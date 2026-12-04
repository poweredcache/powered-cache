<?php
/**
 * Preloader tests.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

/**
 * Preloader test case.
 */
class Preloader_Tests extends TestCase {

	/**
	 * Test files loaded before each test.
	 *
	 * @var array
	 */
	protected $testFiles = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
		'constants.php',
		'classes/SettingsSchema.php',
		'classes/SettingsRepository.php',
		'utils.php',
		'classes/Preloader.php',
	);

	/**
	 * Full preload can read beyond the old post cap while honoring an explicit limit.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_paged_full_preload_uses_the_explicit_post_limit_only_when_set() {
		$filter_installed = false;
		\WP_Mock::userFunction(
			'has_filter',
			[
				'args'   => [ 'powered_cache_preload_post_limit' ],
				'return' => static function () use ( &$filter_installed ) {
					return $filter_installed ? 10 : false;
				},
			]
		);
		\WP_Mock::onFilter( 'powered_cache_preload_post_limit' )->with( 1000 )->reply( 1025 );
		\WP_Mock::userFunction( 'get_post_types', [ 'return' => [ 'post' ] ] );
		\WP_Mock::userFunction( 'is_post_type_viewable', [ 'return' => true ] );
		\WP_Mock::userFunction( 'esc_sql', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );

		$wpdb = \Mockery::mock();
		$wpdb->posts = 'wp_posts';
		foreach ( [ 50, 25 ] as $limit ) {
			$wpdb->shouldReceive( 'prepare' )->once()->with( \Mockery::type( 'string' ), 1200, 0, $limit )->andReturn( 'query-' . $limit );
			$wpdb->shouldReceive( 'get_col' )->once()->with( 'query-' . $limit )->andReturn( [] );
		}

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$preloader = new Preloader();
			$preloader->prepare_public_posts_page( 1000, 50, 1200, true );
			$filter_installed = true;
			$preloader->prepare_public_posts_page( 1000, 50, 1200, true );
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * The estimate counts the same sources and limits as discovery: capped runs stop at 1,000 posts and
	 * 100 archives with posts per taxonomy, and uncapped runs count every post and every archive that has posts.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_estimate_follows_the_discovery_limits() {
		\WP_Mock::userFunction( 'has_filter', [ 'return' => false ] );
		\WP_Mock::userFunction( 'get_home_url', [ 'return' => 'https://example.test' ] );
		\WP_Mock::userFunction( 'home_url', [ 'return' => 'https://example.test' ] );
		\WP_Mock::userFunction( 'trailingslashit', [ 'return' => 'https://example.test/' ] );
		\WP_Mock::userFunction(
			'wp_parse_url',
			[
				'return' => static function ( ...$args ) {
					return parse_url( ...$args ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url
				},
			]
		);
		\WP_Mock::userFunction( 'get_option', [ 'return' => 0 ] );
		\WP_Mock::userFunction( 'get_post_types', [ 'return' => [ 'post', 'page' ] ] );
		\WP_Mock::userFunction( 'is_post_type_viewable', [ 'return' => true ] );
		\WP_Mock::userFunction( 'get_taxonomies', [ 'return' => [ 'category', 'post_tag' ] ] );
		\WP_Mock::userFunction( 'is_taxonomy_viewable', [ 'return' => true ] );
		$terms = [
			'category' => [ 16, 4 ],
			'post_tag' => [ 1100, 150 ],
		];
		\WP_Mock::userFunction(
			'wp_count_terms',
			[
				'return' => static function ( $args ) use ( $terms ) {
					return (string) $terms[ $args['taxonomy'] ][ $args['hide_empty'] ? 1 : 0 ];
				},
			]
		);

		$wpdb        = \Mockery::mock();
		$wpdb->posts = 'wp_posts';
		$wpdb->shouldReceive( 'prepare' )->with( \Mockery::type( 'string' ), [ 'post', 'page' ] )->andReturn( 'count-query' );
		$wpdb->shouldReceive( 'get_var' )->with( 'count-query' )->andReturn( '1637' );

		$previous_db     = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$preloader = new Preloader();
			$settings  = [
				'preload_homepage'        => true,
				'preload_additional_urls' => "/contact/\n/about/",
				'preload_public_posts'    => true,
				'preload_public_tax'      => true,
			];
			// Homepage, 2 additional URLs, 1,000 posts, the 4 categories and 100 of the 150 tags that have posts.
			$this->assertSame( 1107, $preloader->estimate_full_preload( $settings, false ) );
			// Homepage, 2 additional URLs, 1,637 posts and every category and tag that has posts.
			$this->assertSame( 1794, $preloader->estimate_full_preload( $settings, true ) );
			$this->assertSame( 0, $preloader->estimate_full_preload( [], true ) );
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * Capped preloads pick the archives with the most posts, not the least used or empty ones.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_capped_term_preload_picks_the_archives_with_the_most_posts() {
		$query = null;
		\WP_Mock::userFunction(
			'get_terms',
			[
				'return' => static function ( $taxonomy, $args ) use ( &$query ) {
					$query = $args;
					return [];
				},
			]
		);
		\WP_Mock::userFunction( 'add_filter' );
		\WP_Mock::userFunction( 'remove_filter' );
		\WP_Mock::userFunction(
			'absint',
			[
				'return' => static function ( $value ) {
					return abs( (int) $value );
				},
			]
		);

		( new Preloader() )->prepare_preload_taxonomy_urls( 'post_tag', 0, 50 );

		$this->assertTrue( $query['hide_empty'] );
		$this->assertSame( 'count', $query['orderby'] );
		$this->assertSame( 'DESC', $query['order'] );
		$this->assertSame( 50, $query['number'] );
	}

	/**
	 * Public post types and taxonomies without front-end pages are not discovered, since they only return 404s.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_discovery_skips_types_without_front_end_pages() {
		\WP_Mock::userFunction(
			'get_post_types',
			[
				'return' => [
					'post'      => 'post',
					'ppp_email' => 'ppp_email',
				],
			]
		);
		\WP_Mock::userFunction(
			'is_post_type_viewable',
			[
				'return' => static function ( $type ) {
					return 'post' === $type;
				},
			]
		);
		\WP_Mock::userFunction(
			'get_taxonomies',
			[
				'return' => [
					'category'    => 'category',
					'ppp_channel' => 'ppp_channel',
				],
			]
		);
		\WP_Mock::userFunction(
			'is_taxonomy_viewable',
			[
				'return' => static function ( $taxonomy ) {
					return 'category' === $taxonomy;
				},
			]
		);
		\WP_Mock::userFunction( 'has_filter', [ 'return' => false ] );
		\WP_Mock::userFunction( 'esc_sql', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );

		$wpdb = \Mockery::mock();
		$wpdb->posts = 'wp_posts';
		$wpdb->shouldReceive( 'prepare' )->once()->with(
			\Mockery::on(
				static function ( $sql ) {
					return false !== strpos( $sql, "post_type IN ( 'post' )" );
				}
			),
			0,
			1000,
			50
		)->andReturn( 'query' );
		$wpdb->shouldReceive( 'get_col' )->once()->with( 'query' )->andReturn( [] );

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;
		try {
			$preloader = new Preloader();
			$preloader->prepare_public_posts_page( 1000, 50, 0, true );
			$this->assertSame( [ 'category' => 'category' ], $preloader->get_preload_taxonomies() );
			$this->assertConditionsMet();
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}

	/**
	 * The complete 4.0 list reaches populate_preload_queue_urls in one call, so a callback can replace it.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_full_list_is_filtered_once() {
		$preloader = \Mockery::mock( Preloader::class )->makePartial();
		$preloader->shouldReceive( 'prepare_preload_home_urls' )->once()->andReturn( [ 'https://example.test/' ] );
		$preloader->shouldReceive( 'prepare_public_posts_urls' )->once()->andReturn( [ 'https://example.test/a/', 'https://example.test/b/' ] );
		$preloader->shouldReceive( 'get_preload_taxonomies' )->once()->andReturn( [ 'category' => 'category' ] );
		$preloader->shouldReceive( 'prepare_preload_taxonomy_urls' )->once()->with( 'category' )->andReturn( [ 'https://example.test/category/news/' ] );
		\WP_Mock::onFilter( 'populate_preload_queue_urls' )
			->with( [ 'https://example.test/', 'https://example.test/a/', 'https://example.test/b/', 'https://example.test/category/news/' ], 'de' )
			->reply( [ 'https://example.test/' ] );

		$this->assertSame(
			[ 'https://example.test/' ],
			$preloader->prepare_full_list(
				[
					'preload_homepage'     => true,
					'preload_public_posts' => true,
					'preload_public_tax'   => true,
				],
				'de'
			)
		);
	}

	/**
	 * The admin request queues preparation and redirects without discovering any URLs.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider manual_preload_queue_statuses
	 *
	 * @param bool $already_queued Whether an action already exists for the language.
	 * @param int  $action_id      Action Scheduler enqueue result.
	 * @param bool $has_referrer   Whether the admin request has a referrer.
	 */
	public function test_admin_preload_redirects_after_scheduling( $already_queued, $action_id, $has_referrer ) {
		$referrer   = $has_referrer ? 'https://example.test/wp-admin/' : false;
		$fallback   = 'https://example.test/wp-admin/admin.php?page=powered-cache';
		$return_url = $has_referrer ? $referrer : $fallback;
		$status     = $already_queued || $action_id ? 'start_preload' : 'start_preload_err_queue';
		$expected   = $return_url . ( $has_referrer ? '?' : '&' ) . 'pc_action=' . $status;
		$_GET       = [
			'_wpnonce'  => 'test-nonce',
			'lang_code' => 'es',
		];

		\WP_Mock::userFunction( 'wp_unslash', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'sanitize_text_field', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'sanitize_key', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'wp_verify_nonce', [ 'return' => true ] );
		\WP_Mock::userFunction( 'current_user_can', [ 'return' => true ] );
		\WP_Mock::userFunction( 'wp_get_referer', [ 'return' => $referrer ] );
		\WP_Mock::userFunction( 'admin_url', [ 'return' => $fallback ] );
		\WP_Mock::userFunction(
			'as_has_scheduled_action',
			[
				'args'   => [ 'powered_cache_prepare_manual_preload', [ 'es' ], 'powered-cache' ],
				'return' => $already_queued,
			]
		);
		\WP_Mock::userFunction(
			'as_enqueue_async_action',
			[
				'times'  => $already_queued ? 0 : 1,
				'args'   => [ 'powered_cache_prepare_manual_preload', [ 'es' ], 'powered-cache', false, 19 ],
				'return' => $action_id,
			]
		);
		\WP_Mock::userFunction(
			'add_query_arg',
			[
				'args'   => [ 'pc_action', $status, $return_url ],
				'return' => $expected,
			]
		);
		\WP_Mock::userFunction(
			'wp_safe_redirect',
			[
				'times'  => 1,
				'args'   => [ $expected ],
				'return' => static function () {
					throw new \RuntimeException( 'Redirected' );
				},
			]
		);

		$preloader = \Mockery::mock( Preloader::class )->makePartial();
		$preloader->shouldNotReceive( 'setup_preload_queue' );
		$this->expectExceptionMessage( 'Redirected' );
		$preloader->start_preload();
	}

	/**
	 * Manual preload scheduling outcomes.
	 *
	 * @return array
	 */
	public function manual_preload_queue_statuses() {
		return [
			'queued'         => [ false, 17, true ],
			'already queued' => [ true, 0, true ],
			'queue failed'   => [ false, 0, false ],
		];
	}

	/**
	 * Manual preload retains the selected language when automatic preload is disabled.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_scheduled_manual_preload_preserves_selected_language() {
		\WP_Mock::userFunction(
			'PoweredCache\Utils\get_settings',
			[
				'return' => [
					'enable_page_cache' => true,
					'enable_cache_preload' => false,
				],
			]
		);
		\WP_Mock::userFunction( 'sanitize_key', [ 'return_arg' => 0 ] );
		$start = \Patchwork\redefine(
			Async\FullPreload::class . '::start',
			function ( $language, $automatic = false ) {
				$this->assertSame( 'es', $language );
				$this->assertFalse( $automatic );
				return true;
			}
		);

		$preloader = new Preloader();
		\WP_Mock::expectActionAdded( 'powered_cache_prepare_manual_preload', [ $preloader, 'run_scheduled_preload' ] );
		\WP_Mock::expectActionAdded( 'admin_post_powered_cache_preload_cache', [ $preloader, 'start_preload' ] );
		$preloader->setup();
		$preloader->run_scheduled_preload( 'es' );
		\Patchwork\restore( $start );
		$this->assertConditionsMet();
	}

	/**
	 * Full flush wakes preload after the cache directory is removed.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider flush_modes
	 *
	 * @param bool $async Whether a background purge worker runs the flush.
	 */
	public function test_full_flush_rebuilds_preload_after_removal( $async ) {
		$settings = [
			'enable_cache_preload' => true,
			'enable_page_cache' => true,
		];
		$removed  = false;
		$enqueued = false;
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => $settings ] );
		\WP_Mock::userFunction(
			'PoweredCache\Utils\remove_dir',
			[
				'times'  => 1,
				'return' => static function () use ( &$removed ) {
					$removed = true;
				},
			]
		);
		$start = \Patchwork\redefine(
			Async\FullPreload::class . '::start',
			function ( $language, $automatic ) use ( &$removed, &$enqueued ) {
				$this->assertTrue( $removed );
				$this->assertSame( '', $language );
				$this->assertTrue( $automatic );
				$enqueued = true;
				return true;
			}
		);
		$preloader = new Preloader();
		\WP_Mock::expectActionAdded( 'powered_cache_full_purge_completed', [ $preloader, 'setup_preload_queue' ] );
		\WP_Mock::expectActionAdded( 'powered_cache_clean_site_cache_dir', [ $preloader, 'setup_preload_queue' ] );
		\WP_Mock::expectActionNotAdded( 'powered_cache_flushed', [ $preloader, 'setup_preload_queue' ] );
		$preloader->setup();
		\WP_Mock::onAction( 'powered_cache_full_purge_completed' )->with( null )->perform( [ $preloader, 'setup_preload_queue' ] );

		if ( $async ) {
			( new Async\CachePurger() )->process_scheduled_item( [ 'call' => 'powered_cache_flush' ] );
		} else {
			require_once PROJECT . 'admin/dashboard.php';
			\WP_Mock::userFunction( 'delete_transient', [ 'return' => true ] );
			Admin\Dashboard\purge_all_cache( [ 'async_cache_cleaning' => false ] );
		}
		\Patchwork\restore( $start );
		$this->assertTrue( $enqueued );
		$this->assertConditionsMet();
	}

	/**
	 * Flush entry points.
	 *
	 * @return array
	 */
	public function flush_modes() {
		return [
			'synchronous'  => [ false ],
			'asynchronous' => [ true ],
		];
	}

	/**
	 * Generic flush callers keep their existing behavior.
	 */
	public function test_generic_flush_does_not_rebuild_the_preload_queue() {
		\WP_Mock::userFunction( 'PoweredCache\Utils\remove_dir', [ 'times' => 1 ] );
		\WP_Mock::expectAction( 'powered_cache_flushed' );
		\WP_Mock::onAction( 'powered_cache_full_purge_completed' )->with( null )->perform(
			function () {
				$this->fail( 'Generic flush should not rebuild the preload queue.' );
			}
		);

		Utils\powered_cache_flush();
		$this->assertConditionsMet();
	}

	/**
	 * Purge-triggered preload uses the same path and query exclusions as page caching.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_queue_skips_rejected_request_uris() {
		\WP_Mock::userFunction( 'get_post_status', [ 'return' => 'publish' ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => [ 'rejected_uri' => '/private/*' ] ] );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 1 ] );
		\WP_Mock::userFunction( 'get_permalink', [ 'return' => false ] );
		\WP_Mock::userFunction( 'get_rest_url', [ 'return' => 'https://example.test/wp-json/' ] );
		\WP_Mock::userFunction( 'trailingslashit', [ 'return' => static function ( $value ) {
			return rtrim( $value, '/' ) . '/';
		} ] );
		\WP_Mock::userFunction(
			'wp_parse_url',
			[
				'return' => static function ( $url ) {
					return parse_url( $url );
				},
			]
		);

		$preloader = new Preloader();
		$queue     = \Mockery::mock( Async\CachePreloader::class );
		$queue->shouldReceive( 'push_to_queue' )->with( 'https://example.test/public/' )->once();
		$queue->shouldReceive( 'push_to_queue' )->with( 'https://example.test/feed-reader/' )->once();
		$property = new \ReflectionProperty( Preloader::class, 'cache_preloader' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( $preloader, $queue );

		$preloader->add_purged_urls_to_preload_queue(
			123,
			[
				'https://example.test/private/page/?view=1',
				'https://example.test/public/',
				// Purges include feeds and REST routes, whose cache files preloading cannot verify.
				'https://example.test/feed/',
				'https://example.test/feed/rss2/',
				'https://example.test/category/news/feed',
				'https://example.test/?feed=rss2',
				'https://example.test/wp-json/wp/v2/posts/4303/',
				'https://example.test/?rest_route=/wp/v2/posts',
				'https://example.test/sitemap.xml',
				'https://example.test/feed-reader/',
			]
		);
		$this->assertConditionsMet();
	}

	/**
	 * Full runs can observe response status with a bounded and validated request.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider preload_request_origins
	 *
	 * @param string $url Request URL.
	 * @param bool   $validate Whether to apply WordPress safe URL validation.
	 */
	public function test_full_preload_http_request_is_bounded( $url, $validate ) {
		\WP_Mock::userFunction( 'get_home_url', [ 'return' => 'http://dev.test:8081' ] );
		\WP_Mock::userFunction( 'wp_parse_url', [ 'return' => static function ( $value ) {
			return parse_url( $value );
		} ] );
		\WP_Mock::userFunction( 'esc_url_raw', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\log' );
		\WP_Mock::userFunction( 'wp_parse_args', [ 'return' => static function ( $args, $defaults ) {
			return array_replace( $defaults, $args );
		} ] );
		\WP_Mock::userFunction( 'wp_remote_get', [ 'return' => function ( $target, $args ) use ( $url, $validate ) {
			$this->assertSame( $url, $target );
			$this->assertTrue( $args['blocking'] );
			$this->assertEquals( 2, $args['timeout'] );
			$this->assertSame( 0, $args['redirection'] );
			$this->assertSame( 4096, $args['limit_response_size'] );
			$this->assertSame( $validate, $args['reject_unsafe_urls'] );
			$this->assertTrue( $args['sslverify'] );
			return [ 'response' => [ 'code' => 503 ] ];
		} ] );
		$this->assertSame( [ 'response' => [ 'code' => 503 ] ], Preloader::preload_request( $url, [ 'timeout' => 30 ], 2 ) );
		$this->assertConditionsMet();
	}

	/**
	 * Full preload request origin cases.
	 *
	 * @return array
	 */
	public function preload_request_origins() {
		return [
			'configured local origin' => [ 'http://dev.test:8081/page', false ],
			'different port'          => [ 'http://dev.test:8082/page', true ],
			'different host'          => [ 'https://translated.test/page', true ],
			'URL credentials'         => [ 'http://user:pass@dev.test:8081/page', true ],
		];
	}

	/**
	 * Expired pages are queued even while other preload work is pending, so they are not lost.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_expiry_sweeps_queue_pages_while_preload_is_busy() {
		\WP_Mock::userFunction( 'PoweredCache\Utils\site_cache_dir', [ 'return' => '/cache/' ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\permalink_structure_has_trailingslash', [ 'return' => false ] );
		\WP_Mock::userFunction( 'get_site_url', [ 'return' => 'https://example.test' ] );
		\WP_Mock::userFunction(
			'trailingslashit',
			[
				'args'   => [ 'https://example.test' ],
				'return' => 'https://example.test/',
			]
		);

		$queue = \Mockery::mock( Async\CachePreloader::class );
		$queue->shouldReceive( 'is_process_running' )->never();
		$queue->shouldReceive( 'push_to_queue' )->with( 'https://example.test/post' )->once();
		$preloader = \Mockery::mock( Preloader::class )->makePartial();
		$preloader->shouldReceive( 'should_preload_url' )->once()->with( 'https://example.test/post' )->andReturn( true );
		$property = new \ReflectionProperty( Preloader::class, 'cache_preloader' );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( $preloader, $queue );

		$preloader->add_expired_urls_to_preload_queue( [ '/cache/post/index.html', '/cache/post/meta.php' ] );
		$this->assertConditionsMet();
	}

	/**
	 * It skips configured WooCommerce URLs with either pretty or plain permalinks.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_woocommerce_excludes_configured_dynamic_pages() {
		require_once PROJECT . 'compat/plugins/woocommerce.php';
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 1 ] );
		\WP_Mock::userFunction(
			'wc_get_page_id',
			[
				'return' => static function ( $page ) {
					return [
						'cart' => 42,
						'checkout' => 54,
						'myaccount' => 63,
					][ $page ];
				},
			]
		);
		\WP_Mock::userFunction(
			'get_permalink',
			[
				'return' => static function ( $id ) {
					return 42 === $id ? 'https://example.test/store/basket/' : 'https://example.test/?page_id=' . $id;
				},
			]
		);
		\WP_Mock::userFunction(
			'wp_parse_url',
			[
				'return' => static function ( $url ) {
					return parse_url( $url );
				},
			]
		);
		$this->assertFalse( Compat\WooCommerce\exclude_dynamic_pages_from_preload( true, 'https://example.test/store/basket/?utm_source=test' ) );
		$this->assertFalse( Compat\WooCommerce\exclude_dynamic_pages_from_preload( true, 'https://example.test/?checkout_token=test&page_id=54' ) );
		$this->assertFalse( Compat\WooCommerce\exclude_dynamic_pages_from_preload( true, 'https://example.test/?page_id=63' ) );
		$this->assertTrue( Compat\WooCommerce\exclude_dynamic_pages_from_preload( true, 'https://example.test/?page_id=55' ) );
	}

	/**
	 * It normalizes configured font preload URLs and rejects unsafe values.
	 */
	public function test_get_preload_fonts_normalizes_safe_font_urls() {
		global $is_apache;

		$is_apache = false;

		$this->mock_preload_font_settings();

		\WP_Mock::userFunction(
			'home_url',
			array(
				'return' => function ( $path ) {
					return 'https://example.test' . $path;
				},
			)
		);

		$expected = array(
			'https://cdn.example.test/fonts/app.woff2',
			'https://example.test/wp-content/uploads/local.woff',
			'https://static.example.test/font.otf?ver=1',
		);

		\WP_Mock::onFilter( 'powered_cache_preload_fonts' )->with( $expected )->reply( $expected );

		$preloader = new Preloader();

		$this->assertSame( $expected, $preloader->get_preload_fonts() );

		unset( $GLOBALS['is_apache'] );
	}

	/**
	 * It prints preload hints with the correct font MIME types.
	 */
	public function test_preload_fonts_prints_link_tags() {
		global $is_apache;

		$is_apache = false;

		$this->mock_preload_font_settings();

		\WP_Mock::userFunction(
			'home_url',
			array(
				'return' => function ( $path ) {
					return 'https://example.test' . $path;
				},
			)
		);

		\WP_Mock::userFunction(
			'esc_url',
			array(
				'return_arg' => 0,
			)
		);

		\WP_Mock::userFunction(
			'esc_attr',
			array(
				'return_arg' => 0,
			)
		);

		$expected = array(
			'https://cdn.example.test/fonts/app.woff2',
			'https://example.test/wp-content/uploads/local.woff',
			'https://static.example.test/font.otf?ver=1',
		);

		\WP_Mock::onFilter( 'powered_cache_preload_fonts' )->with( $expected )->reply( $expected );

		$preloader = new Preloader();

		ob_start();
		$preloader->preload_fonts();
		$output = ob_get_clean();

		$this->assertStringContainsString( '<link rel="preload" href="https://cdn.example.test/fonts/app.woff2" as="font" type="font/woff2" crossorigin>', $output );
		$this->assertStringContainsString( '<link rel="preload" href="https://example.test/wp-content/uploads/local.woff" as="font" type="font/woff" crossorigin>', $output );
		$this->assertStringContainsString( '<link rel="preload" href="https://static.example.test/font.otf?ver=1" as="font" type="font/otf" crossorigin>', $output );
		$this->assertStringNotContainsString( 'javascript:', $output );
		$this->assertStringNotContainsString( 'readme.txt', $output );

		unset( $GLOBALS['is_apache'] );
	}

	/**
	 * Post invalidations use the full related list and keep the legacy event as a fallback.
	 *
	 * @dataProvider deferred_preload_paths
	 *
	 * @param bool $store_available Whether pending URLs can be written.
	 */
	public function test_deferred_preload_queue_uses_the_available_store( $store_available ) {
		$permalink    = 'https://example.test/post/';
		$home         = 'https://example.test/';
		$category     = 'https://example.test/category/news/';
		$related_urls = $store_available ? [ $category, $home ] : [];
		$expected     = $store_available ? [ $permalink, $category, $home ] : [ $permalink, $home ];

		\WP_Mock::userFunction( 'get_permalink', [ 'args' => [ 123 ], 'return' => $permalink ] );
		\WP_Mock::userFunction(
			'PoweredCache\Utils\get_post_cache_urls',
			[
				'args'   => [ 123 ],
				'times'  => $store_available ? 0 : 1,
				'return' => [ $permalink ],
			]
		);
		\WP_Mock::userFunction(
			'wp_schedule_single_event',
			[
				'times' => $store_available ? 0 : 1,
				'args'  => [
					\Mockery::on(
						static function ( $timestamp ) {
							return is_int( $timestamp ) && $timestamp >= time() && $timestamp <= time() + 20;
						}
					),
					Constants\DEFERRED_PRELOAD_QUEUE_CRON_NAME,
					[
						'post_id'   => 123,
						'urls'      => $expected,
						'post_urls' => [ $permalink ],
					],
				],
			]
		);

		$queue = \Patchwork\redefine(
			Async\IncrementalPreloadQueue::class . '::enqueue',
			function ( $urls ) use ( $expected, $store_available ) {
				$this->assertSame( $expected, $urls );
				return $store_available ? [] : $urls;
			}
		);
		try {
			$preloader = \Mockery::mock( Preloader::class )->makePartial();
			$preloader->shouldReceive( 'should_preload_url' )->times( count( $expected ) )->andReturn( true );
			$preloader->deferred_preload_queue( 123, [ $home ], $related_urls );
			$this->assertConditionsMet();
		} finally {
			\Patchwork\restore( $queue );
		}
	}

	/**
	 * Discard the removed post even when WordPress still has its permalink cached.
	 */
	public function test_removed_post_does_not_enter_incremental_preload() {
		$removed = 'https://example.test/deleted/';
		$home = 'https://example.test/';
		\WP_Mock::userFunction( 'get_permalink', [ 'times' => 0 ] );
		\WP_Mock::userFunction(
			'get_post_status',
			[
				'args'   => [ 123 ],
				'return' => false,
			]
		);

		$queue = \Patchwork\redefine(
			Async\IncrementalPreloadQueue::class . '::enqueue',
			function ( $urls ) use ( $home ) {
				$this->assertSame( [ $home ], $urls );
				return [];
			}
		);
		try {
			$preloader = \Mockery::mock( Preloader::class )->makePartial();
			$preloader->shouldReceive( 'should_preload_url' )->once()->with( $home )->andReturn( true );
			$preloader->deferred_preload_queue( 123, [ $removed, $home ], [ $removed, $home ], [ $removed ] );
			$preloader->shouldAllowMockingProtectedMethods();
			$preloader->shouldReceive( 'add_url_to_preload_queue' )->once()->with( $home );
			$preloader->add_purged_urls_to_preload_queue( 123, [ $removed, $home ], [ $removed ] );
			$this->assertConditionsMet();
		} finally {
			\Patchwork\restore( $queue );
		}
	}

	/**
	 * A legacy cron event can still warm related pages when the post becomes a draft.
	 */
	public function test_legacy_deferred_preload_only_warms_related_urls_for_a_draft() {
		$permalink = 'https://example.test/?p=123';
		$home      = 'https://example.test/';
		$archive   = 'https://example.test/category/news/';

		\WP_Mock::userFunction( 'get_post_status', [ 'args' => [ 123 ], 'return' => 'draft' ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_post_cache_urls', [ 'args' => [ 123 ], 'return' => [ $permalink ] ] );

		$preloader = \Mockery::mock( Preloader::class )->makePartial()->shouldAllowMockingProtectedMethods();
		$preloader->shouldReceive( 'add_url_to_preload_queue' )->once()->with( $home );
		$preloader->shouldReceive( 'add_url_to_preload_queue' )->once()->with( $archive );

		$preloader->add_purged_urls_to_preload_queue( 123, [ $permalink, $home, $archive ] );
		$this->assertConditionsMet();
	}

	/**
	 * Partial preload storage paths.
	 *
	 * @return array
	 */
	public function deferred_preload_paths() {
		return [
			'pending URL table'  => [ true ],
			'legacy cron event' => [ false ],
		];
	}

	/**
	 * Root-relative fonts use the current origin, including mapped domains and ports.
	 *
	 * @dataProvider font_origin_provider
	 *
	 * @param string $home_url Language-specific home URL.
	 * @param string $origin   Expected asset origin.
	 */
	public function test_root_relative_font_ignores_language_and_install_paths( $home_url, $origin ) {
		$this->mock_preload_font_settings();
		\WP_Mock::userFunction(
			'home_url',
			array(
				'args'   => array( '/' ),
				'return' => $home_url,
			)
		);

		$preloader = new Preloader();
		$fonts     = $preloader->get_preload_fonts();

		$this->assertContains( $origin . '/wp-content/uploads/local.woff', $fonts );
		$this->assertContains( 'https://cdn.example.test/fonts/app.woff2', $fonts );
	}

	/**
	 * Language and WordPress installation paths must not prefix root-relative assets.
	 *
	 * @return array
	 */
	public function font_origin_provider() {
		return array(
			'directory language' => array( 'https://example.test/es/', 'https://example.test' ),
			'subdirectory'       => array( 'https://example.test/blog/es/', 'https://example.test' ),
			'mapped domain'      => array( 'https://es.example.test/', 'https://es.example.test' ),
			'custom port'        => array( 'http://example.test:8080/es/', 'http://example.test:8080' ),
		);
	}

	/**
	 * Mock stored settings with representative font preload values.
	 */
	private function mock_preload_font_settings() {
		\WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $option, $default = array() ) {
					if ( \PoweredCache\Constants\SETTING_OPTION !== $option ) {
						return $default;
					}

					return array(
						'preload_fonts' => implode(
							"\n",
							array(
								'https://cdn.example.test/fonts/app.woff2',
								'/wp-content/uploads/local.woff',
								'//static.example.test/font.otf?ver=1',
								'javascript:alert(1)',
								'https://example.test/readme.txt',
							)
						),
					);
				},
			)
		);
	}

	/**
	 * Each speed maps to a pause between requests, and Custom uses the saved seconds.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider request_intervals
	 *
	 * @param array $settings Cache settings.
	 * @param float $expected Expected pause in seconds.
	 */
	public function test_request_interval_follows_the_speed( array $settings, $expected ) {
		\WP_Mock::userFunction(
			'absint',
			[
				'return' => static function ( $value ) {
					return abs( (int) $value );
				},
			]
		);

		$this->assertEquals( $expected, Preloader::request_interval( $settings ) );
	}

	/**
	 * Speeds and their pause in seconds.
	 *
	 * @return array
	 */
	public function request_intervals() {
		return [
			'default'         => [ [], 0.5 ],
			'gentle'          => [ [ 'preload_speed' => 'gentle' ], 2.0 ],
			'fast'            => [ [ 'preload_speed' => 'fast' ], 0.0 ],
			'custom'          => [ [ 'preload_speed' => 'custom', 'preload_request_interval' => 10 ], 10.0 ],
			'custom, unset'   => [ [ 'preload_speed' => 'custom' ], 2.0 ],
			'unknown speed'   => [ [ 'preload_speed' => 'turbo' ], 0.5 ],
			'ignored seconds' => [ [ 'preload_speed' => 'fast', 'preload_request_interval' => 10 ], 0.0 ],
		];
	}
}
