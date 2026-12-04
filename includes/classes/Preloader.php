<?php
/**
 * Cache Preloading functionalities
 *
 * @package PoweredCache
 */

namespace PoweredCache;

use PoweredCache\Async\ActionSchedulerProcess;
use PoweredCache\Async\CachePreloader;
use PoweredCache\Async\FullPreload;
use PoweredCache\Async\IncrementalPreloadQueue;
use function PoweredCache\Utils\get_post_cache_urls;
use function PoweredCache\Utils\permalink_structure_has_trailingslash;
use function PoweredCache\Utils\site_cache_dir;
use const PoweredCache\Constants\DEFERRED_PRELOAD_QUEUE_CRON_NAME;

/**
 * Class Preloader
 */
class Preloader {
	private const MANUAL_PRELOAD_HOOK = 'powered_cache_prepare_manual_preload';

	/**
	 * Plugin settings
	 *
	 * @var $settings
	 */
	private $settings;

	/**
	 * Instance of CachePreloader
	 *
	 * @var CachePreloader
	 */
	private $cache_preloader;

	/**
	 * Tracks whether we’ve added any URLs this request
	 *
	 * @var $queue_dirty
	 */
	private $queue_dirty = false;

	/**
	 * Normalized page-cache exclusion rules keyed by site.
	 *
	 * @var array
	 */
	private $rejected_uris = [];

	/**
	 * REST API path prefixes keyed by site, or an empty string for plain permalinks.
	 *
	 * @var array
	 */
	private $rest_paths = [];

	/**
	 * Return an instance of the current class
	 *
	 * @return Preloader
	 * @since 1.0
	 */
	public static function factory() {

		static $instance;

		if ( ! $instance ) {
			$instance = new self();
			$instance->setup();
		}

		return $instance;
	}

	/**
	 * Setup routine
	 */
	public function setup() {
		$this->settings = \PoweredCache\Utils\get_settings();
		add_filter( 'wp_resource_hints', [ $this, 'dns_prefetch' ], 10, 2 );
		add_filter( 'wp_resource_hints', [ $this, 'preconnect_resources' ], 10, 2 );
		add_action( 'wp_head', [ $this, 'preload_fonts' ], 1 );
		add_action( self::MANUAL_PRELOAD_HOOK, [ $this, 'run_scheduled_preload' ] );
		FullPreload::setup();

		if ( ! empty( $this->settings['enable_page_cache'] ) ) {
			add_action( 'admin_bar_menu', [ $this, 'admin_bar_menu' ] );
			add_action( 'admin_post_powered_cache_preload_cache', [ $this, 'start_preload' ] );
			if ( 'scheduled' === ( $this->settings['preload_full_mode'] ?? 'automatic' ) ) {
				add_action( 'init', [ FullPreload::class, 'ensure_schedule' ] );
			}
		}

		if ( empty( $this->settings['enable_page_cache'] ) || empty( $this->settings['enable_cache_preload'] ) ) {
			return;
		}

		if ( 'automatic' === ( $this->settings['preload_full_mode'] ?? 'automatic' ) ) {
			add_action( 'powered_cache_full_purge_completed', [ $this, 'setup_preload_queue' ] );
			add_action( 'powered_cache_clean_site_cache_dir', [ $this, 'setup_preload_queue' ] );
		}
		add_action( 'powered_cache_advanced_cache_purge_post', [ $this, 'deferred_preload_queue' ], 10, 4 );
		add_action( 'powered_cache_expired_files_deleted', [ $this, 'add_expired_urls_to_preload_queue' ], 10, 2 );
		add_action( DEFERRED_PRELOAD_QUEUE_CRON_NAME, [ $this, 'add_purged_urls_to_preload_queue' ], 10, 3 );
		add_action( 'shutdown', [ $this, 'dispatch_preload_queue' ], 0 );
	}

	/**
	 * Preload Admin bar menu
	 *
	 * @param object $wp_admin_bar Admin bar object
	 *
	 * @since 1.0
	 */
	public function admin_bar_menu( $wp_admin_bar ) {
		if ( POWERED_CACHE_IS_NETWORK && ! current_user_can( 'manage_network' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$wp_admin_bar->add_menu(
			array(
				'id'     => 'preload-cache',
				'title'  => __( 'Preload Cache', 'powered-cache' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=powered_cache_preload_cache' ), 'powered_cache_preload_cache' ),
				'parent' => 'powered-cache',
			)
		);
	}


	/**
	 * Get the instance of CachePreloader
	 *
	 * @return CachePreloader
	 */
	private function get_preloader() {
		if ( ! $this->cache_preloader ) {
			$this->cache_preloader = CachePreloader::factory();
		}

		return $this->cache_preloader;
	}

	/**
	 * Queue preparation of a manual preload and redirect back to the user.
	 */
	public function start_preload() {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'powered_cache_preload_cache' ) ) {
			wp_nonce_ays( '' );
		}

		if ( POWERED_CACHE_IS_NETWORK && ! current_user_can( 'manage_network' ) ) {
			$redirect_url = add_query_arg( 'pc_action', 'start_preload_err_permission', wp_get_referer() );
			wp_safe_redirect( esc_url_raw( $redirect_url ) );
			exit;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			$redirect_url = add_query_arg( 'pc_action', 'start_preload_err_permission', wp_get_referer() );
			wp_safe_redirect( esc_url_raw( $redirect_url ) );
			exit;
		}

		$language = isset( $_GET['lang_code'] ) && is_string( $_GET['lang_code'] ) ? sanitize_key( wp_unslash( $_GET['lang_code'] ) ) : '';
		$queued   = $this->schedule_manual_preload( 'all' === $language ? '' : $language );
		\PoweredCache\Utils\log( $queued ? 'Manual preload requested from the admin bar.' : 'Could not queue manual preload from the admin bar.' );
		$referrer = wp_get_referer();
		if ( ! $referrer ) {
			$referrer = POWERED_CACHE_IS_NETWORK ? network_admin_url( 'admin.php?page=powered-cache' ) : admin_url( 'admin.php?page=powered-cache' );
		}
		wp_safe_redirect( add_query_arg( 'pc_action', $queued ? 'start_preload' : 'start_preload_err_queue', $referrer ) );
		exit;
	}

	/**
	 * Schedule URL discovery outside the admin request, coalescing repeat clicks.
	 *
	 * @param string $language Selected language, or an empty string for all languages.
	 * @return bool
	 */
	private function schedule_manual_preload( $language ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}

		$args  = [ $language ];
		$group = ActionSchedulerProcess::ACTION_SCHEDULER_GROUP;
		if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::MANUAL_PRELOAD_HOOK, $args, $group ) ) {
			return true;
		}

		// Prepare the new queue ahead of preload batches it will replace.
		$priority = max( 0, CachePreloader::preload_action_priority() - 1 );
		return (bool) as_enqueue_async_action( self::MANUAL_PRELOAD_HOOK, $args, $group, false, $priority );
	}

	/**
	 * Whether a full preload requested from the admin bar is waiting for the background runner to start it.
	 *
	 * @return bool
	 */
	public static function is_manual_preload_queued() {
		return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::MANUAL_PRELOAD_HOOK, null, ActionSchedulerProcess::ACTION_SCHEDULER_GROUP );
	}

	/**
	 * Remove a full preload requested from the admin bar that has not started yet.
	 */
	public static function cancel_manual_preload() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::MANUAL_PRELOAD_HOOK, [], ActionSchedulerProcess::ACTION_SCHEDULER_GROUP );
		}
	}

	/**
	 * Rebuild and dispatch the manual preload queue in Action Scheduler.
	 *
	 * @param string $language Selected language, or an empty string for all languages.
	 * @throws \RuntimeException If the preload URLs could not be queued.
	 */
	public function run_scheduled_preload( $language = '' ) {
		if ( ! empty( \PoweredCache\Utils\get_settings()['enable_page_cache'] ) && ! FullPreload::start( sanitize_key( $language ) ) ) {
			throw new \RuntimeException( 'Powered Cache could not start the manual preload.' );
		}
	}

	/**
	 * Setup preload
	 *
	 * @return bool Whether the run was queued.
	 */
	public function setup_preload_queue() {
		return FullPreload::start( '', true );
	}

	/**
	 * Find the home and posts-page URLs for the current site.
	 *
	 * @return array
	 */
	public function prepare_preload_home_urls() {
		// Use the canonical URL for the first request.
		$urls = [ trailingslashit( get_home_url() ) ];
		foreach ( [ 'page_on_front', 'page_for_posts' ] as $option ) {
			$page_id = get_option( $option );
			if ( $page_id ) {
				$urls[] = get_permalink( $page_id );
			}
		}

		return $urls;
	}

	/**
	 * Filter one batch of URLs discovered by a full preload, including WPML language selection.
	 *
	 * @param array  $preload_urls URLs discovered for this site.
	 * @param string $language Selected language.
	 * @return array
	 */
	public function filter_preload_urls( array $preload_urls, $language = '' ) {
		/**
		 * Filters each batch of URLs discovered by a full preload before it is queued.
		 *
		 * @hook   powered_cache_full_preload_urls
		 *
		 * @param  {array}  $preload_urls Discovered URLs.
		 * @param  {string} $language Selected manual preload language, or empty for the default selection.
		 *
		 * @return {array} New value.
		 * @since  4.1
		 */
		return (array) apply_filters( 'powered_cache_full_preload_urls', $preload_urls, $language );
	}

	/**
	 * Check whether the site filters the complete preload list, which keeps the 4.0 list.
	 *
	 * @return bool
	 */
	public static function has_full_list_filter() {
		return false !== has_filter( 'populate_preload_queue_urls' );
	}

	/**
	 * Build the 4.0 preload list of the homepage, posts and archives, and filter it once.
	 *
	 * @param array  $settings Cache settings.
	 * @param string $language Selected language.
	 * @return array
	 */
	public function prepare_full_list( array $settings, $language = '' ) {
		$urls = ! empty( $settings['preload_homepage'] ) ? $this->prepare_preload_home_urls() : [];
		if ( ! empty( $settings['preload_public_posts'] ) ) {
			$urls = array_merge( $urls, $this->prepare_public_posts_urls() );
		}
		if ( ! empty( $settings['preload_public_tax'] ) ) {
			foreach ( $this->get_preload_taxonomies() as $taxonomy ) {
				$urls = array_merge( $urls, array_values( $this->prepare_preload_taxonomy_urls( $taxonomy ) ) );
			}
		}

		/**
		 * Filters the complete list of homepage, post and archive URLs once per full preload.
		 *
		 * A callback keeps the 4.0 discovery limits so the list fits in one request.
		 * Use powered_cache_full_preload_urls to filter batches without those limits.
		 *
		 * @hook   populate_preload_queue_urls
		 *
		 * @param  {array}  $preload_urls The list of preload urls
		 * @param  {string} $language Selected manual preload language, or empty for the default selection.
		 *
		 * @return {array} New value.
		 * @since  2.4
		 */
		return (array) apply_filters( 'populate_preload_queue_urls', $urls, $language );
	}

	/**
	 * Add URLs to preload queue with a delay
	 *
	 * @param int   $post_id      Post ID.
	 * @param array $deleted_urls The URL list of related pages that were purged.
	 * @param array $urls         The full URL list of related pages to preload.
	 * @param array $removed_urls URLs that must no longer be preloaded.
	 *
	 * @since 3.6
	 */
	public function deferred_preload_queue( $post_id, $deleted_urls, $urls = [], $removed_urls = [] ) {
		$related = empty( $urls ) ? $deleted_urls : $urls;
		if ( $removed_urls ) {
			$related = array_diff( $related, $removed_urls );
			$post_id = 0;
		} elseif ( $post_id ) {
			array_unshift( $related, get_permalink( $post_id ) );
		}
		$eligible  = array_values( array_filter( $related, [ $this, 'should_preload_url' ] ) );
		$remaining = IncrementalPreloadQueue::enqueue( $eligible );
		if ( $remaining ) {
			// Keep a snapshot of the post URLs in case its status changes before cron runs.
			wp_schedule_single_event(
				time() + 10,
				DEFERRED_PRELOAD_QUEUE_CRON_NAME,
				[
					'post_id'   => $post_id,
					'urls'      => $remaining,
					'post_urls' => $post_id ? get_post_cache_urls( $post_id ) : [],
				]
			);
		}
	}


	/**
	 * Add related pages to preload queue when the cache got cleared
	 *
	 * @param int        $post_id   Post ID.
	 * @param array      $urls      The URLs waiting to be preloaded.
	 * @param array|null $post_urls Direct post URLs recorded when the event was scheduled.
	 *
	 * @since 2.0
	 */
	public function add_purged_urls_to_preload_queue( $post_id, $urls, $post_urls = null ) {
		if ( $post_id ) {
			$status = get_post_status( $post_id );
			if ( 'publish' === $status ) {
				$this->add_url_to_preload_queue( get_permalink( $post_id ) );
			} else {
				if ( ! $status && null === $post_urls ) {
					// Older events cannot distinguish the deleted post's URLs from related URLs.
					return;
				}
				$urls = array_diff( $urls, $post_urls ?? get_post_cache_urls( $post_id ) );
			}
		}

		foreach ( $urls as $url ) {
			$this->add_url_to_preload_queue( $url );
		}

	}

	/**
	 * Requeue deleted URLs
	 *
	 * @param array $expired_files Full path of cached item
	 */
	public function add_expired_urls_to_preload_queue( $expired_files ) {
		if ( ! $expired_files ) {
			return;
		}

		/**
		 * Filters expired urls preloading status
		 *
		 * @hook   powered_cache_preload_expired_urls
		 *
		 * @param  {boolean} $status True by default for preloading urls.
		 *
		 * @return {boolean} New value.
		 * @since  2.0
		 */
		$preload_expired_urls = apply_filters( 'powered_cache_preload_expired_urls', true );

		if ( true !== $preload_expired_urls ) {
			return;
		}

		/**
		 * Get dir path without cache file name (eg index.html)
		 */
		$expired_files = array_map(
			function ( $item ) {
				return dirname( $item );
			},
			$expired_files
		);

		$expired_files = array_unique( $expired_files ); // prevent double request due to meta.php + index.php file

		// replace path with site url
		$expired_urls      = str_replace( site_cache_dir(), trailingslashit( get_site_url() ), $expired_files );
		$has_trailingslash = permalink_structure_has_trailingslash();

		foreach ( $expired_urls as $url ) {
			if ( $has_trailingslash ) {
				$url = trailingslashit( $url );
			}
			$this->add_url_to_preload_queue( $url );
		}

	}

	/**
	 * Return the post types whose posts are preloaded.
	 *
	 * @return array
	 */
	private function preload_post_types() {
		/**
		 * Filters public post types.
		 *
		 * @hook   powered_cache_preload_post_types
		 *
		 * @param  {array} $types Public post types that have front-end pages.
		 *
		 * @return {array} New value.
		 * @since  1.0
		 */
		return apply_filters(
			'powered_cache_preload_post_types',
			// Public types without front-end pages, such as plugin data types, only return 404s.
			array_filter(
				get_post_types(
					array(
						'public'             => true,
						'publicly_queryable' => true,
					),
					'names',
					'or'
				),
				'is_post_type_viewable'
			)
		);
	}

	/**
	 * Estimate how many URLs a full preload of this site will check, from the same sources and limits as discovery.
	 *
	 * Discovery later skips excluded and duplicate URLs, and sitemaps can add URLs, so the result is approximate.
	 *
	 * @param array $settings Settings for the run.
	 * @param bool  $uncapped Whether the run goes past the default post and term limits.
	 * @return int
	 */
	public function estimate_full_preload( array $settings, $uncapped ) {
		global $wpdb;

		$count = ! empty( $settings['preload_homepage'] ) ? count( $this->prepare_preload_home_urls() ) : 0;
		if ( ! empty( $settings['preload_additional_urls'] ) ) {
			$count += count( self::parse_additional_urls( $settings['preload_additional_urls'] ) );
		}

		if ( ! empty( $settings['preload_public_posts'] ) ) {
			$types = array_values( (array) $this->preload_post_types() );
			$posts = 0;
			if ( $types ) {
				$placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$posts = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( $placeholders )", $types ) );
			}
			$count += $uncapped && false === has_filter( 'powered_cache_preload_post_limit' ) ? $posts : min( $posts, max( 0, (int) $this->preload_max_post_count() ) );
		}

		if ( ! empty( $settings['preload_public_tax'] ) ) {
			// Discovery only reads archives that have posts, capped per taxonomy unless the run is uncapped.
			$all_terms = $uncapped && ! has_filter( 'powered_cache_preload_term_limit' ) && ! has_filter( 'powered_cache_preload_tax_term_args' ) && ! has_filter( 'powered_cache_preload_public_taxonomies_offset' );
			foreach ( $this->get_preload_taxonomies() as $taxonomy ) {
				$terms = wp_count_terms(
					[
						'taxonomy'   => $taxonomy,
						'hide_empty' => true,
					]
				);
				$terms  = is_numeric( $terms ) ? (int) $terms : 0;
				$count += $all_terms ? $terms : min( $terms, max( 0, (int) $this->preload_max_term_count() ) );
			}
		}

		/**
		 * Filters the estimated number of URLs a full preload of the current site checks.
		 *
		 * @hook   powered_cache_full_preload_estimate
		 *
		 * @param  {int}   $count Estimated number of URLs.
		 * @param  {array} $settings Settings for the run.
		 * @param  {bool}  $uncapped Whether the run goes past the default post and term limits.
		 *
		 * @return {int} New value.
		 * @since  4.1
		 */
		return max( 0, (int) apply_filters( 'powered_cache_full_preload_estimate', $count, $settings, $uncapped ) );
	}

	/**
	 * Prepare public post URLs, optionally within a page of the configured limit.
	 *
	 * @param int      $page_offset Offset within the configured result set.
	 * @param int|null $page_size Maximum number of rows for this step.
	 * @return array
	 */
	public function prepare_public_posts_urls( $page_offset = 0, $page_size = null ) {
		return array_values( $this->prepare_public_posts_page( $page_offset, $page_size ) );
	}

	/**
	 * Return a page keyed by post ID, so long runs can advance by ID.
	 *
	 * @param int      $page_offset Number of posts already discovered.
	 * @param int|null $page_size Maximum number of rows for this step.
	 * @param int      $after_id Last discovered post ID, or zero to use the configured offset.
	 * @param bool     $uncapped Whether to omit the default total limit when no limit filter is installed.
	 * @return array
	 */
	public function prepare_public_posts_page( $page_offset, $page_size, $after_id = 0, $uncapped = false ) {
		list( $urls ) = $this->get_public_posts_page( $page_offset, $page_size, $after_id, null, $uncapped );
		return $urls;
	}

	/**
	 * Discover published posts newest first, returning URLs keyed by ID and the last post date.
	 *
	 * @param int    $page_offset Number of posts already discovered.
	 * @param int    $page_size Maximum number of rows for this step.
	 * @param int    $after_id Last discovered post ID.
	 * @param string $after_date Last discovered post date, or an empty string for the first page.
	 * @param bool   $uncapped Whether to omit the default total limit when no limit filter is installed.
	 * @return array
	 */
	public function prepare_recent_public_posts_page( $page_offset, $page_size, $after_id, $after_date, $uncapped = false ) {
		return $this->get_public_posts_page( $page_offset, $page_size, $after_id, $after_date, $uncapped );
	}

	/**
	 * Prepare a page of post URLs using an ID or publication-date cursor.
	 *
	 * @param int         $page_offset Number of posts already discovered.
	 * @param int|null    $page_size Maximum number of rows for this step.
	 * @param int         $after_id Last discovered post ID.
	 * @param string|null $after_date Publication-date cursor, or null for ascending ID order.
	 * @param bool        $uncapped Whether to omit the default total limit when no limit filter is installed.
	 * @return array
	 */
	private function get_public_posts_page( $page_offset, $page_size, $after_id, $after_date, $uncapped ) {
		global $wpdb;

		$public_posts_url = [];
		/**
		 * Filters posts offset for preload.
		 *
		 * @hook   powered_cache_preload_public_posts_offset
		 *
		 * @param  {int} $offset The offset of the post query.
		 *
		 * @return {int} New value.
		 * @since  2.0
		 */
		$offset           = $after_id > 0 ? 0 : max( 0, (int) apply_filters( 'powered_cache_preload_public_posts_offset', 0 ) + $page_offset );
		$max_preload_item = $uncapped && false === has_filter( 'powered_cache_preload_post_limit' )
			? $page_size
			: max( 0, (int) $this->preload_max_post_count() - $page_offset );
		if ( null !== $page_size ) {
			$max_preload_item = min( $max_preload_item, $page_size );
		}
		if ( ! $max_preload_item ) {
			return [ [], $after_date ];
		}

		\PoweredCache\Utils\log( sprintf( 'Adding public posts to queue' ) );
		\PoweredCache\Utils\log( sprintf( 'OFFSET: %s', $offset ) );
		\PoweredCache\Utils\log( sprintf( 'LIMIT: %s', $max_preload_item ) );

		$types = $this->preload_post_types();

		if ( null === $after_date ) {
			$types = array_map( 'esc_sql', $types );
			$types = "'" . implode( "','", $types ) . "'";
			$posts = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ( $types ) AND post_status = 'publish' ORDER BY ID ASC LIMIT %d,%d", $after_id, $offset, $max_preload_item ) ); // phpcs:ignore
		} else {
			$rows  = $this->query_recent_public_posts( $types, $after_id, $after_date, $offset, $max_preload_item );
			$posts = array_column( $rows, 'ID' );
			if ( $rows ) {
				$after_date = end( $rows )['post_date'];
			}
		}

		\PoweredCache\Utils\log( sprintf( 'Found posts: %s', count( $posts ) ) );

		if ( $posts && null !== $page_size ) {
			_prime_post_caches( $posts, false, false );
		}
		foreach ( $posts as $post_id ) {
			$public_posts_url[ (int) $post_id ] = get_permalink( $post_id );
		}

		return [ $public_posts_url, $after_date ];
	}

	/**
	 * Read a bounded set of candidates from each post type using WordPress's type_status_date index.
	 *
	 * @param array  $types Post types included in the preload.
	 * @param int    $after_id Last discovered post ID.
	 * @param string $after_date Last discovered post date.
	 * @param int    $offset Number of rows to skip.
	 * @param int    $limit Maximum number of rows to return.
	 * @return array
	 */
	private function query_recent_public_posts( array $types, $after_id, $after_date, $offset, $limit ) {
		global $wpdb;

		if ( ! $types ) {
			return [];
		}

		$cursor = '' === $after_date ? '' : $wpdb->prepare( ' AND ( post_date < %s OR ( post_date = %s AND ID < %d ) )', $after_date, $after_date, $after_id );
		$order  = 'ORDER BY post_date DESC, ID DESC';
		$pages  = [];
		foreach ( array_unique( $types ) as $type ) {
			$pages[] = $wpdb->prepare( "SELECT ID, post_date FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", $type ) . $cursor . ' ' . $order;
		}

		$query = reset( $pages );
		if ( count( $pages ) > 1 ) {
			// Each type needs at most offset + limit rows for the final ordered page.
			$type_limit = $wpdb->prepare( ' LIMIT %d', $offset + $limit );
			$union      = '(' . implode( $type_limit . ') UNION ALL (', $pages ) . $type_limit . ')';
			$query      = "SELECT ID, post_date FROM ($union) AS candidates $order";
		}
		$query .= $wpdb->prepare( ' LIMIT %d,%d', $offset, $limit );

		return $wpdb->get_results( $query, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * Prep. public tax terms urls for preload queue
	 */
	public function prepare_public_tax_terms_urls() {
		$urls = [];
		foreach ( $this->get_preload_taxonomies() as $taxonomy ) {
			$urls = array_merge( $urls, $this->prepare_preload_taxonomy_urls( $taxonomy ) );
		}

		return $urls;
	}

	/**
	 * Return the public taxonomies configured for preload.
	 *
	 * @return array
	 */
	public function get_preload_taxonomies() {
		/**
		 * Filters public taxonomies.
		 *
		 * @hook powered_cache_preload_taxonomies
		 * @param {array} $taxonomies Public taxonomies that have front-end archives.
		 * @return {array} New value.
		 * @since 1.0
		 */
		return apply_filters( 'powered_cache_preload_taxonomies', array_filter( get_taxonomies( [ 'public' => true ] ), 'is_taxonomy_viewable' ) );
	}

	/**
	 * Prepare URLs for one taxonomy, optionally within a page of its result set.
	 *
	 * @param string   $taxonomy Taxonomy name.
	 * @param int      $page_offset Offset within the configured result set.
	 * @param int|null $page_size Maximum number of terms for this step.
	 * @return array
	 */
	public function prepare_preload_taxonomy_urls( $taxonomy, $page_offset = 0, $page_size = null ) {
		/**
		 * Filters taxonomy offset for preload.
		 *
		 * @hook powered_cache_preload_public_taxonomies_offset
		 * @param {int} $offset Taxonomy offset.
		 * @return {int} New value.
		 * @since 1.0
		 */
		$offset = (int) apply_filters( 'powered_cache_preload_public_taxonomies_offset', 0 );

		/**
		 * Filters term query args.
		 *
		 * @hook powered_cache_preload_tax_term_args
		 * @param {array} $args Arguments for terms.
		 * @return {array} New value.
		 * @since 1.0
		 */
		$args = apply_filters(
			'powered_cache_preload_tax_term_args',
			// The archives with the most posts are the ones visitors are most likely to open.
			[
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'offset'     => $offset,
				'number'     => $this->preload_max_term_count(),
			],
			$taxonomy
		);
		if ( null !== $page_size ) {
			$limit = absint( $args['number'] ?? 0 );
			if ( $limit && $limit <= $page_offset ) {
				return [];
			}
			$args['number'] = $limit ? min( $page_size, $limit - $page_offset ) : $page_size;
			$args['offset'] = absint( $args['offset'] ?? 0 ) + $page_offset;
			if ( ! isset( $args['hierarchical'] ) && empty( $args['hide_empty'] ) && empty( $args['pad_counts'] ) ) {
				$args['hierarchical'] = false;
			}
		}

		$urls = [];
		if ( null !== $page_size && 'count' === ( $args['orderby'] ?? '' ) ) {
			$args['powered_cache_preload_page'] = true;
			add_filter( 'terms_clauses', [ $this, 'order_paged_preload_terms' ], 10, 3 );
			try {
				$terms = get_terms( $taxonomy, $args );
			} finally {
				remove_filter( 'terms_clauses', [ $this, 'order_paged_preload_terms' ], 10 );
			}
		} else {
			$terms = get_terms( $taxonomy, $args );
		}
		if ( ! is_array( $terms ) ) {
			return $urls;
		}
		foreach ( $terms as $term ) {
			$urls[] = get_term_link( $term );
		}
		return $urls;
	}

	/**
	 * Read published-content archives in term ID order for bounded full preload.
	 *
	 * @param string $taxonomy Taxonomy to discover.
	 * @param int    $page_size Number of terms to read.
	 * @param int    $after_term_id Last term discovered.
	 * @return array URLs keyed by term ID.
	 */
	public function prepare_preload_taxonomy_page( $taxonomy, $page_size, $after_term_id ) {
		add_filter( 'terms_clauses', [ $this, 'filter_preload_term_cursor' ], 10, 3 );
		try {
			$terms = get_terms(
				[
					'taxonomy'                           => $taxonomy,
					'number'                             => $page_size,
					'orderby'                            => 'term_id',
					'order'                              => 'ASC',
					'hide_empty'                         => true,
					'hierarchical'                       => false,
					'update_term_meta_cache'             => false,
					'powered_cache_preload_after_term_id' => $after_term_id,
				]
			);
		} finally {
			remove_filter( 'terms_clauses', [ $this, 'filter_preload_term_cursor' ], 10 );
		}
		$urls = [];
		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			$urls[ (int) $term->term_id ] = get_term_link( $term );
		}
		return $urls;
	}

	/**
	 * Apply the cursor only to queries that explicitly provide it.
	 *
	 * @param array $clauses Term SQL clauses.
	 * @param array $taxonomies Queried taxonomies.
	 * @param array $args Term query arguments.
	 * @return array
	 */
	public function filter_preload_term_cursor( array $clauses, array $taxonomies, array $args ) {
		if ( ! empty( $args['powered_cache_preload_after_term_id'] ) ) {
			global $wpdb;
			$clauses['where'] .= $wpdb->prepare( ' AND t.term_id > %d', $args['powered_cache_preload_after_term_id'] );
		}
		return $clauses;
	}

	/**
	 * Keep terms with the same count in stable order between pages.
	 *
	 * @param array $clauses Term SQL clauses.
	 * @param array $taxonomies Queried taxonomies.
	 * @param array $args Term query arguments.
	 * @return array
	 */
	public function order_paged_preload_terms( array $clauses, array $taxonomies, array $args ) {
		if ( ! empty( $args['powered_cache_preload_page'] ) && 'ORDER BY tt.count' === $clauses['orderby'] ) {
			$clauses['order'] .= ', t.term_id ASC';
		}
		return $clauses;
	}

	/**
	 * Max number of posts that will preloaded
	 *
	 * @return mixed|void
	 */
	public function preload_max_post_count() {
		/**
		 * Filters preload post count
		 *
		 * @hook   powered_cache_preload_post_limit
		 *
		 * @param  {int} $limit The number of posts that will preloaded.
		 *
		 * @return {int} New value.
		 * @since  2.0
		 */
		return apply_filters( 'powered_cache_preload_post_limit', 1000 );
	}

	/**
	 * Max number of public terms that will preloaded
	 *
	 * @return mixed|void
	 */
	public function preload_max_term_count() {
		/**
		 * Filters preload term count
		 *
		 * @hook   powered_cache_preload_term_limit
		 *
		 * @param  {int} $limit The number of terms that will preloaded.
		 *
		 * @return {int} New value.
		 * @since  2.0
		 */
		return apply_filters( 'powered_cache_preload_term_limit', 100 );
	}

	/**
	 * Filters domains and URLs for resource hints of relation type
	 *
	 * @param array  $urls          URLs to print for resource hints.
	 * @param string $relation_type The relation type the URLs are printed for, e.g. 'preconnect' or 'prerender'.
	 *
	 * @return array $urls resource hints
	 * @since 2.2 "preconnect" hint split from dns prefetch
	 */
	public function dns_prefetch( $urls, $relation_type ) {
		$domains = $this->get_prefetch_dns();
		if ( $domains && is_array( $domains ) ) {
			foreach ( $domains as $domain ) {
				if ( 'dns-prefetch' === $relation_type ) {
					$domain = str_replace( [ 'http://', 'https://' ], '//', $domain );
					$urls[] = $domain;
				}
			}
		}

		return $urls;
	}

	/**
	 * Add "preconnect" hint for critical resources
	 *
	 * @param array  $urls          URLs
	 * @param string $relation_type the type of hint
	 *
	 * @return array $urls Resource list
	 * @since 2.2
	 */
	public function preconnect_resources( $urls, $relation_type ) {
		$domains = $this->get_preconnect_resources();
		if ( $domains && is_array( $domains ) ) {
			foreach ( $domains as $domain ) {
				if ( 'preconnect' === $relation_type ) {
					$parsed = wp_parse_url( $domain );
					if ( empty( $parsed['scheme'] ) ) {
						$domain = set_url_scheme( $domain );
					}

					$urls[] = $domain;
				}
			}
		}

		return $urls;
	}

	/**
	 * Print font preload hints.
	 */
	public function preload_fonts() {
		foreach ( $this->get_preload_fonts() as $font_url ) {
			printf(
				'<link rel="preload" href="%s" as="font" type="%s" crossorigin>' . "\n",
				esc_url( $font_url ),
				esc_attr( $this->get_preload_font_type( $font_url ) )
			);
		}
	}


	/**
	 *
	 * Get the list of prefetch domains
	 *
	 * @return mixed|void
	 */
	public function get_prefetch_dns() {
		$settings = \PoweredCache\Utils\get_settings();

		$prefetch_dns = preg_split( '#(\r\n|\r|\n)#', $settings['prefetch_dns'], - 1, PREG_SPLIT_NO_EMPTY );

		/**
		 * Filters Prefetched DNS list.
		 *
		 * @hook   powered_cache_prefetch_dns
		 *
		 * @param  {array} $prefetch_dns The list of prefetch domains.
		 *
		 * @return {array} New value.
		 * @since  2.0
		 */
		return apply_filters( 'powered_cache_prefetch_dns', $prefetch_dns );
	}

	/**
	 * Get the list of preconnect domains
	 *
	 * @return mixed|void
	 * @since 2.2
	 */
	public function get_preconnect_resources() {
		$settings = \PoweredCache\Utils\get_settings();

		$preconnect_resources = preg_split( '#(\r\n|\r|\n)#', $settings['preconnect_resource'], - 1, PREG_SPLIT_NO_EMPTY );

		/**
		 * Filters Preconnect  resource list.
		 *
		 * @hook   powered_cache_preconnect_resource
		 *
		 * @param  {array} $preconnect_resources The list of prefetch domains.
		 *
		 * @return {array} New value.
		 * @since  2.2
		 */
		return apply_filters( 'powered_cache_preconnect_resource', $preconnect_resources );
	}

	/**
	 * Get the list of font files that should be preloaded.
	 *
	 * @return array
	 */
	public function get_preload_fonts() {
		$settings = \PoweredCache\Utils\get_settings();

		$preload_fonts = preg_split( '#(\r\n|\r|\n)#', $settings['preload_fonts'], - 1, PREG_SPLIT_NO_EMPTY );
		$preload_fonts = is_array( $preload_fonts ) ? array_filter( array_map( [ $this, 'normalize_preload_font_url' ], $preload_fonts ) ) : [];

		/**
		 * Filters font preload URLs.
		 *
		 * @hook powered_cache_preload_fonts
		 *
		 * @param {array} $preload_fonts The list of font URLs.
		 *
		 * @return {array} New value.
		 * @since 4.0.0
		 */
		$preload_fonts = apply_filters( 'powered_cache_preload_fonts', $preload_fonts );

		return is_array( $preload_fonts ) ? array_values( array_unique( array_filter( $preload_fonts, 'is_string' ) ) ) : [];
	}

	/**
	 * Normalize one configured font URL.
	 *
	 * @param string $font_url Font URL.
	 *
	 * @return string
	 */
	private function normalize_preload_font_url( $font_url ) {
		$font_url = trim( (string) $font_url );

		if ( '' === $font_url ) {
			return '';
		}

		if ( 0 === strpos( $font_url, '//' ) ) {
			$font_url = 'https:' . $font_url;
		} elseif ( 0 === strpos( $font_url, '/' ) ) {
			// Root-relative assets belong to the origin, without a language or install path.
			$font_url = preg_replace( '#^(https?://[^/]+).*$#i', '$1', home_url( '/' ) ) . $font_url;
		} elseif ( ! preg_match( '#^https?://#i', $font_url ) ) {
			return '';
		}

		return $this->get_preload_font_type( $font_url ) ? $font_url : '';
	}

	/**
	 * Return the MIME type for a preloadable font URL.
	 *
	 * @param string $font_url Font URL.
	 *
	 * @return string
	 */
	private function get_preload_font_type( $font_url ) {
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $font_url ) : parse_url( $font_url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
		$path  = isset( $parts['path'] ) ? strtolower( $parts['path'] ) : '';

		if ( ! $path ) {
			return '';
		}

		$extension = pathinfo( $path, PATHINFO_EXTENSION );
		$types     = [
			'woff2' => 'font/woff2',
			'woff'  => 'font/woff',
			'ttf'   => 'font/ttf',
			'otf'   => 'font/otf',
		];

		return isset( $types[ $extension ] ) ? $types[ $extension ] : '';
	}


	/**
	 * Make preload request
	 *
	 * @param string   $url Target URL.
	 * @param array    $args Request arguments.
	 * @param int|null $timeout Maximum time to wait for a verified preload response.
	 *
	 * @return array|\WP_Error
	 */
	public static function preload_request( $url, $args = [], $timeout = null ) {

		/**
		 * Filters args of preload requests.
		 *
		 * @hook   powered_cache_preload_url_request_args
		 *
		 * @param  {array} $args Request defaults.
		 *
		 * @return {array} New value.
		 * @since  2.0
		 */
		$request_args = apply_filters(
			'powered_cache_preload_url_request_args',
			[
				'timeout'    => $timeout ?? 0.01,
				'blocking'   => null !== $timeout,
				'user-agent' => 'Powered Cache Preloader',
				'sslverify'  => null !== $timeout,
			]
		);

		$args        = wp_parse_args( $args, $request_args );
		$request_url = esc_url_raw( $url );
		if ( null !== $timeout ) {
			$same_origin                 = self::is_home_origin( $request_url );
			$args['blocking']           = true;
			$args['timeout']            = min( $timeout, max( 1, (float) ( $args['timeout'] ?? $timeout ) ) );
			$args['redirection']        = 0;
			$args['limit_response_size'] = 4096;
			$args['reject_unsafe_urls']  = ! $same_origin || ! empty( $args['reject_unsafe_urls'] );
			$args['sslverify']           = ! $same_origin || ( $args['sslverify'] ?? true );
		}

		/**
		 * Fires before doing preload HTTP request.
		 *
		 * @hook  powered_cache_preload_http_request
		 *
		 * @param {string} $url Preload URL.
		 * @param {array} $args Request arguments.
		 *
		 * @since 2.0
		 */
		do_action( 'powered_cache_preload_http_request', $url, $args );

		\PoweredCache\Utils\log( sprintf( 'Processing..: %s', $url ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r

		return wp_remote_get( $request_url, $args );
	}

	/**
	 * Resolve manually configured URLs against the current WordPress site.
	 *
	 * @param string $value URL or site-relative path per line.
	 * @return array
	 */
	public static function parse_additional_urls( $value ) {
		$home = rtrim( get_home_url(), '/' );
		$base = rtrim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );
		$urls = [];
		foreach ( preg_split( '/\R/', (string) $value, -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
			$line = trim( $line );
			if ( ! $line || preg_match( '/[\x00-\x20\x7f<>#]/', $line ) || false !== strpos( $line, chr( 92 ) ) ) {
				continue;
			}
			$url = '/' === $line[0] && 0 !== strpos( $line, '//' ) ? $home . $line : $line;
			if ( ! self::is_home_origin( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
				continue;
			}
			$path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
			if ( preg_match( '~(?:^|/)\.{1,2}(?:/|$)~', $path ) || false !== strpos( $path, chr( 92 ) ) || ( $base && $base !== $path && 0 !== strpos( $path, $base . '/' ) ) ) {
				continue;
			}
			$urls[ $url ] = true;
		}
		return array_keys( $urls );
	}

	/**
	 * Match the configured site origin, including its scheme and effective port.
	 *
	 * @param string $url Request URL.
	 * @return bool
	 */
	private static function is_home_origin( $url ) {
		$target = wp_parse_url( $url );
		$home   = wp_parse_url( get_home_url() );
		if ( ! isset( $target['host'], $target['scheme'], $home['host'], $home['scheme'] ) || isset( $target['user'] ) || isset( $target['pass'] ) ) {
			return false;
		}
		$scheme       = strtolower( $target['scheme'] );
		$default_port = 'https' === $scheme ? 443 : 80;

		// The configured origin may use a private address on development and intranet sites.
		return strtolower( $home['scheme'] ) === $scheme
			&& 0 === strcasecmp( $target['host'], $home['host'] )
			&& ( $target['port'] ?? $default_port ) === ( $home['port'] ?? $default_port );
	}

	/**
	 * Resolve the configured request spacing in microseconds.
	 *
	 * @param int $delay Delay in microseconds.
	 * @return int
	 */
	public static function get_request_interval( $delay ) {
		/**
		 * Filters wait time between preload requests.
		 *
		 * @hook   powered_cache_preload_request_interval
		 *
		 * @param  {int} $delay Delay time in microseconds.
		 *
		 * @return {int} New value.
		 * @since  2.0
		 */
		return absint( apply_filters( 'powered_cache_preload_request_interval', $delay ) );
	}

	/**
	 * Resolve the pause between preload requests for the configured speed, in seconds.
	 *
	 * @param array $settings Cache settings.
	 * @return float
	 */
	public static function request_interval( array $settings ) {
		$intervals = [
			'gentle'   => 2000000,
			'balanced' => 500000,
			'fast'     => 0,
		];
		$speed     = $settings['preload_speed'] ?? 'balanced';
		$delay     = 'custom' === $speed ? absint( $settings['preload_request_interval'] ?? 2 ) * 1000000 : ( $intervals[ $speed ] ?? $intervals['balanced'] );
		return self::get_request_interval( $delay ) / 1000000;
	}

	/**
	 * Wait between preload requests.
	 *
	 * @param int $delay Delay in microseconds.
	 */
	public static function wait( $delay = 500000 ) {
		$delay = self::get_request_interval( $delay );

		// Convert the delay to seconds and microseconds
		$seconds      = intdiv( $delay, 1000000 ); // Get full seconds
		$microseconds = $delay % 1000000;   // Get remaining microseconds

		// Use sleep() for full second delays
		if ( $seconds > 0 ) {
			sleep( $seconds );
		}

		// Use usleep() for remaining microseconds
		// sleeping more than 1 seconds may not be supported by the operating system with usleep
		if ( $microseconds > 0 ) {
			usleep( $microseconds );
		}
	}


	/**
	 * Get mobile user agent for preload requests
	 *
	 * @return mixed|void
	 */
	public static function mobile_user_agent() {
		/**
		 * Filters mobile agent name for mobile preload requests
		 *
		 * @hook   powered_cache_preload_mobile_user_agent
		 *
		 * @param  {string} $agent Mobile agent name.
		 *
		 * @return {string} New value.
		 * @since  2.0
		 */
		return apply_filters( 'powered_cache_preload_mobile_user_agent', 'Powered Cache Preloader mobile iPhone' );
	}

	/**
	 * Add a URL to the preload queue with optional filtering.
	 *
	 * @param string $url The URL to add to the preload queue.
	 *
	 * @since 3.4
	 */
	protected function add_url_to_preload_queue( $url ) {
		if ( $this->should_preload_url( $url ) ) {
			$this->get_preloader()->push_to_queue( $url );
			$this->queue_dirty = true;
			\PoweredCache\Utils\log( sprintf( 'URL added to preload queue    : %s', $url ) );
		}
	}

	/**
	 * Check whether a page URL is eligible before submitting it to a preload worker.
	 *
	 * @param string $url Page URL.
	 * @return bool
	 */
	public function should_preload_url( $url ) {
		if ( ! is_string( $url ) || ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );
		if ( ! isset( $parts['host'], $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), [ 'http', 'https' ], true ) ) {
			return false;
		}

		if ( ! $this->is_page_url( $parts ) ) {
			return false;
		}

		$site_id = get_current_blog_id();
		if ( ! isset( $this->rejected_uris[ $site_id ] ) ) {
			$this->rejected_uris[ $site_id ] = AdvancedCache::get_rejected_uri();
		}

		$uri = $parts['path'] ?? '/';
		if ( isset( $parts['query'] ) ) {
			$uri .= '?' . $parts['query'];
		}
		foreach ( $this->rejected_uris[ $site_id ] as $pattern ) {
			if ( 1 === preg_match( '#^(' . $pattern . ')$#', $uri ) ) {
				return false;
			}
		}

		/**
		 * Filters whether a URL should be added to the preload queue.
		 *
		 * @hook   powered_cache_preload_add_url_to_queue
		 *
		 * @param  {boolean}   $preload Whether to preload the URL. Default true.
		 * @param  {string} $url     The URL to be preloaded.
		 *
		 * @return {boolean} Whether to preload the URL.
		 * @since  3.4
		 */
		return (bool) apply_filters( 'powered_cache_preload_add_url_to_queue', true, $url );
	}

	/**
	 * Exclude feeds, REST routes and XML documents, whose cache files preloading cannot verify.
	 *
	 * Purges include these URLs, but only HTML pages are worth a preload request.
	 *
	 * @param array $parts Parsed URL.
	 * @return bool
	 */
	private function is_page_url( array $parts ) {
		parse_str( $parts['query'] ?? '', $query );
		if ( isset( $query['rest_route'] ) || isset( $query['feed'] ) ) {
			return false;
		}

		$path = strtolower( rawurldecode( $parts['path'] ?? '/' ) );
		if ( preg_match( '#\.(?:xml|xsl)$#', $path ) ) {
			return false;
		}

		$feed_base = ! empty( $GLOBALS['wp_rewrite']->feed_base ) ? $GLOBALS['wp_rewrite']->feed_base : 'feed';
		if ( preg_match( '#/' . preg_quote( strtolower( $feed_base ), '#' ) . '(?:/(?:feed|rdf|rss|rss2|atom))?/?$#', $path ) ) {
			return false;
		}

		$site_id = get_current_blog_id();
		if ( ! isset( $this->rest_paths[ $site_id ] ) ) {
			// Plain permalinks use ?rest_route=, which is handled above.
			$rest = wp_parse_url( get_rest_url() );
			$this->rest_paths[ $site_id ] = ! empty( $rest['path'] ) && empty( $rest['query'] ) ? strtolower( trailingslashit( $rest['path'] ) ) : '';
		}

		return '' === $this->rest_paths[ $site_id ] || 0 !== strpos( trailingslashit( $path ), $this->rest_paths[ $site_id ] );
	}

	/**
	 * Dispatch the preload queue if it has been modified.
	 *
	 * @return void
	 * @since 3.6
	 */
	public function dispatch_preload_queue() {
		if ( ! $this->queue_dirty ) {
			return;
		}

		if ( $this->get_preloader()->dispatch_incremental() ) {
			$this->queue_dirty = false;
			\PoweredCache\Utils\log( 'Dispatched preload queue.' );
			return;
		}

		\PoweredCache\Utils\log( 'Could not dispatch all preload URLs.' );
	}

}
