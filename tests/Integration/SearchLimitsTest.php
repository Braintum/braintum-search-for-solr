<?php
/**
 * What an anonymous visitor cannot do to search: page without limit, read a post
 * that is no longer public, or stop search for everybody else.
 *
 * @package BraintumSearch
 */

declare( strict_types=1 );

namespace BraintumSearch\Tests\Integration;

use BraintumSearch\Backend\Memory\MemoryBackend;
use BraintumSearch\Backend\Solr\Endpoint;
use BraintumSearch\Backend\Solr\HttpTransport;
use BraintumSearch\Backend\Solr\Sender;
use BraintumSearch\Contracts\DocumentRef;
use BraintumSearch\Contracts\Result;
use BraintumSearch\Contracts\SearchHit;
use BraintumSearch\Contracts\SearchQuery;
use BraintumSearch\Contracts\SearchResults;
use BraintumSearch\Integration\WordPress\ResultHydration;
use BraintumSearch\Rest\RateLimiter;
use BraintumSearch\Rest\SearchController;
use BraintumSearch\Search\FacetRegistry;
use BraintumSearch\Search\FilterRegistry;
use BraintumSearch\Search\SearchService;
use BraintumSearch\Support\Config;
use BraintumSearch\Support\Credentials;
use BraintumSearch\Support\Encryption;
use BraintumSearch\Support\NullLogger;
use WP_Error;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * @covers \BraintumSearch\Rest\SearchController::handle
 * @covers \BraintumSearch\Integration\WordPress\ResultHydration
 * @covers \BraintumSearch\Backend\Solr\HttpTransport
 * @covers \BraintumSearch\Support\Config::last_page
 */
final class SearchLimitsTest extends WP_UnitTestCase {

	// -- Paging --------------------------------------------------------------

	public function test_the_endpoint_serves_the_last_page_and_refuses_the_next(): void {
		$this->assertInstanceOf( WP_REST_Response::class, $this->request_page( 20, 50 ) );

		$refused = $this->request_page( 21, 50 );

		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'braintum_search_invalid_page', $refused->get_error_code() );
		$this->assertSame( 400, $refused->get_error_data()['status'] );
		$this->assertSame( 20, $refused->get_error_data()['last_page'] );
	}

	public function test_an_enormous_page_number_is_refused_rather_than_fatal(): void {
		$this->assertInstanceOf( WP_Error::class, $this->request_page( PHP_INT_MAX, 50 ) );
	}

	// -- Posts that are no longer public -------------------------------------

	/**
	 * @dataProvider unpublished
	 *
	 * @param array<string,string> $change What changed after the post was indexed.
	 */
	public function test_a_hit_for_a_post_no_longer_public_is_dropped( array $change ): void {
		$kept   = self::factory()->post->create();
		$hidden = self::factory()->post->create( $change );

		$this->assertSame( array( $kept ), wp_list_pluck( $this->hydrate( array( $hidden, $kept ) ), 'ID' ) );
		$this->assertSame( array( $kept ), $this->hydrate( array( $hidden, $kept ), 'ids' ) );
		$this->assertSame( array( $kept => 0 ), $this->hydrate( array( $hidden, $kept ), 'id=>parent' ) );
	}

	/**
	 * @return array<string,array{0:array<string,string>}>
	 */
	public function unpublished(): array {
		return array(
			'draft'    => array( array( 'post_status' => 'draft' ) ),
			'private'  => array( array( 'post_status' => 'private' ) ),
			'trash'    => array( array( 'post_status' => 'trash' ) ),
			'password' => array( array( 'post_password' => 'secret' ) ),
		);
	}

	public function test_an_attachment_is_as_visible_as_the_post_it_belongs_to(): void {
		// Attachments are not indexed unless a site asks for them, and a site
		// that did must still find them.
		$public  = self::factory()->post->create();
		$private = self::factory()->post->create( array( 'post_status' => 'private' ) );
		$shown   = self::factory()->attachment->create( array( 'post_parent' => $public ) );
		$hidden  = self::factory()->attachment->create( array( 'post_parent' => $private ) );
		$loose   = self::factory()->attachment->create();

		$this->assertSame( array( $shown, $loose ), $this->hydrate( array( $shown, $hidden, $loose ), 'ids' ) );
	}

	public function test_relevance_order_survives(): void {
		$first  = self::factory()->post->create();
		$second = self::factory()->post->create();

		$this->assertSame( array( $second, $first ), $this->hydrate( array( $second, $first ), 'ids' ) );
	}

	// -- Refused requests ----------------------------------------------------

	/**
	 * @dataProvider replies
	 *
	 * @param int    $status HTTP status.
	 * @param string $body   Reply body.
	 * @param string $code   Expected failure code.
	 */
	public function test_a_refused_request_is_told_apart_from_a_failing_server( int $status, string $body, string $code ): void {
		$result = $this->transport( $status, $body )->get( '/select', array( 'q' => 'a' ) );

		$this->assertTrue( $result->is_failure() );
		$this->assertSame( $code, $result->code() );
	}

	/**
	 * @return array<string,array{0:int,1:string,2:string}>
	 */
	public function replies(): array {
		return array(
			'syntax error'       => array( 400, '{"error":{"msg":"Cannot parse"}}', Result::REQUEST_REJECTED ),
			'address too long'   => array( 414, '<h1>URI Too Long</h1>', Result::REQUEST_REJECTED ),
			'headers too long'   => array( 431, '<h1>Too Large</h1>', Result::REQUEST_REJECTED ),
			'server error'       => array( 500, '{"error":{"msg":"Boom"}}', 'solr_error' ),
			'not Solr at all'    => array( 400, '<h1>Bad Request</h1>', 'malformed_response' ),
			'missing collection' => array( 404, '', 'not_found' ),
		);
	}

	// -- Plumbing ------------------------------------------------------------

	/**
	 * @return WP_REST_Response|WP_Error
	 */
	private function request_page( int $page, int $per_page ) {
		$request = new WP_REST_Request( 'GET', '/braintum-search/v1/search' );

		$request->set_default_params(
			array(
				'q'            => 'hoodie',
				'page'         => $page,
				'per_page'     => $per_page,
				'sort'         => 'relevance',
				'post_type'    => array(),
				'filters'      => array(),
				'highlight'    => false,
				'facets'       => array(),
				'facet_parent' => array(),
			)
		);

		$controller = new SearchController(
			static function (): SearchService {
				return new SearchService( new MemoryBackend(), new NullLogger(), 0 );
			},
			FilterRegistry::defaults(),
			FacetRegistry::defaults(),
			new Config(),
			new RateLimiter(),
			1
		);

		return $controller->handle( $request );
	}

	/**
	 * @param int[]  $ids    Posts the index returned, in order.
	 * @param string $fields What the query asks for.
	 * @return array<int,mixed>
	 */
	private function hydrate( array $ids, string $fields = '' ): array {
		$hits = array();

		foreach ( $ids as $id ) {
			$hits[] = new SearchHit( new DocumentRef( 1, 'post', $id ), 1.0 );
		}

		$query = new WP_Query();
		$query->set( 'fields', $fields );

		return ResultHydration::posts( new SearchResults( $hits, count( $hits ), new SearchQuery( 'a', 1 ) ), $query );
	}

	private function transport( int $status, string $body ): HttpTransport {
		$sender = new class( $status, $body ) implements Sender {

			/**
			 * @var int
			 */
			private $status;

			/**
			 * @var string
			 */
			private $body;

			public function __construct( int $status, string $body ) {
				$this->status = $status;
				$this->body   = $body;
			}

			public function send( string $method, string $url, array $headers, ?string $body, int $timeout, bool $verify_tls, int $max_bytes, array $addresses ): Result {
				return Result::success(
					array(
						'status' => $this->status,
						'body'   => $this->body,
					)
				);
			}
		};

		return new HttpTransport(
			new Endpoint( 'http', 'solr.test', 8983, '/solr', 'wordpress' ),
			new Credentials( new Encryption() ),
			new NullLogger(),
			5,
			true,
			$sender
		);
	}
}
