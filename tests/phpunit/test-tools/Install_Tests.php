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
