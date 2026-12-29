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
	 * A visitor without a cookie must not pick up an older shared header file.
	 */
	public function test_metadata_follows_the_cookie_variant() {
		$GLOBALS['powered_cache_vary_cookies'] = [ 'language' ];

		$default = powered_cache_meta_file( powered_cache_index_file() );
		$this->assertNotSame( 'meta.php', $default );

		$_COOKIE['language'] = 'fr';
		$french              = powered_cache_meta_file( powered_cache_index_file() );
		$this->assertNotSame( $default, $french );

		$_COOKIE['language'] = 'de';
		$this->assertNotSame( $french, powered_cache_meta_file( powered_cache_index_file() ) );

		unset( $_COOKIE['language'] );
		$this->assertSame( $default, powered_cache_meta_file( powered_cache_index_file() ) );
	}

	/**
	 * Logged-in and mobile copies must not overwrite the headers of the public copy.
	 */
	public function test_metadata_follows_user_and_mobile_variants() {
		$GLOBALS['powered_cache_vary_cookies'] = [];

		$public = powered_cache_meta_file( powered_cache_index_file() );

		$_COOKIE = [ 'wordpress_logged_in_abc' => self::COOKIE ];
		$user    = powered_cache_meta_file( powered_cache_index_file() );
		$_COOKIE = [];

		$GLOBALS['powered_cache_options']['cache_mobile']               = true;
		$GLOBALS['powered_cache_options']['cache_mobile_separate_file'] = true;
		$GLOBALS['powered_cache_mobile_browsers']                       = 'iPhone';
		$GLOBALS['powered_cache_mobile_prefixes']                       = 'w3c';
		$_SERVER['HTTP_USER_AGENT']                                     = 'Mozilla/5.0 (iPhone)';
		$mobile = powered_cache_meta_file( powered_cache_index_file() );

		$this->assertCount( 3, array_unique( [ $public, $user, $mobile ] ) );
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

	/**
	 * Pages of an expired session are not served from the cache.
	 *
	 * @dataProvider login_cookies
	 * @param array $cookies Request cookies.
	 * @param bool  $expected Whether the login is expired.
	 */
	public function test_recognizes_expired_login_cookies( $cookies, $expected ) {
		$_COOKIE = $cookies;

		$this->assertSame( $expected, powered_cache_has_expired_user_cookie() );
	}

	/**
	 * Login cookies.
	 *
	 * @return array
	 */
	public function login_cookies() {
		$valid   = 'boss|' . ( time() + 3600 ) . '|sessiontoken|hmac';
		$expired = 'boss|' . ( time() - 3600 ) . '|sessiontoken|hmac';

		return [
			'no cookie'                    => [ [], false ],
			'valid login'                  => [ [ 'wordpress_logged_in_abc' => $valid ], false ],
			'expired login'                => [ [ 'wordpress_logged_in_abc' => $expired ], true ],
			'expired login after a valid'  => [ [ 'wordpress_logged_in_x' => $valid, 'wordpress_logged_in_abc' => $expired ], true ],
			'custom cookie format'         => [ [ 'wordpress_logged_in_abc' => 'custom-token' ], false ],
			'array cookie'                 => [ [ 'wordpress_logged_in_abc' => [ $expired ] ], false ],
			'expired value, other cookie'  => [ [ 'something_else' => $expired ], false ],
		];
	}

	/**
	 * Pages are stored only when the cache file belongs to the visitor WordPress recognized.
	 *
	 * @dataProvider visitors
	 * @param bool $user_cache Logged-in User Cache setting.
	 * @param bool $has_cookie Whether the request has a logged-in cookie.
	 * @param bool $logged_in Whether WordPress accepted the login.
	 * @param bool $is_rest Whether this is a REST API request.
	 * @param bool $expected Whether the page can be stored.
	 */
	public function test_stores_only_pages_that_match_the_visitor( $user_cache, $has_cookie, $logged_in, $is_rest, $expected ) {
		$GLOBALS['powered_cache_options']['loggedin_user_cache'] = $user_cache;

		$_COOKIE = $has_cookie ? [ 'wordpress_logged_in_abc' => self::COOKIE ] : [];
		\WP_Mock::userFunction( 'is_user_logged_in', [ 'return' => $logged_in ] );
		if ( $is_rest ) {
			define( 'REST_REQUEST', true );
		}

		$this->assertSame( $expected, powered_cache_can_store_for_current_user() );
	}

	/**
	 * Responses marked as private are recognized.
	 *
	 * @dataProvider response_headers
	 * @param array $headers Response headers.
	 * @param bool  $expected Whether the response is private.
	 */
	public function test_recognizes_private_responses( $headers, $expected ) {
		$this->assertSame( $expected, powered_cache_has_private_header( $headers ) );
	}

	/**
	 * Logging out deletes every copy of that session and nothing else.
	 *
	 * @dataProvider logout_requests
	 * @param bool $user_cache Logged-in User Cache setting.
	 * @param bool $logged_in Whether WordPress accepted the login.
	 * @param bool $deleted Whether the copies of the session are deleted.
	 */
	public function test_logout_deletes_the_copies_of_the_session( $user_cache, $logged_in, $deleted ) {
		require_once PROJECT . 'utils.php';
		require_once PROJECT . 'classes/AdvancedCache.php';

		$GLOBALS['powered_cache_vary_cookies'] = [ 'language' ];

		$dir = sys_get_temp_dir() . '/powered-cache-logout-' . uniqid() . '/';
		mkdir( $dir . 'example.org/board-minutes/only-boss', 0777, true );
		mkdir( $dir . 'sub.example.org' );

		$names   = function ( $cookies ) {
			$_COOKIE = $cookies;
			return [ powered_cache_index_file(), powered_cache_index_file( 'application/json' ), powered_cache_meta_file( powered_cache_index_file() ) ];
		};
		$boss    = [ 'wordpress_logged_in_abc' => self::COOKIE ];
		$session = array_merge( $names( $boss ), $names( $boss + [ 'language' => 'fr' ] ) );
		$others  = array_merge( $names( [] ), $names( [ 'wordpress_logged_in_abc' => 'boss|1893456000|othertoken|hmac' ] ) );

		foreach ( [ 'example.org/', 'example.org/board-minutes/', 'sub.example.org/' ] as $path ) {
			foreach ( array_merge( $session, $others ) as $name ) {
				touch( $dir . $path . $name );
			}
		}
		touch( $dir . 'example.org/board-minutes/only-boss/' . $session[0] );

		\WP_Mock::userFunction( 'PoweredCache\Utils\get_page_cache_dir', [ 'return' => $dir ] );
		\WP_Mock::userFunction( 'is_user_logged_in', [ 'return' => $logged_in ] );

		$cache    = new AdvancedCache();
		$settings = new \ReflectionProperty( AdvancedCache::class, 'settings' );
		if ( PHP_VERSION_ID < 80100 ) {
			$settings->setAccessible( true );
		}
		$settings->setValue( $cache, [ 'loggedin_user_cache' => $user_cache ] );

		$_COOKIE = $boss;
		$cache->purge_user_cache_on_logout();

		foreach ( [ 'example.org/', 'example.org/board-minutes/', 'sub.example.org/' ] as $path ) {
			foreach ( $session as $name ) {
				$this->assertSame( ! $deleted, file_exists( $dir . $path . $name ) );
			}
			foreach ( $others as $name ) {
				$this->assertFileExists( $dir . $path . $name );
			}
		}
		$this->assertSame( ! $deleted, is_dir( $dir . 'example.org/board-minutes/only-boss' ) );

		\PoweredCache\Utils\remove_dir( $dir );
	}

	/**
	 * Requests that clear the login cookies.
	 *
	 * @return array
	 */
	public function logout_requests() {
		return [
			'logout'                          => [ true, true, true ],
			'invalid cookie on login page'    => [ true, false, false ],
			'logout with the user cache off'  => [ false, true, false ],
		];
	}

	/**
	 * Response headers.
	 *
	 * @return array
	 */
	public function response_headers() {
		return [
			'WooCommerce cart'     => [ [ 'Content-Type: application/json', 'Cache-Control: no-store' ], true ],
			'WordPress no-cache'   => [ [ 'cache-control: no-cache, must-revalidate, max-age=0, no-store, private' ], true ],
			'public response'      => [ [ 'Cache-Control: public, max-age=600' ], false ],
			'no cache header'      => [ [ 'Content-Type: application/json', 'X-Note: no-store' ], false ],
			'revalidation allowed' => [ [ 'Cache-Control: no-cache' ], false ],
		];
	}

	/**
	 * Visitor types.
	 *
	 * @return array
	 */
	public function visitors() {
		return [
			'anonymous visitor'                         => [ false, false, false, false, true ],
			'anonymous visitor, user cache on'          => [ true, false, false, false, true ],
			'logged-in user, user cache on'             => [ true, true, true, false, true ],
			'forged or expired cookie'                  => [ true, true, false, false, false ],
			'login without a cookie'                    => [ false, false, true, false, false ],
			'login without a cookie, user cache on'     => [ true, false, true, false, false ],
			'anonymous REST request'                    => [ false, false, false, true, true ],
			'REST request with an application password' => [ false, false, true, true, false ],
			'REST request with a cookie and nonce'      => [ true, true, true, true, false ],
		];
	}
}
