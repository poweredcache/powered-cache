<?php
/**
 * Post meta box tests.
 *
 * @package PoweredCache
 */

namespace PoweredCache;

/**
 * The meta box only appears on post types with front-end pages.
 */
class MetaBox_Tests extends TestCase {

	/**
	 * Test files loaded before each test.
	 *
	 * @var array
	 */
	protected $testFiles = array( // phpcs:ignore WordPress.NamingConventions.ValidVariableName.PropertyNotSnakeCase
		'classes/MetaBox.php',
	);

	/**
	 * The box is added for viewable post types only.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 * @dataProvider post_types
	 *
	 * @param string $post_type Edited post type.
	 * @param bool   $shown Whether the box is added.
	 */
	public function test_meta_box_is_limited_to_viewable_post_types( $post_type, $shown ) {
		\WP_Mock::userFunction( 'current_user_can', [ 'return' => true ] );
		\WP_Mock::userFunction(
			'get_post_types',
			[
				'return' => [
					'post'       => 'post',
					'attachment' => 'attachment',
					'ppp_email'  => 'ppp_email',
				],
			]
		);
		\WP_Mock::userFunction(
			'is_post_type_viewable',
			[
				'return' => static function ( $type ) {
					return 'ppp_email' !== $type;
				},
			]
		);
		\WP_Mock::userFunction( 'get_bloginfo', [ 'return' => '6.8' ] );
		\WP_Mock::userFunction( 'PoweredCache\Utils\get_settings', [ 'return' => [ 'enable_page_cache' => true ] ] );
		\WP_Mock::userFunction( 'esc_html__', [ 'return_arg' => 0 ] );
		\WP_Mock::userFunction( 'add_meta_box', [ 'times' => $shown ? 1 : 0 ] );

		( new MetaBox() )->add_meta_boxes( $post_type );
		$this->assertConditionsMet();
	}

	/**
	 * Edited post types and whether the box is added.
	 *
	 * @return array
	 */
	public function post_types() {
		return [
			'post'                   => [ 'post', true ],
			'attachment'             => [ 'attachment', false ],
			'no front-end pages'     => [ 'ppp_email', false ],
			'not public'             => [ 'acf-field-group', false ],
		];
	}
}
