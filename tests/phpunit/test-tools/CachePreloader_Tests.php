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
}
