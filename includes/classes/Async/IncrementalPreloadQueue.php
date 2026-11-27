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
	private const SCHEMA_VERSION = 5;
	private const NEXT_REQUEST = 'powered_cache_preload_next_request';
	private const HISTORY_DAYS = 30;
	private const CLEANUP_BATCH = 500;
	private const DEBOUNCE = 10;
	private const BATCH_SIZE = 5;
	private const MAX_CHECKS = 50;
	private const MAX_REQUESTS = 4;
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
			$written = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (network_id, site_id, url_hash, url, token, due) VALUES {$placeholders} ON DUPLICATE KEY UPDATE token = %s, due = GREATEST(due, %d), retry_at = 0, variant_state = 0", self::table(), ...array_merge( $values, [ $token, $due ] ) ) );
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
		self::schedule_recovery();
		self::with_worker_lock(
			static function () {
				$shared = self::maybe_install_schema();
				if ( (int) get_site_option( self::SCHEMA_VERSION_OPTION ) >= 2 ) {
					self::schedule_cleanup( DAY_IN_SECONDS );
				}
				if ( ! $shared ) {
					self::process_legacy( (int) get_site_option( self::SCHEMA_VERSION_OPTION ) >= 2 );
					return;
				}
				$settings = get_cache_settings();
				if ( empty( $settings['enable_cache_preload'] ) || empty( $settings['enable_page_cache'] ) ) {
					self::cancel();
					return;
				}
				self::process_batch( $settings );
			}
		);
	}

	/**
	 * Serialize warming on a site across the discovery and incremental callbacks.
	 *
	 * @param callable $callback Worker operation.
	 * @return mixed Null if another request owns the worker.
	 */
	private static function with_worker_lock( callable $callback ) {
		global $wpdb;
		$lock = 'pc-incremental-' . md5( $wpdb->dbname . ':' . $wpdb->prefix );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return null;
		}
		try {
			return $callback();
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
	private static function process_legacy( $track_results ) {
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
	 * Add a discovered batch without reopening URLs already checked in this run.
	 *
	 * @param string $run_id Full preload run.
	 * @param array  $urls Discovered URLs.
	 * @throws \RuntimeException When a batch cannot be persisted.
	 */
	public static function enqueue_run( $run_id, array $urls ) {
		global $wpdb;
		$network_id = get_current_network_id();
		$site_id    = get_current_blog_id();
		$now        = time();
		sort( $urls, SORT_STRING );

		foreach ( array_chunk( $urls, 50 ) as $batch ) {
			$values = [];
			foreach ( $batch as $url ) {
				array_push( $values, $network_id, $site_id, hash( 'sha256', $url ), $url, $run_id, $now, $run_id );
			}
			$placeholders = implode( ', ', array_fill( 0, count( $batch ), '(%d, %d, %s, %s, %s, 0, %d, %s)' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			$written = $wpdb->query(
				$wpdb->prepare(
					"INSERT INTO %i (network_id, site_id, url_hash, url, token, due, run_queued_at, run_id)
				VALUES {$placeholders}
				ON DUPLICATE KEY UPDATE run_result = IF(run_id = %s, run_result, ''), retry_at = IF(run_id <> %s AND due = 0, 0, retry_at), variant_state = IF(run_id <> %s AND due = 0, 0, variant_state), run_queued_at = IF(run_id <> %s, %d, run_queued_at), run_id = %s",
					self::table(),
					...array_merge( $values, [ $run_id, $run_id, $run_id, $run_id, $now, $run_id ] )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $written ) {
				throw new \RuntimeException( 'Powered Cache could not save a discovered preload batch.' );
			}
		}
	}

	/**
	 * Drain the current site's discovered URLs through the same worker as invalidated URLs.
	 *
	 * @param string $run_id Full preload run.
	 * @param array  $settings Cache settings.
	 * @return array Worker status and next eligible time.
	 */
	public static function run_discovered( $run_id, array $settings ) {
		return self::with_worker_lock(
			static function () use ( $run_id, $settings ) {
				self::schedule_cleanup( DAY_IN_SECONDS );
				return self::process_batch( $settings, $run_id );
			}
		) ?? [
			'due' => time() + 1,
			'waiting' => 'worker',
		];
	}

	/**
	 * Prioritize invalidations, then work through the bounded discovery batch.
	 *
	 * @param array  $settings Cache settings.
	 * @param string $run_id Full preload run while draining discoveries.
	 * @return array Worker status and next eligible time.
	 * @throws \RuntimeException When the queue cannot be read or updated.
	 */
	private static function process_batch( array $settings, $run_id = '' ) {
		global $wpdb;
		$table      = self::table();
		$network_id = get_current_network_id();
		$site_id    = get_current_blog_id();
		$now        = time();
		$deadline   = microtime( true ) + self::TIME_BUDGET;
		$rows       = [];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		if ( ! empty( $settings['enable_cache_preload'] ) ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT url, url_hash, token, retry_at, variant_state FROM %i WHERE network_id = %d AND site_id = %d AND due > 0 AND due <= %d ORDER BY due, url_hash LIMIT %d', $table, $network_id, $site_id, $now, self::MAX_CHECKS ) );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( 'Powered Cache could not read invalidated preload URLs.' );
			}
		}
		if ( $run_id && count( $rows ) < self::MAX_CHECKS ) {
			$max_due    = empty( $settings['enable_cache_preload'] ) ? $now : 0;
			$discovered = $wpdb->get_results( $wpdb->prepare( "SELECT url, url_hash, token, retry_at, variant_state FROM %i WHERE network_id = %d AND site_id = %d AND run_id = %s AND run_result = '' AND due <= %d AND retry_at <= %d ORDER BY url_hash LIMIT %d", $table, $network_id, $site_id, $run_id, $max_due, $now, self::MAX_CHECKS - count( $rows ) ) );
			if ( $wpdb->last_error ) {
				throw new \RuntimeException( 'Powered Cache could not read discovered preload URLs.' );
			}
			$rows = array_merge( $rows, $discovered );
		}

		$pacing     = $rows ? get_transient( self::NEXT_REQUEST ) : false;
		$next_request = (float) ( $pacing['next'] ?? 0 );
		$previous_request = $next_request;
		$wait_until = 0;
		$waiting    = '';
		$worker     = CachePreloader::factory();
		$request_budget = self::MAX_REQUESTS;
		$scheduler_checked = $request_budget;
		try {
			foreach ( $rows as $row ) {
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				if ( $run_id && $scheduler_checked !== $request_budget ) {
					$scheduler_checked = $request_budget;
					if ( FullPreload::has_due_non_preload_actions() ) {
						$wait_until = time() + 1;
						$waiting    = 'scheduler';
						break;
					}
				}
				if ( ! $worker->should_continue() ) {
					$wait_until = time() + ActionSchedulerProcess::RETRY_DELAY;
					$waiting    = $worker->paused_for_load() ? 'load' : 'worker';
					break;
				}
				$outcome       = [ 'result' => 'skipped' ];
				$variant_state = (int) $row->variant_state;
				if ( Preloader::factory()->should_preload_url( $row->url ) ) {
					$outcome = $worker->process_queue_url( $row->url, $settings, $deadline, $next_request, $request_budget, $variant_state, $row->retry_at > 0 );
				}

				$identity = [ $network_id, $site_id, $row->url_hash, $row->token ];
				if ( null === $outcome ) {
					if ( $variant_state !== (int) $row->variant_state ) {
						$saved = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET retry_at = 0, variant_state = %d WHERE network_id = %d AND site_id = %d AND url_hash = %s AND token = %s', $table, $variant_state, ...$identity ) );
						if ( false === $saved ) {
							throw new \RuntimeException( 'Powered Cache could not save the preload variant checkpoint.' );
						}
					}
					break;
				}
				if ( isset( $outcome['retry'] ) ) {
					$wait_until = $outcome['retry'];
					$waiting    = 'request';
					$saved      = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET due = IF(due > 0, GREATEST(due, %d), 0), retry_at = %d, variant_state = %d WHERE network_id = %d AND site_id = %d AND url_hash = %s AND token = %s', $table, $wait_until, $wait_until, $variant_state, ...$identity ) );
				} else {
					$result  = $outcome['result'];
					$checked = time();
					$saved   = $wpdb->query( $wpdb->prepare( "UPDATE %i SET due = 0, retry_at = 0, variant_state = 0, last_result = %s, last_checked_at = %d, last_warmed_at = GREATEST(last_warmed_at, %d), run_result = IF(run_id <> '' AND run_result = '', %s, run_result) WHERE network_id = %d AND site_id = %d AND url_hash = %s AND token = %s", $table, $result, $checked, 'warmed' === $result ? $checked : 0, $result, ...$identity ) );
				}
				if ( false === $saved ) {
					throw new \RuntimeException( 'Powered Cache could not acknowledge a preload URL.' );
				}
				if ( isset( $outcome['retry'] ) ) {
					break;
				}
			}
		} finally {
			$expires = (int) ceil( max( $next_request, $wait_until ) );
			if ( ( $waiting || $next_request > $previous_request ) && $expires > time() ) {
				set_transient(
					self::NEXT_REQUEST,
					[
						'next' => $next_request,
						'waiting' => $waiting,
						'until' => $wait_until,
					],
					$expires - time()
				);
			}
		}

		$next_incremental = self::next_due();
		$next_request     = (int) ceil( $next_request );
		if ( $next_incremental && ! empty( $settings['enable_cache_preload'] ) && ( ! $run_id || ! is_multisite() || ! ms_is_switched() ) ) {
			self::schedule( max( $next_incremental, $wait_until, $next_request ), true );
		}

		if ( ! $run_id ) {
			return [];
		}
		// An eligible full-only row makes MIN return zero. NULL means discovery can continue.
		$next_full = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(GREATEST(due, retry_at)) FROM %i WHERE network_id = %d AND site_id = %d AND run_id = %s AND run_result = ''", $table, $network_id, $site_id, $run_id ) );
		if ( $wpdb->last_error ) {
			throw new \RuntimeException( 'Powered Cache could not read the active preload batch.' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return [
			'due'     => null === $next_full ? 0 : max( time(), (int) $next_full, $wait_until, $next_request ),
			'waiting' => $waiting,
		];
	}

	/**
	 * Read URL-level results for a run on the current site.
	 *
	 * @param string $run_id Full preload run.
	 * @return array Counts keyed by result, with pending URLs under an empty key.
	 */
	public static function get_run_counts( $run_id ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT run_result, COUNT(*) AS total FROM %i WHERE network_id = %d AND site_id = %d AND run_id = %s GROUP BY run_result', self::table(), get_current_network_id(), get_current_blog_id(), $run_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return array_map( 'intval', array_column( $rows, 'total', 'run_result' ) );
	}

	/**
	 * Return the current invalidation queue activity without scanning its history.
	 *
	 * @return array Current queue state.
	 */
	public static function get_activity() {
		$pending = self::count_pending();
		$pacing  = $pending ? get_transient( self::NEXT_REQUEST ) : false;
		$waiting = ( $pacing['until'] ?? 0 ) > time() ? $pacing['waiting'] : '';
		return [
			'pending' => $pending,
			'waiting' => $waiting,
			'next_check' => $waiting ? $pacing['until'] : 0,
		];
	}

	/**
	 * Count pending invalidations using the due index.
	 *
	 * @return int|null Null when the queue is unavailable.
	 */
	private static function count_pending() {
		if ( ! get_site_option( self::SCHEMA_VERSION_OPTION ) ) {
			return null;
		}
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE network_id = %d AND site_id = %d AND due > 0', self::table(), get_current_network_id(), get_current_blog_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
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
		if ( (int) get_site_option( self::SCHEMA_VERSION_OPTION ) < 2 ) {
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
		if ( (int) get_site_option( self::SCHEMA_VERSION_OPTION ) < 2 ) {
			return;
		}
		global $wpdb;
		$network = get_current_network_id();
		$site_id = get_current_blog_id();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$cutoff  = time() - self::HISTORY_DAYS * DAY_IN_SECONDS;
		if ( self::SCHEMA_VERSION <= (int) get_site_option( self::SCHEMA_VERSION_OPTION ) ) {
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE network_id = %d AND site_id = %d AND due = 0 AND last_checked_at < %d AND run_queued_at < %d ORDER BY last_checked_at LIMIT %d', self::table(), $network, $site_id, $cutoff, $cutoff, self::CLEANUP_BATCH ) );
		} else {
			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE network_id = %d AND site_id = %d AND due = 0 AND last_checked_at < %d ORDER BY last_checked_at LIMIT %d', self::table(), $network, $site_id, $cutoff, self::CLEANUP_BATCH ) );
		}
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
		if ( $version >= self::SCHEMA_VERSION ) {
			$kept    = $wpdb->query( $wpdb->prepare( "UPDATE %i SET due = 0, retry_at = 0, variant_state = 0 WHERE {$scope} AND due > 0 AND (last_checked_at > 0 OR run_id <> '')", $table ) );
			$deleted = false === $kept ? false : $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE {$scope} AND due > 0 AND last_checked_at = 0 AND run_id = ''", $table ) );
		} elseif ( $version >= 2 ) {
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
		if ( $version >= self::SCHEMA_VERSION ) {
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
						run_id char(36) CHARACTER SET ascii NOT NULL DEFAULT '',
						run_result varchar(16) CHARACTER SET ascii NOT NULL DEFAULT '',
						retry_at bigint unsigned NOT NULL DEFAULT 0,
						run_queued_at bigint unsigned NOT NULL DEFAULT 0,
						variant_state tinyint unsigned NOT NULL DEFAULT 0,
						PRIMARY KEY (network_id, site_id, url_hash),
						KEY due (network_id, site_id, due),
						KEY history (network_id, site_id, due, last_checked_at),
						KEY full_run (network_id, site_id, run_id, run_result, url_hash)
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
		$has_run = $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like( 'run_id' ) );
		if ( ! $wpdb->get_var( $has_run ) ) {
			$previous = $wpdb->suppress_errors();
			try {
				$upgraded = $wpdb->query(
					$wpdb->prepare(
						"ALTER TABLE %i
						ADD COLUMN run_id char(36) CHARACTER SET ascii NOT NULL DEFAULT '',
						ADD COLUMN run_result varchar(16) CHARACTER SET ascii NOT NULL DEFAULT '',
						ADD COLUMN retry_at bigint unsigned NOT NULL DEFAULT 0,
						ADD COLUMN run_queued_at bigint unsigned NOT NULL DEFAULT 0,
						ADD COLUMN variant_state tinyint unsigned NOT NULL DEFAULT 0,
						ADD KEY full_run (network_id, site_id, run_id, run_result, url_hash)",
						$table
					)
				);
			} finally {
				$wpdb->suppress_errors( $previous );
			}
			if ( false === $upgraded && ! $wpdb->get_var( $has_run ) ) {
				log( 'Could not upgrade the preload URL table.' );
				return false;
			}
		} elseif ( $version >= 3 ) {
			// Bring tables from earlier 4.1 development builds up to date in place.
			$columns = [
				'run_queued_at' => 'bigint unsigned',
				'variant_state' => 'tinyint unsigned',
			];
			foreach ( $columns as $column => $type ) {
				$has_column = $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like( $column ) );
				if ( $wpdb->get_var( $has_column ) ) {
					continue;
				}
				$previous = $wpdb->suppress_errors();
				try {
					$upgraded = $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN %i {$type} NOT NULL DEFAULT 0", $table, $column ) );
				} finally {
					$wpdb->suppress_errors( $previous );
				}
				if ( false === $upgraded && ! $wpdb->get_var( $has_column ) ) {
					log( 'Could not upgrade the preload URL table.' );
					return false;
				}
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
