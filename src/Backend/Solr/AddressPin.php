<?php
/**
 * Binds a request to the addresses its host was validated against.
 *
 * @package BraintumSearch
 */

namespace BraintumSearch\Backend\Solr;

/**
 * Makes the HTTP API connect to a validated address, not to a fresh DNS answer.
 *
 * {@see EndpointValidator} judges the addresses a host resolves to. Left alone,
 * the transport would then resolve the host again, and whoever controls that
 * name's DNS could answer the second lookup with an internal address. That is
 * DNS rebinding. While this pin is attached there is no second lookup: the
 * connection can only go where the validator looked.
 *
 * The URL keeps its host name, so the Host header, SNI and the certificate check
 * are unaffected. Only the address is fixed.
 *
 * Both of WordPress's transports are covered, through the hooks core provides:
 * `http_api_curl` for cURL, and `requests-fsockopen.remote_socket` for PHP
 * streams. Neither can affect an unrelated request made meanwhile, because each
 * is keyed on this host and port.
 *
 * Behind WP_PROXY_HOST it has no effect, because the proxy makes the connection
 * and does its own lookup.
 *
 * @since 1.0.0
 */
final class AddressPin {

	/**
	 * First libcurl release that accepts several addresses in one entry, 7.59.0.
	 *
	 * @var int
	 */
	private const CURL_MULTIPLE_ADDRESSES = 0x073b00;

	/**
	 * Host name being pinned.
	 *
	 * @var string
	 */
	private $host;

	/**
	 * Port being pinned.
	 *
	 * @var int
	 */
	private $port;

	/**
	 * Addresses the connection may use. Never empty.
	 *
	 * @var string[]
	 */
	private $addresses;

	/**
	 * Constructor.
	 *
	 * @param string   $host      Host name, as it appears in the URL.
	 * @param int      $port      Port.
	 * @param string[] $addresses Validated addresses. At least one.
	 */
	public function __construct( string $host, int $port, array $addresses ) {
		$this->host      = $host;
		$this->port      = $port;
		$this->addresses = array_values( $addresses );
	}

	/**
	 * Start pinning.
	 *
	 * Last on each hook, so nothing attached earlier has the final say over
	 * where the connection goes.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function attach(): void {
		add_action( 'http_api_curl', array( $this, 'pin_curl' ), PHP_INT_MAX );
		add_action( 'requests-fsockopen.remote_socket', array( $this, 'pin_socket' ), PHP_INT_MAX );
	}

	/**
	 * Stop pinning.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function detach(): void {
		remove_action( 'http_api_curl', array( $this, 'pin_curl' ), PHP_INT_MAX );
		remove_action( 'requests-fsockopen.remote_socket', array( $this, 'pin_socket' ), PHP_INT_MAX );
	}

	/**
	 * Pin a cURL handle WordPress is about to use.
	 *
	 * @since 1.0.0
	 *
	 * @param \CurlHandle $handle Handle.
	 * @return void
	 */
	public function pin_curl( $handle ): void {
		$version = curl_version(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_version -- Describes the library behind the handle core passed in. No request is made.
		$number  = is_array( $version ) ? (int) $version['version_number'] : 0;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The handle belongs to the WordPress HTTP API, and http_api_curl exists for setting options on it.
		curl_setopt( $handle, CURLOPT_RESOLVE, array( $this->curl_entry( $number >= self::CURL_MULTIPLE_ADDRESSES ) ) );
	}

	/**
	 * Pin the address the streams transport is about to open.
	 *
	 * Replaced only when it is this host's. A configured proxy has already put
	 * its own address here, and must keep it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $remote_socket Address, such as "tcp://solr.example.com:8983".
	 *                              Passed by reference.
	 * @return void
	 */
	public function pin_socket( &$remote_socket ): void {
		foreach ( array( 'tcp', 'ssl' ) as $scheme ) {
			if ( $scheme . '://' . $this->host . ':' . $this->port === $remote_socket ) {
				$remote_socket = $scheme . '://' . $this->socket_address() . ':' . $this->port;

				return;
			}
		}
	}

	/**
	 * The CURLOPT_RESOLVE entry for this host.
	 *
	 * Every address, so cURL can still try the next when one does not answer.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $several Whether this libcurl accepts more than one address.
	 * @return string
	 */
	public function curl_entry( bool $several = true ): string {
		$addresses = $several ? $this->addresses : array_slice( $this->addresses, 0, 1 );

		return $this->host . ':' . $this->port . ':' . implode( ',', $addresses );
	}

	/**
	 * The first address, bracketed when it is IPv6.
	 *
	 * @return string
	 */
	private function socket_address(): string {
		$address = (string) ( $this->addresses[0] ?? '' );

		return false === strpos( $address, ':' ) ? $address : '[' . $address . ']';
	}
}
