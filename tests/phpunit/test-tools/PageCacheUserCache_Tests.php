<?php
/**
 * Tests for how the page cache drop-in separates logged-in users.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

/**
 * Page cache drop-in user cache tests.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class PageCacheUserCache_Tests extends TestCase {

	const COOKIE = 'boss|1893456000|sessiontoken|hmac';

	/**
	 * Load the drop-in functions. A POST request returns before anything is served.
	 */
	public function setUp(): void {
		parent::setUp();

		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', '/tmp/' );
		}

		$_SERVER['REQUEST_URI']           = '/board-minutes/';
		$_SERVER['REQUEST_METHOD']        = 'POST';
		$_SERVER['QUERY_STRING']          = '';
		$_COOKIE                          = [];
		$GLOBALS['powered_cache_options'] = [
			'loggedin_user_cache' => true,
			'gzip_compression'    => false,
		];

		\WP_Mock::userFunction( 'is_ssl', [ 'return' => false ] );

		require_once PROJECT . 'dropins/page-cache.php';
	}

	/**
	 * Knowing the username must not be enough to work out the file name.
	 */
	public function test_file_name_depends_on_the_whole_cookie() {
		$_COOKIE = [ 'wordpress_logged_in_abc' => self::COOKIE ];
		$real    = powered_cache_index_file();

		$_COOKIE = [ 'wordpress_logged_in_x' => 'boss|1|x|y' ];
		$forged  = powered_cache_index_file();

		$this->assertNotSame( $real, $forged );
		$this->assertStringNotContainsString( 'boss', $real );
		// The server rules that deny direct access match on "-user_".
		$this->assertMatchesRegularExpression( '/^index-user_[a-f0-9]{40}\.html$/', $real );
	}

	/**
	 * The same login session keeps using its cached copy.
	 */
	public function test_file_name_is_stable_for_a_session() {
		$_COOKIE = [ 'wordpress_logged_in_abc' => self::COOKIE ];

		$this->assertSame( powered_cache_index_file(), powered_cache_index_file() );
	}

	/**
	 * Cookie values must not reach the file path.
	 */
	public function test_cookie_cannot_change_the_cache_path() {
		$_COOKIE = [ 'wordpress_logged_in_x' => 'a/../../../uploads/pwn|1|x|y' ];

		$this->assertMatchesRegularExpression( '/^index-user_[a-f0-9]{40}\.html$/', powered_cache_index_file() );
	}

	/**
	 * Switching accounts changes the file even if another site's login cookie comes first.
	 */
	public function test_all_logged_in_cookies_are_part_of_the_file_name() {
		$_COOKIE = [
			'wordpress_logged_in_other' => 'someone|1893456000|token|hmac',
			'wordpress_logged_in_abc'   => self::COOKIE,
		];
		$boss    = powered_cache_index_file();

		$_COOKIE['wordpress_logged_in_abc'] = 'alice|1893456000|token2|hmac2';

		$this->assertNotSame( $boss, powered_cache_index_file() );
	}

	/**
	 * An array cookie is not a login.
	 */
	public function test_array_cookie_is_ignored() {
		$_COOKIE = [ 'wordpress_logged_in_x' => [ 'boss' ] ];

		$this->assertFalse( powered_cache_get_user_cookie() );
	}
}
