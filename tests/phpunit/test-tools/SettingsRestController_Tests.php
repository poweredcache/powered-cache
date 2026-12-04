<?php
/**
 * Settings REST controller tests.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

/**
 * Settings REST controller test case.
 */
class SettingsRestController_Tests extends TestCase {

	/**
	 * Test files loaded before each test.
	 *
	 * @var array
	 */
	protected $testFiles = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
		'constants.php',
		'utils.php',
	);

	/**
	 * Stop preload ends a background run and a queued start, but leaves a WP-CLI run to its terminal.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_cancel_preload_stops_background_runs_only() {
		$cli       = true;
		$calls     = [];
		$patches   = [];
		$patches[] = \Patchwork\redefine(
			Async\FullPreload::class . '::is_cli_running',
			static function () use ( &$cli ) {
				return $cli;
			}
		);
		$patches[] = \Patchwork\redefine(
			Async\FullPreload::class . '::stop',
			static function () use ( &$calls ) {
				$calls[] = 'stop';
			}
		);
		$patches[] = \Patchwork\redefine(
			Preloader::class . '::cancel_manual_preload',
			static function () use ( &$calls ) {
				$calls[] = 'cancel_manual_preload';
			}
		);
		\WP_Mock::userFunction( '__', [ 'return_arg' => 0 ] );
		if ( ! class_exists( 'WP_Error' ) ) {
			$error = new class() {
				/**
				 * Error data.
				 *
				 * @var mixed
				 */
				public $data;

				/**
				 * Keep the error data.
				 *
				 * @param string $code Error code.
				 * @param string $message Error message.
				 * @param mixed  $data Error data.
				 */
				public function __construct( $code = '', $message = '', $data = null ) {
					$this->data = $data;
				}

				/**
				 * Return the error data.
				 *
				 * @return mixed
				 */
				public function get_error_data() {
					return $this->data;
				}
			};
			class_alias( get_class( $error ), 'WP_Error' );
		}
		$controller = new SettingsRestController();

		try {
			$refused = $controller->cancel_preload();
			$cli     = false;
			$stopped = $controller->cancel_preload();
		} finally {
			foreach ( $patches as $patch ) {
				\Patchwork\restore( $patch );
			}
		}

		$this->assertInstanceOf( \WP_Error::class, $refused );
		$this->assertSame( 409, $refused->get_error_data()['status'] );
		$this->assertSame( [ 'stopped' => true ], $stopped );
		$this->assertSame( [ 'cancel_manual_preload', 'stop' ], $calls );
	}

	/**
	 * Cases for the starting flag: [run active, admin-bar job queued, start event scheduled, expected].
	 *
	 * @return array
	 */
	public function preload_starting_cases() {
		return [
			'admin bar job queued'      => [ false, true, false, true ],
			'start event scheduled'     => [ false, false, true, true ],
			'nothing queued'            => [ false, false, false, false ],
			'run already in progress'   => [ true, true, true, false ],
		];
	}

	/**
	 * A full preload that is queued but not yet running is reported as starting, so the panel can say so and refresh.
	 *
	 * @dataProvider preload_starting_cases
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param bool $running Whether a run is active.
	 * @param bool $queued Whether an admin-bar job is queued.
	 * @param bool $scheduled Whether a start event is scheduled.
	 * @param bool $starting Expected starting flag.
	 */
	public function test_preload_stats_report_a_queued_full_preload_as_starting( $running, $queued, $scheduled, $starting ) {
		$patches   = [];
		$patches[] = \Patchwork\redefine(
			Async\FullPreload::class . '::get_status',
			static function () use ( $running ) {
				return [
					'running'     => $running,
					'current_run' => null,
					'last_run'    => [],
					'next_run'    => 0,
				];
			}
		);
		$patches[] = \Patchwork\redefine(
			Async\FullPreload::class . '::is_start_scheduled',
			static function () use ( $scheduled ) {
				return $scheduled;
			}
		);
		$patches[] = \Patchwork\redefine(
			Preloader::class . '::is_manual_preload_queued',
			static function () use ( $queued ) {
				return $queued;
			}
		);
		$patches[] = \Patchwork\redefine(
			Async\IncrementalPreloadQueue::class . '::get_activity',
			static function () {
				return [];
			}
		);
		\WP_Mock::userFunction( 'get_option', [ 'return' => '' ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => [ 'enable_page_cache' => true ] ] );
		$request = \Mockery::mock( 'WP_REST_Request' );
		$request->shouldReceive( 'get_param' )->with( 'details' )->andReturn( '0' );

		try {
			$stats = ( new SettingsRestController() )->get_preload_stats( $request );
		} finally {
			foreach ( $patches as $patch ) {
				\Patchwork\restore( $patch );
			}
		}

		$this->assertSame( $starting, $stats['full']['starting'] );
		$this->assertConditionsMet();
	}

	/**
	 * It registers the settings REST routes.
	 */
	public function test_register_routes_registers_settings_endpoints() {
		$controller = new SettingsRestController();
		$routes     = array();

		\WP_Mock::userFunction(
			'register_rest_route',
			array(
				'times'  => 6,
				'return' => function ( $namespace, $route, $args ) use ( &$routes ) {
					$this->assertSame( SettingsRestController::REST_NAMESPACE, $namespace );

					$routes[ $route ] = $args;

					return true;
				},
			)
		);

		$controller->register_routes();

		$this->assertSame( 'GET', $routes['/settings'][0]['methods'] );
		$this->assertSame( 'POST', $routes['/settings'][1]['methods'] );
		$this->assertSame( array( $controller, 'get_settings' ), $routes['/settings'][0]['callback'] );
		$this->assertSame( array( $controller, 'update_settings' ), $routes['/settings'][1]['callback'] );
		$this->assertSame( array( $controller, 'get_manifest' ), $routes['/settings/manifest']['callback'] );
		$this->assertSame( 'GET', $routes['/settings/preload-stats']['methods'] );
		$this->assertSame( array( $controller, 'get_preload_stats' ), $routes['/settings/preload-stats']['callback'] );
		$this->assertSame( array( $controller, 'can_read_manifest' ), $routes['/settings/preload-stats']['permission_callback'] );
		$this->assertSame( 'POST', $routes['/settings/preload-rebuild']['methods'] );
		$this->assertSame( array( $controller, 'rebuild_preload_list' ), $routes['/settings/preload-rebuild']['callback'] );
		$this->assertSame( array( $controller, 'can_read_manifest' ), $routes['/settings/preload-rebuild']['permission_callback'] );
		$this->assertSame( 'POST', $routes['/settings/preload-cancel']['methods'] );
		$this->assertSame( array( $controller, 'cancel_preload' ), $routes['/settings/preload-cancel']['callback'] );
		$this->assertSame( array( $controller, 'can_read_manifest' ), $routes['/settings/preload-cancel']['permission_callback'] );
		$this->assertSame( 'POST', $routes['/settings/recommended']['methods'] );
		$this->assertSame( array( $controller, 'apply_recommended_settings' ), $routes['/settings/recommended']['callback'] );
		$this->assertSame( array( $controller, 'can_read_manifest' ), $routes['/settings'][0]['permission_callback'] );
		$this->assertSame( array( $controller, 'can_read_manifest' ), $routes['/settings'][1]['permission_callback'] );
		$this->assertSame( array( $controller, 'can_read_manifest' ), $routes['/settings/manifest']['permission_callback'] );
		$this->assertSame( array( $controller, 'can_read_manifest' ), $routes['/settings/recommended']['permission_callback'] );
	}

	/**
	 * It uses settings capability checks for manifest reads.
	 */
	public function test_can_read_manifest_uses_settings_capability_rules() {
		$controller = new SettingsRestController();

		\WP_Mock::userFunction(
			'current_user_can',
			array(
				'times'  => 1,
				'args'   => array( 'manage_options' ),
				'return' => true,
			)
		);

		$this->assertTrue( $controller->can_read_manifest() );
	}

	/**
	 * It returns the new UI manifest without deprecated fields.
	 */
	public function test_get_manifest_returns_current_schema_manifest() {
		global $is_apache;

		$is_apache = true;

		$controller = new SettingsRestController();
		$manifest   = $controller->get_manifest();

		$this->assertSame( SettingsManifest::FORMAT, $manifest['format'] );
		$this->assertTrue( $manifest['fields']['auto_configure_htaccess']['default'] );
		$this->assertArrayHasKey( 'critical_css', $manifest['fields'] );
		$this->assertTrue( $manifest['fields']['critical_css']['premium'] );
		$this->assertArrayNotHasKey( 'js_execution_method', $manifest['fields'] );

		unset( $GLOBALS['is_apache'] );
	}

	/**
	 * It returns current settings without exposing sensitive values.
	 */
	public function test_get_settings_returns_redacted_settings_state() {
		global $is_apache;

		$is_apache = false;

		$defaults = SettingsSchema::defaults( array( 'is_apache' => false ) );

		\WP_Mock::onFilter( 'powered_cache_default_settings' )->with( $defaults )->reply( $defaults );

		\WP_Mock::userFunction(
			'get_option',
			array(
				'times'  => 5,
				'return' => function ( $option, $default = false ) {
					if ( 'active_plugins' === $option ) {
						return array();
					}

					if ( \PoweredCache\Constants\SITE_DEFAULTS_APPLIED_OPTION === $option ) {
						$this->assertFalse( $default );
						return false;
					}

					$this->assertSame( \PoweredCache\Constants\SETTING_OPTION, $option );
					$this->assertSame( array(), $default );

					return array(
						'critical_css'              => true,
						'enable_image_optimization' => true,
						'cloudflare_email'          => 'admin@example.test',
						'cloudflare_api_key'        => 'secret-key',
						'cloudflare_api_token'      => 'secret-token',
						'sucuri_api_key'            => 'sucuri-key',
						'sucuri_api_secret'         => 'sucuri-secret',
					);
				},
			)
		);

		\WP_Mock::userFunction(
			'get_site_option',
			array(
				'times'  => 3,
				'args'   => array( 'active_sitewide_plugins', array() ),
				'return' => array(),
			)
		);

		$controller = new SettingsRestController();
		$response   = $controller->get_settings();

		$this->assertSame( SettingsRestController::STATE_FORMAT, $response['format'] );
		$this->assertSame( SettingsManifest::FORMAT_VERSION, $response['format_version'] );
		$this->assertArrayHasKey( 'validation', $response );
		$this->assertTrue( $response['validation']['valid'] );
		$this->assertTrue( $response['settings']['critical_css'] );
		$this->assertTrue( $response['settings']['enable_image_optimization'] );
		$this->assertSame( '', $response['settings']['cloudflare_email'] );
		$this->assertSame( '', $response['settings']['cloudflare_api_key'] );
		$this->assertSame( '', $response['settings']['cloudflare_api_token'] );
		$this->assertSame( '', $response['settings']['sucuri_api_key'] );
		$this->assertSame( '', $response['settings']['sucuri_api_secret'] );
		$this->assertTrue( $response['sensitive_settings']['cloudflare_email'] );
		$this->assertTrue( $response['sensitive_settings']['cloudflare_api_key'] );
		$this->assertTrue( $response['sensitive_settings']['cloudflare_api_token'] );
		$this->assertTrue( $response['sensitive_settings']['sucuri_api_key'] );
		$this->assertTrue( $response['sensitive_settings']['sucuri_api_secret'] );
		$this->assertArrayHasKey( 'setup_profile', $response );
		$this->assertSame( 0, $response['setup_profile']['plugin_count'] );
		$this->assertFalse( $response['setup_profile']['site_defaults_applied'] );

		unset( $GLOBALS['is_apache'] );
	}

	/**
	 * It returns guided setup recommendations from active plugins.
	 */
	public function test_get_settings_returns_setup_profile_from_active_plugins() {
		global $is_apache;

		$is_apache = false;

		$defaults = SettingsSchema::defaults( array( 'is_apache' => false ) );

		\WP_Mock::onFilter( 'powered_cache_default_settings' )->with( $defaults )->reply( $defaults );

		\WP_Mock::userFunction(
			'get_option',
			array(
				'times'  => 5,
				'return' => function ( $option, $default = false ) {
					if ( 'active_plugins' === $option ) {
						return array(
							'woocommerce/woocommerce.php',
							'sitepress-multilingual-cms/sitepress.php',
							'jetformbuilder/jet-form-builder.php',
						);
					}

					if ( \PoweredCache\Constants\SITE_DEFAULTS_APPLIED_OPTION === $option ) {
						$this->assertFalse( $default );
						return true;
					}

					$this->assertSame( \PoweredCache\Constants\SETTING_OPTION, $option );
					$this->assertSame( array(), $default );

					return array(
						'enable_page_cache' => false,
						'object_cache'       => 'off',
					);
				},
			)
		);

		\WP_Mock::userFunction(
			'get_site_option',
			array(
				'times'  => 3,
				'args'   => array( 'active_sitewide_plugins', array() ),
				'return' => array(),
			)
		);

		$controller = new SettingsRestController();
		$response   = $controller->get_settings();

		$detected_keys       = array_column( $response['setup_profile']['detected'], 'key' );
		$recommendation_keys = array_column( $response['setup_profile']['recommendations'], 'key' );

		$this->assertSame( 3, $response['setup_profile']['plugin_count'] );
		$this->assertTrue( $response['setup_profile']['site_defaults_applied'] );
		$this->assertContains( 'woocommerce', $detected_keys );
		$this->assertContains( 'multilingual', $detected_keys );
		$this->assertContains( 'forms', $detected_keys );
		$this->assertContains( 'page_cache', $recommendation_keys );
		$this->assertContains( 'woocommerce_safeguards', $recommendation_keys );
		$this->assertContains( 'multilingual_preload', $recommendation_keys );

		unset( $GLOBALS['is_apache'] );
	}

	/**
	 * It persists completion of the one-time site defaults action.
	 */
	public function test_marks_site_defaults_as_applied() {
		\WP_Mock::userFunction(
			'update_option',
			array(
				'times'  => 1,
				'args'   => array( \PoweredCache\Constants\SITE_DEFAULTS_APPLIED_OPTION, true, false ),
				'return' => true,
			)
		);

		$method = new \ReflectionMethod( SettingsRestController::class, 'mark_site_defaults_applied' );

		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$method->invoke( new SettingsRestController() );
		$this->assertConditionsMet();
	}

	/**
	 * It preserves redacted sensitive values in partial update payloads.
	 */
	public function test_prepare_update_settings_preserves_redacted_sensitive_values() {
		$controller = new SettingsRestController();
		$current    = array(
			'enable_page_cache'    => true,
			'cloudflare_email'     => 'admin@example.test',
			'cloudflare_api_key'   => 'encrypted-key',
			'cloudflare_api_token' => 'encrypted-token',
		);

		$settings = $controller->prepare_update_settings(
			array(
				'enable_page_cache'    => false,
				'cloudflare_email'     => '',
				'cloudflare_api_key'   => '',
				'cloudflare_api_token' => '',
			),
			$current
		);

		$this->assertFalse( $settings['enable_page_cache'] );
		$this->assertSame( 'admin@example.test', $settings['cloudflare_email'] );
		$this->assertSame( 'encrypted-key', $settings['cloudflare_api_key'] );
		$this->assertSame( 'encrypted-token', $settings['cloudflare_api_token'] );
	}

	/**
	 * It preserves locked Premium values in Free partial update payloads.
	 */
	public function test_prepare_update_settings_preserves_locked_premium_values() {
		$controller = new SettingsRestController();
		$current    = array(
			'enable_page_cache'         => true,
			'enable_image_optimization' => false,
			'critical_css'              => true,
		);

		$settings = $controller->prepare_update_settings(
			array(
				'enable_page_cache'         => false,
				'enable_image_optimization' => true,
				'critical_css'              => false,
			),
			$current
		);

		$this->assertFalse( $settings['enable_page_cache'] );
		$this->assertFalse( $settings['enable_image_optimization'] );
		$this->assertTrue( $settings['critical_css'] );
	}

	/**
	 * It preserves the public sanitized options filter in REST saves.
	 */
	public function test_prepare_update_settings_applies_sanitized_options_filter() {
		$controller = new SettingsRestController();
		$changes    = array( 'enable_page_cache' => false );

		\WP_Mock::onFilter( 'powered_cache_sanitized_options' )
			->with( array( 'enable_page_cache' => false ), $changes )
			->reply( array( 'enable_page_cache' => true ) );

		$settings = $controller->prepare_update_settings(
			$changes,
			array( 'enable_page_cache' => true )
		);

		$this->assertTrue( $settings['enable_page_cache'] );
	}

	/**
	 * It allows callers to explicitly clear sensitive values with null.
	 */
	public function test_prepare_update_settings_clears_sensitive_values_with_null() {
		$controller = new SettingsRestController();
		$current    = array(
			'cloudflare_email'     => 'admin@example.test',
			'cloudflare_api_key'   => 'encrypted-key',
			'cloudflare_api_token' => 'encrypted-token',
		);

		$settings = $controller->prepare_update_settings(
			array(
				'cloudflare_email'     => null,
				'cloudflare_api_key'   => null,
				'cloudflare_api_token' => null,
			),
			$current
		);

		$this->assertSame( '', $settings['cloudflare_email'] );
		$this->assertSame( '', $settings['cloudflare_api_key'] );
		$this->assertSame( '', $settings['cloudflare_api_token'] );
	}

	/**
	 * It encrypts new Cloudflare secret values before storage.
	 */
	public function test_prepare_update_settings_encrypts_new_cloudflare_secrets() {
		$controller = new SettingsRestController();

		$settings = $controller->prepare_update_settings(
			array(
				'cloudflare_api_key'   => 'new-key',
				'cloudflare_api_token' => 'new-token',
			),
			array()
		);

		$encryption = new Encryption();

		$this->assertSame( 'new-key', $encryption->decrypt( $settings['cloudflare_api_key'] ) );
		$this->assertSame( 'new-token', $encryption->decrypt( $settings['cloudflare_api_token'] ) );
	}

	/**
	 * It falls back to request params when no JSON payload is available.
	 */
	public function test_get_request_payload_falls_back_to_request_params() {
		$controller = new SettingsRestController();
		$request    = new class() {
			/**
			 * Return JSON params.
			 *
			 * @return null
			 */
			public function get_json_params() {
				return null;
			}

			/**
			 * Return request params.
			 *
			 * @return array
			 */
			public function get_params() {
				return array(
					'enable_page_cache' => false,
				);
			}
		};

		$method = new \ReflectionMethod( SettingsRestController::class, 'get_request_payload' );

		if ( PHP_VERSION_ID < 80100 ) {
			$method->setAccessible( true );
		}

		$this->assertSame(
			array(
				'enable_page_cache' => false,
			),
			$method->invoke( $controller, $request )
		);
	}
}
