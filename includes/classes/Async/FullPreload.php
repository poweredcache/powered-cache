<?php
/**
 * Resumable full-cache preload.
 *
 * @package PoweredCache
 */

namespace PoweredCache\Async;

use PoweredCache\Preloader;
use function PoweredCache\Utils\get_settings as get_cache_settings;
use function PoweredCache\Utils\log;

/**
 * Keep one full-preload step eligible for the shared runner at a time.
 */
class FullPreload {

	public const STEP_HOOK  = 'powered_cache_full_preload_step';
	public const DAILY_HOOK = 'powered_cache_daily_preload';

	private const RECOVERY_HOOK   = 'powered_cache_recover_full_preload';
	private const START_HOOK      = 'powered_cache_start_full_preload';
	private const STATE_OPTION    = 'powered_cache_full_preload_state';
	private const LAST_RUN_OPTION = 'powered_cache_full_preload_last_run';
	private const FOREGROUND_RUN  = 'powered_cache_full_preload_foreground';
	private const CANCEL_OPTION   = 'powered_cache_full_preload_cancel';
	private const PURGE_OPTION    = 'powered_cache_full_purge_time';
	private const CHUNK_SIZE      = 50;
	private const RECOVERY_TIME   = 60;

	/**
	 * ID of the last run created in this request.
	 *
	 * @var string
	 */
	private static $created = '';

	/**
	 * Whether this process runs the steps itself, for WP-CLI.
	 *
	 * @var bool
	 */
	private static $foreground = false;

	/**
	 * ID of the run this process is running in the foreground.
	 *
	 * @var string
	 */
	private static $foreground_id = '';

	private const EMPTY_RESULTS = [
		'warmed' => 0,
		'cached' => 0,
	];

	/**
	 * Register workers on every request, including when automatic preload is off.
	 */
	public static function setup() {
		add_action( self::STEP_HOOK, [ self::class, 'run_step' ], 10, 2 );
		add_action( self::DAILY_HOOK, [ self::class, 'run_daily' ] );
		add_action( self::RECOVERY_HOOK, [ self::class, 'recover' ] );
		add_action( self::START_HOOK, [ self::class, 'start' ], 10, 4 );
		add_action( 'powered_cache_settings_saved', [ self::class, 'settings_saved' ], 10, 2 );
		add_action( 'powered_cache_flushed', [ self::class, 'record_full_purge' ] );
		add_action( 'powered_cache_clean_site_cache_dir', [ self::class, 'record_full_purge' ] );
	}

	/**
	 * Remember when the whole page cache was last cleared, so the status does not call an older full preload current.
	 */
	public static function record_full_purge() {
		// On a network, clearing one subsite does not empty the cache the network-wide run warms.
		if ( 'powered_cache_clean_site_cache_dir' === current_filter() && POWERED_CACHE_IS_NETWORK && ! is_main_site() ) {
			return;
		}
		self::on_scheduler_site(
			static function () {
				update_option( self::PURGE_OPTION, time(), false );
			}
		);
	}

	/**
	 * Start or wake a full run.
	 *
	 * @param string $language WPML language selection.
	 * @param bool   $automatic Whether a cache event triggered the run.
	 * @param bool   $rebuild Start fresh discovery even if a run is active.
	 * @param array  $overrides Settings that apply to this run only. Requires $rebuild.
	 * @return bool
	 */
	public static function start( $language = '', $automatic = false, $rebuild = false, array $overrides = [] ) {
		return self::on_scheduler_site(
			static function ( $switched ) use ( $language, $automatic, $rebuild, $overrides ) {
				$started = self::locked(
					static function () use ( $language, $automatic, $rebuild, $overrides, $switched ) {
						if ( ! self::can_run( get_cache_settings(), $automatic ) ) {
							return false;
						}

						$state = get_option( self::STATE_OPTION, [] );
						// A WP-CLI run is never replaced while its process is alive. A purge only asks it for a follow-up run.
						$cli_run = ! empty( $state['foreground'] ) && ! self::is_abandoned( $state );
						if ( ! $state || ( ! $cli_run && ( $rebuild || ! empty( $state['foreground'] ) || ( ! $automatic && ( $state['automatic'] || $state['language'] !== $language ) ) ) ) ) {
							$previous = $state;
							$state = self::new_state( $language, $automatic );
							$state['foreground'] = self::$foreground;
							if ( self::$foreground ) {
								set_transient( self::FOREGROUND_RUN, $state['id'], 3 * self::RECOVERY_TIME );
							}
							// A rebuild requested by the user also retries URLs in result backoff.
							$state['retry_all'] = $rebuild;
							// Only a rebuild goes past the 4.0 limits of 1,000 posts and 100 terms per taxonomy.
							$state['uncapped'] = $rebuild;
							$state['settings']  = $rebuild ? $overrides : [];
							self::$created      = $state['id'];
							if ( ! update_option( self::STATE_OPTION, $state, false ) ) {
								self::log_run( $state, 'Could not save the run checkpoint.' );
								return false;
							}
							self::log_run( $state, $automatic ? 'Automatic run started.' : 'Started on demand or on schedule.' );
							if ( $previous ) {
								self::log_run( $previous, 'Replaced by a new run.' );
							}
							if ( $previous && ! $switched ) {
								self::cancel_step( $previous );
							}
						} elseif ( $automatic && empty( $state['restart'] ) && ( $state['site'] || $state['has_warmed'] ) ) {
							// A purge can invalidate URLs the current run already warmed.
							$state['restart'] = true;
							update_option( self::STATE_OPTION, $state, false );
						}

						// The network's main-site cron starts the first step when the caller is on another site.
						$recovery = ! empty( $state['foreground'] ) || self::schedule_recovery( $switched ? 0 : self::RECOVERY_TIME );
						return ( ! $switched && self::queue_step( $state ) ) || $recovery;
					}
				);
				if ( null === $started ) {
					$args = $rebuild ? [ $language, $automatic, true, $overrides ] : [ $language, $automatic ];
					return (bool) wp_next_scheduled( self::START_HOOK, $args ) || wp_schedule_single_event( time() + 5, self::START_HOOK, $args );
				}
				return $started;
			}
		);
	}

	/**
	 * Apply full-preload mode and schedule changes after settings have been saved.
	 *
	 * @param array $previous Previous settings.
	 * @param array $current Saved settings.
	 */
	public static function settings_saved( array $previous, array $current ) {
		$old_mode = $previous['preload_full_mode'] ?? 'automatic';
		$new_mode = $current['preload_full_mode'] ?? 'automatic';
		if ( ! empty( $previous['enable_page_cache'] ) && empty( $current['enable_page_cache'] ) ) {
			self::cancel();
		} elseif ( self::can_run( $previous, true ) && ! self::can_run( $current, true ) ) {
			self::cancel( true );
		}
		if ( ( 'scheduled' === $old_mode || 'scheduled' === $new_mode ) && (
			$old_mode !== $new_mode ||
			( $previous['preload_schedule_time'] ?? '02:00' ) !== ( $current['preload_schedule_time'] ?? '02:00' ) ||
			empty( $previous['enable_page_cache'] ) !== empty( $current['enable_page_cache'] )
		) ) {
			self::refresh_schedule( $current );
		}
		if ( 'automatic' !== $old_mode && 'automatic' === $new_mode && self::can_run( $current, true ) ) {
			self::start( '', true );
		}
	}

	/**
	 * Cancel the current run and its recovery task.
	 *
	 * @param bool $automatic_only Only cancel a run started by a cache event.
	 */
	public static function cancel( $automatic_only = false ) {
		self::on_scheduler_site(
			static function ( $switched ) use ( $automatic_only ) {
				$cancelled = self::locked(
					static function () use ( $automatic_only, $switched ) {
						$state = get_option( self::STATE_OPTION, [] );
						if ( ! $automatic_only || ! empty( $state['automatic'] ) ) {
							if ( $state ) {
								self::stop_run( $state, 'Cancelled.' );
							} else {
								self::clear_run();
							}
							if ( $state && ! $switched ) {
								self::cancel_step( $state );
							}
						}
						return true;
					}
				);
				// A step holds the lock for up to a few seconds. It ends the run when it sees this request.
				if ( null === $cancelled ) {
					$state = get_option( self::STATE_OPTION, [] );
					if ( $state && ( ! $automatic_only || ! empty( $state['automatic'] ) ) ) {
						update_option( self::CANCEL_OPTION, $state['id'], false );
						// Show the stop right away. The step records the final counts when it ends the run.
						self::record_stopped( $state );
					}
				}
			}
		);
	}

	/**
	 * Stop the full preload, including one that is queued to start, as the Stop preload button does.
	 */
	public static function stop() {
		self::on_scheduler_site(
			static function () {
				wp_unschedule_hook( self::START_HOOK );
			}
		);
		self::cancel();
	}

	/**
	 * Apply post and term limits saved with a run, so they hold when the background runner continues it.
	 *
	 * @param array $settings Settings for the run.
	 * @return array Callbacks added, keyed by hook.
	 */
	private static function add_limit_filters( array $settings ) {
		$callbacks = [];
		foreach ( [
			'preload_post_limit' => 'powered_cache_preload_post_limit',
			'preload_term_limit' => 'powered_cache_preload_term_limit',
		] as $key => $hook ) {
			if ( isset( $settings[ $key ] ) ) {
				$limit              = absint( $settings[ $key ] );
				$callbacks[ $hook ] = static function () use ( $limit ) {
					return $limit;
				};
				add_filter( $hook, $callbacks[ $hook ], PHP_INT_MAX );
			}
		}
		return $callbacks;
	}

	/**
	 * Run a full preload in this process, for WP-CLI. If the process stops, the run stops too.
	 *
	 * @param string        $language Language selection.
	 * @param array         $overrides Settings that apply to this run only, such as the URL sources, preload_post_limit and preload_term_limit.
	 * @param callable|null $progress Receives the run status after each step.
	 * @return array Summary of the finished run, or an empty array if it could not start or stopped before finishing.
	 */
	public static function run_now( $language = '', array $overrides = [], $progress = null ) {
		return self::on_scheduler_site(
			static function () use ( $language, $overrides, $progress ) {
				// This process runs every step, so the run never uses the background runner.
				self::$foreground = true;
				try {
					// Another process can hold the run lock briefly, for example while it saves a step.
					for ( $attempt = 0, self::$created = ''; '' === self::$created && $attempt < 10; ++$attempt ) {
						if ( $attempt ) {
							sleep( 1 );
						}
						if ( ! self::start( $language, false, true, $overrides ) ) {
							return [];
						}
					}
					$id = self::$created;
					if ( '' === $id ) {
						return [];
					}
					self::$foreground_id = $id;
					$heartbeat           = 0;
					while ( true ) {
						// The background runner may advance the same run in another process.
						wp_cache_delete( self::STATE_OPTION, 'options' );
						$state = get_option( self::STATE_OPTION, [] );
						if ( ! $state || $state['id'] !== $id ) {
							break;
						}
						// Once this expires, for example after the process was stopped, the run is ended and can be replaced.
						if ( time() - $heartbeat >= self::RECOVERY_TIME / 2 ) {
							$heartbeat = time();
							set_transient( self::FOREGROUND_RUN, $id, 3 * self::RECOVERY_TIME );
						}
						$wait = $state['due'] - microtime( true );
						if ( $wait > 0 ) {
							usleep( (int) ceil( min( $wait, 60 ) * 1000000 ) );
						}
						self::run_step( $state['id'], $state['step'] );
						if ( ( get_option( self::STATE_OPTION, [] )['step'] ?? null ) === $state['step'] ) {
							// Another process holds the run lock or the step had to wait.
							usleep( 500000 );
						}
						if ( $progress ) {
							$progress( self::get_status() );
						}
						// Discovered posts and terms stay in the in-memory cache, so a long run would keep every page it found.
						if ( function_exists( 'wp_cache_supports' ) && function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
							wp_cache_flush_runtime();
						}
					}
					self::end_foreground( $id );
					wp_cache_delete( self::LAST_RUN_OPTION, 'options' );
					$summary = (array) get_option( self::LAST_RUN_OPTION, [] );
					// A run that stopped early has no summary of its own, or one marked as stopped.
					return ( $summary['id'] ?? '' ) === $id && empty( $summary['stopped'] ) ? $summary : [];
				} finally {
					self::$foreground    = false;
					self::$foreground_id = '';
				}
			}
		);
	}

	/**
	 * Remove full-preload state and cron events when the plugin is disabled.
	 *
	 * @param bool $uninstall Whether to remove the saved result too.
	 */
	public static function deactivate( $uninstall = false ) {
		self::on_scheduler_site(
			static function () use ( $uninstall ) {
				self::cancel();
				wp_clear_scheduled_hook( self::DAILY_HOOK );
				wp_unschedule_hook( self::START_HOOK );
				if ( $uninstall ) {
					delete_option( self::LAST_RUN_OPTION );
					delete_option( self::PURGE_OPTION );
				}
			}
		);
	}

	/**
	 * Return the last completed run on the scheduler site.
	 *
	 * @return array
	 */
	public static function get_last_run() {
		return self::on_scheduler_site(
			static function () {
				return (array) get_option( self::LAST_RUN_OPTION, [] );
			}
		);
	}

	/**
	 * Read saved progress and indexed counts for the active run, the last run and the next daily run.
	 *
	 * @return array
	 */
	public static function get_status() {
		return self::on_scheduler_site(
			static function () {
				$state  = get_option( self::STATE_OPTION, [] );
				// A run that is being stopped ends when its current step does.
				if ( $state && ( self::end_abandoned( $state ) || self::cancel_requested( $state ) ) ) {
					$state = [];
				}
				$status = [
					'running'     => (bool) $state,
					'current_run' => null,
					'last_run'    => (array) get_option( self::LAST_RUN_OPTION, [] ),
					'next_run'    => (int) wp_next_scheduled( self::DAILY_HOOK ),
					'cache_cleared_at' => (int) get_option( self::PURGE_OPTION, 0 ),
				];
				if ( ! $state ) {
					return $status;
				}

				$summary               = self::run_summary( $state );
				$status['current_run'] = [
					// Discovery alternates with warming each batch, so it ends only after the last site's archives.
					'discovering' => ! in_array( $state['phase'], [ 'done', 'complete' ], true ) || ( POWERED_CACHE_IS_NETWORK && 'done' === $state['phase'] && self::site_at_offset( $state['site'] + 1 ) ),
					'processed'   => $summary['processed'],
					'pending'     => $summary['pending'],
					'estimate'    => (int) ( $state['estimate'] ?? 0 ),
					'cli'         => ! empty( $state['foreground'] ),
					'results'     => $summary['results'],
					'waiting'     => $state['waiting'],
					'next_check'  => (int) ceil( $state['due'] ),
				];
				return $status;
			}
		);
	}

	/**
	 * Update the next daily event on a schedule or page-cache change.
	 *
	 * @param array $settings Saved settings.
	 */
	public static function refresh_schedule( array $settings ) {
		self::on_scheduler_site(
			static function () use ( $settings ) {
				wp_clear_scheduled_hook( self::DAILY_HOOK );
				self::schedule_daily( $settings );
			}
		);
	}

	/**
	 * Restore a missing daily event after activation or a failed schedule write.
	 */
	public static function ensure_schedule() {
		if ( ( ! POWERED_CACHE_IS_NETWORK || (int) get_current_blog_id() === (int) get_main_site_id() ) && ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			self::schedule_daily( get_cache_settings() );
		}
	}

	/**
	 * Check whether there is a full run with work left to do.
	 *
	 * @return bool
	 */
	public static function is_running() {
		return self::on_scheduler_site(
			static function () {
				return (bool) get_option( self::STATE_OPTION, [] );
			}
		);
	}

	/**
	 * Start today's run and calculate tomorrow's time in the site timezone.
	 */
	public static function run_daily() {
		$settings = get_cache_settings();
		if ( 'scheduled' !== ( $settings['preload_full_mode'] ?? 'automatic' ) || empty( $settings['enable_page_cache'] ) ) {
			return;
		}
		self::schedule_daily( $settings );
		log( 'Daily full preload requested.' );
		self::start();
	}

	/**
	 * Repair a missing continuation, including after a PHP or queue write failure.
	 */
	public static function recover() {
		self::locked(
			static function () {
				$state = get_option( self::STATE_OPTION, [] );
				if ( ! $state ) {
					return true;
				}
				if ( ! self::can_run( get_cache_settings(), $state['automatic'] ) ) {
					self::stop_run( $state, 'Stopped because current cache settings disable this run.' );
					return true;
				}
				// A WP-CLI run is never handed to the background runner.
				if ( ! empty( $state['foreground'] ) ) {
					self::end_abandoned( $state );
					return true;
				}
				self::schedule_recovery();
				return self::queue_step( $state );
			}
		);
		// The cron event is consumed even when another worker currently holds the lock.
		$state = get_option( self::STATE_OPTION, [] );
		if ( $state && empty( $state['foreground'] ) ) {
			self::schedule_recovery();
		}
	}

	/**
	 * Process one discovery or warming step.
	 *
	 * @param string $id Run ID.
	 * @param int    $step Step number.
	 */
	public static function run_step( $id, $step ) {
		self::locked(
			static function () use ( $id, $step ) {
				$state = get_option( self::STATE_OPTION, [] );
				if ( ! $state || $state['id'] !== $id || $state['step'] !== $step ) {
					return true;
				}
				if ( self::cancel_requested( $state ) ) {
					self::stop_run( $state, 'Cancelled.' );
					return true;
				}
				$settings = array_replace( get_cache_settings(), $state['settings'] );
				if ( ! self::can_run( $settings, $state['automatic'] ) ) {
					self::stop_run( $state, 'Stopped because current cache settings disable this run.' );
					return true;
				}
				if ( empty( $state['foreground'] ) ) {
					self::schedule_recovery();
				}
				if ( self::step_needs_delay( $state ) ) {
					return true;
				}
				if ( ! IncrementalPreloadQueue::maybe_install_schema() ) {
					// Without the table there are no counts to keep.
					self::clear_run();
					self::log_run( $state, 'Stopped because the preload URL table is unavailable.' );
					return true;
				}
				$checkpoint = $state;
				$limits     = self::add_limit_filters( $settings );
				try {
					$state = self::advance( $state, $settings );
				} finally {
					foreach ( $limits as $hook => $callback ) {
						remove_filter( $hook, $callback, PHP_INT_MAX );
					}
				}
				// The run may have been stopped while this step was working.
				if ( self::cancel_requested( $checkpoint ) ) {
					self::stop_run( $checkpoint, 'Cancelled.' );
					return true;
				}
				if ( 'complete' === $state['phase'] ) {
					self::log_run( $checkpoint, 'Finished processing the run.' );
					$summary = [
						'id'          => $state['id'],
						'finished_at' => time(),
						'processed'   => $state['processed'],
					] + $state['results'];
					update_option( self::LAST_RUN_OPTION, $summary, false );
					if ( ! empty( $state['restart'] ) && self::can_run( $settings, true ) ) {
						$state = self::new_state( '', true );
					} else {
						self::clear_run();
						return true;
					}
				}

				++$state['step'];
				if ( ! update_option( self::STATE_OPTION, $state, false ) ) {
					self::log_run( $state, 'Could not save the run checkpoint.' );
					return false;
				}
				if ( $state['id'] !== $id ) {
					self::log_run( $state, 'Started the follow-up automatic run.' );
				} elseif ( $state['phase'] !== $checkpoint['phase'] ) {
					self::log_run( $state, 'Entered this phase.' );
				} elseif ( ! empty( $state['waiting'] ) && ( $checkpoint['waiting'] ?? '' ) !== $state['waiting'] ) {
					self::log_run( $state, sprintf( 'Waiting for %s. Next check after %s UTC.', $state['waiting'], gmdate( 'H:i:s', (int) ceil( $state['due'] ) ) ) );
				}

				return self::queue_step( $state );
			}
		);
	}

	/**
	 * Warm the current discovery batch, or discover the next one for this site.
	 *
	 * @param array $state Run state.
	 * @param array $settings Current settings.
	 * @return array
	 */
	private static function advance( array $state, array $settings ) {
		$site_id = $state['blog_id'];
		if ( ! $site_id ) {
			$site_id = POWERED_CACHE_IS_NETWORK ? self::site_at_offset( $state['site'] ) : (int) get_current_blog_id();
		}
		if ( ! $site_id ) {
			$state['phase'] = 'complete';
			return $state;
		}

		$state['blog_id'] = $site_id;
		$state['waiting'] = '';
		$switched         = (int) get_current_blog_id() !== $site_id;
		if ( $switched ) {
			switch_to_blog( $site_id );
		}
		try {
			if ( $state['draining'] ) {
				return self::drain( $state, $settings );
			}
			if ( 'done' === $state['phase'] ) {
				return self::finish_site( $state );
			}
			list( $state, $found ) = self::discover( $state, $settings, ! $switched );
			$found                 = self::unique_urls( $found ? Preloader::factory()->filter_preload_urls( $found, $state['language'] ) : [] );
			if ( $found ) {
				IncrementalPreloadQueue::enqueue_run( $state['id'], $found );
				$state['draining'] = true;
			}
			return $state;
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Let the shared URL worker process the discovered batch before discovery continues.
	 *
	 * @param array $state Run checkpoint.
	 * @param array $settings Current cache settings.
	 * @return array Updated checkpoint.
	 */
	private static function drain( array $state, array $settings ) {
		$result              = IncrementalPreloadQueue::run_discovered( $state['id'], $settings, $state['retry_all'] );
		$state['waiting']    = $result['waiting'];
		$state['due']        = $result['due'];
		$state['has_warmed'] = true;
		if ( ! $state['due'] ) {
			$state['draining'] = false;
		}
		return $state;
	}

	/**
	 * Read run counts in the site that owns the URL rows.
	 *
	 * @param array $state Run checkpoint.
	 * @return array Result counts.
	 */
	private static function get_site_run_counts( array $state ) {
		if ( ! $state['blog_id'] ) {
			return [];
		}
		$switched = (int) get_current_blog_id() !== $state['blog_id'];
		if ( $switched ) {
			switch_to_blog( $state['blog_id'] );
		}
		try {
			return IncrementalPreloadQueue::get_run_counts( $state['id'] );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Discover the next bounded batch: homepage, sitemaps, posts, then terms.
	 *
	 * @param array $state Run state.
	 * @param array $settings Current settings.
	 * @param bool  $include_sitemaps Whether this is the request's own site, where Premium versions before 4.1 queue sitemaps.
	 * @return array Updated state and discovered URLs.
	 */
	private static function discover( array $state, array $settings, $include_sitemaps ) {
		$preloader = Preloader::factory();
		$found     = [];

		switch ( $state['phase'] ) {
			case 'home':
				// A callback on the complete list keeps the 4.0 list, filtered once.
				$state['listed'] = Preloader::has_full_list_filter();
				if ( $state['listed'] ) {
					$found = $preloader->prepare_full_list( $settings, $state['language'] );
				} else {
					$found = ! empty( $settings['preload_homepage'] ) ? $preloader->prepare_preload_home_urls() : [];
				}
				if ( ! empty( $settings['preload_additional_urls'] ) ) {
					$found = array_merge( $found, Preloader::parse_additional_urls( $settings['preload_additional_urls'] ) );
				}
				// The status panel and WP-CLI show progress against this until discovery ends. Networks discover one site at a time.
				if ( ! POWERED_CACHE_IS_NETWORK ) {
					$state['estimate'] = $state['listed'] ? count( $found ) : $preloader->estimate_full_preload( $settings, $state['uncapped'] );
				}
				/**
				 * Filters the sitemap roots read by the full preload. Powered Cache Premium supplies them.
				 *
				 * @hook   powered_cache_full_preload_sitemaps
				 *
				 * @param  {array} $sitemaps Sitemap URLs.
				 *
				 * @return {array} New value.
				 * @since  4.1
				 */
				$state['sitemaps'] = ! empty( $settings['enable_sitemap_preload'] )
					? self::site_sitemaps( apply_filters( 'powered_cache_full_preload_sitemaps', [] ), POWERED_CACHE_IS_NETWORK ) : [];
				$state['phase']    = 'sitemap';
				break;
			case 'sitemap':
				if ( $state['sitemaps'] && ! empty( $settings['enable_sitemap_preload'] ) ) {
					return self::discover_sitemap( $state );
				}
				$state['sitemaps'] = [];
				$state['phase']    = 'posts';
				break;
			case 'posts':
				if ( ! empty( $settings['preload_public_posts'] ) && ! $state['listed'] ) {
					list( $found, $state['post_date'] ) = $preloader->prepare_recent_public_posts_page( $state['offset'], self::CHUNK_SIZE, $state['post_id'], $state['post_date'], $state['uncapped'] );
					if ( $found ) {
						$state['post_id'] = array_key_last( $found );
					}
				}
				$state['offset'] += count( $found );
				if ( count( $found ) < self::CHUNK_SIZE ) {
					$state['phase']  = 'terms';
					$state['offset'] = 0;
					$state['terms']  = ! empty( $settings['preload_public_tax'] ) && ! $state['listed'] ? $preloader->get_preload_taxonomies() : [];
				}
				break;
			case 'terms':
				if ( ! $state['terms'] ) {
					// Premium versions before 4.1 warm sitemaps in their own queue.
					if ( $include_sitemaps && ! empty( $settings['enable_sitemap_preload'] ) && ! empty( $settings['enable_cache_preload'] ) && ! has_filter( 'powered_cache_full_preload_sitemaps' ) && function_exists( '\\PoweredCachePremium\\Utils\\preload_sitemap' ) ) {
						\PoweredCachePremium\Utils\preload_sitemap();
					}
					$state['phase'] = 'done';
					break;
				}
				$tax = reset( $state['terms'] );
				// Only full rebuilds go past the 4.0 limit of 100 terms per taxonomy, unless term filters are set.
				if ( $state['uncapped'] && ! has_filter( 'powered_cache_preload_term_limit' ) && ! has_filter( 'powered_cache_preload_tax_term_args' ) && ! has_filter( 'powered_cache_preload_public_taxonomies_offset' ) ) {
					$found = $preloader->prepare_preload_taxonomy_page( $tax, self::CHUNK_SIZE, $state['term_id'] );
					if ( $found ) {
						$state['term_id'] = array_key_last( $found );
					}
				} else {
					$found = $preloader->prepare_preload_taxonomy_urls( $tax, $state['offset'], self::CHUNK_SIZE );
				}
				$state['offset'] += count( $found );
				if ( count( $found ) < self::CHUNK_SIZE ) {
					array_shift( $state['terms'] );
					$state['offset']  = 0;
					$state['term_id'] = 0;
				}
				break;
		}

		return [ $state, array_values( $found ) ];
	}

	/**
	 * Read a single sitemap, keeping its child sitemaps for later steps.
	 *
	 * @param array $state Run state.
	 * @return array Updated state and the sitemap's page URLs.
	 */
	private static function discover_sitemap( array $state ) {
		if ( ! CachePreloader::factory()->should_continue() ) {
			$state['waiting'] = CachePreloader::factory()->paused_for_load() ? 'load' : 'worker';
			self::log_run( $state, 'Deferred by the preload continuation check.' );
			$state['due'] = time() + ActionSchedulerProcess::RETRY_DELAY;
			return [ $state, [] ];
		}
		$sitemap = reset( $state['sitemaps'] );
		/**
		 * Reads one sitemap for the full preload. Powered Cache Premium supplies the reader.
		 *
		 * @hook   powered_cache_full_preload_read_sitemap
		 *
		 * @param  {array|false|null} $result False when unread, null for a temporary failure, or child sitemaps and page URLs.
		 * @param  {string}           $sitemap Sitemap URL.
		 * @param  {int}              $attempt Retry attempt.
		 *
		 * @return {array|false|null} New value.
		 * @since  4.1
		 */
		$result = apply_filters( 'powered_cache_full_preload_read_sitemap', false, $sitemap, $state['attempt'] );
		if ( null === $result && $state['attempt'] < ActionSchedulerProcess::MAX_RETRIES ) {
			++$state['attempt'];
			$state['waiting'] = 'request';
			$state['due']     = time() + ActionSchedulerProcess::RETRY_DELAY;
			return [ $state, [] ];
		}
		$state['attempt'] = 0;
		array_shift( $state['sitemaps'] );
		$state['seen'][ $sitemap ] = true;
		$pending = array_fill_keys( $state['sitemaps'], true );
		foreach ( $result['sitemaps'] ?? [] as $child ) {
			if ( ! isset( $state['seen'][ $child ] ) ) {
				$pending[ $child ] = true;
			}
		}
		$state['sitemaps'] = array_keys( $pending );
		return [ $state, (array) ( $result['urls'] ?? [] ) ];
	}

	/**
	 * Record the finished site's results and move to the next site.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	private static function finish_site( array $state ) {
		$counts = self::get_site_run_counts( $state );
		unset( $counts[''] );
		$state['processed'] += array_sum( $counts );
		foreach ( $counts as $result => $count ) {
			$state['results'][ $result ] = ( $state['results'][ $result ] ?? 0 ) + $count;
		}
		if ( ! POWERED_CACHE_IS_NETWORK ) {
			$state['phase'] = 'complete';
			return $state;
		}
		return array_replace(
			self::new_state( $state['language'], $state['automatic'] ),
			array_intersect_key( $state, array_flip( [ 'id', 'step', 'restart', 'due', 'results', 'processed', 'has_warmed', 'retry_all', 'uncapped', 'foreground', 'settings' ] ) ),
			[ 'site' => $state['site'] + 1 ]
		);
	}

	/**
	 * Create an empty run checkpoint.
	 *
	 * @param string $language Selected language.
	 * @param bool   $automatic Whether the run was started automatically.
	 * @return array
	 */
	private static function new_state( $language, $automatic ) {
		return [
			'id'         => wp_generate_uuid4(),
			'step'       => 0,
			'language'   => $language,
			'automatic'  => $automatic,
			'restart'    => false,
			'phase'      => 'home',
			'site'       => 0,
			'blog_id'    => 0,
			'offset'     => 0,
			'post_id'    => 0,
			'post_date'  => '',
			'term_id'    => 0,
			'terms'      => [],
			'sitemaps'   => [],
			'seen'       => [],
			'attempt'    => 0,
			'draining'   => false,
			'has_warmed' => false,
			'due'        => 0,
			'waiting'    => '',
			'processed'  => 0,
			'results'    => self::EMPTY_RESULTS,
			'retry_all'  => false,
			'uncapped'   => false,
			'foreground' => false,
			'estimate'   => 0,
			'listed'     => false,
			'settings'   => [],
		];
	}

	/**
	 * Remove empty, non-string, and duplicate URLs after discovery.
	 *
	 * @param array $urls Discovered URLs.
	 * @return array
	 */
	private static function unique_urls( array $urls ) {
		return array_values( array_unique( array_filter( $urls, 'is_string' ) ) );
	}

	/**
	 * Keep the sitemaps that belong to the current site.
	 *
	 * Network-wide settings share one sitemap list, so each site reads only its own sitemaps.
	 * A sitemap that matches no site stays with the main site.
	 *
	 * @param array $sitemaps Sitemap URLs.
	 * @param bool  $network Whether the network-wide run visits every site.
	 * @return array
	 */
	private static function site_sitemaps( array $sitemaps, $network ) {
		$sitemaps = self::unique_urls( $sitemaps );
		if ( ! $network || ! is_multisite() ) {
			return $sitemaps;
		}

		$site_id = (int) get_current_blog_id();
		$main_id = (int) get_main_site_id();

		return array_values(
			array_filter(
				$sitemaps,
				static function ( $sitemap ) use ( $site_id, $main_id ) {
					$parts = wp_parse_url( $sitemap );
					$site  = empty( $parts['host'] ) ? false : get_site_by_path(
						strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ),
						$parts['path'] ?? '/'
					);

					return ( $site ? (int) $site->blog_id : $main_id ) === $site_id;
				}
			)
		);
	}

	/**
	 * Find the next site without collecting the full network in memory.
	 *
	 * @param int $offset Site offset.
	 * @return int
	 */
	private static function site_at_offset( $offset ) {
		$sites = get_sites(
			[
				'fields' => 'ids',
				'number' => 1,
				'offset' => $offset,
				'orderby' => 'id',
				'order' => 'ASC',
			]
		);
		return (int) reset( $sites );
	}

	/**
	 * Check whether a request is eligible in the selected mode.
	 *
	 * @param array $settings Current settings.
	 * @param bool  $automatic Whether the request was caused by a cache event.
	 * @return bool
	 */
	private static function can_run( array $settings, $automatic ) {
		return ! empty( $settings['enable_page_cache'] ) && ( ! $automatic || ( ! empty( $settings['enable_cache_preload'] ) && 'automatic' === ( $settings['preload_full_mode'] ?? 'automatic' ) ) );
	}

	/**
	 * Keep one pending action for this checkpoint.
	 *
	 * @param array $state Checkpoint to schedule.
	 * @return bool
	 */
	private static function queue_step( array $state ) {
		// A WP-CLI run is never handed to the background runner.
		if ( ! empty( $state['foreground'] ) ) {
			return true;
		}
		if ( ! function_exists( 'as_enqueue_async_action' ) || ( class_exists( '\ActionScheduler', false ) && ! \ActionScheduler::is_initialized() ) ) {
			self::log_run( $state, 'Action Scheduler is unavailable to queue this step.' );
			return false;
		}

		$args     = [ $state['id'], $state['step'] ];
		$group    = ActionSchedulerProcess::ACTION_SCHEDULER_GROUP;
		// Let a full run finish while automatic expiry work is pending.
		$priority = max( 0, CachePreloader::preload_action_priority() - 1 );
		if ( as_has_scheduled_action( self::STEP_HOOK, $args, $group ) ) {
			return true;
		}
		if ( self::step_needs_delay( $state ) ) {
			$action = as_schedule_single_action( (int) ceil( $state['due'] ), self::STEP_HOOK, $args, $group, false, $priority );
		} else {
			$action = as_enqueue_async_action( self::STEP_HOOK, $args, $group, false, $priority );
		}
		if ( ! $action ) {
			self::log_run( $state, 'Could not queue this step.' );
		}
		return (bool) $action;
	}

	/**
	 * Whether someone stopped this run while a step held the lock.
	 *
	 * @param array $state Run checkpoint.
	 * @return bool
	 */
	private static function cancel_requested( array $state ) {
		// Another process writes the request, so skip this request's cached copy and cached absence.
		wp_cache_delete( self::CANCEL_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( self::CANCEL_OPTION, '' ) === $state['id'];
	}

	/**
	 * Whether a WP-CLI run lost its process, which refreshes the heartbeat while it runs.
	 *
	 * @param array $state Run checkpoint.
	 * @return bool
	 */
	private static function is_abandoned( array $state ) {
		return ! empty( $state['foreground'] ) && get_transient( self::FOREGROUND_RUN ) !== $state['id'];
	}

	/**
	 * Whether a full preload waits for WP-Cron to start it, because the run lock was busy when it was requested.
	 *
	 * @return bool
	 */
	public static function is_start_scheduled() {
		return self::on_scheduler_site(
			static function () {
				foreach ( (array) _get_cron_array() as $hooks ) {
					if ( isset( $hooks[ self::START_HOOK ] ) ) {
						return true;
					}
				}
				return false;
			}
		);
	}

	/**
	 * Whether a WP-CLI run is in progress in a live process.
	 *
	 * @return bool
	 */
	public static function is_cli_running() {
		return self::on_scheduler_site(
			static function () {
				$state = get_option( self::STATE_OPTION, [] );
				return ! empty( $state['foreground'] ) && ! self::is_abandoned( $state );
			}
		);
	}

	/**
	 * End the run this process started with run_now() if it is still going, for example when the command
	 * is stopped with Ctrl+C or hits a fatal error, so the next command can start right away.
	 */
	public static function end_foreground_run() {
		$id = self::$foreground_id;
		if ( '' === $id ) {
			return;
		}
		self::$foreground_id = '';
		self::on_scheduler_site(
			static function () use ( $id ) {
				self::end_foreground( $id );
			}
		);
	}

	/**
	 * Clear a WP-CLI run and its heartbeat if they still belong to it.
	 *
	 * @param string $id Run ID.
	 */
	private static function end_foreground( $id ) {
		wp_cache_delete( self::STATE_OPTION, 'options' );
		$state = get_option( self::STATE_OPTION, [] );
		if ( $state && $state['id'] === $id && ! empty( $state['foreground'] ) ) {
			self::stop_run( $state, 'Stopped because the WP-CLI process ended.' );
		}
		// Another command may have taken over with its own heartbeat.
		if ( get_transient( self::FOREGROUND_RUN ) === $id ) {
			delete_transient( self::FOREGROUND_RUN );
		}
	}

	/**
	 * End a WP-CLI run whose process stopped, so it is not shown as running.
	 *
	 * @param array $state Run checkpoint.
	 * @return bool Whether the run was ended.
	 */
	private static function end_abandoned( array $state ) {
		if ( ! self::is_abandoned( $state ) ) {
			return false;
		}
		self::stop_run( $state, 'Stopped because the WP-CLI process ended.' );
		return true;
	}

	/**
	 * Include the Action Scheduler arguments in lifecycle log entries.
	 *
	 * @param array  $state Run checkpoint.
	 * @param string $message Debug message.
	 */
	private static function log_run( array $state, $message ) {
		log( sprintf( 'Full preload %s step %d (%s): %s', $state['id'], $state['step'], $state['phase'], $message ) );
	}

	/**
	 * Wait for the scheduler until the checkpoint is due. The URL worker waits for short request pacing itself.
	 *
	 * @param array $state Checkpoint to schedule.
	 * @return bool
	 */
	private static function step_needs_delay( array $state ) {
		$inline = $state['draining'] && '' === $state['waiting'] ? CachePreloader::INLINE_WAIT : 0;
		return $state['due'] > microtime( true ) + $inline;
	}

	/**
	 * Check the shared runner for due work outside the page preload queue.
	 *
	 * @return bool
	 */
	public static function has_due_non_preload_actions() {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return false;
		}

		return self::on_scheduler_site(
			static function () {
				global $wpdb;

				if ( isset( $wpdb->actionscheduler_actions ) && class_exists( '\\ActionScheduler', false ) && \ActionScheduler::store() instanceof \ActionScheduler_DBStore ) {
					// The public query API cannot exclude hooks. Use the indexed due-date lookup on the DB store.
					return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$wpdb->actionscheduler_actions} WHERE status = 'pending' AND scheduled_date_gmt <= %s AND hook NOT IN (%s, %s, %s) LIMIT 1", gmdate( 'Y-m-d H:i:s', time() ), self::STEP_HOOK, CachePreloader::ACTION_HOOK, IncrementalPreloadQueue::ACTION_HOOK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				}

				// On alternate stores, conservatively yield to any due action.
				return (bool) as_get_scheduled_actions(
					[
						'status'   => 'pending',
						'date'     => time(),
						'per_page' => 1,
						'orderby'  => 'none',
					],
					'ids'
				);
			}
		);
	}

	/**
	 * Remove the pending action for a superseded checkpoint.
	 *
	 * @param array $state Checkpoint being cancelled.
	 */
	private static function cancel_step( array $state ) {
		if ( function_exists( 'as_unschedule_all_actions' ) && ( ! class_exists( '\ActionScheduler', false ) || \ActionScheduler::is_initialized() ) ) {
			as_unschedule_all_actions( self::STEP_HOOK, [ $state['id'], $state['step'] ], ActionSchedulerProcess::ACTION_SCHEDULER_GROUP );
		}
	}

	/**
	 * Schedule a cron wakeup to recover a missing step.
	 *
	 * @param int $delay Delay in seconds.
	 * @return bool
	 */
	private static function schedule_recovery( $delay = self::RECOVERY_TIME ) {
		return (bool) wp_next_scheduled( self::RECOVERY_HOOK ) || wp_schedule_single_event( time() + $delay, self::RECOVERY_HOOK );
	}

	/**
	 * Schedule the next local occurrence, including across DST changes.
	 *
	 * @param array $settings Current settings.
	 */
	private static function schedule_daily( array $settings ) {
		if ( 'scheduled' !== ( $settings['preload_full_mode'] ?? 'automatic' ) || empty( $settings['enable_page_cache'] ) ) {
			return;
		}

		$clock = $settings['preload_schedule_time'] ?? '02:00';
		if ( ! is_string( $clock ) || ! preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $clock ) ) {
			$clock = '02:00';
		}
		$now   = new \DateTimeImmutable( 'now', wp_timezone() );
		$next  = new \DateTimeImmutable( $now->format( 'Y-m-d' ) . ' ' . $clock, $now->getTimezone() );
		if ( $next <= $now ) {
			$next = new \DateTimeImmutable( $now->modify( '+1 day' )->format( 'Y-m-d' ) . ' ' . $clock, $now->getTimezone() );
		}
		wp_schedule_single_event( $next->getTimestamp(), self::DAILY_HOOK );
	}

	/**
	 * Count what a run has checked so far, including the results stored in the URL table.
	 *
	 * @param array $state Run checkpoint.
	 * @return array Processed count, pending URLs of the current batch and results by type.
	 */
	private static function run_summary( array $state ) {
		$counts  = self::get_site_run_counts( $state );
		$pending = $counts[''] ?? 0;
		unset( $counts[''] );
		$results = $state['results'];
		foreach ( $counts as $result => $count ) {
			$results[ $result ] = ( $results[ $result ] ?? 0 ) + $count;
		}
		return [
			'processed' => $state['processed'] + array_sum( $counts ),
			'pending'   => $pending,
			'results'   => $results,
		];
	}

	/**
	 * Keep what a run did before it was stopped as the last run, so the status does not show an older result.
	 *
	 * @param array $state Run checkpoint.
	 */
	private static function record_stopped( array $state ) {
		$summary = self::run_summary( $state );
		update_option(
			self::LAST_RUN_OPTION,
			[
				'id'          => $state['id'],
				'finished_at' => time(),
				'processed'   => $summary['processed'],
				'stopped'     => true,
			] + $summary['results'],
			false
		);
	}

	/**
	 * End a run before it finished.
	 *
	 * @param array  $state Run checkpoint.
	 * @param string $message Log message.
	 */
	private static function stop_run( array $state, $message ) {
		self::record_stopped( $state );
		self::clear_run();
		self::log_run( $state, $message );
	}

	/**
	 * Delete the checkpoint and prevent old callbacks from reviving it.
	 */
	private static function clear_run() {
		delete_option( self::STATE_OPTION );
		delete_option( self::CANCEL_OPTION );
		wp_clear_scheduled_hook( self::RECOVERY_HOOK );
	}

	/**
	 * Serialize run starts, worker steps and cancellations across PHP processes.
	 *
	 * @param callable $callback Work to run under the lock.
	 * @return mixed Null when another connection holds the lock.
	 */
	private static function locked( callable $callback ) {
		global $wpdb;

		$key = 'pc-preload-' . md5( $wpdb->dbname . ':' . $wpdb->options );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ) ) {
			return null;
		}
		try {
			return $callback();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Place network-wide runs and their cron events on the main site.
	 *
	 * @param callable $callback Scheduler operation.
	 * @return mixed
	 */
	private static function on_scheduler_site( callable $callback ) {
		$main     = POWERED_CACHE_IS_NETWORK ? (int) get_main_site_id() : (int) get_current_blog_id();
		$switched = (int) get_current_blog_id() !== $main;
		if ( $switched ) {
			switch_to_blog( $main );
		}
		try {
			return $callback( $switched );
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}
}
