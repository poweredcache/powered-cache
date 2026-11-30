<?php
/**
 * Cache preloader tests.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

use PoweredCache\Async\CachePreloader;
use PoweredCache\Async\IncrementalPreloadQueue;

/**
 * Cache preloader test case.
 */
class CachePreloader_Tests extends TestCase {

	/**
	 * Test files loaded before each test.
	 *
	 * @var array
	 */
	protected $testFiles = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
		'utils.php',
		'classes/Async/ActionSchedulerProcess.php',
		'classes/Async/CachePreloader.php',
		'classes/Async/IncrementalPreloadQueue.php',
		'classes/Preloader.php',
	);

	/**
	 * Actions scheduled by version 4.0 move their eligible URLs into the URL table.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_actions_from_before_update_move_into_the_url_table() {
		$stored = [];
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'should_preload_url' )->andReturnUsing(
			static function ( $url ) {
				return false === strpos( $url, '/cart/' );
			}
		);
		\Patchwork\redefine(
			Preloader::class . '::factory',
			static function () use ( $preloader ) {
				return $preloader;
			}
		);
		\Patchwork\redefine(
			IncrementalPreloadQueue::class . '::enqueue',
			static function ( array $urls ) use ( &$stored ) {
				$stored[] = $urls;
				return [];
			}
		);
		\WP_Mock::userFunction( 'as_schedule_single_action', [ 'times' => 0 ] );

		$worker = new CachePreloader();
		$this->assertFalse( $worker->process_scheduled_item( ...json_decode( '["https://example.test/legacy/",3]', true ) ) );
		$this->assertFalse( $worker->process_scheduled_item( ...json_decode( '[["https://example.test/new/","https://example.test/cart/"]]', true ) ) );
		$this->assertSame(
			[
				[ 'https://example.test/legacy/' ],
				[ 'https://example.test/new/' ],
			],
			$stored
		);
		$this->assertConditionsMet();
	}

	/**
	 * A legacy action is retried with the URLs the table could not store.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_legacy_action_retries_unsaved_urls_at_preload_priority() {
		$urls = [ 'https://example.test/first/', 'https://example.test/second/' ];
		$preloader = \Mockery::mock( Preloader::class );
		$preloader->shouldReceive( 'should_preload_url' )->andReturn( true );
		\Patchwork\redefine(
			Preloader::class . '::factory',
			static function () use ( $preloader ) {
				return $preloader;
			}
		);
		\Patchwork\redefine(
			IncrementalPreloadQueue::class . '::enqueue',
			static function ( array $pending ) {
				return $pending;
			}
		);
		\WP_Mock::userFunction(
			'as_schedule_single_action',
			[
				'times'  => 1,
				'args'   => [ \Mockery::type( 'int' ), 'powered_cache_preload', [ $urls, 1 ], 'powered-cache', false, 20 ],
				'return' => 1,
			]
		);

		$worker = new CachePreloader();
		$this->assertSame( $urls, $worker->process_scheduled_item( $urls ) );
		$this->assertConditionsMet();
	}

	/**
	 * URLs the table could not store stay in the request queue for the caller to report.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_dispatch_incremental_keeps_unsaved_urls() {
		$calls = [];
		\Patchwork\redefine(
			IncrementalPreloadQueue::class . '::enqueue',
			static function ( array $urls ) use ( &$calls ) {
				$calls[] = $urls;
				return array_slice( $urls, 1 );
			}
		);

		$worker = new CachePreloader();
		$worker->push_to_queue( 'https://example.test/first/' );
		$worker->push_to_queue( 'https://example.test/second/' );
		$this->assertFalse( $worker->dispatch_incremental() );
		$this->assertTrue( $worker->dispatch_incremental() );
		$this->assertSame( [ 'https://example.test/second/' ], $calls[1] );
	}

	/**
	 * Each HTTP outcome is reported as its own result, including a failed mobile variant.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider http_outcomes
	 *
	 * @param int|string $desktop Desktop status, or "error".
	 * @param int        $mobile Mobile status.
	 * @param bool       $retried Whether the URL already had a transient failure.
	 * @param mixed      $expected Expected outcome, "retry", or null when the worker yields.
	 */
	public function test_results_follow_the_http_outcome( $desktop, $mobile, $retried, $expected ) {
		$url      = 'https://example.test/page/';
		$settings = [
			'cache_mobile'               => true,
			'cache_mobile_separate_file' => true,
			'preload_speed'              => 'fast',
		];
		$cached   = [];
		\WP_Mock::userFunction( 'absint', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );
		\WP_Mock::userFunction( 'wp_remote_retrieve_header', [ 'return' => '' ] );
		\WP_Mock::userFunction( 'is_wp_error', [ 'return' => static function ( $response ) {
			return is_object( $response );
		} ] );
		\WP_Mock::userFunction( 'wp_remote_retrieve_response_code', [ 'return' => static function ( $response ) {
			return is_array( $response ) ? $response['code'] : '';
		} ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\is_url_cached', [ 'return' => static function ( $target, $is_mobile ) use ( &$cached ) {
			return ! empty( $cached[ (int) $is_mobile ] );
		} ] );
		$patches = [
			\Patchwork\redefine( Preloader::class . '::mobile_user_agent', static function () {
				return 'Mobile';
			} ),
			\Patchwork\redefine( Preloader::class . '::get_request_interval', static function ( $delay ) {
				return $delay;
			} ),
			\Patchwork\redefine( Preloader::class . '::preload_request', static function ( $target, $args ) use ( $desktop, $mobile, &$cached ) {
				$is_mobile = ! empty( $args );
				$status    = $is_mobile ? $mobile : $desktop;
				if ( 'error' === $status ) {
					return new class() {
						/**
						 * Error code of a failed connection.
						 *
						 * @return string
						 */
						public function get_error_code() {
							return 'http_request_failed';
						}
					};
				}
				// A 200 with "cached" creates the file; a plain 200 is a page that cannot be cached.
				if ( 'cached' === $status ) {
					$cached[ (int) $is_mobile ] = true;
					$status = 200;
				}
				return [ 'code' => $status ];
			} ),
		];

		try {
			$worker        = new CachePreloader();
			$next_request  = 0.0;
			$budget        = 4;
			$variant_state = 0;
			$outcome = $worker->process_queue_url( $url, $settings, microtime( true ) + 10, $next_request, $budget, $variant_state, $retried );
			if ( null === $expected ) {
				// The desktop failure is kept while the worker waits before the mobile request.
				$this->assertNull( $outcome );
				$this->assertSame( 6, $variant_state );
			} elseif ( 'retry' === $expected ) {
				// Transient failures wait at least 15 seconds before the same URL is retried.
				$this->assertGreaterThanOrEqual( time() + 15, $outcome['retry'] );
			} else {
				$this->assertSame( $expected, $outcome );
			}
		} finally {
			foreach ( $patches as $patch ) {
				\Patchwork\restore( $patch );
			}
		}
	}

	/**
	 * HTTP outcomes for desktop and mobile requests.
	 *
	 * @return array
	 */
	public function http_outcomes() {
		return [
			'both variants warmed'          => [ 'cached', 'cached', false, [ 'result' => 'warmed' ] ],
			'page excluded from cache'      => [ 200, 200, false, [ 'result' => 'not_cacheable' ] ],
			'mobile variant not cacheable'  => [ 'cached', 200, false, [ 'result' => 'not_cacheable' ] ],
			'redirect'                      => [ 301, 301, false, [ 'result' => 'redirect' ] ],
			'removed page'                  => [ 410, 410, false, [ 'result' => 'not_found' ] ],
			'blocked by a firewall'         => [ 403, 403, false, [ 'result' => 'failed' ] ],
			'first server error is retried' => [ 503, 503, false, 'retry' ],
			'second server error fails'     => [ 'error', 'error', true, null ],
		];
	}
}
