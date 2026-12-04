<?php
/**
 * Tests for the resumable full-cache preload.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

use PoweredCache\Async\FullPreload;
use PoweredCache\Async\IncrementalPreloadQueue;

/**
 * Full preload lifecycle tests.
 */
class FullPreload_Tests extends TestCase {

	/**
	 * Source files needed in isolated test processes.
	 *
	 * @var array
	 */
	protected $testFiles = [ // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
		'classes/Async/FullPreload.php',
		'classes/Async/ActionSchedulerProcess.php',
		'classes/Async/CachePreloader.php',
		'classes/Async/IncrementalPreloadQueue.php',
		'classes/Preloader.php',
		'utils.php',
	];

	/**
	 * Stored options.
	 *
	 * @var array
	 */
	private $options = [];

	/**
	 * Pending full-preload actions as [timestamp, args].
	 *
	 * @var array
	 */
	private $actions = [];

	/**
	 * Simulated current time.
	 *
	 * @var float
	 */
	private $clock = 1800000000.0;

	/**
	 * Whether the recovery event is scheduled.
	 *
	 * @var bool
	 */
	private $recovery = false;

	/**
	 * Number of async enqueues to reject.
	 *
	 * @var int
	 */
	private $enqueue_failures = 0;

	/**
	 * Batches written to the URL table.
	 *
	 * @var array
	 */
	private $batches = [];

	/**
	 * Worker results returned by successive drain calls.
	 *
	 * @var array
	 */
	private $drains = [];

	/**
	 * Patchwork handles to restore.
	 *
	 * @var array
	 */
	private $patches = [];

	/**
	 * Stored transients.
	 *
	 * @var array
	 */
	private $transients = [];

	/**
	 * Restore redefined methods and the database global.
	 */
	public function tearDown(): void {
		foreach ( $this->patches as $patch ) {
			\Patchwork\restore( $patch );
		}
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Install an in-memory WordPress, Action Scheduler and URL table.
	 *
	 * @param array                $settings Cache settings.
	 * @param \Mockery\MockInterface $preloader Preloader double.
	 * @param array                $filters Hooks that have callbacks.
	 */
	private function harness( array $settings, $preloader, array $filters = [] ) {
		if ( $preloader instanceof \Mockery\MockInterface ) {
			$preloader->shouldReceive( 'estimate_full_preload' )->andReturn( 0 )->byDefault();
		}
		$wpdb = \Mockery::mock();
		$wpdb->dbname  = 'test';
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $query ) {
				return $query;
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturn( '1' );
		$GLOBALS['wpdb'] = $wpdb;

		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => $settings ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 1 ] );
		if ( ! function_exists( 'wp_cache_delete' ) ) {
			\WP_Mock::userFunction( 'wp_cache_delete' );
		}
		\WP_Mock::userFunction( 'wp_generate_uuid4', [ 'return' => 'run-1' ] );
		\WP_Mock::userFunction(
			'has_filter',
			[
				'return' => static function ( $hook ) use ( $filters ) {
					return in_array( $hook, $filters, true ) ? 10 : false;
				},
			]
		);
		\WP_Mock::userFunction(
			'PoweredCache\Async\microtime',
			[
				'return' => function () {
					return $this->clock;
				},
			]
		);
		\WP_Mock::userFunction(
			'PoweredCache\Async\time',
			[
				'return' => function () {
					return (int) $this->clock;
				},
			]
		);
		\WP_Mock::userFunction(
			'get_option',
			[
				'return' => function ( $option, $default = false ) {
					return $this->options[ $option ] ?? $default;
				},
			]
		);
		\WP_Mock::userFunction(
			'update_option',
			[
				'return' => function ( $option, $value ) {
					$this->options[ $option ] = $value;
					return true;
				},
			]
		);
		\WP_Mock::userFunction(
			'delete_option',
			[
				'return' => function ( $option ) {
					unset( $this->options[ $option ] );
					return true;
				},
			]
		);
		\WP_Mock::userFunction(
			'wp_next_scheduled',
			[
				'return' => function () {
					return $this->recovery;
				},
			]
		);
		\WP_Mock::userFunction(
			'wp_schedule_single_event',
			[
				'return' => function () {
					$this->recovery = true;
					return true;
				},
			]
		);
		\WP_Mock::userFunction(
			'wp_clear_scheduled_hook',
			[
				'return' => function () {
					$this->recovery = false;
					return 1;
				},
			]
		);
		\WP_Mock::userFunction(
			'as_has_scheduled_action',
			[
				'return' => function ( $hook, $args ) {
					return in_array( $args, array_column( $this->actions, 1 ), true );
				},
			]
		);
		\WP_Mock::userFunction(
			'set_transient',
			[
				'return' => function ( $key, $value ) {
					$this->transients[ $key ] = $value;
					return true;
				},
			]
		);
		\WP_Mock::userFunction(
			'get_transient',
			[
				'return' => function ( $key ) {
					return $this->transients[ $key ] ?? false;
				},
			]
		);
		\WP_Mock::userFunction(
			'delete_transient',
			[
				'return' => function ( $key ) {
					unset( $this->transients[ $key ] );
					return true;
				},
			]
		);
		\WP_Mock::userFunction(
			'as_enqueue_async_action',
			[
				'return' => function ( $hook, $args, $group, $unique, $priority ) {
					$this->assertSame( FullPreload::STEP_HOOK, $hook );
					$this->assertSame( 19, $priority );
					if ( $this->enqueue_failures-- > 0 ) {
						return 0;
					}
					$this->actions[] = [ 0, $args ];
					$this->assertCount( 1, $this->actions );
					return 1;
				},
			]
		);
		\WP_Mock::userFunction(
			'as_schedule_single_action',
			[
				'return' => function ( $timestamp, $hook, $args ) {
					$this->assertSame( FullPreload::STEP_HOOK, $hook );
					$this->actions[] = [ $timestamp, $args ];
					$this->assertCount( 1, $this->actions );
					return 1;
				},
			]
		);

		$this->patches[] = \Patchwork\redefine(
			Preloader::class . '::factory',
			static function () use ( $preloader ) {
				return $preloader;
			}
		);
		$this->patches[] = \Patchwork\redefine(
			IncrementalPreloadQueue::class . '::maybe_install_schema',
			static function () {
				return true;
			}
		);
		$this->patches[] = \Patchwork\redefine(
			IncrementalPreloadQueue::class . '::enqueue_run',
			function ( $run_id, $urls ) {
				$this->assertSame( 'run-1', $run_id );
				$this->batches[] = $urls;
			}
		);
		$this->patches[] = \Patchwork\redefine(
			IncrementalPreloadQueue::class . '::run_discovered',
			function () {
				return array_shift( $this->drains ) ?? [
					'due'     => 0,
					'waiting' => '',
				];
			}
		);
		$this->patches[] = \Patchwork\redefine(
			IncrementalPreloadQueue::class . '::get_run_counts',
			function () {
				$total = count( array_merge( ...( $this->batches ?: [ [] ] ) ) );
				return [
					'warmed' => $total - 1,
					'cached' => 1,
				];
			}
		);
	}

	/**
	 * Run the pending action whenever it becomes due.
	 *
	 * @param int $limit Maximum number of actions.
	 * @return int Number of actions run.
	 */
	private function run_actions( $limit = 50 ) {
		for ( $count = 0; $count < $limit && $this->actions; ++$count ) {
			list( $timestamp, $args ) = array_shift( $this->actions );
			$this->clock = max( $this->clock, (float) $timestamp );
			FullPreload::run_step( ...$args );
		}
		return $count;
	}

	/**
	 * Preloader double that discovers a homepage, 60 posts and one term.
	 *
	 * @param bool $uncapped Whether discovery goes past the 4.0 limits.
	 * @return \Mockery\MockInterface
	 */
	private function preloader( $uncapped = false ) {
		$posts = [];
		for ( $id = 60; $id > 0; --$id ) {
			$posts[ $id ] = 'https://example.test/post-' . $id . '/';
		}
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->once()->andReturn( [ 'https://example.test/' ] );
		$preloader->shouldReceive( 'prepare_recent_public_posts_page' )->once()->with( 0, 50, 0, '', $uncapped )->andReturn( [ array_slice( $posts, 0, 50, true ), '2026-01-11 00:00:00' ] );
		$preloader->shouldReceive( 'prepare_recent_public_posts_page' )->once()->with( 50, 50, 11, '2026-01-11 00:00:00', $uncapped )->andReturn( [ array_slice( $posts, 50, null, true ), '2026-01-01 00:00:00' ] );
		$preloader->shouldReceive( 'get_preload_taxonomies' )->once()->andReturn( [ 'category' ] );
		if ( $uncapped ) {
			$preloader->shouldReceive( 'prepare_preload_taxonomy_page' )->once()->with( 'category', 50, 0 )->andReturn( [ 7 => 'https://example.test/category/news/' ] );
		} else {
			// Automatic runs keep the 4.0 term query, limited to 100 terms per taxonomy.
			$preloader->shouldReceive( 'prepare_preload_taxonomy_urls' )->once()->with( 'category', 0, 50 )->andReturn( [ 'https://example.test/category/news/' ] );
		}
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				// Simulate a language integration that adds one translation per URL.
				$translated = [];
				foreach ( $urls as $url ) {
					$translated[] = $url;
					$translated[] = $url . 'de/';
				}
				return $translated;
			}
		);
		return $preloader;
	}

	/**
	 * Settings for a site with the local sources enabled.
	 *
	 * @return array
	 */
	private function settings() {
		return [
			'enable_page_cache'        => true,
			'enable_cache_preload'     => true,
			'preload_full_mode'        => 'automatic',
			'preload_homepage'         => true,
			'preload_public_posts'     => true,
			'preload_public_tax'       => true,
			'enable_sitemap_preload'   => false,
			'preload_speed'            => 'balanced',
		];
	}

	/**
	 * Discovered batches pass through the language filter and the URL table one at a time.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_run_streams_each_discovered_batch_through_the_url_table() {
		$this->harness( $this->settings(), $this->preloader() );

		$this->assertTrue( FullPreload::start() );
		$this->run_actions();

		$this->assertCount( 4, $this->batches );
		$this->assertSame( [ 'https://example.test/', 'https://example.test/de/' ], $this->batches[0] );
		$this->assertCount( 100, $this->batches[1] );
		$this->assertCount( 20, $this->batches[2] );
		$this->assertSame( [ 'https://example.test/category/news/', 'https://example.test/category/news/de/' ], $this->batches[3] );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertSame(
			[
				'id'          => 'run-1',
				'finished_at' => 1800000000,
				'processed'   => 124,
				'warmed'      => 123,
				'cached'      => 1,
			],
			$this->options['powered_cache_full_preload_last_run']
		);
		$this->assertFalse( $this->recovery );
		$this->assertConditionsMet();
	}

	/**
	 * Only a rebuild goes past the 4.0 limits of 1,000 posts and 100 terms per taxonomy.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_rebuild_discovers_past_the_4_0_limits() {
		$this->harness( $this->settings(), $this->preloader( true ) );

		$this->assertTrue( FullPreload::start( '', false, true ) );
		$this->run_actions();

		$this->assertCount( 4, $this->batches );
		$this->assertSame( 124, $this->options['powered_cache_full_preload_last_run']['processed'] );
		$this->assertConditionsMet();
	}

	/**
	 * A callback on the complete list receives the 4.0 list once, and batch callbacks still run.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_full_list_filter_keeps_the_4_0_list() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_full_list' )->once()->with( $this->settings(), '' )->andReturn( [ 'https://example.test/', 'https://example.test/post-1/' ] );
		$preloader->shouldNotReceive( 'prepare_preload_home_urls', 'prepare_recent_public_posts_page', 'get_preload_taxonomies' );
		$preloader->shouldReceive( 'filter_preload_urls' )->once()->andReturnUsing(
			static function ( $urls ) {
				return array_merge( $urls, [ 'https://example.test/de/' ] );
			}
		);
		$this->harness( $this->settings(), $preloader, [ 'populate_preload_queue_urls' ] );

		$this->assertTrue( FullPreload::start() );
		$this->run_actions();

		$this->assertSame( [ [ 'https://example.test/', 'https://example.test/post-1/', 'https://example.test/de/' ] ], $this->batches );
		$this->assertConditionsMet();
	}

	/**
	 * Stopping while a step holds the run lock leaves a request, which ends the run before it does more work.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stop_while_a_step_holds_the_lock_ends_the_run() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->never();
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );
		\WP_Mock::userFunction( 'wp_unschedule_hook' );
		$lock          = '1';
		$wpdb          = \Mockery::mock();
		$wpdb->dbname  = 'test';
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $query ) {
				return $query;
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnUsing(
			static function ( $query ) use ( &$lock ) {
				return false !== strpos( $query, 'GET_LOCK' ) ? $lock : '1';
			}
		);
		$GLOBALS['wpdb'] = $wpdb;
		$this->assertTrue( FullPreload::start() );

		$lock = '0';
		FullPreload::stop();
		$this->assertSame( 'run-1', $this->options['powered_cache_full_preload_cancel'] );
		$this->assertFalse( FullPreload::get_status()['running'] );
		// The status shows the stopped run right away, not an older finished one.
		$this->assertSame( 'run-1', $this->options['powered_cache_full_preload_last_run']['id'] );
		$this->assertTrue( $this->options['powered_cache_full_preload_last_run']['stopped'] );

		$lock = '1';
		$this->run_actions();
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_cancel', $this->options );
		$this->assertSame( [], $this->batches );
		$this->assertConditionsMet();
	}

	/**
	 * A stopped run replaces an older finished run as the last run, marked as stopped and with what it checked.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stopped_run_becomes_the_last_run() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->once()->andReturn( [ 'https://example.test/', 'https://example.test/blog/' ] );
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );
		\WP_Mock::userFunction( 'wp_unschedule_hook' );
		$this->options['powered_cache_full_preload_last_run'] = [
			'id'          => 'earlier-run',
			'finished_at' => 1700000000,
			'processed'   => 1636,
			'cached'      => 1624,
		];
		$this->drains = [
			[
				'due'     => 1800000030,
				'waiting' => 'request',
			],
		];

		FullPreload::start();
		$this->run_actions( 2 );
		FullPreload::stop();

		$last = FullPreload::get_status()['last_run'];
		$this->assertSame( 'run-1', $last['id'] );
		$this->assertTrue( $last['stopped'] );
		$this->assertSame( 2, $last['processed'] );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertConditionsMet();
	}

	/**
	 * A stop that arrives while a step is working ends the run when that step finishes, without saving it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stop_during_a_step_ends_the_run_when_the_step_finishes() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->once()->andReturnUsing(
			function () {
				// Another process asks to stop while this step discovers URLs.
				$this->options['powered_cache_full_preload_cancel'] = 'run-1';
				return [ 'https://example.test/' ];
			}
		);
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );

		FullPreload::start();
		$this->run_actions( 1 );

		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_cancel', $this->options );
		$this->assertSame( [], $this->actions );
		$this->assertConditionsMet();
	}

	/**
	 * Clearing the whole page cache is remembered, so the status can tell it happened after the last full preload.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_full_purge_time_is_reported() {
		$this->harness( $this->settings(), \Mockery::mock( Preloader::class ) );
		\WP_Mock::userFunction( 'current_filter', [ 'return' => 'powered_cache_flushed' ] );

		$this->assertSame( 0, FullPreload::get_status()['cache_cleared_at'] );
		FullPreload::record_full_purge();
		$this->assertGreaterThan( 0, FullPreload::get_status()['cache_cleared_at'] );
		$this->assertSame( $this->options['powered_cache_full_purge_time'], FullPreload::get_status()['cache_cleared_at'] );
	}

	/**
	 * A start event in WP-Cron, whatever its arguments, means a full preload is about to start.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_start_event_in_cron_is_reported() {
		$this->harness( $this->settings(), \Mockery::mock( Preloader::class ) );
		$cron = [ 1800000000 => [ 'powered_cache_recover_full_preload' => [] ] ];
		\WP_Mock::userFunction(
			'_get_cron_array',
			[
				'return' => static function () use ( &$cron ) {
					return $cron;
				},
			]
		);

		$this->assertFalse( FullPreload::is_start_scheduled() );
		$cron[1800000005] = [ 'powered_cache_start_full_preload' => [ md5( 'args' ) => [ 'args' => [ '', false ] ] ] ];
		$this->assertTrue( FullPreload::is_start_scheduled() );
	}

	/**
	 * The first step estimates the run's URLs, and the status reports the estimate for the progress bar.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_first_step_stores_the_estimate_for_the_status() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->once()->andReturn( [ 'https://example.test/' ] );
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$preloader->shouldReceive( 'estimate_full_preload' )->once()->with( \Mockery::type( 'array' ), false )->andReturn( 1119 );
		$this->harness( $this->settings(), $preloader );

		FullPreload::start();
		$this->run_actions( 1 );

		$this->assertSame( 1119, FullPreload::get_status()['current_run']['estimate'] );
		$this->assertConditionsMet();
	}

	/**
	 * The status panel reports discovery as finished only after the last phase, not while a batch is being warmed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_status_reports_discovery_until_the_last_phase() {
		$this->harness( $this->settings(), \Mockery::mock( Preloader::class ) );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );
		$this->assertTrue( FullPreload::start() );
		$this->options['powered_cache_full_preload_state']['blog_id']  = 1;
		$this->options['powered_cache_full_preload_state']['draining'] = true;

		foreach ( [ 'home', 'sitemap', 'posts', 'terms' ] as $phase ) {
			$this->options['powered_cache_full_preload_state']['phase'] = $phase;
			$this->assertTrue( FullPreload::get_status()['current_run']['discovering'], $phase );
		}
		$this->options['powered_cache_full_preload_state']['phase'] = 'done';
		$this->assertFalse( FullPreload::get_status()['current_run']['discovering'] );
		$this->assertConditionsMet();
	}

	/**
	 * A worker that must wait keeps discovery paused until its next request is due.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_discovery_waits_for_the_worker_to_drain_its_batch() {
		$this->harness( $this->settings(), $this->preloader() );
		$this->drains = [
			[
				'due'     => 1800000030,
				'waiting' => 'request',
			],
		];

		FullPreload::start();
		$this->run_actions( 2 );

		$state = $this->options['powered_cache_full_preload_state'];
		$this->assertTrue( $state['draining'] );
		$this->assertSame( 'request', $state['waiting'] );
		$this->assertSame( [ [ 1800000030, [ 'run-1', 2 ] ] ], $this->actions );
		$status = FullPreload::get_status();
		// The worker is warming the homepage batch, and the sitemaps, posts and archives are still to be found.
		$this->assertTrue( $status['current_run']['discovering'] );
		$this->assertSame( 1800000030, $status['current_run']['next_check'] );

		$this->run_actions();
		$this->assertCount( 4, $this->batches );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertConditionsMet();
	}

	/**
	 * Short request pacing continues at once, so the run does not wait for the next scheduler tick.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_short_pacing_continues_without_a_scheduled_delay() {
		$this->harness( $this->settings(), $this->preloader() );
		$this->drains = [
			[
				'due'     => 1800000002,
				'waiting' => '',
			],
		];

		FullPreload::start();
		$this->run_actions( 2 );

		$this->assertTrue( $this->options['powered_cache_full_preload_state']['draining'] );
		$this->assertSame( [ [ 0, [ 'run-1', 2 ] ] ], $this->actions );

		$this->run_actions();
		$this->assertCount( 4, $this->batches );
		$this->assertConditionsMet();
	}

	/**
	 * WP-CLI runs the steps itself, with sources that apply to that run only.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_foreground_run_uses_its_own_sources() {
		$posts = [];
		for ( $id = 3; $id > 0; --$id ) {
			$posts[ $id ] = 'https://example.test/post-' . $id . '/';
		}
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->never();
		$preloader->shouldReceive( 'prepare_recent_public_posts_page' )->once()->andReturn( [ $posts, '2026-01-01 00:00:00' ] );
		$preloader->shouldReceive( 'get_preload_taxonomies' )->never();
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'wp_cache_delete' );
		\WP_Mock::userFunction(
			'as_unschedule_all_actions',
			[
				'return' => function ( $hook, $args ) {
					$this->actions = array_values(
						array_filter(
							$this->actions,
							static function ( $action ) use ( $args ) {
								return $action[1] !== $args;
							}
						)
					);
				},
			]
		);
		$this->recovery = true;
		$statuses       = 0;

		$summary = FullPreload::run_now(
			'',
			[
				'preload_homepage'   => false,
				'preload_public_tax' => false,
			],
			static function ( $status ) use ( &$statuses ) {
				$statuses += $status['running'] ? 1 : 0;
			}
		);

		$this->assertSame( [ array_values( $posts ) ], $this->batches );
		$this->assertSame( 3, $summary['processed'] );
		$this->assertGreaterThan( 0, $statuses );
		$this->assertSame( [], $this->actions );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertConditionsMet();
	}

	/**
	 * A foreground run queues no step actions or recovery event, and background runs queue them again afterwards.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_foreground_run_queues_no_step_actions() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_recent_public_posts_page' )->andReturn( [ [ 1 => 'https://example.test/post-1/' ], '2026-01-01 00:00:00' ], [ [], '2026-01-01 00:00:00' ] );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->andReturn( [] );
		$preloader->shouldReceive( 'get_preload_taxonomies' )->andReturn( [] );
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'wp_cache_delete' );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );

		$summary = FullPreload::run_now(
			'',
			[
				'preload_homepage'   => false,
				'preload_public_tax' => false,
			]
		);

		$this->assertSame( 1, $summary['processed'] );
		$this->assertSame( [], $this->actions );
		$this->assertFalse( $this->recovery );
		$this->assertSame( [], $this->transients );

		FullPreload::start();
		$this->assertCount( 1, $this->actions );
		$this->assertConditionsMet();
	}

	/**
	 * A live WP-CLI run is not replaced or resumed by other starts, and ends instead of resuming once its process stops.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cli_run_is_kept_while_alive_and_ends_with_its_process() {
		$this->harness( $this->settings(), \Mockery::mock( Preloader::class ) );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );
		$this->assertTrue( FullPreload::start() );
		$this->options['powered_cache_full_preload_state']['foreground'] = true;
		$this->transients['powered_cache_full_preload_foreground']        = 'run-1';
		$this->actions  = [];
		$this->recovery = false;

		FullPreload::recover();
		$this->assertTrue( FullPreload::start() );
		$this->assertTrue( FullPreload::start( '', false, true ) );
		$this->assertTrue( $this->options['powered_cache_full_preload_state']['foreground'] );
		$this->assertTrue( FullPreload::get_status()['running'] );
		$this->assertSame( [], $this->actions );
		$this->assertFalse( $this->recovery );

		unset( $this->transients['powered_cache_full_preload_foreground'] );
		$this->assertFalse( FullPreload::get_status()['running'] );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertSame( [], $this->actions );
		$this->assertConditionsMet();
	}

	/**
	 * A WP-CLI process that exits ends its own run, but leaves a run that another command took over.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_exiting_cli_process_ends_only_its_own_run() {
		$this->harness( $this->settings(), \Mockery::mock( Preloader::class ) );
		\WP_Mock::userFunction( 'wp_cache_delete' );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );
		$end = new \ReflectionMethod( FullPreload::class, 'end_foreground' );
		if ( PHP_VERSION_ID < 80100 ) {
			$end->setAccessible( true );
		}
		$this->assertTrue( FullPreload::start() );
		$this->options['powered_cache_full_preload_state']['foreground'] = true;
		$this->transients['powered_cache_full_preload_foreground']        = 'run-1';

		$end->invoke( null, 'other-run' );
		$this->assertTrue( FullPreload::is_cli_running() );

		$end->invoke( null, 'run-1' );
		$this->assertFalse( FullPreload::is_cli_running() );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertSame( [], $this->transients );
		$this->assertConditionsMet();
	}

	/**
	 * end_foreground_run() ends the run of a process that exits mid-run, and does nothing once run_now() has returned.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_end_foreground_run_only_ends_an_unfinished_run() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_recent_public_posts_page' )->andReturn( [ [ 1 => 'https://example.test/post-1/' ], '2026-01-01 00:00:00' ], [ [], '2026-01-01 00:00:00' ] );
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'wp_cache_delete' );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );

		FullPreload::run_now(
			'',
			[
				'preload_homepage'   => false,
				'preload_public_tax' => false,
			]
		);
		$this->options['powered_cache_full_preload_state'] = [
			'id'         => 'run-1',
			'step'       => 0,
			'phase'      => 'home',
			'foreground' => true,
			'blog_id'    => 0,
			'processed'  => 0,
			'results'    => [],
		];
		FullPreload::end_foreground_run();
		$this->assertArrayHasKey( 'powered_cache_full_preload_state', $this->options );

		// As if the process exited inside run_now(), which leaves its run ID set.
		$id = new \ReflectionProperty( FullPreload::class, 'foreground_id' );
		if ( PHP_VERSION_ID < 80100 ) {
			$id->setAccessible( true );
		}
		$id->setValue( null, 'run-1' );
		FullPreload::end_foreground_run();
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertConditionsMet();
	}

	/**
	 * Cache backends that support it drop the in-memory cache after each foreground step.
	 *
	 * @return array
	 */
	public function runtime_flush_support() {
		return [
			'supported'   => [ true, '1+' ],
			'unsupported' => [ false, 0 ],
		];
	}

	/**
	 * A foreground run releases discovered posts from memory only when the cache backend can flush its runtime cache.
	 *
	 * @dataProvider runtime_flush_support
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param bool       $supported Whether the cache backend supports flush_runtime.
	 * @param int|string $flushes Expected wp_cache_flush_runtime() calls.
	 */
	public function test_foreground_run_flushes_the_runtime_cache_when_supported( $supported, $flushes ) {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_recent_public_posts_page' )->once()->andReturn( [ [ 1 => 'https://example.test/post-1/' ], '2026-01-01 00:00:00' ] );
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'wp_cache_delete' );
		\WP_Mock::userFunction(
			'as_unschedule_all_actions',
			[
				'return' => function ( $hook, $args ) {
					$this->actions = array_values(
						array_filter(
							$this->actions,
							static function ( $action ) use ( $args ) {
								return $action[1] !== $args;
							}
						)
					);
				},
			]
		);
		\WP_Mock::userFunction(
			'wp_cache_supports',
			[
				'args'   => [ 'flush_runtime' ],
				'return' => $supported,
			]
		);
		\WP_Mock::userFunction( 'wp_cache_flush_runtime', [ 'times' => $flushes ] );
		$this->recovery = true;

		$summary = FullPreload::run_now(
			'',
			[
				'preload_homepage'   => false,
				'preload_public_tax' => false,
			]
		);

		$this->assertSame( 1, $summary['processed'] );
		$this->assertConditionsMet();
	}

	/**
	 * A foreground run that is stopped part way reports no result, although its stopped summary is the last run.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stopped_foreground_run_reports_no_result() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->once()->andReturnUsing(
			function () {
				$this->options['powered_cache_full_preload_cancel'] = 'run-1';
				return [ 'https://example.test/' ];
			}
		);
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );

		$this->assertSame( [], FullPreload::run_now() );
		$this->assertTrue( $this->options['powered_cache_full_preload_last_run']['stopped'] );
		$this->assertConditionsMet();
	}

	/**
	 * A foreground run that stops early reports no result, even when an earlier run left one.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_foreground_run_that_stops_reports_no_result() {
		$this->harness( $this->settings(), \Mockery::mock( Preloader::class ) );
		\WP_Mock::userFunction( 'wp_cache_delete' );
		\WP_Mock::userFunction( 'as_unschedule_all_actions' );
		$this->patches[] = \Patchwork\redefine(
			IncrementalPreloadQueue::class . '::maybe_install_schema',
			static function () {
				return false;
			}
		);
		$this->options['powered_cache_full_preload_last_run'] = [
			'id'          => 'earlier-run',
			'finished_at' => 1700000000,
			'processed'   => 9,
			'warmed'      => 9,
		];

		$this->assertSame( [], FullPreload::run_now() );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertConditionsMet();
	}

	/**
	 * Post and term limits saved with a run apply in every background step.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_saved_limits_apply_in_background_steps() {
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_recent_public_posts_page' )->once()->andReturn( [ [ 1 => 'https://example.test/post-1/' ], '2026-01-01 00:00:00' ] );
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$this->harness( $this->settings(), $preloader );
		\WP_Mock::userFunction( 'absint', [ 'return_arg' => 0 ] );
		\WP_Mock::expectFilterAdded( 'powered_cache_preload_post_limit', \WP_Mock\Functions::type( 'callable' ), PHP_INT_MAX );
		\WP_Mock::expectFilterAdded( 'powered_cache_preload_term_limit', \WP_Mock\Functions::type( 'callable' ), PHP_INT_MAX );
		$removed = [];
		\WP_Mock::userFunction(
			'remove_filter',
			[
				'return' => static function ( $hook, $callback, $priority ) use ( &$removed ) {
					$removed[ $hook ] = [ $callback(), $priority ];
				},
			]
		);

		FullPreload::start(
			'',
			false,
			true,
			[
				'preload_homepage'   => false,
				'preload_public_tax' => false,
				'preload_post_limit' => 2,
				'preload_term_limit' => 5,
			]
		);
		$this->run_actions();

		$this->assertSame( [ [ 'https://example.test/post-1/' ] ], $this->batches );
		// Each step adds the saved limits and removes them again afterwards.
		$this->assertSame(
			[
				'powered_cache_preload_post_limit' => [ 2, PHP_INT_MAX ],
				'powered_cache_preload_term_limit' => [ 5, PHP_INT_MAX ],
			],
			$removed
		);
		$this->assertConditionsMet();
	}

	/**
	 * A rejected enqueue leaves the run to the recovery event, with one pending action afterwards.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_failed_enqueue_is_recovered_with_one_pending_action() {
		$this->harness( $this->settings(), $this->preloader() );
		$this->enqueue_failures = 1;

		$this->assertTrue( FullPreload::start() );
		$this->assertSame( [], $this->actions );
		$this->assertTrue( $this->recovery );

		FullPreload::recover();
		FullPreload::recover();
		$this->assertCount( 1, $this->actions );
		$this->run_actions();
		$this->assertCount( 4, $this->batches );
		$this->assertConditionsMet();
	}

	/**
	 * A missing URL table ends the run instead of retrying it forever.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_missing_url_table_stops_the_run() {
		$this->harness( $this->settings(), \Mockery::mock( Preloader::class ) );
		$this->patches[] = \Patchwork\redefine(
			IncrementalPreloadQueue::class . '::maybe_install_schema',
			static function () {
				return false;
			}
		);

		FullPreload::start();
		$this->run_actions();

		$this->assertSame( [], $this->batches );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_state', $this->options );
		$this->assertArrayNotHasKey( 'powered_cache_full_preload_last_run', $this->options );
		$this->assertConditionsMet();
	}

	/**
	 * Sitemaps, including child sitemaps, are read before local posts.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_sitemaps_are_read_before_local_discovery() {
		$index   = 'https://example.test/sitemap_index.xml';
		$child   = 'https://example.test/post-sitemap.xml';
		$settings = [ 'enable_sitemap_preload' => true ] + $this->settings();
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->once()->andReturn( [ 'https://example.test/' ] );
		$preloader->shouldReceive( 'filter_preload_urls' )->andReturnUsing(
			static function ( $urls ) {
				return $urls;
			}
		);
		$preloader->shouldReceive( 'prepare_recent_public_posts_page' )->once()->andReturn( [ [], '' ] );
		$preloader->shouldReceive( 'get_preload_taxonomies' )->once()->andReturn( [] );
		$this->harness( $settings, $preloader );
		$worker = \Mockery::mock( Async\CachePreloader::class );
		$worker->shouldReceive( 'should_continue' )->twice()->andReturn( true );
		$this->patches[] = \Patchwork\redefine(
			Async\CachePreloader::class . '::factory',
			static function () use ( $worker ) {
				return $worker;
			}
		);
		\WP_Mock::onFilter( 'powered_cache_full_preload_sitemaps' )->with( [] )->reply( [ $index ] );
		\WP_Mock::onFilter( 'powered_cache_full_preload_read_sitemap' )->with( false, $index, 0 )->reply( [ 'sitemaps' => [ $child, $index ] ] );
		\WP_Mock::onFilter( 'powered_cache_full_preload_read_sitemap' )->with( false, $child, 0 )->reply( [ 'urls' => [ 'https://example.test/from-sitemap/', 'https://example.test/' ] ] );

		FullPreload::start();
		$this->run_actions();

		$this->assertSame(
			[
				[ 'https://example.test/' ],
				[ 'https://example.test/from-sitemap/', 'https://example.test/' ],
			],
			$this->batches
		);
		$this->assertConditionsMet();
	}

	/**
	 * The daily event uses the site timezone rather than a fixed UTC time.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_schedule_uses_the_site_timezone() {
		$timezone = new \DateTimeZone( 'Europe/Istanbul' );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 1 ] );
		\WP_Mock::userFunction( 'wp_timezone', [ 'return' => $timezone ] );
		\WP_Mock::userFunction(
			'wp_clear_scheduled_hook',
			[
				'args' => [ FullPreload::DAILY_HOOK ],
				'times' => 1,
			]
		);
		\WP_Mock::userFunction(
			'wp_schedule_single_event',
			[
				'times'  => 1,
				'return' => function ( $timestamp, $hook ) use ( $timezone ) {
					$local = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( $timezone );
					$this->assertSame( '02:00', $local->format( 'H:i' ) );
					$this->assertSame( FullPreload::DAILY_HOOK, $hook );
					$this->assertGreaterThan( time(), $timestamp );
					return true;
				},
			]
		);

		FullPreload::refresh_schedule(
			[
				'preload_full_mode' => 'scheduled',
				'preload_schedule_time' => '02:00',
				'enable_page_cache' => true,
			]
		);
		$this->assertConditionsMet();
	}

	/**
	 * A network-wide run reads each sitemap in the site it belongs to, and unmatched sitemaps in the main site.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_network_run_reads_each_site_its_own_sitemaps() {
		$main     = 'https://example.test/sitemap_index.xml';
		$sub      = 'https://shop.example.test/wp-sitemap.xml';
		$folder   = 'https://example.test/blog/wp-sitemap.xml';
		$external = 'https://cdn.other.test/sitemap.xml';
		$owners   = [
			'example.test/sitemap_index.xml'  => 1,
			'shop.example.test/wp-sitemap.xml' => 2,
			'example.test/blog/wp-sitemap.xml' => 3,
		];
		$sitemaps = [ $main, $sub, $folder, $external, $sub ];

		\WP_Mock::userFunction( 'is_multisite', [ 'return' => true ] );
		\WP_Mock::userFunction( 'get_main_site_id', [ 'return' => 1 ] );
		\WP_Mock::userFunction(
			'wp_parse_url',
			[
				'return' => static function ( $url ) {
					return parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
				},
			]
		);
		\WP_Mock::userFunction(
			'get_site_by_path',
			[
				'return' => static function ( $domain, $path ) use ( $owners ) {
					$key = $domain . $path;
					return isset( $owners[ $key ] ) ? (object) [ 'blog_id' => $owners[ $key ] ] : false;
				},
			]
		);
		$site_id = 1;
		\WP_Mock::userFunction(
			'get_current_blog_id',
			[
				'return' => static function () use ( &$site_id ) {
					return $site_id;
				},
			]
		);
		$method = new \ReflectionMethod( FullPreload::class, 'site_sitemaps' );
		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$this->assertSame( [ $main, $sub, $folder, $external ], $method->invoke( null, $sitemaps, false ) );
		$this->assertSame( [ $main, $external ], $method->invoke( null, $sitemaps, true ) );
		$site_id = 2;
		$this->assertSame( [ $sub ], $method->invoke( null, $sitemaps, true ) );
		$site_id = 3;
		$this->assertSame( [ $folder ], $method->invoke( null, $sitemaps, true ) );
		$site_id = 4;
		$this->assertSame( [], $method->invoke( null, $sitemaps, true ) );
	}
}
