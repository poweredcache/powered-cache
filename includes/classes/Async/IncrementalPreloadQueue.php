<?php
/**
 * URL store and worker for partial cache preloads.
 *
 * @package PoweredCache
 */

namespace PoweredCache\Async;

use PoweredCache\Preloader;
use function PoweredCache\Utils\get_settings as get_cache_settings;
use function PoweredCache\Utils\log;

// %i is available since WordPress 6.2.
// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnsupportedPlaceholder

/**
 * Coalesce repeated invalidations before they reach Action Scheduler.
 */
class IncrementalPreloadQueue {

	public const ACTION_HOOK = 'powered_cache_incremental_preload';

	private const RECOVERY_HOOK = 'powered_cache_recover_incremental_preload';
	private const CLEANUP_HOOK = 'powered_cache_clean_incremental_preload_history';
	// Preserve the option written by the first version of the queue.
	private const SCHEMA_VERSION_OPTION = 'powered_cache_incremental_preload_installed';
	private const SCHEMA_VERSION = 2;
	private const HISTORY_DAYS = 30;
	private const CLEANUP_BATCH = 500;
	private const DEBOUNCE = 10;
	private const BATCH_SIZE = 5;
	private const TIME_BUDGET = 10;

	/**
	 * Sites already woken during this request.
	 *
	 * @var array
	 */
	private static $woken = [];

	/**
	 * Register the site-local worker and its recovery callback.
	 */
	public static function setup() {
		add_action( self::ACTION_HOOK, [ self::class, 'run' ] );
		add_action( self::RECOVERY_HOOK, [ self::class, 'recover' ] );
		add_action( self::CLEANUP_HOOK, [ self::class, 'cleanup' ] );
	}

	/**
	 * Persist a request's eligible URLs and return any that still need the legacy queue.
	 *
	 * @param array $urls URLs prepared by the preloader.
	 * @return array
	 */
	public static function enqueue( array $urls ) {
		if ( ! $urls || ! self::maybe_install_schema() ) {
			return $urls;
		}

		global $wpdb;
		$pending   = array_values( array_unique( $urls ) );
		$remaining = [];
		$site_id   = get_current_blog_id();
		$network   = get_current_network_id();
		$due       = time() + self::DEBOUNCE;
		$token     = wp_generate_uuid4();

		// Use a consistent order when concurrent bulk writes contain the same URLs.
		sort( $pending, SORT_STRING );
		// Keep a recovery event available if the request exits after persisting URLs.
		self::schedule_recovery();
		foreach ( array_chunk( $pending, 50 ) as $batch ) {
			$values = [];
			foreach ( $batch as $url ) {
				array_push( $values, $network, $site_id, hash( 'sha256', $url ), $url, $token, $due );
			}
			$placeholders = implode( ', ', array_fill( 0, count( $batch ), '(%d, %d, %s, %s, %s, %d)' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$written = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (network_id, site_id, url_hash, url, token, due) VALUES {$placeholders} ON DUPLICATE KEY UPDATE token = %s, due = GREATEST(due, %d)", self::table(), ...array_merge( $values, [ $token, $due ] ) ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			if ( false === $written ) {
				array_push( $remaining, ...$batch );
			}
		}
		if ( count( $remaining ) < count( $pending ) ) {
			self::schedule_recovery();
			self::schedule( $due );
		}
		return $remaining;
	}

	/**
	 * Process a bounded batch for the current site.
	 *
	 * @throws \RuntimeException When the pending URL store cannot be read or updated.
	 */
	public static function run() {
		if ( ! get_site_option( self::SCHEMA_VERSION_OPTION ) ) {
			return;
		}
		global $wpdb;
		$lock = 'pc-incremental-' . md5( $wpdb->dbname . ':' . $wpdb->prefix );
		self::schedule_recovery();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}
		try {
			$track_results = self::maybe_install_schema();
			if ( $track_results ) {
				self::schedule_cleanup( DAY_IN_SECONDS );
			}
			self::process( $track_results );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Warm due URLs, acknowledging only the version that was read.
	 *
	 * @param bool $track_results Whether the URL history columns are available.
	 * @throws \RuntimeException When the pending URL store cannot be read or updated.
	 */
	private static function process( $track_results ) {
		global $wpdb;
		$settings = get_cache_settings();
		if ( empty( $settings['enable_cache_preload'] ) || empty( $settings['enable_page_cache'] ) ) {
			self::cancel();
			return;
		}

		$network  = get_current_network_id();
		$site_id  = get_current_blog_id();
		$deadline = microtime( true ) + self::TIME_BUDGET;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT url, url_hash, token FROM %i WHERE network_id = %d AND site_id = %d AND due > 0 AND due <= %d ORDER BY due, url_hash LIMIT %d', self::table(), $network, $site_id, time(), self::BATCH_SIZE ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Powered Cache could not read pending preload URLs.' );
		}

		$retry  = 0;
		$worker = CachePreloader::factory();
		foreach ( $rows as $row ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			if ( ! $worker->should_continue() ) {
				$retry = time() + ActionSchedulerProcess::RETRY_DELAY;
				break;
			}
			$result = 'skipped';
			if ( Preloader::factory()->should_preload_url( $row->url ) ) {
				$result = $worker->process_incremental_url( $row->url, $settings, $track_results );
			}
			if ( $track_results ) {
				$checked = time();
				$saved = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET due = 0, last_result = %s, last_checked_at = %d, last_warmed_at = GREATEST(last_warmed_at, %d) WHERE network_id = %d AND site_id = %d AND url_hash = %s AND token = %s AND due > 0',
						self::table(),
						$result,
						$checked,
						'warmed' === $result ? $checked : 0,
						$network,
						$site_id,
						$row->url_hash,
						$row->token
					)
				);
			} else {
				$saved = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE network_id = %d AND site_id = %d AND url_hash = %s AND token = %s AND due > 0', self::table(), $network, $site_id, $row->url_hash, $row->token ) );
			}
			if ( false === $saved ) {
				throw new \RuntimeException( 'Powered Cache could not acknowledge a preload URL.' );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		$next = self::next_due();
		if ( $next ) {
			self::schedule( max( $next, $retry ), true );
		}
	}

	/**
	 * Restore a missing Action Scheduler task while URLs are pending.
	 */
	public static function recover() {
		$due = self::next_due();
		if ( $due ) {
			unset( self::$woken[ get_current_blog_id() ] );
			self::schedule_recovery();
			self::schedule( $due );
		}
	}

	/**
	 * Get the next due time for this site, including work waiting for a runner.
	 *
	 * @return int
	 */
	public static function next_due() {
		if ( ! get_site_option( self::SCHEMA_VERSION_OPTION ) ) {
			return 0;
		}
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(due) FROM %i WHERE network_id = %d AND site_id = %d AND due > 0', self::table(), get_current_network_id(), get_current_blog_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Summarize the current site queue and retained URL results.
	 *
	 * @return array Empty when the history schema is unavailable.
	 */
	public static function get_stats() {
		if ( self::SCHEMA_VERSION !== (int) get_site_option( self::SCHEMA_VERSION_OPTION ) ) {
			return [];
		}
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$stats = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COALESCE(SUM(due > 0), 0) AS pending,
					COALESCE(SUM(due = 0 AND last_result = 'warmed'), 0) AS warmed,
					COALESCE(SUM(due = 0 AND last_result = 'cached'), 0) AS cached,
					COALESCE(SUM(due = 0 AND last_result = 'unconfirmed'), 0) AS unconfirmed,
					COALESCE(SUM(due = 0 AND last_result = 'skipped'), 0) AS skipped,
					COALESCE(MAX(last_warmed_at), 0) AS last_warmed_at
				FROM %i
				WHERE network_id = %d AND site_id = %d AND (due > 0 OR last_checked_at >= %d)",
				self::table(),
				get_current_network_id(),
				get_current_blog_id(),
				time() - self::HISTORY_DAYS * DAY_IN_SECONDS
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return $stats ? array_map( 'intval', $stats ) + [ 'history_days' => self::HISTORY_DAYS ] : [];
	}

	/**
	 * Discard pending work and history for exact URLs on the current site.
	 *
	 * @param array $urls URLs that have been removed.
	 */
	public static function remove_urls( array $urls ) {
		if ( ! $urls || ! get_site_option( self::SCHEMA_VERSION_OPTION ) ) {
			return;
		}

		global $wpdb;
		$hashes       = array_map(
			static function ( $url ) {
				return hash( 'sha256', $url );
			},
			$urls
		);
		$placeholders = implode( ', ', array_fill( 0, count( $hashes ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE network_id = %d AND site_id = %d AND url_hash IN ({$placeholders})", self::table(), get_current_network_id(), get_current_blog_id(), ...array_values( $hashes ) ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( false === $removed ) {
			log( 'Could not remove deleted URLs from the incremental preload queue.' );
		}
	}

	/**
	 * Remove expired results in bounded batches and leave pending URLs in place.
	 */
	public static function cleanup() {
		if ( self::SCHEMA_VERSION !== (int) get_site_option( self::SCHEMA_VERSION_OPTION ) ) {
			return;
		}
		global $wpdb;
		$network = get_current_network_id();
		$site_id = get_current_blog_id();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE network_id = %d AND site_id = %d AND due = 0 AND last_checked_at < %d ORDER BY last_checked_at LIMIT %d', self::table(), $network, $site_id, time() - self::HISTORY_DAYS * DAY_IN_SECONDS, self::CLEANUP_BATCH ) );
		if ( self::CLEANUP_BATCH === $deleted ) {
			self::schedule_cleanup( MINUTE_IN_SECONDS );
		} elseif ( false === $deleted || $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE network_id = %d AND site_id = %d AND due = 0 LIMIT 1', self::table(), $network, $site_id ) ) ) {
			self::schedule_cleanup( DAY_IN_SECONDS );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Keep one history cleanup event on this site.
	 *
	 * @param int $delay Seconds until cleanup.
	 */
	private static function schedule_cleanup( $delay ) {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::CLEANUP_HOOK );
		}
	}

	/**
	 * Keep at most one pending continuation on the current site.
	 *
	 * @param int  $due Earliest run time.
	 * @param bool $continuation Whether the current worker already holds the site lock.
	 */
	private static function schedule( $due, $continuation = false ) {
		if ( ! function_exists( 'as_schedule_single_action' ) || ( class_exists( '\ActionScheduler', false ) && ! \ActionScheduler::is_initialized() ) ) {
			return;
		}

		$group   = ActionSchedulerProcess::ACTION_SCHEDULER_GROUP;
		$site_id = get_current_blog_id();
		if ( $continuation ) {
			$query = [
				'hook'     => self::ACTION_HOOK,
				'group'    => $group,
				'status'   => 'pending',
				'per_page' => 1,
			];
			if ( as_get_scheduled_actions( $query, 'ids' ) ) {
				return;
			}
		} elseif ( ! empty( self::$woken[ $site_id ] ) || as_has_scheduled_action( self::ACTION_HOOK, [], $group ) ) {
			self::$woken[ $site_id ] = true;
			return;
		}

		// Unique actions also match a running action. The locked worker can schedule its successor.
		self::$woken[ $site_id ] = (bool) as_schedule_single_action( max( time(), $due ), self::ACTION_HOOK, [], $group, ! $continuation, CachePreloader::preload_action_priority() );
	}

	/**
	 * Keep a single WP-Cron event to recover a missing scheduler wake-up.
	 */
	private static function schedule_recovery() {
		if ( ! wp_next_scheduled( self::RECOVERY_HOOK ) ) {
			wp_schedule_single_event( time() + ActionSchedulerProcess::RETRY_DELAY, self::RECOVERY_HOOK );
		}
	}

	/**
	 * Clear pending work for the current site or network.
	 *
	 * @param bool $network_wide Whether the whole network has disabled preloading.
	 */
	public static function cancel( $network_wide = false ) {
		$version = (int) get_site_option( self::SCHEMA_VERSION_OPTION );
		if ( ! $version ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		$network = get_current_network_id();
		$site_id = get_current_blog_id();
		$scope = $network_wide
			? $wpdb->prepare( 'network_id = %d', $network )
			: $wpdb->prepare( 'network_id = %d AND site_id = %d', $network, $site_id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The scope contains only prepared site IDs.
		if ( self::SCHEMA_VERSION === $version ) {
			$kept = $wpdb->query( $wpdb->prepare( "UPDATE %i SET due = 0 WHERE {$scope} AND due > 0 AND last_checked_at > 0", $table ) );
			$deleted = false === $kept ? false : $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE {$scope} AND due > 0 AND last_checked_at = 0", $table ) );
		} else {
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE {$scope} AND due > 0", $table ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( false === $deleted ) {
			log( 'Could not clear pending incremental preload URLs.' );
			return;
		}
		unset( self::$woken[ $site_id ] );
		self::clear_schedule();
	}

	/**
	 * Remove the current site's queued callback and recovery event.
	 *
	 * @param bool $uninstall Whether to remove the history cleanup as well.
	 */
	public static function clear_schedule( $uninstall = false ) {
		wp_clear_scheduled_hook( self::RECOVERY_HOOK );
		if ( $uninstall ) {
			wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		}
		if ( function_exists( 'as_unschedule_all_actions' ) && ( ! class_exists( '\ActionScheduler', false ) || \ActionScheduler::is_initialized() ) ) {
			as_unschedule_all_actions( self::ACTION_HOOK, [], ActionSchedulerProcess::ACTION_SCHEDULER_GROUP );
		}
	}

	/**
	 * Remove the pending URL table with the plugin.
	 */
	public static function uninstall() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		delete_site_option( self::SCHEMA_VERSION_OPTION );
	}

	/**
	 * Install or upgrade the shared preload queue table.
	 *
	 * @return bool
	 */
	public static function maybe_install_schema() {
		$version = (int) get_site_option( self::SCHEMA_VERSION_OPTION );
		if ( self::SCHEMA_VERSION === $version ) {
			return true;
		}

		global $wpdb;
		$table = self::table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $version || ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			$collation = $wpdb->get_charset_collate();
			$created = $wpdb->query(
				$wpdb->prepare(
					"CREATE TABLE IF NOT EXISTS %i (
						network_id bigint unsigned NOT NULL,
						site_id bigint unsigned NOT NULL,
						url_hash char(64) CHARACTER SET ascii NOT NULL,
						url text NOT NULL,
						token char(36) CHARACTER SET ascii NOT NULL,
						due bigint unsigned NOT NULL,
						last_result varchar(16) NOT NULL DEFAULT '',
						last_checked_at bigint unsigned NOT NULL DEFAULT 0,
						last_warmed_at bigint unsigned NOT NULL DEFAULT 0,
						PRIMARY KEY (network_id, site_id, url_hash),
						KEY due (network_id, site_id, due),
						KEY history (network_id, site_id, due, last_checked_at)
					) ENGINE=InnoDB {$collation}",
					$table
				)
			);
			if ( false === $created ) {
				log( 'Could not create the incremental preload table. Using the legacy queue.' );
				return false;
			}
		}

		// Add the result fields together so existing pending rows keep their due time and token.
		$has_history = $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like( 'last_warmed_at' ) );
		if ( ! $wpdb->get_var( $has_history ) ) {
			$previous = $wpdb->suppress_errors();
			try {
				$upgraded = $wpdb->query(
					$wpdb->prepare(
						"ALTER TABLE %i
						ADD COLUMN last_result varchar(16) NOT NULL DEFAULT '',
						ADD COLUMN last_checked_at bigint unsigned NOT NULL DEFAULT 0,
						ADD COLUMN last_warmed_at bigint unsigned NOT NULL DEFAULT 0,
						ADD KEY history (network_id, site_id, due, last_checked_at)",
						$table
					)
				);
			} finally {
				$wpdb->suppress_errors( $previous );
			}
			if ( false === $upgraded && ! $wpdb->get_var( $has_history ) ) {
				log( 'Could not upgrade the incremental preload table. Using the legacy queue.' );
				return false;
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

		return update_site_option( self::SCHEMA_VERSION_OPTION, self::SCHEMA_VERSION ) || self::SCHEMA_VERSION === (int) get_site_option( self::SCHEMA_VERSION_OPTION );
	}

	/**
	 * Keep multisite queues in one table, scoped by network and site in every query.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'powered_cache_preload_queue';
	}
}
