<?php
/**
 * Tests for the pending incremental preload queue.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

use PoweredCache\Async\CachePreloader;
use PoweredCache\Async\IncrementalPreloadQueue;

/**
 * Exercise the enqueue and worker entry points.
 */
class IncrementalPreloadQueue_Tests extends TestCase {

	/**
	 * Provide the WordPress constants used by this queue.
	 */
	public function setUp(): void {
		parent::setUp();
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}
		if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
			define( 'MINUTE_IN_SECONDS', 60 );
		}
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}
	}

	/**
	 * Reproduce the repeated URLs in a 1,400-product catalog import.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_catalog_import_persists_one_row_per_url_and_wakes_the_worker_once() {
		\WP_Mock::userFunction( 'get_site_option', [ 'return' => '5' ] );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 3 ] );
		\WP_Mock::userFunction( 'get_current_network_id', [ 'return' => 2 ] );
		\WP_Mock::userFunction( 'wp_generate_uuid4', [ 'return' => 'import-test-token' ] );
		\WP_Mock::userFunction( 'wp_next_scheduled', [ 'return' => true ] );
		\WP_Mock::userFunction(
			'as_has_scheduled_action',
			[
				'times' => 1,
				'return' => false,
			]
		);
		\WP_Mock::onFilter( 'powered_cache_preload_action_priority' )->with( 20 )->reply( 20 );
		\WP_Mock::userFunction(
			'as_schedule_single_action',
			[
				'times'  => 1,
				'args'   => [ \Mockery::type( 'int' ), IncrementalPreloadQueue::ACTION_HOOK, [], 'powered-cache', true, 20 ],
				'return' => 1,
			]
		);

		$rows = [];
		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				return [ $sql, $args ];
			}
		);
		$wpdb->shouldReceive( 'query' )->times( 1400 )->andReturnUsing(
			function ( $query ) use ( &$rows ) {
				list( $sql, $args ) = $query;
				$this->assertStringContainsString( 'ON DUPLICATE KEY UPDATE token = %s, due = GREATEST(due, %d)', $sql );
				$this->assertSame( 'wp_powered_cache_preload_queue', array_shift( $args ) );
				foreach ( array_chunk( array_slice( $args, 0, -2 ), 6 ) as $row ) {
					list( $network, $site, $hash, $url ) = $row;
					$this->assertSame( hash( 'sha256', $url ), $hash );
					$rows[ "$network:$site:$hash" ] = $url;
				}
				return 4;
			}
		);

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			for ( $index = 0; $index < 1400; ++$index ) {
				$this->assertSame(
					[],
					IncrementalPreloadQueue::enqueue(
						[
							'https://example.test/',
							'https://example.test/shop/',
							'https://example.test/product-category/' . ( $index % 20 ),
							'https://example.test/product/' . $index,
						]
					)
				);
			}
			$this->assertCount( 1422, $rows );
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * An invalidation during an HTTP warm stays in the queue.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_worker_acknowledges_only_the_token_it_processed() {
		$url      = 'https://example.test/product/';
		$hash     = hash( 'sha256', $url );
		$settings = [
			'enable_cache_preload' => true,
			'enable_page_cache'   => true,
		];
		$due = time() + 10;
		\WP_Mock::userFunction( 'get_site_option', [ 'return' => '5' ] );
		\WP_Mock::userFunction( 'get_current_network_id', [ 'return' => 2 ] );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 3 ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => $settings ] );
		\WP_Mock::userFunction( 'get_transient', [ 'return' => false ] );
		\WP_Mock::userFunction( 'wp_next_scheduled', [ 'return' => true ] );
		\WP_Mock::userFunction( 'as_get_scheduled_actions', [ 'return' => [] ] );
		\WP_Mock::onFilter( 'powered_cache_preload_action_priority' )->with( 20 )->reply( 20 );
		\WP_Mock::userFunction(
			'as_schedule_single_action',
			[
				'times'  => 1,
				'args'   => [ $due, IncrementalPreloadQueue::ACTION_HOOK, [], 'powered-cache', false, 20 ],
				'return' => 1,
			]
		);

		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->prefix = 'wp_3_';
		$wpdb->dbname = 'test';
		$wpdb->last_error = '';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				return [ $sql, $args ];
			}
		);
		$wpdb->shouldReceive( 'get_var' )->times( 3 )->andReturn( '1', (string) $due, '1' );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			[
				(object) [
					'url' => $url,
					'url_hash' => $hash,
					'token' => 'before-purge',
					'retry_at' => 0,
					'variant_state' => 0,
				],
			]
		);
		$wpdb->shouldReceive( 'query' )
			->once()
			->andReturnUsing(
				function ( $query ) use ( $hash ) {
					list( $sql, $args ) = $query;
					$this->assertStringContainsString( 'SET due = 0, retry_at = 0, variant_state = 0, last_result = %s, last_checked_at = %d, last_warmed_at = GREATEST(last_warmed_at, %d)', $sql );
					$this->assertStringContainsString( 'AND token = %s', $sql );
					$this->assertSame( [ 'wp_powered_cache_preload_queue', 'warmed' ], array_slice( $args, 0, 2 ) );
					$this->assertSame( $args[2], $args[3] );
					$this->assertSame( [ 2, 3, $hash, 'before-purge' ], array_slice( $args, 5 ) );
					return 0; // A newer token has replaced the row the worker saw.
				}
			);

		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'should_preload_url' )->once()->with( $url )->andReturn( true );
		$worker = \Mockery::mock( CachePreloader::class );
		$worker->shouldReceive( 'should_continue' )->once()->andReturn( true );
		$worker->shouldReceive( 'process_queue_url' )->once()->with( $url, $settings, \Mockery::type( 'float' ), 0.0, 20, 0, false )->andReturn( [ 'result' => 'warmed' ] );
		$factory = \Patchwork\redefine(
			Preloader::class . '::factory',
			static function () use ( $preloader ) {
				return $preloader;
			}
		);
		$worker_factory = \Patchwork\redefine(
			CachePreloader::class . '::factory',
			static function () use ( $worker ) {
				return $worker;
			}
		);

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			IncrementalPreloadQueue::run();
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
			\Patchwork\restore( $factory );
			\Patchwork\restore( $worker_factory );
		}
	}
	/**
	 * Full runs skip URLs that recently redirected, went missing or could not be cached.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider backoff_runs
	 *
	 * @param bool $retry_all Whether the run was a user rebuild.
	 */
	public function test_full_run_skips_urls_in_result_backoff( $retry_all ) {
		$missing  = 'https://example.test/removed/';
		$fresh    = 'https://example.test/new/';
		$settings = [
			'enable_cache_preload' => true,
			'enable_page_cache'    => true,
		];
		\WP_Mock::userFunction( 'get_site_option', [ 'return' => '1' ] );
		\WP_Mock::userFunction( 'get_current_network_id', [ 'return' => 2 ] );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 3 ] );
		\WP_Mock::userFunction( 'get_transient', [ 'return' => false ] );
		\WP_Mock::userFunction( 'wp_next_scheduled', [ 'return' => true ] );

		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->prefix = 'wp_3_';
		$wpdb->dbname = 'test';
		$wpdb->last_error = '';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				return [ $sql, $args ];
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturn( '1', '0', null, '1' );
		$row = static function ( $url, $result, $checked ) {
			return (object) [
				'url'             => $url,
				'url_hash'        => hash( 'sha256', $url ),
				'token'           => 'run-1',
				'retry_at'        => 0,
				'variant_state'   => 0,
				'due'             => '0',
				'last_result'     => $result,
				'last_checked_at' => (string) $checked,
			];
		};
		$wpdb->shouldReceive( 'get_results' )->twice()->andReturn(
			[],
			[ $row( $missing, 'not_found', time() - DAY_IN_SECONDS ), $row( $fresh, '', 0 ) ]
		);
		$saved = [];
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			static function ( $query ) use ( &$saved ) {
				$saved[] = $query;
				return 1;
			}
		);

		$requested = [];
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'should_preload_url' )->andReturn( true );
		$worker = \Mockery::mock( CachePreloader::class );
		$worker->shouldReceive( 'should_continue' )->andReturn( true );
		$worker->shouldReceive( 'process_queue_url' )->andReturnUsing(
			static function ( $url ) use ( &$requested ) {
				$requested[] = $url;
				return [ 'result' => 'warmed' ];
			}
		);
		$patches = [
			\Patchwork\redefine(
				Preloader::class . '::factory',
				static function () use ( $preloader ) {
					return $preloader;
				}
			),
			\Patchwork\redefine(
				CachePreloader::class . '::factory',
				static function () use ( $worker ) {
					return $worker;
				}
			),
		];

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$this->assertSame( 0, IncrementalPreloadQueue::run_discovered( 'run-1', $settings, $retry_all )['due'] );
			$this->assertSame( $retry_all ? [ $missing, $fresh ] : [ $fresh ], $requested );
			$this->assertCount( 2, $saved );
			if ( ! $retry_all ) {
				// The skipped row only records its previous result for this run.
				$this->assertStringStartsWith( 'UPDATE %i SET run_result = %s WHERE', $saved[0][0] );
				$this->assertSame( 'not_found', $saved[0][1][1] );
			}
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
			foreach ( $patches as $patch ) {
				\Patchwork\restore( $patch );
			}
		}
	}

	/**
	 * Scheduled or automatic runs, and a user rebuild.
	 *
	 * @return array
	 */
	public function backoff_runs() {
		return [
			'automatic run' => [ false ],
			'user rebuild'  => [ true ],
		];
	}

	/**
	 * A long interval resumes at the mobile variant even when the desktop file was absent.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_worker_resumes_the_mobile_variant_after_yielding() {
		$url      = 'https://example.test/product/';
		$settings = [
			'cache_mobile'               => true,
			'cache_mobile_separate_file' => true,
			'preload_speed'              => 'gentle',
		];
		$clock    = 1800000000.0;
		$requests = [];
		\WP_Mock::userFunction( 'PoweredCache\Async\microtime', [ 'return' => static function () use ( &$clock ) {
			return $clock;
		} ] );
		\WP_Mock::userFunction( 'absint', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'is_wp_error', [ 'return' => false ] );
		\WP_Mock::userFunction( 'wp_remote_retrieve_response_code', [ 'return' => 200 ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\is_url_cached', [ 'return' => false ] );
		// A filtered 20-second interval is longer than the worker waits inline.
		\WP_Mock::onFilter( 'powered_cache_preload_request_interval' )->with( 2000000 )->reply( 20000000 );
		$patches = [
			\Patchwork\redefine( Preloader::class . '::mobile_user_agent', static function () {
				return 'Mobile';
			} ),
			\Patchwork\redefine( Preloader::class . '::preload_request', function ( $request_url, $args ) use ( $url, &$requests ) {
				$this->assertSame( $url, $request_url );
				$requests[] = $args;
				return [];
			} ),
		];

		try {
			$worker        = \Mockery::mock( CachePreloader::class )->makePartial();
			$next_request  = 0.0;
			$budget        = 4;
			$variant_state = 0;
			$this->assertNull( $worker->process_queue_url( $url, $settings, $clock + 10, $next_request, $budget, $variant_state, false ) );
			$this->assertNotSame( 0, $variant_state );
			$this->assertSame( [ [] ], $requests );

			$clock  = $next_request;
			$budget = 4;
			$this->assertSame( [ 'result' => 'not_cacheable' ], $worker->process_queue_url( $url, $settings, $clock + 10, $next_request, $budget, $variant_state, false ) );
			$this->assertSame( [ [], [ 'user-agent' => 'Mobile' ] ], $requests );
			$this->assertConditionsMet();
		} finally {
			foreach ( $patches as $patch ) {
				\Patchwork\restore( $patch );
			}
		}
	}

	/**
	 * A failed table installation returns the URLs to the caller.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_table_creation_failure_returns_the_urls() {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
		\WP_Mock::userFunction( 'get_site_option', [ 'return' => false ] );
		\WP_Mock::userFunction( 'dbDelta', [ 'times' => 1 ] );
		\WP_Mock::userFunction( 'update_site_option', [ 'times' => 0 ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\log', [ 'times' => 1 ] );
		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->shouldReceive( 'get_charset_collate' )->once()->andReturn( 'DEFAULT CHARACTER SET utf8mb4' );
		$wpdb->shouldReceive( 'prepare' )->once()->with( 'SHOW COLUMNS FROM %i LIKE %s', 'wp_powered_cache_preload_queue', 'variant_state' )->andReturn( 'show columns' );
		$wpdb->shouldReceive( 'get_var' )->once()->with( 'show columns' )->andReturn( null );
		$wpdb->shouldReceive( 'query' )->never();

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$urls = [ 'https://example.test/product/' ];
			$this->assertSame( $urls, IncrementalPreloadQueue::enqueue( $urls ) );
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * A missed scheduler wake-up is restored from the pending URL table.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_recovery_schedules_a_missing_worker() {
		$due = time() + 10;
		\WP_Mock::userFunction( 'get_site_option', [ 'return' => '5' ] );
		\WP_Mock::userFunction( 'get_current_network_id', [ 'return' => 2 ] );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 3 ] );
		\WP_Mock::userFunction( 'wp_next_scheduled', [ 'return' => false ] );
		\WP_Mock::userFunction( 'wp_schedule_single_event', [ 'times' => 1 ] );
		\WP_Mock::userFunction( 'as_has_scheduled_action', [ 'return' => false ] );
		\WP_Mock::onFilter( 'powered_cache_preload_action_priority' )->with( 20 )->reply( 20 );
		\WP_Mock::userFunction(
			'as_schedule_single_action',
			[
				'times'  => 1,
				'args'   => [ $due, IncrementalPreloadQueue::ACTION_HOOK, [], 'powered-cache', true, 20 ],
				'return' => 1,
			]
		);
		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->once()->andReturn( 'next due' );
		$wpdb->shouldReceive( 'get_var' )->once()->with( 'next due' )->andReturn( (string) $due );

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			IncrementalPreloadQueue::recover();
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * An outdated schema is installed with dbDelta before URLs are stored.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_schema_is_installed_before_the_first_write() {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
		\WP_Mock::userFunction( 'get_site_option', [ 'return' => false ] );
		\WP_Mock::userFunction(
			'update_site_option',
			[
				'args'   => [ 'powered_cache_preload_queue_version', 1 ],
				'times'  => 1,
				'return' => true,
			]
		);
		\WP_Mock::userFunction(
			'dbDelta',
			[
				'times'  => 1,
				'return' => function ( $sql ) {
					$this->assertStringContainsString( 'CREATE TABLE wp_powered_cache_preload_queue (', $sql );
					$this->assertStringContainsString( 'variant_state tinyint(3) unsigned NOT NULL DEFAULT 0', $sql );
					return [];
				},
			]
		);
		\WP_Mock::userFunction( 'get_current_network_id', [ 'return' => 2 ] );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 3 ] );
		\WP_Mock::userFunction( 'wp_next_scheduled', [ 'return' => true ] );
		\WP_Mock::userFunction( 'wp_generate_uuid4', [ 'return' => 'new-token' ] );
		\WP_Mock::userFunction( 'as_has_scheduled_action', [ 'return' => true ] );

		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->shouldReceive( 'get_charset_collate' )->once()->andReturn( 'DEFAULT CHARACTER SET utf8mb4' );
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				return [ $sql, $args ];
			}
		);
		$wpdb->shouldReceive( 'get_var' )->once()->with( [ 'SHOW COLUMNS FROM %i LIKE %s', [ 'wp_powered_cache_preload_queue', 'variant_state' ] ] )->andReturn( 'variant_state' );
		$wpdb->shouldReceive( 'query' )->once()->andReturnUsing(
			function ( $query ) {
				$this->assertStringContainsString( 'INSERT INTO', $query[0] );
				return 1;
			}
		);

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$this->assertSame( [], IncrementalPreloadQueue::enqueue( [ 'https://example.test/product/' ] ) );
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * Statistics are scoped to the current site and expired completed rows are removable.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_stats_and_cleanup_scope_history_to_the_current_site() {
		\WP_Mock::userFunction( 'get_site_option', [ 'return' => '5' ] );
		\WP_Mock::userFunction( 'get_current_network_id', [ 'return' => 2 ] );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 3 ] );
		\WP_Mock::userFunction( 'wp_next_scheduled', [ 'return' => false ] );
		\WP_Mock::userFunction(
			'wp_schedule_single_event',
			[
				'times' => 1,
				'args' => [ \Mockery::type( 'int' ), 'powered_cache_clean_incremental_preload_history' ],
			]
		);
		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				return [ $sql, $args ];
			}
		);
		$wpdb->shouldReceive( 'get_row' )->once()->andReturnUsing(
			function ( $query, $format ) {
				$this->assertSame( ARRAY_A, $format );
				$this->assertStringContainsString( 'WHERE network_id = %d AND site_id = %d AND (due > 0 OR last_checked_at >= %d)', $query[0] );
				$this->assertSame( [ 'wp_powered_cache_preload_queue', 2, 3 ], array_slice( $query[1], 0, 3 ) );
				return [
					'pending' => '4',
					'warmed' => '3',
					'cached' => '2',
					'unconfirmed' => '1',
					'skipped' => '0',
					'last_warmed_at' => '1800000000',
				];
			}
		);
		$wpdb->shouldReceive( 'query' )->once()->andReturnUsing(
			function ( $query ) {
				$this->assertStringContainsString( 'AND due = 0 AND last_checked_at < %d', $query[0] );
				$this->assertSame( [ 'wp_powered_cache_preload_queue', 2, 3 ], array_slice( $query[1], 0, 3 ) );
				$this->assertSame( $query[1][3], $query[1][4] );
				$this->assertSame( 500, $query[1][5] );
				return 500;
			}
		);
		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$stats = IncrementalPreloadQueue::get_stats();
			$this->assertSame( 4, $stats['pending'] );
			$this->assertSame( 1800000000, $stats['last_warmed_at'] );
			$this->assertSame( 30, $stats['history_days'] );
			IncrementalPreloadQueue::cleanup();
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * Problem examples are the newest recent URLs for each result that did not warm the cache.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_problem_urls_list_recent_examples_by_result() {
		\WP_Mock::userFunction( 'get_site_option', [ 'return' => '1' ] );
		\WP_Mock::userFunction( 'get_current_network_id', [ 'return' => 2 ] );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 3 ] );
		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				return [ $sql, $args ];
			}
		);
		$queried = [];
		$wpdb->shouldReceive( 'get_col' )->times( 4 )->andReturnUsing(
			function ( $query ) use ( &$queried ) {
				$this->assertStringContainsString( 'due = 0 AND last_checked_at >= %d AND last_result = %s ORDER BY last_checked_at DESC LIMIT %d', $query[0] );
				$this->assertSame( [ 'wp_powered_cache_preload_queue', 2, 3 ], array_slice( $query[1], 0, 3 ) );
				$this->assertGreaterThanOrEqual( time() - 30 * DAY_IN_SECONDS - 1, $query[1][3] );
				$this->assertSame( 5, $query[1][5] );
				$queried[] = $query[1][4];
				return 'not_found' === $query[1][4] ? [ 'https://example.test/old/' ] : [];
			}
		);
		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$this->assertSame( [ 'not_found' => [ 'https://example.test/old/' ] ], IncrementalPreloadQueue::get_problem_urls() );
			$this->assertSame( [ 'failed', 'not_found', 'redirect', 'not_cacheable' ], $queried );
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}
}
