<?php
/**
 * Custom table definitions.
 *
 * @package BraintumSearch
 */

namespace BraintumSearch\Support;

/**
 * The two tables Braintum Search owns, and their installation.
 *
 * Two tables rather than options, and the reasoning is the plan's section 17.5:
 * a log is exactly the shape that grows without bound, and an autoloaded option
 * that grows without bound is one of the most common causes of WordPress
 * performance collapse. Run history and per-object failures are logs.
 *
 * Times are stored as Unix timestamps in bigint columns, not as datetime. A
 * datetime column carries no timezone, so every reader has to know which zone
 * the writer meant, and WordPress has three plausible answers. An integer has
 * one meaning everywhere.
 *
 * Installation is lazy. Activation installs the tables eagerly, but a site that
 * was upgraded rather than activated never runs that hook, so the first write
 * checks as well. The check is one non-autoloaded option read, and only on a
 * request that is already recording a run.
 *
 * @since 0.8.0
 */
final class Tables {

	/**
	 * Option holding the installed table version.
	 *
	 * @var string
	 */
	public const OPTION_VERSION = 'braintum_search_db_version';

	/**
	 * Current table layout version.
	 *
	 * Bumped when a column changes. Independent of both the plugin version and
	 * the schema contract version, for the same reason those are independent of
	 * each other: most releases change none of them.
	 *
	 * @var int
	 */
	public const VERSION = 1;

	/**
	 * What ensure() found this request, once it has looked.
	 *
	 * Null until then. Cached so that a request recording many runs checks once,
	 * and so that one whose install failed does not retry it on every write.
	 * A later request does retry, because a failed install records no version.
	 *
	 * @var bool|null
	 */
	private static $ensured = null;

	/**
	 * Whether both tables were found, once this request has looked.
	 *
	 * @var bool|null
	 */
	private static $present = null;

	/**
	 * The index-run table name, with the site prefix.
	 *
	 * @since 0.8.0
	 *
	 * @return string
	 */
	public static function runs(): string {
		global $wpdb;

		return $wpdb->prefix . 'braintum_search_index_runs';
	}

	/**
	 * The failure table name, with the site prefix.
	 *
	 * @since 0.8.0
	 *
	 * @return string
	 */
	public static function failures(): string {
		global $wpdb;

		return $wpdb->prefix . 'braintum_search_failures';
	}

	/**
	 * Install or update the tables if they are not current.
	 *
	 * The recorded version is trusted: it is written only once both tables have
	 * been seen to exist, so a matching version means a past install succeeded.
	 * Anything else installs, and an install that fails leaves no version behind,
	 * so the next request tries again rather than assuming the tables are there.
	 *
	 * @since 0.8.0
	 * @since 1.0.0 Returns whether the tables are present.
	 *
	 * @param bool $force Install even if the version matches.
	 * @return bool Whether both tables are present.
	 */
	public static function ensure( bool $force = false ): bool {
		if ( null !== self::$ensured && ! $force ) {
			return self::$ensured;
		}

		if ( ! $force && (int) get_option( self::OPTION_VERSION, 0 ) === self::VERSION ) {
			self::$ensured = true;

			return true;
		}

		self::$ensured = self::install();

		return self::$ensured;
	}

	/**
	 * Create the tables, and record the version only if they now exist.
	 *
	 * The return value of dbDelta() says nothing useful about failure: it lists
	 * the statements it meant to run, whether or not they ran. So success is
	 * judged by looking for the tables afterwards.
	 *
	 * Database errors are suppressed while it runs. This is called from the
	 * activation hook, where anything printed is "unexpected output", and with
	 * WP_DEBUG on, wpdb prints every failed statement. The failure is not lost:
	 * the version stays unrecorded, the next request retries, and the Tools
	 * screen says history is unavailable until a retry succeeds.
	 *
	 * @since 0.8.0
	 * @since 1.0.0 Returns whether the tables are present, and records the
	 *              version only when they are.
	 *
	 * @return bool Whether both tables are present.
	 */
	public static function install(): bool {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$runs    = self::runs();
		$fails   = self::failures();

		$suppressed = $wpdb->suppress_errors( true );

		/*
		 * dbDelta is particular about formatting: two spaces after PRIMARY KEY,
		 * one field per line, KEY definitions last. Deviating from it makes
		 * dbDelta re-issue ALTER statements on every call, forever.
		 */
		dbDelta(
			"CREATE TABLE {$runs} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				site_id bigint(20) unsigned NOT NULL DEFAULT 0,
				kind varchar(20) NOT NULL DEFAULT '',
				state varchar(20) NOT NULL DEFAULT '',
				target varchar(120) NOT NULL DEFAULT '',
				started_at bigint(20) unsigned NOT NULL DEFAULT 0,
				finished_at bigint(20) unsigned NOT NULL DEFAULT 0,
				processed bigint(20) unsigned NOT NULL DEFAULT 0,
				written bigint(20) unsigned NOT NULL DEFAULT 0,
				removed bigint(20) unsigned NOT NULL DEFAULT 0,
				failed bigint(20) unsigned NOT NULL DEFAULT 0,
				total bigint(20) unsigned NOT NULL DEFAULT 0,
				message varchar(500) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY site_started (site_id,started_at)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$fails} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				run_id bigint(20) unsigned NOT NULL DEFAULT 0,
				site_id bigint(20) unsigned NOT NULL DEFAULT 0,
				object_type varchar(40) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				message varchar(500) NOT NULL DEFAULT '',
				created_at bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY run (run_id)
			) {$charset};"
		);

		// Look again rather than trust a result cached before the install.
		self::$present = null;

		$present = self::exist();

		$wpdb->suppress_errors( $suppressed );

		if ( $present ) {
			update_option( self::OPTION_VERSION, self::VERSION, false );
		} else {
			// No version, so ensure() retries on a later request. Deleted rather
			// than left alone, in case an older version is recorded for tables
			// that have since gone.
			delete_option( self::OPTION_VERSION );
		}

		return $present;
	}

	/**
	 * Whether both tables are present, by asking the database.
	 *
	 * Unlike ensure(), this never installs and never trusts the recorded
	 * version, which is what install() needs to judge its own result.
	 *
	 * @since 0.8.0
	 *
	 * @return bool
	 */
	public static function exist(): bool {
		global $wpdb;

		if ( null !== self::$present ) {
			return self::$present;
		}

		self::$present = false;

		foreach ( array( self::runs(), self::failures() ) as $table ) {
			// esc_like(): the prefix and the names contain underscores, which
			// LIKE would otherwise read as "any character".
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );

			if ( (string) $found !== $table ) {
				return false;
			}
		}

		self::$present = true;

		return true;
	}
}
