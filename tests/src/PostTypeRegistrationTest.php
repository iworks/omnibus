<?php
/**
 * Port of issue #46/#51 (main-branch commit c1616eda) to the 4.0 branch:
 * the price log post type was registered with no arguments, so WordPress
 * applied rewrite => true and query_var => true and generated frontend
 * rewrite rules for a post type that has no frontend. Multilingual
 * plugins also pick up the rewrite slug as a translatable string.
 *
 * The CPT is internal storage; it must be registered with public,
 * query, rewrite, REST and export surfaces all disabled. Internal
 * WP_Query calls with post_type => iw_omnibus_price_log do not depend
 * on the post type being public.
 */

use PHPUnit\Framework\TestCase;

final class PostTypeRegistrationTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__test_options']                = array();
		$GLOBALS['__test_filters']                = array();
		$GLOBALS['__test_post_types_registered']  = array();
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/post-types/class-iworks-omnibus-post-type.php';
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/post-types/class-iworks-omnibus-post-type-price-log.php';
	}

	private function register(): void {
		$post_type = new iWorks_Omnibus_Post_Type_Price_Log();
		$post_type->register();
	}

	public function test_registers_expected_post_type_name(): void {
		$this->register();
		$this->assertArrayHasKey( 'iw_omnibus_price_log', $GLOBALS['__test_post_types_registered'] );
	}

	public function test_is_not_public(): void {
		$this->register();
		$args = $GLOBALS['__test_post_types_registered']['iw_omnibus_price_log'];
		$this->assertFalse( $args['public'], 'the price log must not be public' );
		$this->assertFalse( $args['publicly_queryable'], 'the price log must not be publicly queryable' );
		$this->assertTrue( $args['exclude_from_search'], 'the price log must be excluded from search' );
	}

	public function test_registers_no_rewrite_rules_or_query_var(): void {
		$this->register();
		$args = $GLOBALS['__test_post_types_registered']['iw_omnibus_price_log'];
		$this->assertFalse( $args['rewrite'], 'no rewrite rules may be generated' );
		$this->assertFalse( $args['query_var'], 'no query var may be registered' );
	}

	public function test_hides_admin_and_rest_surfaces(): void {
		$this->register();
		$args = $GLOBALS['__test_post_types_registered']['iw_omnibus_price_log'];
		$this->assertFalse( $args['show_ui'], 'no admin UI' );
		$this->assertFalse( $args['show_in_rest'], 'no REST exposure' );
		$this->assertFalse( $args['can_export'], 'not exportable' );
	}
}
