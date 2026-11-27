<?php
/**
 * Resumable full-cache preload.
 *
 * @package PoweredCache
 */

namespace PoweredCache\Async;

use PoweredCache\Preloader;
use function PoweredCache\Utils\get_settings as get_cache_settings;
use function PoweredCache\Utils\is_url_cached;
use function PoweredCache\Utils\log;

/**
 * Keep one full-preload step eligible for the shared runner at a time.
 */
class FullPreload {

	public const STEP_HOOK  = 'powered_cache_full_preload_step';
	public const DAILY_HOOK = 'powered_cache_daily_preload';

	private const RECOVERY_HOOK         = 'powered_cache_recover_full_preload';
	private const START_HOOK            = 'powered_cache_start_full_preload';
	private const STATE_OPTION          = 'powered_cache_full_preload_state';
	private const LAST_RUN_OPTION       = 'powered_cache_full_preload_last_run';
	private const URLS_OPTION           = 'powered_cache_full_preload_urls';
	private const CHUNKS_PREFIX         = 'powered_cache_full_preload_chunk_';
	private const CHUNK_SIZE            = 50;
	private const STORED_CHUNK_SIZE     = 250;
	private const MAX_REQUESTS_PER_STEP = 4;
	private const PAGE_REQUEST_TIMEOUT  = 3;
	private const SLOW_PAGE_SECONDS     = 1.5;
	private const PAGE_RETRY_DELAY      = 15;
	private const INLINE_DELAY          = 5;
	private const WARM_TIME_BUDGET      = 10;
	private const RECOVERY_TIME         = 60;

	private const EMPTY_RESULTS = [
		'warmed'      => 0,
		'cached'      => 0,
		'unconfirmed' => 0,
	];

	/**
	 * Register workers on every request, including when automatic preload is off.
	 */
	public static function setup() {
		add_action( self::STEP_HOOK, [ self::class, 'run_step' ], 10, 2 );
		add_action( self::DAILY_HOOK, [ self::class, 'run_daily' ] );
		add_action( self::RECOVERY_HOOK, [ self::class, 'recover' ] );
		add_action( self::START_HOOK, [ self::class, 'start' ], 10, 3 );
		add_action( 'powered_cache_settings_saved', [ self::class, 'settings_saved' ], 10, 2 );
	}

	/**
	 * Start or wake a full run.
	 *
	 * @param string $language WPML language selection.
	 * @param bool   $automatic Whether a cache event triggered the run.
	 * @param bool   $rebuild Start fresh discovery even if a run is active.
	 * @return bool
	 */
	public static function start( $language = '', $automatic = false, $rebuild = false ) {
		return self::on_scheduler_site(
			static function ( $switched ) use ( $language, $automatic, $rebuild ) {
				$started = self::locked(
					static function () use ( $language, $automatic, $rebuild, $switched ) {
						if ( ! self::can_run( get_cache_settings(), $automatic ) ) {
							return false;
						}

						$state = get_option( self::STATE_OPTION, [] );
						if ( ! $state || $rebuild || ( ! $automatic && ( $state['automatic'] || $state['language'] !== $language ) ) ) {
							$previous = $state;
							$state = self::new_state( $language, $automatic );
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
						$recovery = self::schedule_recovery( $switched ? 0 : self::RECOVERY_TIME );
						return ( ! $switched && self::queue_step( $state ) ) || $recovery;
					}
				);
				if ( null === $started ) {
					$args = $rebuild ? [ $language, $automatic, true ] : [ $language, $automatic ];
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
				self::locked(
					static function () use ( $automatic_only, $switched ) {
						$state = get_option( self::STATE_OPTION, [] );
						if ( ! $automatic_only || ! empty( $state['automatic'] ) ) {
							self::clear_run();
							if ( $state ) {
								self::log_run( $state, 'Cancelled.' );
							}
							if ( $state && ! $switched ) {
								self::cancel_step( $state );
							}
						}
						return true;
					}
				);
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
	 * Read saved progress and indexed counts for the active run.
	 *
	 * @return array
	 */
	public static function get_status() {
		return self::on_scheduler_site(
			static function () {
				$state  = get_option( self::STATE_OPTION, [] );
				$status = [
					'running'     => (bool) $state,
					'current_run' => null,
					'last_run'    => (array) get_option( self::LAST_RUN_OPTION, [] ),
				];
				if ( ! $state ) {
					return $status;
				}

				$warming = in_array( $state['phase'], [ 'warm_home', 'warm' ], true );
				$status['current_run'] = [
					'discovering'   => ! $warming,
					'processed'     => $state['progress']['processed'] ?? null,
					'pending'       => $state['progress']['pending'] ?? null,
					'batch_pending' => null,
					'results'       => ( $state['results'] ?? [] ) + self::EMPTY_RESULTS,
				];

				$status['current_run']['waiting']    = $state['waiting'] ?? '';
				$status['current_run']['next_check'] = (int) ceil( $state['due'] );
				if ( ! empty( $state['table_queue'] ) ) {
					$counts = self::get_site_run_counts( $state );
					$status['current_run']['pending']   = $counts[''] ?? 0;
					unset( $counts[''] );
					$status['current_run']['processed'] = $state['progress']['processed'] + array_sum( $counts );
					foreach ( $counts as $result => $count ) {
						$status['current_run']['results'][ $result ] = ( $status['current_run']['results'][ $result ] ?? 0 ) + $count;
					}
				}

				// Older in-flight runs can report the current batch without reconstructing their totals.
				if ( ! isset( $state['progress'] ) && $warming && isset( $state['chunk'], $state['chunks'] ) && $state['chunk'] < $state['chunks'] ) {
					$urls = self::read_chunk( $state, $state['chunk'] );
					if ( $urls ) {
						$status['current_run']['batch_pending'] = max( 0, count( $urls ) - $state['offset'] );
					}
				}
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
					self::clear_run();
					self::log_run( $state, 'Stopped because current cache settings disable this run.' );
					return true;
				}
				self::schedule_recovery();
				return self::queue_step( $state );
			}
		);
		// The cron event is consumed even when another worker currently holds the lock.
		if ( get_option( self::STATE_OPTION, [] ) ) {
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
				$settings = get_cache_settings();
				if ( ! self::can_run( $settings, $state['automatic'] ) ) {
					self::clear_run();
					self::log_run( $state, 'Stopped because current cache settings disable this run.' );
					return true;
				}
				self::schedule_recovery();
				if ( self::step_needs_delay( $state ) ) {
					return true;
				}
				if ( ! isset( $state['chunks'] ) ) {
					// Older versions saved one URL list. Rebuild using the saved run settings.
					$state = self::reset_source( $state );
				}
				$state['results'] = $state['results'] ?? self::EMPTY_RESULTS;
				$checkpoint = $state;
				$state      = self::advance( $state, $settings );
				if ( 'complete' === $state['phase'] ) {
					self::log_run( $checkpoint, 'Finished processing the run.' );
					$summary = [ 'finished_at' => time() ] + $state['results'];
					if ( ! empty( $state['table_queue'] ) ) {
						$summary['processed'] = $state['progress']['processed'];
					}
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
				} elseif ( empty( $checkpoint['yielded'] ) && ! empty( $state['yielded'] ) ) {
					self::log_run( $state, 'Yielded to other scheduled actions.' );
				} elseif ( ! empty( $state['waiting'] ) && ( $checkpoint['waiting'] ?? '' ) !== $state['waiting'] ) {
					self::log_run( $state, sprintf( 'Waiting for %s. Next check after %s UTC.', $state['waiting'], gmdate( 'H:i:s', (int) ceil( $state['due'] ) ) ) );
				}

				return self::queue_step( $state );
			}
		);
	}

	/**
	 * Advance local discovery or sitemap warming for one site.
	 *
	 * @param array $state Run state.
	 * @param array $settings Current settings.
	 * @return array
	 * @throws \RuntimeException When a previously opened preload queue is unavailable.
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
		if ( array_key_exists( 'table_queue', $state ) && false !== $state['table_queue'] ) {
			$available = IncrementalPreloadQueue::maybe_install_schema();
			if ( $state['table_queue'] && ! $available ) {
				throw new \RuntimeException( 'Powered Cache could not open the active preload queue.' );
			}
			$state['table_queue'] = $available;
		}
		$state['waiting'] = '';
		if ( empty( $settings['enable_sitemap_preload'] ) && ( 'sitemap' === $state['phase'] || ( $state['sitemap_url'] && empty( $state['table_queue'] ) ) ) ) {
			$state['sitemaps'] = [];
			return self::finish_source( $state );
		}

		// Chunk options belong to the scheduler site, even when warming another site.
		$urls = [];
		$warming = in_array( $state['phase'], [ 'warm_home', 'warm' ], true );
		if ( $warming && empty( $state['table_queue'] ) && $state['chunk'] < $state['chunks'] ) {
			$urls = self::read_chunk( $state, $state['chunk'] );
			if ( ! isset( $urls[ $state['offset'] ] ) ) {
				return self::recover_source( $state );
			}
		} elseif ( 'terms' === $state['phase'] && ! $state['terms'] && has_filter( 'populate_preload_queue_urls' ) ) {
			// Preserve the whole-list filter. The usual path never reads the full list.
			for ( $index = 0; $index < $state['chunks']; ++$index ) {
				$chunk = self::read_chunk( $state, $index );
				if ( ! $chunk ) {
					return self::recover_source( $state );
				}
				array_push( $urls, ...$chunk );
			}
		}

		$switched = (int) get_current_blog_id() !== $site_id;
		if ( $switched ) {
			switch_to_blog( $site_id );
		}
		try {
			if ( $warming ) {
				return empty( $state['table_queue'] ) ? self::warm( $state, $urls, $settings ) : self::drain_discovery_batch( $state, $settings );
			}
			list( $state, $found ) = self::discover( $state, $urls, $settings, ! $switched );
			if ( ! empty( $state['table_queue'] ) && in_array( $state['phase'], [ 'warm_home', 'warm' ], true ) && count( $found ) <= self::STORED_CHUNK_SIZE ) {
				if ( $found ) {
					IncrementalPreloadQueue::enqueue_run( $state['id'], $found );
				}
				return $state;
			}
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}

		return self::save_chunks( $state, $found );
	}

	/**
	 * Drain one discovery batch and reuse chunk options only for oversized source lists.
	 *
	 * @param array $state Run checkpoint.
	 * @param array $settings Current cache settings.
	 * @return array Updated checkpoint.
	 */
	private static function drain_discovery_batch( array $state, array $settings ) {
		if ( $state['chunk'] < $state['chunks'] && empty( $state['table_staged'] ) ) {
			// A network run keeps its temporary discovery chunks on the scheduler site.
			$urls = self::on_scheduler_site(
				static function () use ( $state ) {
					return self::read_chunk( $state, $state['chunk'] );
				}
			);
			if ( ! $urls ) {
				return self::recover_source( $state );
			}
			IncrementalPreloadQueue::enqueue_run( $state['id'], $urls );
			$state['table_staged'] = true;
		}

		$result = IncrementalPreloadQueue::run_discovered( $state['id'], $settings );
		$state['waiting'] = $result['waiting'];
		$state['due'] = $result['due'];
		$state['has_warmed'] = true;
		if ( $state['due'] ) {
			return $state;
		}
		if ( ! empty( $state['table_staged'] ) && ++$state['chunk'] < $state['chunks'] ) {
			$state['table_staged'] = false;
			return $state;
		}
		return self::finish_source( $state );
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
	 * Open a new set of chunks without overwriting the active checkpoint.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	private static function reset_chunks( array $state ) {
		$state['chunk_slot'] = 1 - $state['chunk_slot'];
		$state['chunk_set']  = $state['step'] + 1;
		$state['chunks']     = 0;
		$state['chunk']      = 0;
		$state['offset']     = 0;
		$state['mobile']     = false;
		$state['table_staged'] = false;
		if ( isset( $state['progress'] ) ) {
			$state['progress']['pending'] = 0;
		}
		return $state;
	}

	/**
	 * Restart discovery for the current site or sitemap.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	private static function reset_source( array $state ) {
		$fresh = self::new_state( $state['language'], $state['automatic'] );
		$fresh = array_replace( $fresh, array_intersect_key( $state, array_flip( [ 'id', 'step', 'site', 'blog_id', 'restart', 'has_warmed', 'chunk_slot', 'sitemaps', 'seen', 'results', 'local_discovery_pending' ] ) ) );
		$fresh['progress'] = $state['progress'] ?? null;
		$fresh['table_queue'] = $state['table_queue'] ?? false;
		$fresh = self::reset_chunks( $fresh );
		if ( ! empty( $state['sitemap_url'] ) ) {
			array_unshift( $fresh['sitemaps'], $state['sitemap_url'] );
			$fresh['phase'] = 'sitemap';
		}
		return $fresh;
	}

	/**
	 * Rebuild missing work once, then advance to the next source.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	private static function recover_source( array $state ) {
		if ( $state['rebuilding'] ) {
			self::log_run( $state, 'A URL chunk was unavailable after rebuilding. Moving to the next source.' );
			return self::finish_source( $state );
		}
		self::log_run( $state, 'A URL chunk was unavailable. Rebuilding this source.' );
		if ( isset( $state['progress']['processed_before_batch'] ) ) {
			$state['progress']['processed'] = $state['progress']['processed_before_batch'];
		}
		if ( ! empty( $state['resume_discovery'] ) ) {
			$state = array_replace( self::reset_chunks( $state ), $state['resume_discovery']['cursor'] );
			$state['resume_discovery'] = null;
		} else {
			$state = self::reset_source( $state );
		}
		$state['rebuilding'] = true;
		$state['due']        = time() + ActionSchedulerProcess::RETRY_DELAY;
		return $state;
	}

	/**
	 * Return a bounded chunk belonging to the current run and source.
	 *
	 * @param array $state Run state.
	 * @param int   $index Chunk index.
	 * @return array
	 */
	private static function read_chunk( array $state, $index ) {
		$stored = get_option( self::CHUNKS_PREFIX . $state['chunk_slot'] . '_' . $index, [] );
		if ( ( $stored['owner'] ?? null ) !== [ $state['id'], $state['site'], $state['chunk_set'] ] || ! is_array( $stored['urls'] ?? null ) ) {
			return [];
		}
		return $stored['urls'];
	}

	/**
	 * Write new chunks before publishing the checkpoint that refers to them.
	 *
	 * @param array $state Run state.
	 * @param array $urls Discovered URLs.
	 * @return array
	 * @throws \RuntimeException If a chunk cannot be saved.
	 */
	private static function save_chunks( array $state, array $urls ) {
		if ( $urls && ! $state['chunks'] && isset( $state['progress'] ) ) {
			$state['progress']['processed_before_batch'] = $state['progress']['processed'];
		}
		foreach ( array_chunk( $urls, self::STORED_CHUNK_SIZE ) as $chunk ) {
			$option = self::CHUNKS_PREFIX . $state['chunk_slot'] . '_' . $state['chunks'];
			$stored = [
				'owner' => [ $state['id'], $state['site'], $state['chunk_set'] ],
				'urls'  => $chunk,
			];
			if ( ! update_option( $option, $stored, false ) && get_option( $option ) !== $stored ) {
				throw new \RuntimeException( 'Powered Cache could not save a preload URL chunk.' );
			}
			++$state['chunks'];
			if ( isset( $state['progress'] ) ) {
				$state['progress']['pending'] += count( $chunk );
			}
		}
		return $state;
	}

	/**
	 * Discover a page of posts, terms or sitemap URLs.
	 *
	 * @param array $state Run state.
	 * @param array $urls All discovered local URLs when the compatibility filter is present.
	 * @param array $settings Current settings.
	 * @param bool  $include_sitemaps Whether to read this request's site's sitemaps.
	 * @return array
	 */
	private static function discover( array $state, array $urls, array $settings, $include_sitemaps ) {
		$preloader   = Preloader::factory();
		$offset      = $state['offset'];
		$found       = [];
		$filter_urls = has_filter( 'populate_preload_queue_urls' );
		// Finish in-flight runs and whole-list consumers with the original collection strategy.
		$paged       = ! $filter_urls && array_key_exists( 'resume_discovery', $state );
		$phase       = $state['phase'];
		$page_cursor = $paged && in_array( $phase, [ 'posts', 'terms' ], true )
			? array_intersect_key( $state, array_flip( [ 'phase', 'offset', 'post_id', 'post_date', 'term_id', 'terms' ] ) )
			: [];

		switch ( $phase ) {
			case 'home':
				$found             = ! empty( $settings['preload_homepage'] ) ? $preloader->prepare_preload_home_urls() : [];
				if ( ! empty( $settings['preload_additional_urls'] ) ) {
					$found = array_merge( $found, Preloader::parse_additional_urls( $settings['preload_additional_urls'] ) );
				}
				// Whole-list filters can replace or remove the canonical homepage.
				$state['phase']    = $found && ! $filter_urls ? 'warm_home' : 'posts';
				$state['sitemaps'] = $include_sitemaps && ! empty( $settings['enable_sitemap_preload'] )
					? array_values( array_unique( apply_filters( 'powered_cache_full_preload_sitemaps', [] ) ) ) : [];
				if ( $paged && $state['sitemaps'] ) {
					$state['local_discovery_pending'] = true;
					if ( ! $found ) {
						$state['phase'] = 'sitemap';
					}
				}
				break;
			case 'posts':
				if ( ! empty( $settings['preload_public_posts'] ) ) {
					// A checkpoint created before date ordering keeps its original ID cursor.
					if ( $state['automatic'] && isset( $state['post_date'] ) ) {
						list( $found, $state['post_date'] ) = $preloader->prepare_recent_public_posts_page( $offset, self::CHUNK_SIZE, $state['post_id'], $state['post_date'], $paged );
					} else {
						$found = $preloader->prepare_public_posts_page( $offset, self::CHUNK_SIZE, $state['post_id'] ?? 0, $paged );
					}
					if ( $found ) {
						$state['post_id'] = array_key_last( $found );
					}
				}
				$state['offset'] += count( $found );
				if ( count( $found ) < self::CHUNK_SIZE ) {
					$state['phase']  = 'terms';
					$state['offset'] = 0;
					$state['terms']  = ! empty( $settings['preload_public_tax'] ) ? $preloader->get_preload_taxonomies() : [];
				}
				break;
			case 'terms':
				if ( $state['terms'] ) {
					$tax = reset( $state['terms'] );
					if ( $paged && ! has_filter( 'powered_cache_preload_term_limit' ) && ! has_filter( 'powered_cache_preload_tax_term_args' ) && ! has_filter( 'powered_cache_preload_public_taxonomies_offset' ) ) {
						$found = $preloader->prepare_preload_taxonomy_page( $tax, self::CHUNK_SIZE, $state['term_id'] );
						if ( $found ) {
							$state['term_id'] = array_key_last( $found );
						}
					} else {
						$found = $preloader->prepare_preload_taxonomy_urls( $tax, $offset, self::CHUNK_SIZE );
					}
					$state['offset'] += count( $found );
					if ( count( $found ) < self::CHUNK_SIZE ) {
						array_shift( $state['terms'] );
						$state['offset']  = 0;
						$state['term_id'] = 0;
					}
					break;
				}
				$state['phase']    = 'warm';
				$state['offset']   = 0;
				if ( $include_sitemaps && ! empty( $settings['enable_sitemap_preload'] ) && ! has_filter( 'powered_cache_full_preload_sitemaps' ) && ! empty( $settings['enable_cache_preload'] ) && function_exists( '\\PoweredCachePremium\\Utils\\preload_sitemap' ) ) {
					\PoweredCachePremium\Utils\preload_sitemap();
				}
				if ( $filter_urls ) {
					$state = self::reset_chunks( $state );
					$found = self::unique_urls( $preloader->filter_preload_urls( $urls, $state['language'] ) );
				}
				break;
			case 'sitemap':
				return self::discover_sitemap( $state );
		}

		$found = $filter_urls ? $found : self::unique_urls( $found );
		if ( $page_cursor && $found ) {
			$state['resume_discovery'] = [
				'phase'  => $state['phase'],
				'offset' => $state['offset'],
				'cursor' => $page_cursor,
			];
			$state                    = self::reset_chunks( $state );
			$state['phase']           = 'warm';
		}
		return [ $state, $found ];
	}

	/**
	 * Read a single sitemap and switch back to warming its eligible URLs.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	private static function discover_sitemap( array $state ) {
		if ( ! CachePreloader::factory()->should_continue() ) {
			$state['waiting'] = CachePreloader::factory()->paused_for_load() ? 'load' : 'worker';
			self::log_run( $state, 'Deferred by the preload continuation check.' );
			$state['due'] = time() + ActionSchedulerProcess::RETRY_DELAY;
			return [ $state, [] ];
		}
		$sitemap = reset( $state['sitemaps'] );
		$result  = apply_filters( 'powered_cache_full_preload_read_sitemap', false, $sitemap, $state['attempt'] );
		if ( null === $result && $state['attempt'] < ActionSchedulerProcess::MAX_RETRIES ) {
			++$state['attempt'];
			$state['waiting'] = 'request';
			$state['due'] = time() + ActionSchedulerProcess::RETRY_DELAY;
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
		$state['sitemaps']   = array_keys( $pending );
		$state                = self::reset_chunks( $state );
		$state['phase']       = 'warm';
		$state['sitemap_url'] = $sitemap;
		return [ $state, self::unique_urls( $result['urls'] ?? [] ) ];
	}

	/**
	 * Send due cache requests within a short action budget. Never exceed the configured rate.
	 *
	 * @param array $state Run state.
	 * @param array $urls URLs in the active chunk.
	 * @param array $settings Current settings.
	 * @return array
	 */
	private static function warm( array $state, array $urls, array $settings ) {
		$preloader = Preloader::factory();
		$mobile    = ! empty( $settings['cache_mobile'] ) && ! empty( $settings['cache_mobile_separate_file'] );
		$deadline  = microtime( true ) + self::WARM_TIME_BUDGET;
		$requests  = 0;
		$state['yielded'] = false;
		for ( $i = 0; $i < self::CHUNK_SIZE && isset( $urls[ $state['offset'] ] ) && microtime( true ) < $deadline; ++$i ) {
			$url     = $urls[ $state['offset'] ];
			$variant = $mobile && $state['mobile'];
			if ( $preloader->should_preload_url( $url ) ) {
				if ( is_url_cached( $url, $variant, $settings['gzip_compression'], true ) ) {
					++$state['results']['cached'];
				} else {
					$now   = microtime( true );
					$delay = $state['due'] - $now;
					if ( $requests >= self::MAX_REQUESTS_PER_STEP || $delay > self::INLINE_DELAY || max( $now, $state['due'] ) + 1 > $deadline ) {
						break;
					}
					if ( ( $requests || $delay > 0 ) && self::has_due_non_preload_actions() ) {
						return self::yield_step( $state );
					}
					if ( $delay > 0 ) {
						// Keep short pacing delays inside the batch so minute-based runners can keep working.
						$seconds = (int) $delay;
						time_nanosleep( $seconds, (int) ( ( $delay - $seconds ) * 1000000000 ) );
						if ( self::has_due_non_preload_actions() ) {
							return self::yield_step( $state );
						}
					}
					if ( ! CachePreloader::factory()->should_continue() ) {
						$state['waiting'] = CachePreloader::factory()->paused_for_load() ? 'load' : 'worker';
						self::log_run( $state, 'Deferred by the preload continuation check.' );
						$state['due'] = time() + ActionSchedulerProcess::RETRY_DELAY;
						return $state;
					}

					$started = microtime( true );
					$timeout = min( self::PAGE_REQUEST_TIMEOUT, (int) floor( $deadline - $started ) );
					if ( $timeout < 1 ) {
						break;
					}
					++$requests;
					$state = self::warm_url( $state, $url, $variant, $settings, $timeout );
					if ( $state['retry_url'] ) {
						return $state;
					}
				}
			}
			if ( $variant || ! $mobile ) {
				++$state['offset'];
				if ( isset( $state['progress'] ) ) {
					++$state['progress']['processed'];
					--$state['progress']['pending'];
				}
			}
			$state['mobile']     = $mobile && ! $variant;
			$state['retry_url']  = false;
			$state['has_warmed'] = true;
		}

		if ( isset( $urls[ $state['offset'] ] ) ) {
			return $state;
		}
		if ( ++$state['chunk'] < $state['chunks'] ) {
			$state['offset'] = 0;
			return $state;
		}
		return self::finish_source( $state );
	}

	/**
	 * Warm and verify a single cache variant within the remaining step budget.
	 *
	 * @param array  $state Run state.
	 * @param string $url Page URL.
	 * @param bool   $mobile Whether to warm the mobile cache file.
	 * @param array  $settings Current settings.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array
	 */
	private static function warm_url( array $state, $url, $mobile, array $settings, $timeout ) {
		$args     = $mobile ? [ 'user-agent' => Preloader::mobile_user_agent() ] : [];
		$started  = microtime( true );
		$response = Preloader::preload_request( $url, $args, $timeout );
		$finished = microtime( true );

		$state['has_warmed'] = true;
		$state['due']        = $finished + Preloader::get_request_interval( absint( $settings['preload_request_interval'] ) * 1000000 ) / 1000000;
		if ( $finished - $started >= self::SLOW_PAGE_SECONDS ) {
			// Schedule a continuation so a slow origin can recover between requests.
			$state['due'] = max( $state['due'], $finished + self::INLINE_DELAY + 1 );
		}

		$code        = (int) wp_remote_retrieve_response_code( $response );
		$http_failed = is_wp_error( $response );
		if ( $http_failed || 408 === $code || 429 === $code || $code >= 500 ) {
			$backoff      = max( self::PAGE_RETRY_DELAY << min( $state['failed_urls'], 3 ), CachePreloader::retry_after( $response ) );
			$state['due'] = max( $state['due'], $finished + $backoff );
			$error        = $http_failed ? $response->get_error_code() : sprintf( 'HTTP %d', $code );
			if ( ! $state['retry_url'] ) {
				self::log_run( $state, sprintf( 'Page request failed (%s). Retrying after %d seconds.', $error, (int) ceil( $state['due'] - $finished ) ) );
				$state['retry_url'] = true;
				return $state;
			}
			self::log_run( $state, sprintf( 'Page request failed again (%s). Moving to the next request.', $error ) );
			++$state['failed_urls'];
		} else {
			$state['failed_urls'] = 0;
		}

		$state['retry_url'] = false;
		$result = 'unconfirmed';
		if ( $code >= 200 && $code < 300 ) {
			clearstatcache();
			if ( is_url_cached( $url, $mobile, $settings['gzip_compression'], true ) ) {
				$result = 'warmed';
			}
		}
		++$state['results'][ $result ];
		return $state;
	}

	/**
	 * Move from local pages to sitemaps or to the next site.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	private static function finish_source( array $state ) {
		if ( isset( $state['progress'] ) ) {
			$state['progress']['pending'] = 0;
		}
		if ( 'warm_home' === $state['phase'] ) {
			$state['phase'] = ! empty( $state['local_discovery_pending'] ) && $state['sitemaps'] ? 'sitemap' : 'posts';
			return self::reset_chunks( $state );
		}
		if ( ! empty( $state['resume_discovery'] ) ) {
			$resume                    = $state['resume_discovery'];
			$state                     = self::reset_chunks( $state );
			$state['phase']            = $resume['phase'];
			$state['offset']           = $resume['offset'];
			$state['resume_discovery'] = null;
			$state['rebuilding']       = false;
			return $state;
		}
		if ( $state['sitemaps'] ) {
			$state['phase']       = 'sitemap';
			$state['sitemap_url'] = '';
			$state['rebuilding']  = false;
			return $state;
		}
		if ( ! empty( $state['local_discovery_pending'] ) ) {
			$state                            = self::reset_chunks( $state );
			$state['local_discovery_pending'] = false;
			$state['phase']                   = 'posts';
			$state['sitemap_url']             = '';
			$state['rebuilding']              = false;
			return $state;
		}
		if ( ! empty( $state['table_queue'] ) ) {
			$counts = self::get_site_run_counts( $state );
			unset( $counts[''] );
			$state['progress']['processed'] += array_sum( $counts );
			foreach ( $counts as $result => $count ) {
				$state['results'][ $result ] = ( $state['results'][ $result ] ?? 0 ) + $count;
			}
		}
		if ( ! POWERED_CACHE_IS_NETWORK ) {
			$state['phase'] = 'complete';
			return $state;
		}
		$next = self::new_state( $state['language'], $state['automatic'] );
		$next['progress'] = $state['progress'] ?? null;
		$next['table_queue'] = $state['table_queue'] ?? false;
		return array_replace( $next, array_intersect_key( $state, array_flip( [ 'id', 'step', 'restart', 'due', 'results' ] ) ), [ 'site' => $state['site'] + 1 ] );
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
			'resume_discovery' => null,
			'local_discovery_pending' => false,
			'chunk_slot' => 0,
			'chunk_set'  => 0,
			'chunks'     => 0,
			'chunk'      => 0,
			'sitemap_url' => '',
			'rebuilding' => false,
			'table_queue' => null,
			'table_staged' => false,
			'retry_url'  => false,
			'failed_urls' => 0,
			'terms'      => [],
			'sitemaps'   => [],
			'seen'       => [],
			'mobile'     => false,
			'has_warmed' => false,
			'due'        => 0,
			'attempt'    => 0,
			'progress'   => [
				'processed'              => 0,
				'pending'                => 0,
				'processed_before_batch' => 0,
			],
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
	 * Include the Action Scheduler arguments in lifecycle log entries.
	 *
	 * @param array  $state Run checkpoint.
	 * @param string $message Debug message.
	 */
	private static function log_run( array $state, $message ) {
		log( sprintf( 'Full preload %s step %d (%s): %s', $state['id'], $state['step'], $state['phase'], $message ) );
	}

	/**
	 * Defer longer waits to the scheduler. The warming step handles short waits itself.
	 *
	 * @param array $state Checkpoint to schedule.
	 * @return bool
	 */
	private static function step_needs_delay( array $state ) {
		$delay = $state['due'] - microtime( true );
		return $delay > ( in_array( $state['phase'], [ 'warm_home', 'warm' ], true ) && empty( $state['yielded'] ) && empty( $state['table_queue'] ) ? self::INLINE_DELAY : 0 );
	}

	/**
	 * Give the runner time for other work, including with a zero request interval.
	 *
	 * @param array $state Current checkpoint.
	 * @return array
	 */
	private static function yield_step( array $state ) {
		$state['due']     = max( $state['due'], microtime( true ) + 1 );
		$state['yielded'] = true;
		$state['waiting'] = 'scheduler';
		return $state;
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
		if ( function_exists( 'as_unschedule_all_actions' ) && \ActionScheduler::is_initialized() ) {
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
	 * Delete stored work and prevent old callbacks from reviving it.
	 */
	private static function clear_run() {
		delete_option( self::STATE_OPTION );
		delete_option( self::URLS_OPTION . '0' );
		delete_option( self::URLS_OPTION . '1' );
		delete_option( 'powered_cache_full_preload_window' );
		self::clear_chunks();
		wp_clear_scheduled_hook( self::RECOVERY_HOOK );
	}

	/**
	 * Remove both reusable chunk slots and invalidate their non-autoloaded option caches.
	 */
	private static function clear_chunks() {
		global $wpdb;

		$prefix = $wpdb->esc_like( self::CHUNKS_PREFIX ) . '%';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $prefix ) );
		if ( $names && false !== $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $prefix ) ) ) {
			wp_cache_delete_multiple( $names, 'options' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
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
