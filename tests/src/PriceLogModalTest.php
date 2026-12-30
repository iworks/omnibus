<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the admin-bar price-log modal: the admin bar node, the
 * modal markup/config printing, the AJAX endpoint (security gates,
 * group building, free-flavor truncation) and the log-row decoration
 * (lowest price marking, sorting, audit user resolution).
 *
 * @since 4.0.0
 */
class PriceLogModalTest extends TestCase {

	private $modal;

	protected function setUp(): void {
		$GLOBALS['__test_options']   = array();
		$GLOBALS['__test_caps']      = array();
		$GLOBALS['__test_nonces']    = array();
		$GLOBALS['__test_products']  = array();
		$GLOBALS['__test_post_types'] = array();
		$GLOBALS['__test_meta']      = array();
		$GLOBALS['__test_filters']   = array();
		$GLOBALS['__test_added_actions'] = array();
		$GLOBALS['__test_screen']    = null;
		$GLOBALS['__test_post_id']   = 0;
		$GLOBALS['__test_is_admin']  = false;
		$GLOBALS['__test_cond']      = array();
		$_GET                        = array();
		$_POST                       = array();
		unset( $GLOBALS['iworks_omnibus'] );
		$this->modal = new iworks_omnibus_price_log_modal();
	}

	/**
	 * The constructor wires the admin bar, the modal printing (admin
	 * and footer) and the AJAX endpoint.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_wires_hooks(): void {
		$added = $GLOBALS['__test_added_actions'];
		$this->assertSame( array( $this->modal, 'action_admin_bar_menu' ), $added['admin_bar_menu'][0] ?? null, 'the admin bar node is registered' );
		$this->assertArrayHasKey( 'admin_enqueue_scripts', $added );
		$this->assertArrayHasKey( 'wp_footer', $added );
		$this->assertArrayHasKey( 'wp_ajax_iworks_omnibus_get_price_log', $added );
	}

	/**
	 * user_can_manage_log(): administrators and shop managers by
	 * default, the filter can override the decision.
	 *
	 * @since 4.0.0
	 */
	public function test_user_can_manage_log(): void {
		$m = new ReflectionMethod( $this->modal, 'user_can_manage_log' );
		$GLOBALS['__test_caps']['manage_options'] = true;
		$this->assertTrue( $m->invoke( $this->modal ), 'an administrator may open the log' );
		$GLOBALS['__test_caps'] = array( 'manage_woocommerce' => true );
		$this->assertTrue( $m->invoke( $this->modal ), 'a shop manager may open the log' );
		$GLOBALS['__test_caps'] = array();
		$this->assertFalse( $m->invoke( $this->modal ), 'a subscriber may not' );
		add_filter( 'iworks/omnibus/price_log/user_can_manage', fn () => 'yes' );
		$this->assertTrue( $m->invoke( $this->modal ), 'the filter result is cast to bool' );
	}

	/**
	 * is_product_screen(): the wp-admin product edit screen and the
	 * front-end single product page qualify; everything else does not.
	 *
	 * @since 4.0.0
	 */
	public function test_is_product_screen(): void {
		$m = new ReflectionMethod( $this->modal, 'is_product_screen' );
		$GLOBALS['__test_caps']['manage_options'] = true;
		// admin product edit screen
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'post_type' => 'product', 'base' => 'post' );
		$this->assertTrue( $m->invoke( $this->modal ) );
		$GLOBALS['__test_screen'] = (object) array( 'post_type' => 'product', 'base' => 'post-new' );
		$this->assertTrue( $m->invoke( $this->modal ), 'the new-product screen qualifies' );
		// other screens
		$GLOBALS['__test_screen'] = (object) array( 'post_type' => 'product', 'base' => 'edit' );
		$this->assertFalse( $m->invoke( $this->modal ), 'the product list is not a modal screen' );
		$GLOBALS['__test_screen'] = (object) array( 'post_type' => 'page', 'base' => 'post' );
		$this->assertFalse( $m->invoke( $this->modal ), 'a non-product edit screen is not' );
		// front end
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_screen']   = null;
		$GLOBALS['__test_cond']     = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$this->assertTrue( $m->invoke( $this->modal ), 'a front-end single product qualifies' );
		$GLOBALS['__test_cond'] = array( 'is_shop' => true );
		$this->assertFalse( $m->invoke( $this->modal ), 'the shop page does not' );
		// no caps: nothing qualifies
		$GLOBALS['__test_caps'] = array();
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$this->assertFalse( $m->invoke( $this->modal ), 'caps come first' );
	}

	/**
	 * The admin bar node is added on the product edit screen with the
	 * posted product id, and skipped elsewhere.
	 *
	 * @since 4.0.0
	 */
	public function test_admin_bar_node(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'post_type' => 'product', 'base' => 'post' );
		// no capability: no node
		$GLOBALS['__test_caps'] = array();
		$bar = new WP_Admin_Bar();
		$this->modal->action_admin_bar_menu( $bar );
		$this->assertSame( array(), $bar->nodes, 'no node without caps' );
		// with caps and a post id
		$GLOBALS['__test_caps']['manage_options'] = true;
		$_GET['post'] = '5515';
		$this->modal->action_admin_bar_menu( $bar );
		$node = $bar->get_node( 'iwo-omnibus-price-log' );
		$this->assertNotNull( $node, 'the node is added' );
		$this->assertSame( 'top-secondary', $node['parent'] );
		$this->assertStringContainsString( 'Price log', $node['title'] );
		// not a product screen: no node
		$GLOBALS['__test_screen'] = (object) array( 'post_type' => 'page', 'base' => 'post' );
		$bar = new WP_Admin_Bar();
		$this->modal->action_admin_bar_menu( $bar );
		$this->assertSame( array(), $bar->nodes, 'no node off the product screen' );
		// product screen without a post id: no node
		$GLOBALS['__test_screen'] = (object) array( 'post_type' => 'product', 'base' => 'post' );
		unset( $_GET['post'] );
		$bar = new WP_Admin_Bar();
		$this->modal->action_admin_bar_menu( $bar );
		$this->assertSame( array(), $bar->nodes, 'no node without a post id' );
	}

	/**
	 * The modal markup prints on a product screen: the dialog, the
	 * styles, the free-flavor upsell dialog and the JSON config with
	 * the nonce and the post id.
	 *
	 * @since 4.0.0
	 */
	public function test_print_modal_free(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'post_type' => 'product', 'base' => 'post' );
		$_GET['post'] = '5515';
		ob_start();
		$this->modal->action_print_modal();
		$out = ob_get_clean();
		$this->assertStringContainsString( '<dialog id="omnibus-price-log-dialog">', $out, 'the modal dialog is printed' );
		$this->assertStringContainsString( '<dialog id="omnibus-exclude-pro-dialog">', $out, 'the free flavor prints the upsell dialog' );
		$this->assertStringContainsString( 'Wrong price is a Pro feature', $out );
		$this->assertStringContainsString( 'https://premium.iworks.pl/product/omnibus-pro/', $out );
		$this->assertStringContainsString( 'iwo-price-log-node', $out, 'the admin bar node styles are printed' );
		// the config JSON
		$this->assertMatchesRegularExpression( '/var config = \{.*\};/s', $out );
		preg_match( '/var config = (\{.*?\});/s', $out, $matches );
		$config = json_decode( $matches[1], true );
		$this->assertFalse( $config['pro'], 'the config reports the free flavor' );
		$this->assertSame( 5515, $config['postId'] );
		$this->assertSame( 'http://example.org/wp-admin/admin-ajax.php', $config['ajaxUrl'] );
		$this->assertSame( 'nonce-omnibus-price-log-modal', $config['nonce'] );
		$this->assertArrayHasKey( 'title', $config['i18n'] );
		$this->assertArrayHasKey( 'buy', $config['i18n'] );
	}

	/**
	 * The modal is not printed off-screen or without a post id.
	 *
	 * @since 4.0.0
	 */
	public function test_print_modal_is_conditional(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'post_type' => 'page', 'base' => 'post' );
		$_GET['post'] = '5515';
		ob_start();
		$this->modal->action_print_modal();
		$this->assertSame( '', ob_get_clean(), 'nothing prints off the product screen' );
		// product screen without a post id
		$GLOBALS['__test_screen'] = (object) array( 'post_type' => 'product', 'base' => 'post' );
		unset( $_GET['post'] );
		ob_start();
		$this->modal->action_print_modal();
		$this->assertSame( '', ob_get_clean(), 'nothing prints without a post id' );
	}

	/**
	 * The AJAX endpoint rejects a user without the capability with a
	 * 403 JSON error.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_rejects_without_capability(): void {
		$GLOBALS['__test_caps'] = array();
		try {
			$this->modal->action_wp_ajax_iworks_omnibus_get_price_log();
			$this->fail( 'expected the 403 JSON error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success );
			$this->assertSame( 403, $e->status_code );
		}
	}

	/**
	 * The AJAX endpoint dies on an invalid nonce.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_rejects_invalid_nonce(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$this->expectException( RuntimeException::class );
		$this->modal->action_wp_ajax_iworks_omnibus_get_price_log();
	}

	/**
	 * The AJAX endpoint rejects a non-product post id.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_rejects_wrong_post_type(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-price-log-modal'] = 'ok';
		$_REQUEST['nonce'] = 'ok';
		$_POST['post_id']  = '5515';
		$GLOBALS['__test_post_types'][5515] = 'page';
		try {
			$this->modal->action_wp_ajax_iworks_omnibus_get_price_log();
			$this->fail( 'expected the wrong-data JSON error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success );
			$this->assertStringContainsString( 'Wrong request data', $e->payload['message'] ?? '' );
		}
	}

	/**
	 * The AJAX endpoint rejects an unknown product.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_rejects_unknown_product(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-price-log-modal'] = 'ok';
		$_REQUEST['nonce'] = 'ok';
		$_POST['post_id']  = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		// no product object registered
		try {
			$this->modal->action_wp_ajax_iworks_omnibus_get_price_log();
			$this->fail( 'expected the wrong-data JSON error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success );
		}
	}

	/**
	 * The AJAX endpoint serves a simple product: one group with the
	 * decorated log rows, the days window and no exclude nonce in the
	 * free flavor.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_serves_simple_product_log(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-price-log-modal'] = 'ok';
		$_REQUEST['nonce'] = 'ok';
		$_POST['post_id']  = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '100', '80', true, 'simple' );
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn () => array(
				array(
					'omnibus_id'    => 1,
					'price_regular' => '100.00',
					'price_sale'    => '80.00',
					'currency'      => 'PLN',
					'days'          => 5,
					'excluded'      => 0,
				),
				array(
					'omnibus_id'    => 2,
					'price_regular' => '100.00',
					'price_sale'    => null,
					'currency'      => 'PLN',
					'days'          => 40,
					'excluded'      => 1,
					'excluded_by'   => 7,
				),
			) ),
		);
		try {
			$this->modal->action_wp_ajax_iworks_omnibus_get_price_log();
			$this->fail( 'expected the JSON success' );
		} catch ( SendJsonException $e ) {
			$this->assertTrue( $e->success );
			$this->assertSame( 30, $e->payload['days'], 'the days window defaults to 30' );
			$this->assertFalse( $e->payload['truncated'] );
			$this->assertNull( $e->payload['excludeNonce'], 'the free flavor sends no exclude nonce' );
			$this->assertCount( 1, $e->payload['groups'] );
			$rows = $e->payload['groups'][0]['rows'];
			$this->assertCount( 2, $rows );
			// sorted newest first
			$this->assertSame( 1, $rows[0]['omnibus_id'] );
			// the excluded row keeps its audit info
			$this->assertSame( 1, $rows[1]['excluded'] );
			$this->assertSame( 'admin', $rows[1]['excluded_by_login'], 'the audit user login is resolved' );
		}
	}

	/**
	 * The AJAX endpoint serves a variable product: one group per
	 * variation, titled with the variation name.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_serves_variable_product_groups(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-price-log-modal'] = 'ok';
		$_REQUEST['nonce'] = 'ok';
		$_POST['post_id']  = '5500';
		$GLOBALS['__test_post_types'][5500] = 'product';
		$variable = $this->make_product( 5500, '100', '80', true, 'variable' );
		$variable->available_variations = array( array( 'variation_id' => 5501 ) );
		$GLOBALS['__test_products'][5500] = $variable;
		get_the_title( 5501 );
		$GLOBALS['__test_titles'][5501] = 'Blue - S';
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn () => array(
				array(
					'omnibus_id'    => 1,
					'price_regular' => '100.00',
					'price_sale'    => '80.00',
					'currency'      => 'PLN',
					'days'          => 5,
					'excluded'      => 0,
				),
			) ),
		);
		try {
			$this->modal->action_wp_ajax_iworks_omnibus_get_price_log();
			$this->fail( 'expected the JSON success' );
		} catch ( SendJsonException $e ) {
			$this->assertTrue( $e->success );
			$this->assertCount( 1, $e->payload['groups'], 'one group per variation' );
			$this->assertSame( 'Blue - S', $e->payload['groups'][0]['title'] );
		}
	}

	/**
	 * The AJAX endpoint rejects an unsupported product type.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_rejects_unsupported_type(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-price-log-modal'] = 'ok';
		$_REQUEST['nonce'] = 'ok';
		$_POST['post_id']  = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '10', '5', true, 'grouped2' );
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		try {
			$this->modal->action_wp_ajax_iworks_omnibus_get_price_log();
			$this->fail( 'expected the unsupported-type JSON error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success );
			$this->assertStringContainsString( 'not supported', $e->payload['message'] ?? '' );
		}
	}

	/**
	 * get_log_rows(): the cheapest non-excluded row inside the window
	 * per currency is marked as the lowest, rows sort newest first and
	 * ties break on the higher id.
	 *
	 * @since 4.0.0
	 */
	public function test_get_log_rows_marks_lowest_and_sorts(): void {
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn () => array(
				array(
					'omnibus_id'    => 1,
					'price_regular' => '100.00',
					'price_sale'    => '90.00',
					'currency'      => 'PLN',
					'days'          => 10,
					'excluded'      => 0,
				),
				array(
					'omnibus_id'    => 2,
					'price_regular' => '100.00',
					'price_sale'    => '80.00',
					'currency'      => 'PLN',
					'days'          => 20,
					'excluded'      => 0,
				),
				array(
					'omnibus_id'    => 3,
					'price_regular' => '100.00',
					'price_sale'    => '70.00',
					'currency'      => 'USD',
					'days'          => 20,
					'excluded'      => 0,
				),
				array(
					'omnibus_id'    => 4,
					'price_regular' => '100.00',
					'price_sale'    => '10.00',
					'currency'      => 'PLN',
					'days'          => 5,
					'excluded'      => 1,
				),
			) ),
		);
		$m = new ReflectionMethod( $this->modal, 'get_log_rows' );
		$rows = $m->invoke( $this->modal, 5515 );
		$this->assertSame( array( 4, 1, 3, 2 ), array_map( fn ( $r ) => $r['omnibus_id'], $rows ), 'rows sort newest first; the same-days tie breaks on the higher id' );
		$lowest = array_filter( array_column( $rows, 'lowest' ) );
		$this->assertCount( 2, array_keys( $lowest ), 'one lowest row per currency' );
		$this->assertTrue( $rows[3]['lowest'], 'the PLN 80.00 row is the lowest' );
		$this->assertTrue( $rows[2]['lowest'], 'the USD 70.00 row is the lowest for its currency' );
		$this->assertFalse( $rows[0]['lowest'], 'the excluded cheap row never counts' );
		$this->assertFalse( $rows[1]['lowest'], 'the pricier PLN row is not' );
	}

	/**
	 * get_log_rows(): a null sale price falls back to the regular
	 * price for the lowest-price comparison.
	 *
	 * @since 4.0.0
	 */
	public function test_get_log_rows_null_sale_uses_regular(): void {
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn () => array(
				array(
					'omnibus_id'    => 1,
					'price_regular' => '50.00',
					'price_sale'    => null,
					'currency'      => 'PLN',
					'days'          => 10,
					'excluded'      => 0,
				),
				array(
					'omnibus_id'    => 2,
					'price_regular' => '100.00',
					'price_sale'    => '80.00',
					'currency'      => 'PLN',
					'days'          => 20,
					'excluded'      => 0,
				),
			) ),
		);
		$m = new ReflectionMethod( $this->modal, 'get_log_rows' );
		$rows = $m->invoke( $this->modal, 5515 );
		$this->assertTrue( $rows[0]['lowest'], 'the 50.00 regular-price row is the lowest' );
		$this->assertFalse( $rows[1]['lowest'] );
	}

	/**
	 * get_log_rows(): rows outside the days window are never marked as
	 * the lowest.
	 *
	 * @since 4.0.0
	 */
	public function test_get_log_rows_ignores_rows_outside_window(): void {
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn () => array(
				array(
					'omnibus_id'    => 1,
					'price_regular' => '10.00',
					'price_sale'    => '5.00',
					'currency'      => 'PLN',
					'days'          => 200,
					'excluded'      => 0,
				),
			) ),
		);
		$m = new ReflectionMethod( $this->modal, 'get_log_rows' );
		$rows = $m->invoke( $this->modal, 5515 );
		$this->assertFalse( $rows[0]['lowest'], 'a 200-day-old row is outside the 30-day window' );
	}

	/**
	 * The tie-break: same days value, the higher omnibus_id sorts
	 * first.
	 *
	 * @since 4.0.0
	 */
	public function test_get_log_rows_tie_breaks_on_id(): void {
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn () => array(
				array(
					'omnibus_id'    => 1,
					'price_regular' => '100.00',
					'price_sale'    => '90.00',
					'currency'      => 'PLN',
					'days'          => 10,
					'excluded'      => 0,
				),
				array(
					'omnibus_id'    => 2,
					'price_regular' => '100.00',
					'price_sale'    => '90.00',
					'currency'      => 'PLN',
					'days'          => 10,
					'excluded'      => 0,
				),
			) ),
		);
		$m = new ReflectionMethod( $this->modal, 'get_log_rows' );
		$rows = $m->invoke( $this->modal, 5515 );
		$this->assertSame( 2, $rows[0]['omnibus_id'], 'the higher id comes first on a tie' );
	}

	/**
	 * The Pro flavor prints the exclusion dialog from the renderer
	 * instead of the upsell dialog, and the config reports pro.
	 *
	 * @since 4.0.0
	 */
	public function test_print_modal_pro(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return true;
			}
		};
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'post_type' => 'product', 'base' => 'post' );
		$_GET['post'] = '5515';
		ob_start();
		$this->modal->action_print_modal();
		$out = ob_get_clean();
		$this->assertStringContainsString( '<dialog id="omnibus-exclude-dialog">', $out, 'the exclusion dialog is printed' );
		$this->assertStringContainsString( 'Why is this price wrong?', $out, 'the renderer dialog content is present' );
		$this->assertStringNotContainsString( 'Wrong price is a Pro feature', $out, 'no upsell in the Pro flavor' );
		preg_match( '/var config = (\{.*?\});/s', $out, $matches );
		$config = json_decode( $matches[1], true );
		$this->assertTrue( $config['pro'], 'the config reports the Pro flavor' );
	}

	/**
	 * The free flavor truncates groups with more than 10 rows and
	 * flags the payload.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_truncates_long_groups_in_free(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-price-log-modal'] = 'ok';
		$_REQUEST['nonce'] = 'ok';
		$_POST['post_id']  = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '100', '80', true, 'simple' );
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		$rows = array();
		for ( $i = 1; $i <= 13; $i++ ) {
			$rows[] = array(
				'omnibus_id'    => $i,
				'price_regular' => '100.00',
				'price_sale'    => '80.00',
				'currency'      => 'PLN',
				'days'          => $i,
				'excluded'      => 0,
			);
		}
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn () => $rows ),
		);
		try {
			$this->modal->action_wp_ajax_iworks_omnibus_get_price_log();
			$this->fail( 'expected the JSON success' );
		} catch ( SendJsonException $e ) {
			$this->assertTrue( $e->success );
			$this->assertTrue( $e->payload['truncated'], 'the payload is flagged' );
			$this->assertCount( 10, $e->payload['groups'][0]['rows'], 'only the 10 most recent rows are served' );
		}
	}

	/**
	 * A product fake with variation support.
	 *
	 * @since 4.0.0
	 */
	private function make_product( $id, $regular = '100', $sale = '80', $on_sale = true, $type = 'simple' ) {
		return new class( $id, $regular, $sale, $on_sale, $type ) extends FakeProduct {
			public $available_variations = array();
			public function __construct( $id, $regular, $sale, $on_sale, $type ) {
				parent::__construct( $id, $regular, $sale, $on_sale );
				$this->type = $type;
			}
			public function get_available_variations() {
				return $this->available_variations;
			}
		};
	}

	/**
	 * get_log_rows() stamps every row with the human origin label:
	 * the declared integration, "(unknown)" for null.
	 *
	 * @since 4.0.0
	 */
	public function test_get_log_rows_carries_origin_label(): void {
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn () => array(
				array(
					'omnibus_id'    => 1,
					'price_regular' => '100.00',
					'price_sale'    => null,
					'currency'      => 'PLN',
					'days'          => 10,
					'excluded'      => 0,
					'origin'        => 'woocommerce',
				),
				array(
					'omnibus_id'    => 2,
					'price_regular' => '100.00',
					'price_sale'    => null,
					'currency'      => 'PLN',
					'days'          => 20,
					'excluded'      => 0,
				),
			) ),
		);
		$m    = new ReflectionMethod( $this->modal, 'get_log_rows' );
		$rows = $m->invoke( $this->modal, 5515 );
		$this->assertSame( 'WooCommerce', $rows[0]['origin_label'], 'the declared origin gets its label' );
		$this->assertSame( '(unknown)', $rows[1]['origin_label'], 'a missing origin shows as (unknown)' );
	}
}
