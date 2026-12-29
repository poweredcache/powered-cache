<?php
/**
 * Install and upgrade tests.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound

if ( ! defined( __NAMESPACE__ . '\POWERED_CACHE_DB_VERSION' ) ) {
	define( __NAMESPACE__ . '\POWERED_CACHE_DB_VERSION', '4.1' );
}

/**
 * Install test case.
 */
class Install_Tests extends TestCase {

	/**
	 * Test files loaded before each test.
	 *
	 * @var array
	 */
	protected $testFiles = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
		'constants.php',
		'classes/Install.php',
		'classes/Async/IncrementalPreloadQueue.php',
	);

	/**
	 * It runs the 4.0 settings migration during upgrades without dropping legacy keys.
	 */
	public function test_upgrade_40_persists_compatible_settings_shape() {
		\WP_Mock::userFunction(
			'get_option',
			array(
				'times'  => 2,
				'return' => function ( $option, $default = false ) {
					if ( \PoweredCache\Constants\DB_VERSION_OPTION_NAME === $option ) {
						return '3.7.3';
					}

					$this->assertSame( \PoweredCache\Constants\SETTING_OPTION, $option );
					$this->assertSame( array(), $default );

					return array(
						'accepted_query_strings' => 'utm_source',
						'js_execution_method'    => 'delayed',
						'combine_js'             => true,
					);
				},
			)
		);

		\WP_Mock::userFunction(
			'PoweredCache\Utils\log',
			array(
				'times' => 1,
				'args'  => array( 'Upgraded to version 4.0' ),
			)
		);

		$install = new Testable_Install();
		$install->upgrade_40();

		$this->assertSame( 1, $install->legacy_async_cleanup_count );
		$this->assertCount( 1, $install->saved_settings );
		$this->assertFalse( $install->saved_settings[0]['network_wide'] );
		$this->assertSame( 'utm_source', $install->saved_settings[0]['settings']['accepted_query_strings'] );
		$this->assertSame( 'utm_source', $install->saved_settings[0]['settings']['ignored_query_strings'] );
		$this->assertSame( 'delayed', $install->saved_settings[0]['settings']['js_execution_method'] );
		$this->assertTrue( $install->saved_settings[0]['settings']['js_delay'] );
		$this->assertFalse( $install->saved_settings[0]['settings']['combine_js'] );
	}

	/**
	 * It skips 4.0 settings migration when the stored version is already current.
	 */
	public function test_upgrade_40_skips_current_install() {
		\WP_Mock::userFunction(
			'get_option',
			array(
				'times'  => 1,
				'args'   => array( \PoweredCache\Constants\DB_VERSION_OPTION_NAME ),
				'return' => '4.0',
			)
		);

		$install = new Testable_Install();
		$install->upgrade_40();

		$this->assertSame( 0, $install->legacy_async_cleanup_count );
		$this->assertSame( array(), $install->saved_settings );
	}

	/**
	 * It passes the network storage flag through 4.0 migrations.
	 */
	public function test_upgrade_40_supports_network_storage() {
		\WP_Mock::userFunction(
			'get_site_option',
			array(
				'times'  => 2,
				'return' => function ( $option, $default = false ) {
					if ( \PoweredCache\Constants\DB_VERSION_OPTION_NAME === $option ) {
						return '3.7.3';
					}

					$this->assertSame( \PoweredCache\Constants\SETTING_OPTION, $option );
					$this->assertSame( array(), $default );

					return array(
						'accepted_query_strings' => 'utm_campaign',
					);
				},
			)
		);

		\WP_Mock::userFunction(
			'PoweredCache\Utils\log',
			array(
				'times' => 1,
				'args'  => array( 'Upgraded to version 4.0' ),
			)
		);

		$install = new Testable_Install();
		$install->upgrade_40( true );

		$this->assertSame( 1, $install->legacy_async_cleanup_count );
		$this->assertCount( 1, $install->saved_settings );
		$this->assertTrue( $install->saved_settings[0]['network_wide'] );
		$this->assertSame( 'utm_campaign', $install->saved_settings[0]['settings']['ignored_query_strings'] );
	}

	/**
	 * It runs 4.0 migration from the normal single-site upgrade entrypoint.
	 */
	public function test_maybe_upgrade_runs_40_migration_and_updates_db_version() {
		\WP_Mock::userFunction(
			'get_site_option',
			[
				'args'   => [ 'powered_cache_preload_queue_version' ],
				'return' => 5,
			]
		);
		\WP_Mock::userFunction(
			'get_option',
			array(
				'times'  => 3,
				'return' => function ( $option, $default = false ) {
					if ( \PoweredCache\Constants\DB_VERSION_OPTION_NAME === $option ) {
						return '3.7.3';
					}

					$this->assertSame( \PoweredCache\Constants\SETTING_OPTION, $option );
					$this->assertSame( array(), $default );

					return array(
						'accepted_query_strings' => 'utm_source',
					);
				},
			)
		);

		\WP_Mock::userFunction(
			'PoweredCache\Utils\log',
			array(
				'times' => 2,
			)
		);

		\WP_Mock::userFunction(
			'update_option',
			array(
				'times'  => 1,
				'return' => function ( $option, $value ) {
					$this->assertSame( \PoweredCache\Constants\DB_VERSION_OPTION_NAME, $option );
					$this->assertSame( POWERED_CACHE_DB_VERSION, $value );

					return true;
				},
			)
		);

		\WP_Mock::userFunction( 'as_unschedule_all_actions' );
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => [] ] );
		$install = new Testable_Install();
		$install->maybe_upgrade();

		$this->assertCount( 1, $install->saved_settings );
		$this->assertSame( 'utm_source', $install->saved_settings[0]['settings']['ignored_query_strings'] );
		$this->assertSame( [ [ '3.7.3', false ] ], $install->upgrade_411_calls );
	}

	/**
	 * Private responses cached by older versions are removed on update.
	 *
	 * @dataProvider purge_upgrade_versions
	 * @param string|false $current_version Stored database version.
	 * @param bool         $network_wide Whether the plugin is network activated.
	 * @param int          $site_purges Expected purges of the site cache.
	 * @param int          $network_purges Expected purges of the whole page cache.
	 */
	public function test_upgrade_411_purges_the_page_cache( $current_version, $network_wide, $site_purges, $network_purges ) {
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );
		\WP_Mock::userFunction( 'PoweredCache\Utils\clean_site_cache_dir', [ 'times' => $site_purges ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\clean_page_cache_dir', [ 'times' => $network_purges ] );

		$upgrade = new \ReflectionMethod( Install::class, 'upgrade_411' );
		if ( PHP_VERSION_ID < 80100 ) {
			$upgrade->setAccessible( true );
		}
		$upgrade->invoke( new Install(), $current_version, $network_wide );

		$this->assertConditionsMet();
	}

	/**
	 * Versions that can hold private responses in the cache.
	 *
	 * @return array
	 */
	public function purge_upgrade_versions() {
		return [
			'fresh installation' => [ false, false, 0, 0 ],
			'from 4.1'           => [ '4.1', false, 1, 0 ],
			'network from 4.1'   => [ '4.1', true, 0, 1 ],
			'already on 4.1.1'   => [ '4.1.1', false, 0, 0 ],
		];
	}

	/**
	 * Create the queue on a fresh install and repair a 4.1 site missing the schema.
	 *
	 * @dataProvider queue_install_versions
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @param string|false $db_version Version stored before the request.
	 */
	public function test_installs_preload_schema_without_existing_queue_work( $db_version ) {
		\WP_Mock::userFunction(
			'get_option',
			[
				'args'   => [ Constants\DB_VERSION_OPTION_NAME ],
				'return' => $db_version,
			]
		);
		\WP_Mock::userFunction(
			'get_option',
			[
				'args'   => [ Constants\SETTING_OPTION, [] ],
				'return' => [],
			]
		);
		\WP_Mock::userFunction(
			'get_site_option',
			[
				'args'   => [ 'powered_cache_preload_queue_version' ],
				'return' => false,
			]
		);
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );
		\WP_Mock::userFunction( 'is_admin', [ 'return' => true ] );
		\WP_Mock::userFunction( 'as_unschedule_all_actions', [ 'times' => 0 ] );

		$schema_installed = false;
		\WP_Mock::userFunction(
			'update_site_option',
			[
				'args'   => [ 'powered_cache_preload_queue_version', 1 ],
				'times'  => 1,
				'return' => static function () use ( &$schema_installed ) {
					$schema_installed = true;
					return true;
				},
			]
		);
		\WP_Mock::userFunction(
			'update_option',
			[
				'args'   => [ Constants\DB_VERSION_OPTION_NAME, '4.1' ],
				'times'  => $db_version ? 0 : 1,
				'return' => function () use ( &$schema_installed ) {
					$this->assertTrue( $schema_installed );
					return true;
				},
			]
		);

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}
		\WP_Mock::userFunction(
			'dbDelta',
			[
				'times'  => 1,
				'return' => function ( $sql ) {
					$this->assertStringContainsString( 'CREATE TABLE wp_powered_cache_preload_queue (', $sql );
					$this->assertStringContainsString( 'PRIMARY KEY  (network_id,site_id,url_hash)', $sql );
					$this->assertStringContainsString( 'KEY full_run (network_id,site_id,run_id,run_result,url_hash)', $sql );
					return [];
				},
			]
		);
		$wpdb = \Mockery::mock();
		$wpdb->base_prefix = 'wp_';
		$wpdb->shouldReceive( 'get_charset_collate' )->once()->andReturn( 'DEFAULT CHARACTER SET utf8mb4' );
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) {
				return [ $sql, $args ];
			}
		);
		$wpdb->shouldReceive( 'get_var' )->once()->with( [ 'SHOW COLUMNS FROM %i LIKE %s', [ 'wp_powered_cache_preload_queue', 'variant_state' ] ] )->andReturn( 'variant_state' );

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$install = new Testable_Install();
			if ( $db_version ) {
				$install->check_version();
			} else {
				$install->maybe_upgrade();
			}
			$this->assertTrue( $schema_installed );
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * Stored versions that can require a new queue table.
	 *
	 * @return array
	 */
	public function queue_install_versions() {
		return [
			'fresh installation' => [ false ],
			'already on 4.1'      => [ '4.1' ],
		];
	}

	/**
	 * Verify hook-scoped cleanup and automatic restart before committing the upgrade version.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider preload_upgrade_modes
	 * @param array $settings Preload settings for the upgraded site.
	 * @param bool  $automatic Whether to start a full run.
	 * @param bool  $started Whether the new run could be queued.
	 */
	public function test_upgrade_41_replaces_the_legacy_preload_queue( $settings, $automatic, $started ) {
		\WP_Mock::userFunction(
			'get_site_option',
			[
				'args'   => [ 'powered_cache_preload_queue_version' ],
				'return' => 5,
			]
		);
		$expected_hooks = [
			'powered_cache_preload',
			'powered_cache_preload_complete',
			'powered_cache_sitemap_preload',
			'powered_cache_sitemap_preload_complete',
			'powered_cache_sitemap_preload_pages',
			'powered_cache_sitemap_preload_pages_complete',
		];
		$cancelled = [];
		\WP_Mock::userFunction(
			'get_option',
			[
				'args'   => [ Constants\DB_VERSION_OPTION_NAME ],
				'return' => '4.0',
			]
		);
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => $settings ] );
		\WP_Mock::userFunction(
			'as_unschedule_all_actions',
			[
				'times'  => count( $expected_hooks ),
				'return' => static function ( $hook ) use ( &$cancelled ) {
					$cancelled[] = $hook;
				},
			]
		);
		\WP_Mock::userFunction(
			'update_option',
			[
				'times' => ! $automatic || $started ? 1 : 0,
				'args'  => [ Constants\DB_VERSION_OPTION_NAME, '4.1' ],
			]
		);
		$start_calls = 0;
		$start = \Patchwork\redefine(
			Async\FullPreload::class . '::start',
			function ( $language, $automatic ) use ( &$start_calls, &$cancelled, $expected_hooks, $started ) {
				++$start_calls;
				$this->assertSame( $expected_hooks, $cancelled );
				$this->assertSame( '', $language );
				$this->assertTrue( $automatic );
				return $started;
			}
		);

		try {
			( new Testable_Install() )->maybe_upgrade();
			$this->assertSame( $expected_hooks, $cancelled );
			$this->assertSame( (int) $automatic, $start_calls );
			$this->assertConditionsMet();
		} finally {
			\Patchwork\restore( $start );
		}
	}

	/**
	 * Without the URL table, pending 4.0 preload jobs stay and the upgrade is retried later.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_upgrade_41_keeps_legacy_jobs_when_the_url_table_is_unavailable() {
		\WP_Mock::userFunction(
			'get_option',
			[
				'args'   => [ Constants\DB_VERSION_OPTION_NAME ],
				'return' => '4.0',
			]
		);
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );
		\WP_Mock::userFunction( 'as_unschedule_all_actions', [ 'times' => 0 ] );
		\WP_Mock::userFunction( 'update_option', [ 'times' => 0 ] );
		$install = \Patchwork\redefine(
			Async\IncrementalPreloadQueue::class . '::maybe_install_schema',
			static function () {
				return false;
			}
		);
		$start = \Patchwork\redefine(
			Async\FullPreload::class . '::start',
			function () {
				$this->fail( 'A full run must not start without the URL table.' );
			}
		);

		try {
			( new Testable_Install() )->maybe_upgrade();
			$this->assertConditionsMet();
		} finally {
			\Patchwork\restore( $install );
			\Patchwork\restore( $start );
		}
	}

	/**
	 * Preload configurations a site can have during the migration.
	 *
	 * @return array
	 */
	public function preload_upgrade_modes() {
		$enabled = [
			'enable_page_cache'    => true,
			'enable_cache_preload' => true,
		];
		return [
			'legacy automatic' => [ $enabled, true, true ],
			'enqueue failure'  => [ $enabled, true, false ],
			'manual only'      => [ $enabled + [ 'preload_full_mode' => 'manual' ], false, false ],
			'daily schedule'   => [ $enabled + [ 'preload_full_mode' => 'scheduled' ], false, false ],
			'preload off'      => [ [ 'enable_page_cache' => true ], false, false ],
			'page cache off'   => [ [ 'enable_cache_preload' => true ], false, false ],
		];
	}

	/**
	 * The network upgrade clears each site's queue before saving the shared DB version.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_network_upgrade_cleans_site_queues_before_saving_the_db_version() {
		\WP_Mock::userFunction(
			'get_site_option',
			[
				'args'   => [ 'powered_cache_preload_queue_version' ],
				'return' => 5,
			]
		);
		$version = '4.0';
		$site = 8;
		$cancelled = [];
		\WP_Mock::userFunction(
			'get_site_option',
			[
				'args'   => [ Constants\DB_VERSION_OPTION_NAME ],
				'return' => static function () use ( &$version ) {
					return $version;
				},
			]
		);
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );
		\WP_Mock::userFunction( 'get_current_network_id', [ 'return' => 2 ] );
		\WP_Mock::userFunction(
			'get_sites',
			[
				'times'  => 1,
				'args'   => [ [ 'network_id' => 2, 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC', 'number' => 100, 'offset' => 0 ] ],
				'return' => [ 4, 8 ],
			]
		);
		\WP_Mock::userFunction(
			'switch_to_blog',
			[
				'return' => static function ( $site_id ) use ( &$site ) {
					$site = $site_id;
				},
			]
		);
		\WP_Mock::userFunction(
			'restore_current_blog',
			[
				'times'  => 2,
				'return' => static function () use ( &$site ) {
					$site = 8;
				},
			]
		);
		\WP_Mock::userFunction(
			'as_unschedule_all_actions',
			[
				'times'  => 12,
				'return' => static function ( $hook ) use ( &$site, &$cancelled ) {
					$cancelled[ $site ][] = $hook;
				},
			]
		);
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => [] ] );
		\WP_Mock::userFunction(
			'update_site_option',
			[
				'times'  => 1,
				'args'   => [ Constants\DB_VERSION_OPTION_NAME, '4.1' ],
				'return' => function ( $option, $new_version ) use ( &$version, &$cancelled, &$site ) {
					$this->assertCount( 6, $cancelled[4] );
					$this->assertSame( $cancelled[4], $cancelled[8] );
					$this->assertSame( 8, $site );
					$version = $new_version;
				},
			]
		);

		$install = new Testable_Install();
		$install->maybe_upgrade_network_wide();
		$install->maybe_upgrade_network_wide();
		$this->assertSame( [ [ '4.0', true ] ], $install->upgrade_411_calls );
		$this->assertConditionsMet();
	}
}

/**
 * Test double for install routines.
 */
class Testable_Install extends Install {

	/**
	 * Captured settings saves.
	 *
	 * @var array
	 */
	public $saved_settings = array();

	/**
	 * Number of legacy async cleanup calls.
	 *
	 * @var int
	 */
	public $legacy_async_cleanup_count = 0;

	/**
	 * Captured 4.1.1 upgrade calls.
	 *
	 * @var array
	 */
	public $upgrade_411_calls = array();

	// Skip earlier migration routines so entrypoint coverage can isolate 4.0 behavior.
	public function maybe_migrate_from_1x() {
	}

	public function upgrade_30( $network_wide = false ) {
	}

	public function upgrade_32( $network_wide = false ) {
	}

	public function upgrade_33( $network_wide = false ) {
	}

	public function upgrade_34( $network_wide = false ) {
	}

	/**
	 * Capture the cache purge without touching the filesystem.
	 *
	 * @param string|false $current_version Stored database version.
	 * @param bool         $network_wide Whether the plugin is network activated.
	 * @return void
	 */
	protected function upgrade_411( $current_version, $network_wide = false ) {
		$this->upgrade_411_calls[] = [ $current_version, $network_wide ];
	}

	/**
	 * Capture legacy async cleanup without touching WordPress storage.
	 *
	 * @return void
	 */
	protected function cleanup_legacy_async_jobs() {
		++$this->legacy_async_cleanup_count;
	}

	/**
	 * Capture settings saves without touching filesystem-backed configuration.
	 *
	 * @param array $settings Settings payload.
	 * @param bool  $network_wide Whether settings should use network storage.
	 *
	 * @return array Saved settings.
	 */
	protected function save_settings( array $settings, $network_wide = false ) {
		$this->saved_settings[] = array(
			'settings'     => $settings,
			'network_wide' => $network_wide,
		);

		return $settings;
	}
}
