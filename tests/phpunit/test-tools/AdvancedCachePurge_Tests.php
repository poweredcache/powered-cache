<?php
/**
 * Advanced cache purge tests.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

/**
 * Advanced cache purge test case.
 */
class AdvancedCachePurge_Tests extends TestCase {

	/**
	 * Test files loaded before each test.
	 *
	 * @var array
	 */
	protected $testFiles = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
		'classes/AdvancedCache.php',
		'utils.php',
	);

	/**
	 * It purges a published post when an editor updates it without changing status.
	 */
	public function test_published_post_update_triggers_purge() {
		$cache = new class() extends AdvancedCache {
			/**
			 * Purged post IDs.
			 *
			 * @var array
			 */
			public $purged_post_ids = array();

			/**
			 * Record the post that would be purged.
			 *
			 * @param int $post_id Post ID.
			 */
			public function purge_post( $post_id ) {
				$this->purged_post_ids[] = $post_id;
			}
		};

		$cache->purge_on_post_update( 'publish', 'publish', (object) array( 'ID' => 42 ) );

		$this->assertSame( array( 42 ), $cache->purged_post_ids );
	}

	/**
	 * Use the original URL for both trash and hard deletes through the common purge path.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider removal_paths
	 * @param bool   $trashed Whether WordPress changes the post status or directly deletes it.
	 * @param bool   $async Whether page cache purging is asynchronous.
	 * @param string $url Original permalink of the post.
	 */
	public function test_removing_published_content_purges_its_original_urls( $trashed, $async, $url = 'https://example.test/post/' ) {
		$post              = \Mockery::namedMock( 'WP_Post' );
		$post->ID          = 42;
		$post->post_status = 'publish';
		$post->post_type   = 'post';
		$home              = 'https://example.test/';
		$related           = array_values( array_unique( [ strtok( $url, '?' ), $home ] ) );
		$urls              = array_values( array_unique( array_merge( $related, [ $url ] ) ) );
		\WP_Mock::userFunction( 'get_current_blog_id', [ 'return' => 3 ] );
		\WP_Mock::userFunction(
			'get_post',
			[
				'args'   => [ 42 ],
				'times'  => $trashed ? 2 : 1,
				'return' => $post,
			]
		);
		\WP_Mock::userFunction( 'wp_is_post_autosave', [ 'return' => false ] );
		\WP_Mock::userFunction( 'wp_is_post_revision', [ 'return' => false ] );
		\WP_Mock::userFunction(
			'is_post_type_viewable',
			[
				'args'   => [ 'post' ],
				'return' => true,
			]
		);
		\WP_Mock::userFunction(
			'PoweredCache\Utils\get_post_related_urls',
			[
				'args'   => [ 42 ],
				'times'  => 1,
				'return' => $related,
			]
		);
		\WP_Mock::userFunction(
			'PoweredCache\Utils\get_post_cache_urls',
			[
				'args'   => [ 42 ],
				'times'  => 1,
				'return' => [ $url ],
			]
		);
		foreach ( $urls as $purged_url ) {
			\WP_Mock::userFunction(
				'PoweredCache\Utils\delete_page_cache',
				[
					'args'   => [ $purged_url ],
					'times'  => $async ? 0 : 1,
					'return' => true,
				]
			);
		}
		\WP_Mock::expectAction( 'powered_cache_advanced_cache_purge_post', 42, $urls, $urls, [ $url ] );

		$discarded = [];
		$queue = \Patchwork\redefine(
			Async\IncrementalPreloadQueue::class . '::remove_urls',
			static function ( $urls ) use ( &$discarded ) {
				$discarded = $urls;
			}
		);

		try {
			$cache = new AdvancedCache();
			$settings = new \ReflectionProperty( AdvancedCache::class, 'settings' );
			$purger_property = new \ReflectionProperty( AdvancedCache::class, 'cache_purger' );
			if ( PHP_VERSION_ID < 80100 ) {
				$settings->setAccessible( true );
				$purger_property->setAccessible( true );
			}
			$settings->setValue( $cache, [ 'async_cache_cleaning' => $async ] );
			if ( $async ) {
				$purger = \Mockery::mock( Async\CachePurger::class );
				$purger->shouldReceive( 'push_to_queue' )->with(
					[
						'call' => 'delete_page_cache',
						'urls' => $urls,
					]
				)->once();
				$purger->shouldReceive( 'save' )->once()->andReturnSelf();
				$purger->shouldReceive( 'dispatch' )->once();
				$purger_property->setValue( $cache, $purger );
			}

			$cache->remember_removed_post( 42 );
			if ( $trashed ) {
				$post->post_status = 'trash';
				$cache->purge_on_post_update( 'trash', 'publish', $post );
			} else {
				$cache->purge_saved_post_urls( 42 );
			}
			$this->assertSame( [ $url ], $discarded );
			$this->assertConditionsMet();
		} finally {
			\Patchwork\restore( $queue );
		}
	}

	/**
	 * Published-content removal paths.
	 *
	 * @return array
	 */
	public function removal_paths() {
		return [
			'trash'                  => [ true, false ],
			'permanent delete'       => [ false, false ],
			'trash with async purge' => [ true, true ],
			'delete with async purge' => [ false, true ],
			'plain permalink'         => [ false, false, 'https://example.test/?p=42' ],
			'language query'          => [ true, false, 'https://example.test/post/?lang=fr' ],
		];
	}

	/**
	 * A change to a post also invalidates the archives of its term's parents.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_related_urls_include_parent_term_archives() {
		$permalink = 'https://example.test/product/';
		$home      = 'https://example.test/';
		$term      = (object) [
			'term_id' => 4,
			'slug'    => 'child',
		];
		$taxonomy  = (object) [
			'public'       => true,
			'name'         => 'product_cat',
			'show_in_rest' => false,
		];
		$parent    = \Mockery::namedMock( 'WP_Term' );
		$parent->slug = 'parent';

		\WP_Mock::userFunction( 'get_post_status', [ 'return' => 'publish' ] );
		\WP_Mock::userFunction( 'get_post', [ 'return' => (object) [ 'post_date' => '' ] ] );
		\WP_Mock::userFunction( 'get_post_type', [ 'return' => 'product' ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_post_cache_urls', [ 'return' => [ $permalink ] ] );
		\WP_Mock::userFunction( 'get_object_taxonomies', [ 'return' => [ $taxonomy ] ] );
		\WP_Mock::userFunction( 'get_the_terms', [ 'return' => [ $term ] ] );
		\WP_Mock::userFunction( 'is_wp_error', [ 'return' => false ] );
		\WP_Mock::userFunction( 'is_taxonomy_hierarchical', [ 'return' => true ] );
		\WP_Mock::userFunction( 'get_ancestors', [ 'return' => [ 3 ] ] );
		\WP_Mock::userFunction( 'get_term', [ 'return' => $parent ] );
		\WP_Mock::userFunction(
			'get_term_link',
			[
				'return' => static function ( $slug ) {
					return 'https://example.test/category/' . $slug . '/';
				},
			]
		);
		\WP_Mock::userFunction( 'get_post_type_archive_link', [ 'return' => 'https://example.test/shop/' ] );
		\WP_Mock::userFunction( 'get_post_type_archive_feed_link', [ 'return' => 'https://example.test/shop/feed/' ] );
		\WP_Mock::userFunction( 'home_url', [ 'return' => $home ] );
		\WP_Mock::userFunction( 'get_option', [ 'return' => 'posts' ] );

		$this->assertContains( 'https://example.test/category/parent/', Utils\get_post_related_urls( 42 ) );
	}

	/**
	 * It ignores the last-updated timestamp change WordPress makes after post saves.
	 */
	public function test_site_timestamp_update_does_not_trigger_purge() {
		\WP_Mock::userFunction( 'switch_to_blog', array( 'times' => 0 ) );
		\WP_Mock::userFunction( 'restore_current_blog', array( 'times' => 0 ) );

		$old_site               = $this->get_site_data();
		$new_site               = clone $old_site;
		$new_site->last_updated = '2026-10-20 09:18:24';

		$cache = new AdvancedCache();
		$cache->purge_on_site_update( $new_site, $old_site );

		$this->assertConditionsMet();
	}

	/**
	 * It detects site changes that can affect cached URLs or availability.
	 */
	public function test_cache_relevant_site_update_is_detected() {
		$cache = new class() extends AdvancedCache {
			/**
			 * Expose the site update check for testing.
			 *
			 * @param object $new_site New site object.
			 * @param object $old_site Old site object.
			 *
			 * @return bool
			 */
			public function update_affects_cache( $new_site, $old_site ) {
				return $this->site_update_affects_cache( $new_site, $old_site );
			}
		};

		$old_site         = $this->get_site_data();
		$new_site         = clone $old_site;
		$new_site->domain = 'new.example.com';

		$this->assertTrue( $cache->update_affects_cache( $new_site, $old_site ) );
	}

	/**
	 * Return representative multisite data.
	 *
	 * @return object
	 */
	private function get_site_data() {
		return (object) array(
			'id'           => 68,
			'site_id'      => 1,
			'domain'       => 'example.com',
			'path'         => '/',
			'registered'   => '2020-01-01 00:00:00',
			'last_updated' => '2026-10-20 09:00:00',
			'public'       => 1,
			'archived'     => 0,
			'mature'       => 0,
			'spam'         => 0,
			'deleted'      => 0,
			'lang_id'      => 0,
		);
	}
}
