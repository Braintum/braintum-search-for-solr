<?php
/**
 * History table installation tests.
 *
 * @package BraintumSearch
 */

declare( strict_types=1 );

namespace BraintumSearch\Tests\Integration;

use BraintumSearch\Indexing\RunHistory;
use BraintumSearch\Support\Tables;
use ReflectionProperty;
use WP_UnitTestCase;

/**
 * A failed install must leave no version behind, so a later request retries
 * instead of assuming tables that are not there. WordPress.org's review caught
 * the version being recorded regardless.
 *
 * The tables are created and dropped for real, so this runs outside the
 * per-test transaction: CREATE and DROP commit implicitly in MySQL.
 *
 * @covers \BraintumSearch\Support\Tables
 * @covers \BraintumSearch\Indexing\RunHistory::available
 * @covers \BraintumSearch\Indexing\RunHistory::open
 */
final class TablesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();

		// The test framework turns CREATE TABLE into CREATE TEMPORARY TABLE,
		// which SHOW TABLES does not list. Real tables are what is under test.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->drop_tables();
	}

	public function tear_down(): void {
		remove_all_filters( 'dbdelta_create_queries' );

		// Leave the tables installed, as the rest of the suite expects.
		$this->forget();
		Tables::ensure( true );

		parent::tear_down();
	}

	public function test_install_creates_both_tables_and_records_the_version(): void {
		$this->assertTrue( Tables::install() );
		$this->assertTrue( $this->table_exists( Tables::runs() ) );
		$this->assertTrue( $this->table_exists( Tables::failures() ) );
		$this->assertSame( Tables::VERSION, (int) get_option( Tables::OPTION_VERSION ) );
	}

	public function test_a_failed_install_records_no_version_and_prints_nothing(): void {
		update_option( Tables::OPTION_VERSION, Tables::VERSION, false );

		$this->fail_creation();

		ob_start();
		$installed = Tables::install();
		$output    = (string) ob_get_clean();

		$this->assertFalse( $installed );
		$this->assertFalse( get_option( Tables::OPTION_VERSION ), 'A stale version must not survive a failed install either.' );
		$this->assertSame( '', $output, 'Activation must print nothing, even when the install fails.' );
	}

	public function test_ensure_retries_on_a_later_request_after_a_failure(): void {
		$this->fail_creation();

		$this->assertFalse( Tables::ensure() );

		// The same request does not retry on every write.
		remove_all_filters( 'dbdelta_create_queries' );
		$this->assertFalse( Tables::ensure() );

		// A new request does, and succeeds once the cause is gone.
		$this->forget();

		$this->assertTrue( Tables::ensure() );
		$this->assertTrue( $this->table_exists( Tables::runs() ) );
		$this->assertSame( Tables::VERSION, (int) get_option( Tables::OPTION_VERSION ) );
	}

	public function test_history_skips_writes_when_the_tables_are_missing(): void {
		$this->fail_creation();

		$history = new RunHistory( get_current_blog_id() );

		ob_start();
		$run_id = $history->open( 'full', 10 );
		$history->record_failures( 1, array( 'post-1' => 'Refused.' ) );
		$history->close( 1, 'complete' );
		$output = (string) ob_get_clean();

		$this->assertSame( 0, $run_id );
		$this->assertFalse( $history->available() );
		$this->assertSame( array(), $history->recent() );
		$this->assertSame( '', $output, 'No database error may be printed for a missing table.' );
	}

	/**
	 * Make dbDelta() create nothing, as a database user without CREATE would.
	 *
	 * @return void
	 */
	private function fail_creation(): void {
		add_filter( 'dbdelta_create_queries', '__return_empty_array' );
	}

	/**
	 * Drop both tables and the recorded version.
	 *
	 * @return void
	 */
	private function drop_tables(): void {
		global $wpdb;

		foreach ( array( Tables::runs(), Tables::failures() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

		delete_option( Tables::OPTION_VERSION );

		$this->forget();
	}

	/**
	 * Clear what Tables remembers for the current request, as a new one would.
	 *
	 * @return void
	 */
	private function forget(): void {
		foreach ( array( 'ensured', 'present' ) as $name ) {
			( new ReflectionProperty( Tables::class, $name ) )->setValue( null, null );
		}
	}

	/**
	 * Whether a table exists, asked directly rather than through Tables.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
