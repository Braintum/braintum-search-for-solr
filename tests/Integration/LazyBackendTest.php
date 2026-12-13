<?php
/**
 * Queries that are not searches never build a search backend.
 *
 * @package BraintumSearch
 */

declare( strict_types=1 );

namespace BraintumSearch\Tests\Integration;

use BraintumSearch\Backend\Memory\MemoryBackend;
use BraintumSearch\Bootstrap;
use BraintumSearch\Integration\WooCommerce\ShopIntegration;
use BraintumSearch\Search\FacetRegistry;
use BraintumSearch\Search\FilterRegistry;
use BraintumSearch\Search\SearchService;
use BraintumSearch\Support\Config;
use BraintumSearch\Support\Container;
use BraintumSearch\Support\NullLogger;
use ReflectionMethod;
use WP_Block;
use WP_Query;
use WP_UnitTestCase;

/**
 * Building the search service validates the configured address, which is a DNS
 * lookup. posts_pre_query and the Query Loop filter fire for every menu, widget
 * and listing on a page, so neither may cost one until a search is being answered.
 *
 * @covers \BraintumSearch\Bootstrap
 * @covers \BraintumSearch\Integration\WordPress\QueryIntegration::is_marked
 * @covers \BraintumSearch\Integration\WooCommerce\ShopIntegration::mark_collection_query
 */
final class LazyBackendTest extends WP_UnitTestCase {

	/**
	 * How many times the search service was built.
	 *
	 * @var int
	 */
	private $built = 0;

	public function test_ordinary_queries_do_not_build_the_search_service(): void {
		$this->attach_search();

		new WP_Query( array( 'post_type' => 'post' ) );
		new WP_Query( array( 'post_type' => 'page' ) );
		// A search, but not the page's main query.
		new WP_Query( array( 's' => 'hoodie' ) );
		get_posts( array( 'suppress_filters' => false ) );

		$this->assertSame( 0, $this->built );
	}

	public function test_a_main_query_that_is_not_a_search_does_not_either(): void {
		$this->attach_search();

		$this->go_to( home_url( '/' ) );

		$this->assertSame( 0, $this->built );
	}

	public function test_the_main_search_still_does(): void {
		$this->attach_search();

		$this->go_to( home_url( '/?s=hoodie' ) );

		$this->assertTrue( is_search() );
		$this->assertSame( 1, $this->built );
	}

	public function test_an_ordinary_query_loop_block_does_not_build_it(): void {
		$shop = new ShopIntegration(
			function (): SearchService {
				return $this->service();
			},
			static function (): FilterRegistry {
				return FilterRegistry::defaults();
			},
			new Config(),
			1
		);

		$block = new WP_Block(
			array( 'blockName' => 'core/post-template' ),
			array( 'query' => array( 'postType' => 'post' ) )
		);

		$this->assertSame( array( 'post_type' => 'post' ), $shop->mark_collection_query( array( 'post_type' => 'post' ), $block ) );
		$this->assertSame( 0, $this->built );
	}

	/**
	 * Attach the plugin's own search hooks over a service that counts.
	 */
	private function attach_search(): void {
		$container = new Container();

		$container->instance( 'config', new Config( array( 'search.enabled' => true ) ) );
		$container->instance( 'site_id', 1 );
		$container->instance( 'search.filters', FilterRegistry::defaults() );
		$container->instance( 'search.facets', FacetRegistry::defaults() );
		$container->instance( 'languages', null );
		$container->share(
			'search.service',
			function (): SearchService {
				return $this->service();
			}
		);

		( new ReflectionMethod( Bootstrap::class, 'register_search' ) )->invoke( Bootstrap::instance(), $container );
	}

	/**
	 * A search service, counted.
	 */
	private function service(): SearchService {
		++$this->built;

		return new SearchService( new MemoryBackend( FilterRegistry::defaults(), FacetRegistry::defaults() ), new NullLogger(), 0 );
	}
}
