<?php
/**
 * Installation functionalities
 *
 * @package PoweredCache
 */

namespace PoweredCache;

use PoweredCache\Async\CachePreloader;
use PoweredCache\Async\FullPreload;
use PoweredCache\Async\IncrementalPreloadQueue;
use const PoweredCache\Constants\DB_VERSION_OPTION_NAME;
use const PoweredCache\Constants\SETTING_OPTION;

/**
 * Class Install
 */
class Install {
	/**
	 * Placeholder constructor.
	 */
	public function __construct() {
	}

	/**
	 * Return an instance of the current class
	 *
	 * @since 2.0
	 */
	public static function factory() {
		static $instance = false;

		if ( ! $instance ) {
			$instance = new self();
			$instance->setup();
		}

		return $instance;
	}

	/**
	 * Setup Hooks
	 */
	public function setup() {
		add_action( 'init', [ $this, 'check_version' ], 5 );
	}

	/**
	 * Check DB version and run the updater is required.
	 */
	public function check_version() {
		if ( defined( 'IFRAME_REQUEST' ) && IFRAME_REQUEST ) {
			return;
		}

		$network_wide    = POWERED_CACHE_IS_NETWORK;
		$current_version = $network_wide ? get_site_option( DB_VERSION_OPTION_NAME ) : get_option( DB_VERSION_OPTION_NAME );
		if ( version_compare( $current_version, POWERED_CACHE_DB_VERSION, '<' ) ) {
			$this->install();
			$current_version = $network_wide ? get_site_option( DB_VERSION_OPTION_NAME ) : get_option( DB_VERSION_OPTION_NAME );
			if ( version_compare( $current_version, POWERED_CACHE_DB_VERSION, '<' ) ) {
				return;
			}
			/**
			 * Fires after plugin update.
			 *
			 * @hook  powered_cache_updated
			 *
			 * @since 2.0
			 */
			do_action( 'powered_cache_updated' );
		} elseif ( is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			// A site may already have the 4.1 DB version without the preload schema.
			IncrementalPreloadQueue::maybe_install_schema();
		}
	}

	/**
	 * Perform Installation
	 */
	public function install() {
		if ( ! is_blog_installed() ) {
			return;
		}

		$lock_key = 'powered_cache_installing';
		// Check if we are not already running
		if ( $this->has_lock( $lock_key ) ) {
			return;
		}

		// lets set the transient now.
		$this->set_lock( $lock_key );

		if ( POWERED_CACHE_IS_NETWORK ) {
			$this->maybe_upgrade_network_wide();
		} else {
			$this->maybe_upgrade();
		}

		$this->remove_lock( $lock_key );
	}

	/**
	 * Upgrade routine for network wide activation
	 */
	public function maybe_upgrade_network_wide() {
		$current_version = get_site_option( DB_VERSION_OPTION_NAME );
		if ( version_compare( $current_version, POWERED_CACHE_DB_VERSION, '<' ) ) {
			$this->upgrade_30( true );
			$this->upgrade_32( true );
			$this->upgrade_33( true );
			$this->upgrade_34( true );
			$this->upgrade_40( true );

			if ( ! $this->upgrade_41( $current_version, true ) ) {
				return;
			}
			$this->upgrade_411( $current_version, true );
			\PoweredCache\Utils\log( sprintf( '[Networkwide] Upgrade DB version: %s', POWERED_CACHE_DB_VERSION ) );
			update_site_option( DB_VERSION_OPTION_NAME, POWERED_CACHE_DB_VERSION );
		}
	}

	/**
	 * Upgrade routine
	 */
	public function maybe_upgrade() {
		$current_version = get_option( DB_VERSION_OPTION_NAME );
		if ( version_compare( $current_version, POWERED_CACHE_DB_VERSION, '<' ) ) {
			\PoweredCache\Utils\log( sprintf( 'Upgrade DB version: %s', POWERED_CACHE_DB_VERSION ) );
			$this->maybe_migrate_from_1x();
			$this->upgrade_30();
			$this->upgrade_32();
			$this->upgrade_33();
			$this->upgrade_34();
			$this->upgrade_40();

			if ( ! $this->upgrade_41( $current_version ) ) {
				return;
			}
			$this->upgrade_411( $current_version );
			update_option( DB_VERSION_OPTION_NAME, POWERED_CACHE_DB_VERSION );
		}
	}

	/**
	 * Changing "accepted query string" as "ignored query string" with version 3.x
	 *
	 * @param bool $network_wide whether plugin activated network-wide or not
	 *
	 * @return void
	 * @since 3.0
	 */
	public function upgrade_30( $network_wide = false ) {
		$current_version = $network_wide ? get_site_option( DB_VERSION_OPTION_NAME ) : get_option( DB_VERSION_OPTION_NAME );
		if ( ! version_compare( $current_version, '3.0', '<' ) ) {
			return;
		}

		$settings = \PoweredCache\Utils\get_settings( $network_wide );

		if ( empty( $settings['accepted_query_strings'] ) ) {
			return;
		}

		$settings['ignored_query_strings'] = $settings['accepted_query_strings'];
		unset( $settings['accepted_query_strings'] );

		$settings = $this->save_settings( $settings, $network_wide );

		\PoweredCache\Utils\log( 'Upgraded to version 3.0' );
	}

	/**
	 * Changing js execution method
	 *
	 * @param bool $network_wide whether plugin activated network-wide or not
	 *
	 * @return void
	 * @since 3.2
	 */
	public function upgrade_32( $network_wide = false ) {
		$current_version = $network_wide ? get_site_option( DB_VERSION_OPTION_NAME ) : get_option( DB_VERSION_OPTION_NAME );
		if ( ! version_compare( $current_version, '3.2', '<' ) ) {
			return;
		}

		$settings = \PoweredCache\Utils\get_settings( $network_wide );

		if ( ! empty( $settings['js_execution_method'] ) ) {
			if ( in_array( $settings['js_execution_method'], [ 'async', 'defer' ], true ) ) {
				$settings['js_defer'] = true;
			}

			if ( 'delayed' === $settings['js_execution_method'] ) {
				$settings['js_delay']   = true;
				$settings['combine_js'] = false;
			}

			unset( $settings['js_execution_method'] );
			unset( $settings['js_execution_optimized_only'] );
		}

		$settings = $this->save_settings( $settings, $network_wide );

		\PoweredCache\Utils\log( 'Upgraded to version 3.2' );
	}

	/**
	 * Upgrade routine for version 3.3
	 *
	 * @param bool $network_wide whether plugin activated network-wide or not
	 *
	 * @return void
	 */
	public function upgrade_33( $network_wide = false ) {
		$current_version = $network_wide ? get_site_option( DB_VERSION_OPTION_NAME ) : get_option( DB_VERSION_OPTION_NAME );
		if ( ! version_compare( $current_version, '3.3', '<' ) ) {
			return;
		}

		$settings = \PoweredCache\Utils\get_settings( $network_wide );

		// disable rewrite file optimizer if auto configure htaccess is disabled
		if ( ! $settings['auto_configure_htaccess'] && $settings['rewrite_file_optimizer'] ) {
			$settings['rewrite_file_optimizer'] = false;
		}

		$settings = $this->save_settings( $settings, $network_wide );

		if ( $settings['auto_configure_htaccess'] && $settings['rewrite_file_optimizer'] ) {
			if ( $network_wide ) {
				\PoweredCache\Utils\clean_page_cache_dir();
			} else {
				\PoweredCache\Utils\clean_site_cache_dir();
			}
		}

		\PoweredCache\Utils\log( 'Upgraded to version 3.3' );
	}

	/**
	 * Upgrade routine for version 3.4
	 *
	 * @param bool $network_wide whether plugin activated network-wide or not
	 * *
	 * @return void
	 */
	public function upgrade_34( $network_wide = false ) {
		$current_version = $network_wide ? get_site_option( DB_VERSION_OPTION_NAME ) : get_option( DB_VERSION_OPTION_NAME );
		if ( ! version_compare( $current_version, '3.4', '<' ) ) {
			return;
		}

		$settings = \PoweredCache\Utils\get_settings( $network_wide );

		$encryption = new Encryption();

		if ( ! empty( $settings['cloudflare_api_key'] ) && false === $encryption->decrypt( $settings['cloudflare_api_key'] ) ) {
			$settings['cloudflare_api_key'] = $encryption->encrypt( $settings['cloudflare_api_key'] );
		}

		if ( ! empty( $settings['cloudflare_api_token'] ) && false === $encryption->decrypt( $settings['cloudflare_api_token'] ) ) {
			$settings['cloudflare_api_token'] = $encryption->encrypt( $settings['cloudflare_api_token'] );
		}

		$settings = $this->save_settings( $settings, $network_wide );

		\PoweredCache\Utils\log( 'Upgraded to version 3.4' );
	}

	/**
	 * Upgrade routine for version 4.0.
	 *
	 * @param bool $network_wide Whether plugin activated network-wide or not.
	 *
	 * @return void
	 */
	public function upgrade_40( $network_wide = false ) {
		$current_version = $network_wide ? get_site_option( DB_VERSION_OPTION_NAME ) : get_option( DB_VERSION_OPTION_NAME );
		if ( ! version_compare( $current_version, '4.0', '<' ) ) {
			return;
		}

		$this->cleanup_legacy_async_jobs();

		$settings = $network_wide ? get_site_option( SETTING_OPTION, array() ) : get_option( SETTING_OPTION, array() );

		if ( ! is_array( $settings ) || ! SettingsRepository::has_legacy_settings( $settings ) ) {
			return;
		}

		$this->save_settings( SettingsRepository::migrate_legacy_settings( $settings ), $network_wide );

		\PoweredCache\Utils\log( 'Upgraded to version 4.0' );
	}

	/**
	 * Install the preload queue and replace pending legacy preload jobs.
	 *
	 * @param string|false $current_version Stored database version.
	 * @param bool         $network_wide Whether to clean legacy jobs across the network.
	 * @return bool Whether the queue migration can be marked complete.
	 */
	protected function upgrade_41( $current_version, $network_wide = false ) {
		$installed = IncrementalPreloadQueue::maybe_install_schema();

		if ( ! $current_version || version_compare( $current_version, '4.1', '>=' ) ) {
			return true;
		}
		// Keep pending 4.0 preload jobs until their replacement queue exists, and retry on a later request.
		if ( ! $installed ) {
			return false;
		}
		if ( ! function_exists( 'as_unschedule_all_actions' ) || ( class_exists( '\ActionScheduler', false ) && ! \ActionScheduler::is_initialized() ) ) {
			return false;
		}

		if ( $network_wide ) {
			$offset     = 0;
			$batch_size = 100;
			do {
				$sites = get_sites(
					[
						'network_id' => get_current_network_id(),
						'fields'     => 'ids',
						'orderby'    => 'id',
						'order'      => 'ASC',
						'number'     => $batch_size,
						'offset'     => $offset,
					]
				);
				foreach ( $sites as $site_id ) {
					switch_to_blog( $site_id );
					try {
						if ( ! $this->cancel_legacy_preload_actions() ) {
							return false;
						}
					} finally {
						restore_current_blog();
					}
				}
				$offset        += $batch_size;
				$has_more_sites = count( $sites ) === $batch_size;
			} while ( $has_more_sites );
		} elseif ( ! $this->cancel_legacy_preload_actions() ) {
			return false;
		}

		$settings = \PoweredCache\Utils\get_settings();
		if ( ! empty( $settings['enable_page_cache'] ) && ! empty( $settings['enable_cache_preload'] ) && 'automatic' === ( $settings['preload_full_mode'] ?? 'automatic' ) ) {
			return FullPreload::start( '', true );
		}
		return true;
	}

	/**
	 * Purge the page cache, older versions could store private responses under predictable file names.
	 *
	 * @param string|false $current_version Stored database version.
	 * @param bool         $network_wide Whether plugin activated network-wide or not.
	 * @return void
	 */
	protected function upgrade_411( $current_version, $network_wide = false ) {
		if ( ! $current_version || version_compare( $current_version, '4.1.1', '>=' ) ) {
			return;
		}

		if ( $network_wide ) {
			\PoweredCache\Utils\clean_page_cache_dir();
		} else {
			\PoweredCache\Utils\clean_site_cache_dir();
		}

		\PoweredCache\Utils\log( 'Upgraded to version 4.1.1' );
	}

	/**
	 * Cancel pending legacy preload actions on the current site.
	 *
	 * @return bool Whether the scheduler store was available for cleanup.
	 */
	private function cancel_legacy_preload_actions() {
		global $wpdb;

		if ( isset( $wpdb->actionscheduler_actions ) && class_exists( '\ActionScheduler', false ) && \ActionScheduler::store() instanceof \ActionScheduler_DBStore ) {
			// Switching to a site does not install its queue tables if it has never used Action Scheduler.
			$table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->actionscheduler_actions ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
			if ( $wpdb->last_error ) {
				return false;
			}
			if ( ! $table ) {
				return true;
			}
		}

		foreach ( [ CachePreloader::ACTION_HOOK, 'powered_cache_sitemap_preload', 'powered_cache_sitemap_preload_pages' ] as $hook ) {
			as_unschedule_all_actions( $hook );
			as_unschedule_all_actions( $hook . '_complete' );
		}
		return true;
	}

	/**
	 * Remove queues and cron events left by the retired background processor.
	 *
	 * @return void
	 */
	protected function cleanup_legacy_async_jobs() {
		global $wpdb;

		$identifiers = array(
			'wp_powered_cache_preload',
			'wp_powered_cache_purger',
			'wp_powered_cache_db_optimizer',
			'wp_powered_cache_critical_css',
			'wp_powered_cache_ucss',
			'wp_powered_cache_sitemap_preload',
		);

		foreach ( $identifiers as $identifier ) {
			delete_site_option( $identifier . '_status' );
			delete_site_transient( $identifier . '_process_lock' );
			wp_clear_scheduled_hook( $identifier . '_cron' );

			$batch_pattern = $wpdb->esc_like( $identifier . '_batch_' ) . '%';
			if ( is_multisite() ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_keys = $wpdb->get_col( $wpdb->prepare( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s AND site_id = %d", $batch_pattern, get_current_network_id() ) );
			} else {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$batch_keys = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $batch_pattern ) );
			}

			foreach ( $batch_keys as $batch_key ) {
				delete_site_option( $batch_key );
			}
		}
	}

	/**
	 * Check if a lock exists of the upgrade routine
	 *
	 * @param string $lock_name transient name
	 *
	 * @return bool
	 */
	private function has_lock( $lock_name ) {
		if ( POWERED_CACHE_IS_NETWORK ) {
			if ( 'yes' === get_site_transient( $lock_name ) ) {
				return true;
			}

			return false;
		}

		if ( 'yes' === get_transient( $lock_name ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Set the lock
	 *
	 * @param string $lock_name transient name for the lock
	 *
	 * @return bool
	 */
	private function set_lock( $lock_name ) {
		if ( POWERED_CACHE_IS_NETWORK ) {
			return set_site_transient( $lock_name, 'yes', MINUTE_IN_SECONDS );
		}

		return set_transient( $lock_name, 'yes', MINUTE_IN_SECONDS );
	}

	/**
	 * Remove lock
	 *
	 * @param string $lock_name transient name for the lock
	 *
	 * @return bool
	 */
	private function remove_lock( $lock_name ) {
		if ( POWERED_CACHE_IS_NETWORK ) {
			return delete_site_transient( $lock_name );
		}

		return delete_transient( $lock_name );
	}


	/**
	 * Migrate existing options and extension settings from 1.x
	 */
	public function maybe_migrate_from_1x() {
		if ( POWERED_CACHE_IS_NETWORK ) { // 1x wasn't support network wide activation
			return;
		}

		$db_version      = get_option( DB_VERSION_OPTION_NAME );
		$old_options     = get_option( SETTING_OPTION );
		$default_options = \PoweredCache\Utils\get_settings();

		if ( empty( $db_version ) && ! empty( $old_options ) ) {
			\PoweredCache\Utils\log( 'Upgrading from version 1.x' );
			$migrated_options = [];

			// migrate the settings with same key
			foreach ( $default_options as $key => $default_value ) {
				if ( isset( $old_options[ $key ] ) ) {
					$migrated_options[ $key ] = $old_options[ $key ];
				} else {
					$migrated_options[ $key ] = $default_value;
				}
			}

			$changed_keys = [
				'enable_page_caching' => 'enable_page_cache',
				'configure_htaccess'  => 'auto_configure_htaccess',
				'cdn_status'          => 'enable_cdn',
				'show_cache_message'  => 'cache_footprint',
			];

			foreach ( $changed_keys as $old_key => $new_key ) {
				if ( isset( $old_options[ $old_key ] ) ) {
					$migrated_options[ $new_key ] = $old_options[ $old_key ];
				}
			}

			$active_extensions  = (array) $old_options['active_extensions'];
			$extension_settings = (array) $old_options['extension_settings'];

			$migrated_options['enable_cloudflare'] = in_array( 'cloudflare', $active_extensions, true );
			if ( ! empty( $extension_settings['cloudflare'] ) ) {
				$migrated_options['cloudflare_email']   = $extension_settings['cloudflare']['email'];
				$migrated_options['cloudflare_api_key'] = $extension_settings['cloudflare']['api_key'];
				$migrated_options['cloudflare_zone']    = $extension_settings['cloudflare']['zone'];
			}

			$migrated_options['enable_lazy_load'] = in_array( 'lazy-load', $active_extensions, true );

			if ( ! empty( $extension_settings['lazyload'] ) ) {
				$migrated_options['lazy_load_post_content']   = $extension_settings['lazyload']['post_content'];
				$migrated_options['lazy_load_images']         = $extension_settings['lazyload']['image'];
				$migrated_options['lazy_load_iframes']        = $extension_settings['lazyload']['iframe'];
				$migrated_options['lazy_load_widgets']        = $extension_settings['lazyload']['widget_text'];
				$migrated_options['lazy_load_post_thumbnail'] = $extension_settings['lazyload']['post_thumbnail'];
				$migrated_options['lazy_load_avatars']        = $extension_settings['lazyload']['avatar'];
			}

			$migrated_options['enable_cache_preload'] = in_array( 'preload', $active_extensions, true );

			if ( ! empty( $extension_settings['preload'] ) ) {
				$migrated_options['preload_homepage']       = (bool) $extension_settings['preload']['homepage'];
				$migrated_options['preload_public_posts']   = (bool) $extension_settings['preload']['post_count'];
				$migrated_options['preload_public_tax']     = (bool) $extension_settings['preload']['taxonomies'];
				$migrated_options['enable_sitemap_preload'] = (bool) $extension_settings['preload']['sitemap_integration'];
				$migrated_options['preload_sitemap']        = $extension_settings['preload']['sitemaps'];
			}

			$migrated_options['enable_varnish'] = in_array( 'varnish', $active_extensions, true );
			if ( ! empty( $extension_settings['varnish'] ) ) {
				$migrated_options['varnish_ip'] = $extension_settings['varnish']['varnish_ip'];
			}

			if ( in_array( 'minifier', $active_extensions, true ) && ! empty( $extension_settings['minifier'] ) ) {
				$migrated_options['minify_html']         = $extension_settings['minifier']['minify_html'];
				$migrated_options['minify_css']          = $extension_settings['minifier']['minify_css'];
				$migrated_options['combine_css']         = $extension_settings['minifier']['concat_css'];
				$migrated_options['minify_js']           = $extension_settings['minifier']['minify_js'];
				$migrated_options['combine_js']          = $extension_settings['minifier']['concat_js'];
				$migrated_options['excluded_css_files']  = $extension_settings['minifier']['excluded_css'];
				$migrated_options['excluded_js_files']   = $extension_settings['minifier']['excluded_js'];
				$migrated_options['js_execution_method'] = $extension_settings['minifier']['js_execution'];
			}

			$migrated_options = $this->save_settings( $migrated_options ); // make it current

			\PoweredCache\Utils\log( 'Upgraded from version 1.x' );

			// remove old crons
			wp_clear_scheduled_hook( 'powered_cache_preload_hook' );
			wp_clear_scheduled_hook( 'powered_cache_preload_child_process' );
			wp_clear_scheduled_hook( 'powered_cache_purge_cache' );
		}
	}

	/**
	 * Save settings through the repository and refresh generated configuration.
	 *
	 * @param array $settings Settings payload.
	 * @param bool  $network_wide Whether settings should use network storage.
	 *
	 * @return array Saved settings.
	 */
	protected function save_settings( array $settings, $network_wide = false ) {
		$settings_repository = SettingsRepository::factory( $network_wide );

		$settings_repository->save( $settings );
		$settings = $settings_repository->all();

		Config::factory()->save_configuration( $settings, $network_wide );

		return $settings;
	}

}
