<?php
/**
 * Requests go to the validated address, and nowhere else.
 *
 * @package BraintumSearch
 */

declare( strict_types=1 );

namespace BraintumSearch\Tests\Integration;

use BraintumSearch\Backend\Solr\AddressPin;
use BraintumSearch\Backend\Solr\Endpoint;
use BraintumSearch\Backend\Solr\HttpTransport;
use BraintumSearch\Backend\Solr\WpHttpSender;
use BraintumSearch\Contracts\Result;
use BraintumSearch\Support\Credentials;
use BraintumSearch\Support\Encryption;
use BraintumSearch\Support\NullLogger;
use WP_UnitTestCase;
use WpOrg\Requests\Transport\Curl;
use WpOrg\Requests\Transport\Fsockopen;

/**
 * Sends real requests to a local server under a name ending in ".invalid",
 * which RFC 2606 reserves so that it never resolves. A reply can therefore only
 * mean the connection used the pinned address rather than looking the name up.
 *
 * @covers \BraintumSearch\Backend\Solr\AddressPin
 * @covers \BraintumSearch\Backend\Solr\WpHttpSender
 * @covers \BraintumSearch\Backend\Solr\HttpTransport
 */
final class AddressPinTest extends WP_UnitTestCase {

	private const HOST = 'solr.invalid';

	/**
	 * The local server's process.
	 *
	 * @var resource|null
	 */
	private static $server = null;

	/**
	 * The local server's port.
	 *
	 * @var int
	 */
	private static $port = 0;

	/**
	 * The script the local server runs.
	 *
	 * @var string
	 */
	private static $script = '';

	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		// Ask the system for a free port, then hand it to the server.
		$probe      = stream_socket_server( 'tcp://127.0.0.1:0' );
		self::$port = (int) substr( strrchr( (string) stream_socket_get_name( $probe, false ), ':' ), 1 );
		fclose( $probe );

		self::$script = (string) tempnam( sys_get_temp_dir(), 'pin' );
		file_put_contents( self::$script, '<?php header( "Content-Type: application/json" ); echo json_encode( array( "host" => $_SERVER["HTTP_HOST"] ) );' );

		$pipes        = array();
		self::$server = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- A test needs a real server to connect to.
			array( PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$script ),
			array(
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);

		for ( $i = 0; $i < 100; $i++ ) {
			$socket = @stream_socket_client( 'tcp://127.0.0.1:' . self::$port, $code, $message, 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Refused until the server is up.

			if ( false !== $socket ) {
				fclose( $socket );
				return;
			}

			usleep( 50000 );
		}

		self::fail( 'The local server did not start.' );
	}

	public static function tear_down_after_class(): void {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server );
			proc_close( self::$server );
		}

		unlink( self::$script );

		parent::tear_down_after_class();
	}

	/**
	 * @return array<string,array{0:string}>
	 */
	public function transports(): array {
		return array(
			'cURL'    => array( Curl::class ),
			'streams' => array( Fsockopen::class ),
		);
	}

	/**
	 * @dataProvider transports
	 */
	public function test_the_connection_uses_the_validated_address( string $transport ): void {
		$this->use_transport( $transport );

		$result = $this->solr( array( '127.0.0.1' ) )->get_admin( 'admin/info/system' );

		$this->assertTrue( $result->is_ok(), $result->message() );
		$this->assertSame( self::HOST . ':' . self::$port, $result->value()['host'], 'The host name still reaches the server.' );
	}

	/**
	 * @dataProvider transports
	 */
	public function test_the_pin_does_not_outlive_the_request( string $transport ): void {
		$this->use_transport( $transport );

		// Compared rather than expected to be empty: WooCommerce keeps a
		// listener of its own on the first of these.
		$before = $this->listeners();

		$this->solr( array( '127.0.0.1' ) )->get_admin( 'admin/info/system' );

		$this->assertWPError( wp_remote_get( 'http://' . self::HOST . ':' . self::$port . '/' ) );
		$this->assertSame( $before, $this->listeners() );
	}

	/**
	 * How many listeners each hook the pin uses has.
	 *
	 * @return array<string,int>
	 */
	private function listeners(): array {
		$counts = array();

		foreach ( array( 'http_api_curl', 'requests-fsockopen.remote_socket' ) as $hook ) {
			$callbacks       = isset( $GLOBALS['wp_filter'][ $hook ] ) ? $GLOBALS['wp_filter'][ $hook ]->callbacks : array();
			$counts[ $hook ] = array_sum( array_map( 'count', $callbacks ) );
		}

		return $counts;
	}

	public function test_a_host_without_a_validated_address_is_never_contacted(): void {
		$sent = $this->count_requests();

		$this->assertSame( 'unresolvable', $this->solr( array() )->get_admin( 'admin/info/system' )->code() );
		$this->assertSame( 0, $sent->count );
	}

	public function test_an_address_literal_needs_no_pin(): void {
		$result = $this->send( 'http://127.0.0.1:' . self::$port . '/', array( '127.0.0.1' ) );

		$this->assertTrue( $result->is_ok(), $result->message() );
	}

	public function test_a_proxy_address_is_left_alone(): void {
		$pin    = new AddressPin( self::HOST, 8983, array( '203.0.113.10' ) );
		$socket = 'tcp://proxy.example.com:3128';

		$pin->pin_socket( $socket );

		$this->assertSame( 'tcp://proxy.example.com:3128', $socket );
	}

	public function test_ipv6_addresses_are_written_as_each_transport_expects(): void {
		$pin    = new AddressPin( self::HOST, 8983, array( '2001:db8::10', '203.0.113.10' ) );
		$socket = 'ssl://' . self::HOST . ':8983';

		$pin->pin_socket( $socket );

		$this->assertSame( 'ssl://[2001:db8::10]:8983', $socket );
		$this->assertSame( self::HOST . ':8983:2001:db8::10,203.0.113.10', $pin->curl_entry() );
		$this->assertSame( self::HOST . ':8983:2001:db8::10', $pin->curl_entry( false ) );
	}

	/**
	 * Make the HTTP API use one transport.
	 *
	 * @param string $transport Transport class.
	 */
	private function use_transport( string $transport ): void {
		add_action(
			'requests-requests.before_request',
			static function ( &$url, &$headers, &$data, &$type, &$options ) use ( $transport ): void {
				$options['transport'] = $transport;
			},
			10,
			5
		);
	}

	/**
	 * Count requests, and let none out.
	 *
	 * @return object{count:int}
	 */
	private function count_requests(): object {
		$sent = (object) array( 'count' => 0 );

		add_filter(
			'pre_http_request',
			static function () use ( $sent ) {
				++$sent->count;

				return new \WP_Error( 'blocked', 'Blocked by the test.' );
			}
		);

		return $sent;
	}

	/**
	 * A transport for the local server, validated to the given addresses.
	 *
	 * @param string[] $addresses Addresses.
	 */
	private function solr( array $addresses ): HttpTransport {
		return new HttpTransport(
			new Endpoint( 'http', self::HOST, self::$port, '/solr', 'wordpress', $addresses ),
			new Credentials( new Encryption() ),
			new NullLogger(),
			5
		);
	}

	/**
	 * Send straight through the sender.
	 *
	 * @param string   $url       URL.
	 * @param string[] $addresses Addresses.
	 */
	private function send( string $url, array $addresses ): Result {
		return ( new WpHttpSender() )->send( 'GET', $url, array(), null, 5, true, 1024, $addresses );
	}
}
