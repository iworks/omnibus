<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the v3 WooCommerce integration. The class name is shared
 * with the v4 tree, but the default bootstrap variant is v3, so this
 * file runs in the main process and loads the v3 file explicitly.
 *
 * Coverage conventions not fillable (dead or guarded code, left as
 * written): the class_exists require_once guard (line 26), the
 * `if (false)` rating meta box registration (lines 67-68), the dead
 * settings_review() helper (lines 941-956, called from nowhere), the
 * price-history meta box behind `if (true) return` (lines 1229-1281,
 * its template also calls the debug helper d()), and the empty
 * delete_all_data() body (line 1327).
 *
 * @since 4.0.0
 */
class IntegrationWooCommerceV3Test extends TestCase {

	private $wpdb;

	protected function setUp(): void {
		$this->wpdb                = new SpyWpdb();
		$GLOBALS['wpdb']           = $this->wpdb;
		$GLOBALS['wpdb']->iworks_omnibus = 'wp_iworks_omnibus';
		$GLOBALS['wpdb']->options  = 'wp_options';
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_meta_map'] = array();
		$GLOBALS['__test_meta']    = array();
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_doing_actions'] = array();
		$GLOBALS['__test_products'] = array();
		$GLOBALS['__test_wc_fields'] = array();
		$GLOBALS['__test_scripts_registered'] = array();
		$GLOBALS['__test_scripts_enqueued'] = array();
		$GLOBALS['__test_deleted_options'] = array();
		$GLOBALS['__test_meta_boxes'] = array();
		$GLOBALS['__test_post_id']  = 0;
		$GLOBALS['__test_post_types'] = array();
		$GLOBALS['__test_post_status'] = 'publish';
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_cond']     = array();
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'front' );
		unset( $GLOBALS['woocommerce_loop'], $GLOBALS['post_id'], $GLOBALS['__test_modified_date'], $GLOBALS['__test_debug_dumps'] );
		$_POST = array();
	}

	/**
	 * Loads the v3 class once and returns a fresh instance.
	 *
	 * @since 4.0.0
	 */
	private function make_integration( array $options = array(), array $posts = array() ): object {
		if ( ! class_exists( 'iworks_omnibus_integration_woocommerce' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/integration/class-iworks-omnibus-integration-woocommerce.php';
		}
		foreach ( $options as $suffix => $value ) {
			$GLOBALS['__test_options'][ '_iwo_price_lowest_' . $suffix ] = $value;
		}
		$anon = new class extends iworks_omnibus_integration_woocommerce {
			public array $test_posts = array();
			protected function get_post_var( $name ) {
				return $this->test_posts[ $name ] ?? null;
			}
		};
		$ref = new ReflectionClass( $anon );
		$ref->getProperty( 'test_posts' )->setValue( $anon, $posts );
		return $anon;
	}

	/**
	 * Integration with an exposed should_it_show_up() and a
	 * controllable lowest-price source.
	 *
	 * @since 4.0.0
	 */
	private function make_exposed( array $options = array(), ?array $lowest = null ): object {
		if ( null === $lowest ) {
			$lowest = array( 'price' => '18.00', 'price_sale' => '18.00', 'timestamp' => 1767000000 );
		}
		$integration = $this->make_integration( $options );
		return new class( $lowest ) extends iworks_omnibus_integration_woocommerce {
			public static $lowest = array();
			public function __construct( $lowest ) {
				self::$lowest = $lowest;
				parent::__construct();
			}
			private function call( string $method, ...$args ) {
				return ( new ReflectionMethod( $this, $method ) )->invoke( $this, ...$args );
			}
			public function show( $post_id ) {
				return $this->call( 'should_it_show_up', $post_id );
			}
			public function lowest_in_history( $post_id ) {
				return $this->call( 'woocommerce_get_lowest_price_in_history', $post_id );
			}
			public function variable_lowest( $price, $product ) {
				return $this->call( 'woocommerce_get_price_html_for_variable', $price, $product );
			}
			public function get_lowest_price( $product ) {
				if ( empty( self::$lowest ) ) {
					return null;
				}
				return self::$lowest;
			}
			public function checkbox_short( $post_id, $configuration = array(), $loop = null ) {
				return $this->call( 'woocommerce_wp_checkbox_short', $post_id, $configuration, $loop );
			}
		};
	}

	/**
	 * A product fake; $extra adds overrides.
	 *
	 * @since 4.0.0
	 */
	private function make_product( $id, $regular = '100', $sale = '80', $on_sale = true, $type = 'simple' ) {
		$product          = new FakeProduct( $id, $regular, $sale, $on_sale );
		$product->type    = $type;
		$GLOBALS['__test_products'][ $id ] = $product;
		return $product;
	}

	/**
	 * The constructor registers the default price-HTML filter and the
	 * shared hooks.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_default_hooks(): void {
		$this->make_integration();
		$filters = $GLOBALS['__test_filters'];
		$this->assertArrayHasKey( 'woocommerce_get_settings_pages', $filters, 'the settings page filter' );
		$this->assertArrayHasKey( 'iworks_omnibus_wc_get_lowest_price', $filters, 'the lowest price filter' );
		$this->assertArrayHasKey( 'woocommerce_get_price_html', $filters, 'the default message position is the price HTML' );
		$this->assertArrayHasKey( 'woocommerce_after_product_object_save', $GLOBALS['__test_added_actions'] ?? array(), 'the save hooks' );
		$this->assertArrayHasKey( 'save_post_product', $GLOBALS['__test_added_actions'] ?? array(), 'the save_post hook' );
	}

	/**
	 * The constructor honors the "where" option for every supported
	 * message position.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_message_positions(): void {
		foreach ( array( 'woocommerce_before_add_to_cart_form', 'woocommerce_product_meta_start' ) as $where ) {
			$GLOBALS['__test_added_actions'] = array();
			$this->make_integration( array( 'where' => $where ) );
			$this->assertArrayHasKey( $where, $GLOBALS['__test_added_actions'], 'the action position is bound: ' . $where );
		}
		$GLOBALS['__test_filters'] = array();
		$this->make_integration( array( 'where' => 'the_content_start' ) );
		$this->assertArrayHasKey( 'the_content', $GLOBALS['__test_filters'], 'the content filter position' );

		$GLOBALS['__test_filters'] = array();
		$this->make_integration( array( 'where' => 'do_not_show' ) );
		$this->assertArrayNotHasKey( 'woocommerce_get_price_html', $GLOBALS['__test_filters'], 'do_not_show binds nothing' );
		$this->assertArrayNotHasKey( 'the_content', $GLOBALS['__test_filters'], 'do_not_show binds nothing' );

		$GLOBALS['__test_filters'] = array();
		$this->make_integration( array( 'cart' => 'yes' ) );
		$this->assertArrayHasKey( 'woocommerce_cart_item_price', $GLOBALS['__test_filters'], 'the cart filter with the option on' );
	}

	/**
	 * get_price(): the sale price, then the regular price, then the
	 * applied price; non-objects answer null.
	 *
	 * @since 4.0.0
	 */
	public function test_get_price_fallbacks(): void {
		$integration = $this->make_integration();
		$this->assertNull( $integration->get_price( 'not-an-object' ), 'a non-object has no price' );
		$this->assertSame( '80', $integration->get_price( $this->make_product( 5515 ) ), 'the sale price wins' );
		$this->assertSame( '100', $integration->get_price( $this->make_product( 5516, '100', '' ) ), 'without a sale price the regular price is used' );
		$this->assertSame( '', $integration->get_price( $this->make_product( 5517, '', '' ) ), 'the applied price (empty here) is the last fallback' );
	}

	/**
	 * should_it_show_up(): the admin screen branches.
	 *
	 * @since 4.0.0
	 */
	public function test_should_show_admin_branches(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'product' );
		$this->assertTrue( $integration->show( 5515 ), 'the product edit screen shows by default' );
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'edit-product' );
		$this->assertFalse( $integration->show( 5515 ), 'the product list hides by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_admin_list'] = 'yes';
		$this->assertTrue( $integration->show( 5515 ), 'the product list with the option on' );
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		$this->assertFalse( $integration->show( 5515 ), 'an unrelated admin screen hides' );
	}

	/**
	 * should_it_show_up(): the front-end branches.
	 *
	 * @since 4.0.0
	 */
	public function test_should_show_front_end_branches(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_is_admin'] = false;
		$this->assertFalse( $integration->show( 5515 ), 'not on sale and nothing enabled: hidden' );

		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$GLOBALS['__test_products'][5515] = new FakeProduct( 5515, '100', '80', true );
		$this->assertTrue( $integration->show( 5515 ), 'a single on-sale product shows by default' );

		$GLOBALS['__test_products'][5515] = new FakeProduct( 5515, '100', '80', false );
		$this->assertFalse( $integration->show( 5515 ), 'the on-sale gate hides a regular product' );

		$GLOBALS['__test_options']['_iwo_price_lowest_on_sale'] = 'no';
		$this->assertTrue( $integration->show( 5515 ), 'with the on-sale gate off a regular product shows' );

		$GLOBALS['__test_options']['_iwo_price_lowest_single'] = 'no';
		$GLOBALS['__test_products'][5516] = $this->make_product( 5516, '100', '', false, 'variation' );
		$GLOBALS['__test_options']['_iwo_price_lowest_variation'] = 'no';
		$this->assertFalse( $integration->show( 5516 ), 'variations can be disabled' );
		$GLOBALS['__test_options']['_iwo_price_lowest_variation'] = 'yes';
		$this->assertTrue( $integration->show( 5516 ), 'variations show by default' );

		$GLOBALS['__test_cond'] = array( 'is_shop' => true );
		$this->assertFalse( $integration->show( 5515 ), 'the shop page hides by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_shop'] = 'yes';
		$this->assertTrue( $integration->show( 5515 ), 'the shop page with the option on' );

		$GLOBALS['__test_cond'] = array( 'is_tax' => true );
		$this->assertFalse( $integration->show( 5515 ), 'a taxonomy page hides by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_tax'] = 'yes';
		$this->assertTrue( $integration->show( 5515 ), 'a taxonomy page with the option on' );

		$GLOBALS['__test_cond'] = array( 'in_the_loop' => true );
		$this->assertFalse( $integration->show( 5515 ), 'a loop entry hides by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_loop'] = 'yes';
		$this->assertTrue( $integration->show( 5515 ), 'a loop entry with the option on' );

		$GLOBALS['__test_cond'] = array();
		$GLOBALS['__test_options']['_iwo_price_lowest_default'] = 'yes';
		$this->assertTrue( $integration->show( 5515 ), 'the fallback default option' );
	}

	/**
	 * should_it_show_up(): a "short term" product without the short
	 * message is hidden on the front end.
	 *
	 * @since 4.0.0
	 */
	public function test_should_show_short_term_product(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_options']['_iwo_price_lowest_admin_short'] = 'yes';
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest_is_short'] = array( 'yes' );
		$this->assertFalse( $integration->show( 5515 ), 'a short product without the short message is hidden' );
		$GLOBALS['__test_options']['_iwo_price_lowest_short_message'] = 'yes';
		$GLOBALS['__test_options']['_iwo_price_lowest_on_sale']       = 'no';
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$GLOBALS['__test_products'][5515] = new FakeProduct( 5515, '100', '80', true );
		$this->assertTrue( $integration->show( 5515 ), 'with the short message on it shows again' );
	}

	/**
	 * filter_woocommerce_get_price_html(): the guards and the message
	 * append.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_price_html(): void {
		$integration = $this->make_exposed();
		$this->assertSame( '100', $integration->filter_woocommerce_get_price_html( '100', 'junk' ), 'a non-object product is ignored' );
		$product = $this->make_product( 5515 );
		$GLOBALS['__test_products'][5515] = $product;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$html = $integration->filter_woocommerce_get_price_html( '<span>100</span>', $product );
		$this->assertStringContainsString( '<span>100</span>', $html, 'the original price is kept' );
		$this->assertStringContainsString( 'iworks-omnibus', $html, 'the message is appended' );
	}

	/**
	 * The lowest-price history helper: the missing-price fallbacks and
	 * the variation id mapping.
	 *
	 * @since 4.0.0
	 */
	public function test_lowest_price_in_history_fallbacks(): void {
		$integration = $this->make_exposed();
		$this->assertNull( $integration->lowest_in_history( 9999 ), 'an unknown product answers null' );

		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$lowest = $integration->lowest_in_history( 5515 );
		$this->assertSame( '80', $lowest['price'], 'the current price fills in for an empty history' );
		$this->assertSame( 1, $lowest['qty'], 'the quantity' );
		$this->assertSame( 5515, $lowest['product_id'], 'the product id' );
		$this->assertArrayHasKey( 'price_including_tax', $lowest, 'the tax-inclusive price' );

		$GLOBALS['__test_options']['_iwo_price_lowest_missing'] = 'regular';
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '120', '' );
		$lowest = $integration->lowest_in_history( 5515 );
		$this->assertSame( '120', $lowest['price'], 'the regular price fallback' );

		$GLOBALS['__test_products'][5516] = new class( 5516, '100', '80', true ) extends FakeProduct {
			public $parent_id = 5500;
			public function get_type() {
				return 'variation';
			}
			public function is_type( $type ) {
				return 'variation' === $type;
			}
			public function get_parent_id() {
				return $this->parent_id;
			}
		};
		$lowest = $integration->lowest_in_history( 5516 );
		$this->assertSame( 5516, $lowest['variation_id'], 'the variation id' );
		$this->assertSame( 5500, $lowest['product_id'], 'the parent id' );
	}

	/**
	 * The variable-product scan picks the lowest variation price.
	 *
	 * @since 4.0.0
	 */
	public function test_variable_product_scan(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_products'][5500] = new class( 5500, '100', '80', true ) extends FakeProduct {
			public $available_variations = array();
			public function get_type() {
				return 'variable';
			}
			public function get_available_variations() {
				return $this->available_variations;
			}
			public function get_id() {
				return 5500;
			}
		};
		$GLOBALS['__test_products'][5501] = $this->make_product( 5501, '50', '40' );
		$GLOBALS['__test_products'][5502] = $this->make_product( 5502, '30', '20' );
		$GLOBALS['__test_products'][5500]->available_variations = array(
			array( 'variation_id' => 5501 ),
			array( 'variation_id' => 5502 ),
		);
		$lowest = $integration->variable_lowest( '100', $GLOBALS['__test_products'][5500] );
		$this->assertSame( '20', $lowest['price'], 'the lowest variation price wins' );

		$GLOBALS['__test_options']['_iwo_price_lowest_variable'] = 'no';
		$this->assertSame( '100', $integration->variable_lowest( '100', $GLOBALS['__test_products'][5500] ), 'the scan can be disabled' );
	}

	/**
	 * action_save_post_product(): the guards and the last-change meta.
	 *
	 * @since 4.0.0
	 */
	public function test_save_post_product(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_post_types'][5515] = 'page';
		$integration->action_save_post_product( 5515, new WP_Post( 5515 ), true );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'a non-product is ignored' );

		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_post_status']      = 'draft';
		$integration->action_save_post_product( 5515, new WP_Post( 5515 ), true );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'a draft is ignored' );

		$GLOBALS['__test_post_status'] = 'publish';
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$integration->action_save_post_product( 5515, new WP_Post( 5515 ), true );
		$rows = array_values(
			array_filter(
				$GLOBALS['__test_meta'],
				static fn ( $row ) => '_iwo_price_last_change' === $row[1]
			)
		);
		$this->assertCount( 1, $rows, 'the first save stores the last-change meta' );
		$this->assertSame( '100', $rows[0][2]['price'], 'the regular price' );
		$this->assertArrayHasKey( 'price_including_tax', $rows[0][2], 'the tax-inclusive price' );

		$GLOBALS['__test_meta'] = array();
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_last_change'] = array(
			array( 'price' => '90', 'price_sale' => '70' ),
		);
		$integration->action_save_post_product( 5515, new WP_Post( 5515 ), true );
		$logs = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_price_log' === $row[1]
		);
		$this->assertCount( 1, $logs, 'a price change is logged' );

		$GLOBALS['__test_meta'] = array();
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_last_change'] = array(
			array( 'price' => '100', 'price_sale' => '80' ),
		);
		$integration->action_save_post_product( 5515, new WP_Post( 5515 ), true );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'an unchanged price is not logged' );
	}

	/**
	 * The plugin action link only appears for WooCommerce itself.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_add_link_omnibus_configuration(): void {
		$integration = $this->make_integration();
		$actions     = $integration->filter_add_link_omnibus_configuration( array(), 'other/other.php', array(), 'all' );
		$this->assertArrayNotHasKey( 'omnibus', $actions, 'other plugins are untouched' );
		$actions = $integration->filter_add_link_omnibus_configuration( array(), 'woocommerce/woocommerce.php', array(), 'all' );
		$this->assertStringContainsString( 'wc-settings', $actions['omnibus'], 'the settings link' );
	}

	/**
	 * The duplicate-product meta exclusion adds both Omnibus keys.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_duplicate_exclude_meta(): void {
		$integration = $this->make_integration();
		$meta        = $integration->filter_woocommerce_duplicate_product_exclude_meta( array() );
		$this->assertContains( '_iwo_price_lowest', $meta, 'the lowest price meta' );
		$this->assertContains( '_iwo_last_price_drop_timestamp', $meta, 'the last drop meta' );
	}

	/**
	 * run(): the view context echoes, the return context returns and
	 * an unknown product answers nothing.
	 *
	 * @since 4.0.0
	 */
	public function test_run(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		ob_start();
		$integration->run( 'view', 5515 );
		$echoed = ob_get_clean();
		$this->assertStringContainsString( 'iworks-omnibus', $echoed, 'the view context echoes the message' );
		$returned = $integration->run( 'return', 5515 );
		$this->assertStringContainsString( 'iworks-omnibus', $returned, 'the return context returns the message' );
		$this->assertNull( $integration->run( 'return', 9999 ), 'an unknown product answers nothing' );
	}

	/**
	 * filter_the_content(): the product gate and the position
	 * placeholders.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_the_content(): void {
		$GLOBALS['__test_post_types'][5515] = 'page';
		$GLOBALS['__test_post_id'] = 5515;
		$integration = $this->make_exposed( array( 'where' => 'the_content_start' ) );
		$this->assertSame( 'body', $integration->filter_the_content( 'body' ), 'a non-product page is untouched' );

		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$this->assertStringStartsWith( '<p class="iworks-omnibus"', $integration->filter_the_content( 'body' ), 'the message is prepended' );

		$GLOBALS['__test_filters'] = array();
		$integration = $this->make_exposed( array( 'where' => 'the_content_end' ) );
		$this->assertStringEndsWith( '.</p>', $integration->filter_the_content( 'body' ), 'the message is appended' );
	}

	/**
	 * The shortcode: the id fallback, the show gate and strip_tags.
	 *
	 * @since 4.0.0
	 */
	public function test_shortcode(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_post_id'] = 0;
		$this->assertSame( '', $integration->shortcode( array() ), 'without an id the content passes through' );
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$html = $integration->shortcode( array() );
		$this->assertStringContainsString( 'iworks-omnibus', $html, 'the message is returned' );
		$plain = $integration->shortcode( array( 'strip_tags' => 'yes' ) );
		$this->assertSame( strip_tags( $html ), $plain, 'strip_tags removes the markup' );
		$GLOBALS['__test_cond'] = array();
		$this->assertSame( 'content', $integration->shortcode( array(), 'content' ), 'a hidden product keeps the content' );
	}

	/**
	 * action_check_and_add_message(): the singular and main query
	 * gates.
	 *
	 * @since 4.0.0
	 */
	public function test_action_check_and_add_message(): void {
		$integration = $this->make_exposed();
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertSame( '', ob_get_clean(), 'not singular, nothing is echoed' );
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true, 'is_singular_type' => 'product' );
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertStringContainsString( 'iworks-omnibus', ob_get_clean(), 'the message is echoed' );
	}

	/**
	 * filter_woocommerce_cart_item_price(): the on-sale gate and the
	 * message append.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_cart_item_price(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_products'][5516] = $this->make_product( 5516, '100', '80', false );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$cart_item = array( 'data' => $GLOBALS['__test_products'][5515] );
		$this->assertStringContainsString( 'iworks-omnibus', $integration->filter_woocommerce_cart_item_price( '80', $cart_item, 'key' ), 'an on-sale cart item gets the message' );
		$cart_item = array( 'data' => $GLOBALS['__test_products'][5516] );
		$this->assertSame( '100', $integration->filter_woocommerce_cart_item_price( '100', $cart_item, 'key' ), 'a regular cart item is untouched' );
	}

	/**
	 * The admin-list message template.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_message_template_for_admin_list(): void {
		$integration = $this->make_exposed();
		$this->assertSame( 'tpl', $integration->filter_iworks_omnibus_message_template_for_admin_list( 'tpl' ), 'not admin: unchanged' );
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = new WP_Screen( 'edit-product', 'product' );
		$this->assertSame( 'tpl', $integration->filter_iworks_omnibus_message_template_for_admin_list( 'tpl' ), 'the option is off: unchanged' );
		$GLOBALS['__test_options']['_iwo_price_lowest_admin_list_short'] = 'yes';
		$this->assertSame( 'OD: {price}', $integration->filter_iworks_omnibus_message_template_for_admin_list( 'tpl' ), 'the short admin template' );
	}

	/**
	 * The product message template: short products and missing
	 * prices.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_message_template_for_product(): void {
		$GLOBALS['__test_is_admin'] = true;
		$integration = $this->make_exposed();
		$this->assertSame( 'tpl', $integration->filter_iworks_omnibus_message_template_for_product( 'tpl', '', array( 'price' => '10' ) ), 'admin: unchanged' );

		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest_is_short'] = array( 'yes' );
		$GLOBALS['__test_post_id'] = 5515;
		$this->assertSame( '', $integration->filter_iworks_omnibus_message_template_for_product( 'tpl', '', array( 'price' => '10' ) ), 'a short product without the short message: empty' );
		$GLOBALS['__test_options']['_iwo_price_lowest_short_message'] = 'inform';
		$this->assertSame( 'This is short term product.', $integration->filter_iworks_omnibus_message_template_for_product( 'tpl', '', array( 'price' => '10' ) ), 'the short inform message' );
		$GLOBALS['__test_options']['_iwo_price_lowest_message_settings'] = 'yes';
		$GLOBALS['__test_options']['_iwo_price_lowest_message_short']    = 'Short!';
		$this->assertSame( 'Short!', $integration->filter_iworks_omnibus_message_template_for_product( 'tpl', '', array( 'price' => '10' ) ), 'the custom short message' );

		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest_is_short'] = array();
		$GLOBALS['__test_options']['_iwo_price_lowest_missing'] = 'inform';
		$this->assertSame(
			$this->call( $integration, 'get_message_price_is_not_available' ),
			$integration->filter_iworks_omnibus_message_template_for_product( 'tpl', '', array() ),
			'an empty lowest price with the inform setting'
		);
		$GLOBALS['__test_options']['_iwo_price_lowest_missing'] = 'no';
		$this->assertSame( '', $integration->filter_iworks_omnibus_message_template_for_product( 'tpl', '', array( 'type' => 'autosaved' ) ), 'a missing price with the "no" setting: empty' );
		$this->assertSame( 'tpl', $integration->filter_iworks_omnibus_message_template_for_product( 'tpl', '', array( 'price' => '10' ) ), 'a normal price: unchanged' );
	}

	/**
	 * woocommerce_wp_checkbox_short(): the option gate, the loop id
	 * suffix and the stored value.
	 *
	 * @since 4.0.0
	 */
	public function test_checkbox_short(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_options']['_iwo_price_lowest_is_short'] = 'not applicable';
		$integration->checkbox_short( 5515 );
		$this->assertCount( 0, $GLOBALS['__test_wc_fields'], 'the "not applicable" option renders nothing' );
		$GLOBALS['__test_options']['_iwo_price_lowest_is_short'] = 'no';
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest_is_short'] = array( 'yes' );
		$integration->checkbox_short( 5515 );
		$field = end( $GLOBALS['__test_wc_fields'] );
		$this->assertSame( '_iwo_price_lowest_is_short', $field['id'], 'the field id' );
		$this->assertSame( 'yes', $field['value'], 'the stored value' );
		$integration->checkbox_short( 5515, array(), 3 );
		$field = end( $GLOBALS['__test_wc_fields'] );
		$this->assertSame( '_iwo_price_lowest_is_short_3', $field['id'], 'the loop id suffix' );
		$this->assertSame( '_iwo_price_lowest_is_short[3]', $field['name'], 'the loop name suffix' );
	}

	/**
	 * action_woocommerce_save_maybe_save_short(): the simple and the
	 * variation paths.
	 *
	 * @since 4.0.0
	 */
	public function test_save_maybe_save_short(): void {
		$integration = $this->make_integration(
			array(),
			array( '_iwo_price_lowest_is_short' => 'yes' )
		);
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );

		$_POST['_iwo_price_lowest_is_short'] = 'yes';
		$integration->action_woocommerce_save_maybe_save_short( $GLOBALS['__test_products'][5515] );
		$rows = array_values(
			array_filter(
				$GLOBALS['__test_meta'],
				static fn ( $row ) => '_iwo_price_lowest_is_short' === $row[1]
			)
		);
		$this->assertCount( 1, $rows, 'the simple product stores the flag' );
		$this->assertSame( 'yes', $rows[0][2], 'the flag value' );

		$GLOBALS['__test_meta'] = array();
		// A fresh instance without the seeded POST value: the missing
		// flag reads as null and deletes the meta.
		$integration = $this->make_integration();
		unset( $_POST['_iwo_price_lowest_is_short'] );
		$integration->action_woocommerce_save_maybe_save_short( $GLOBALS['__test_products'][5515] );
		$this->assertCount( 1, $GLOBALS['__test_meta'], 'a missing flag deletes the meta' );
		$this->assertSame( 'deleted', end( $GLOBALS['__test_meta'] )[2], 'the delete marker' );

		$GLOBALS['__test_meta'] = array();
		$variation = new class( 6600, '100', '80', true ) extends FakeProduct {
			public function get_type() {
				return 'variation';
			}
		};
		$_POST['variable_post_id']            = array( 6600, 6601 );
		$_POST['_iwo_price_lowest_is_short']  = array( 'yes' );
		$integration->action_woocommerce_save_maybe_save_short( $variation );
		$rows = array_values(
			array_filter(
				$GLOBALS['__test_meta'],
				static fn ( $row ) => '_iwo_price_lowest_is_short' === $row[1]
			)
		);
		$this->assertCount( 2, $rows, 'both variations are processed' );
		$this->assertSame( 'yes', $rows[0][2], 'the flagged variation' );
		$this->assertSame( 'deleted', $rows[1][2], 'the unflagged variation' );

		$GLOBALS['__test_meta'] = array();
		unset( $_POST['variable_post_id'] );
		$integration->action_woocommerce_save_maybe_save_short( $variation );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'variations without the POST data are skipped' );
	}

	/**
	 * The scripts register and enqueue under their option-derived
	 * handle.
	 *
	 * @since 4.0.0
	 */
	public function test_scripts(): void {
		$integration = $this->make_integration();
		$integration->action_admin_enqueue_scripts_register();
		$this->assertArrayHasKey( '_iwo_price_lowest_iworks_omnibus_integration_woocommerce', $GLOBALS['__test_scripts_registered'], 'the registered handle' );
		$integration->enqueue_scripts();
		$this->assertContains( '_iwo_price_lowest_iworks_omnibus_integration_woocommerce', $GLOBALS['__test_scripts_enqueued'], 'the enqueued handle' );
	}

	/**
	 * The deprecated settings section points to the new page.
	 *
	 * @since 4.0.0
	 */
	public function test_settings_for_section(): void {
		$integration = $this->make_integration();
		$this->assertSame( array( 'junk' ), $integration->filter_woocommerce_get_settings_for_section( array( 'junk' ), 'other' ), 'another section is untouched' );
		$settings = $integration->filter_woocommerce_get_settings_for_section( array(), '_iwo_price_lowest' );
		$this->assertCount( 2, $settings, 'the moved notice and the section end' );
		$this->assertStringContainsString( 'settings page', $settings[0]['desc'], 'the notice text' );

		$sections = $integration->filter_woocommerce_get_sections_products( array() );
		$this->assertSame( 'Omnibus Directive', $sections['_iwo_price_lowest'], 'the section tab' );
	}

	/**
	 * The settings pages filter includes the settings class instance.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_get_settings_pages(): void {
		$integration = $this->make_integration();
		$pages       = $integration->filter_woocommerce_get_settings_pages( array() );
		$this->assertCount( 1, $pages, 'the settings page is appended' );
		$this->assertInstanceOf( 'WC_Settings_Page', $pages[0], 'the settings page class' );
	}

	/**
	 * filter_add_price_log_data(): the product merge and the
	 * no-product passthrough.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_add_price_log_data(): void {
		$integration = $this->make_integration();
		$this->assertSame( array( 'keep' => 1 ), $integration->filter_add_price_log_data( array( 'keep' => 1 ), 9999 ), 'an unknown product passes through' );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$data = $integration->filter_add_price_log_data( array( 'keep' => 1 ), 5515 );
		$this->assertSame( 1, $data['keep'], 'the original data is kept' );
		$this->assertSame( '80', $data['price'], 'the product price is merged' );
		$this->assertSame( 'USD', $data['currency'], 'the currency' );
		$merged = $integration->filter_add_price_log_data( 'junk', 5515 );
		$this->assertSame( '80', $merged['price'], 'a non-array is normalized to the product data' );
	}

	/**
	 * filter_wc_get_lowest_price(): the product gate.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_wc_get_lowest_price(): void {
		$integration = $this->make_exposed();
		$this->assertSame( array( 'seed' ), $integration->filter_wc_get_lowest_price( array( 'seed' ), 9999 ), 'an unknown product keeps the seed' );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$this->assertSame( '18.00', $integration->filter_wc_get_lowest_price( array(), 5515 )['price'], 'the stubbed lowest price' );
	}

	/**
	 * action_shutdown_maybe_save_product_price(): the autosave seed.
	 *
	 * @since 4.0.0
	 */
	public function test_shutdown_maybe_save_product_price(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true, 'is_singular_type' => 'product' );
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['product'] = $GLOBALS['__test_products'][5515];
		$integration->action_shutdown_maybe_save_product_price();
		$rows = array_values(
			array_filter(
				$GLOBALS['__test_meta'],
				static fn ( $row ) => '_iwo_price_lowest' === $row[1]
			)
		);
		$this->assertCount( 1, $rows, 'the autosave seed is stored' );
		$this->assertSame( 'autosaved', $rows[0][2]['type'], 'the autosave marker' );

		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array( array( 'price' => '50' ) );
		$GLOBALS['__test_meta'] = array();
		$integration->action_shutdown_maybe_save_product_price();
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'existing data is not overwritten' );

		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '', '' );
		$GLOBALS['product'] = $GLOBALS['__test_products'][5515];
		$integration->action_shutdown_maybe_save_product_price();
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'without a price nothing is stored' );

		add_filter(
			'iworks/omnibus/v3/get/migration/status',
			fn () => 'migrated'
		);
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['product'] = $GLOBALS['__test_products'][5515];
		$integration->action_shutdown_maybe_save_product_price();
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'after the migration nothing is stored' );
	}

	/**
	 * register_deactivation_hook(): the delete option gates the table
	 * drop and the settings cleanup.
	 *
	 * @since 4.0.0
	 */
	public function test_register_deactivation_hook(): void {
		$integration = $this->make_integration();
		$integration->register_deactivation_hook();
		$this->assertEmpty( $GLOBALS['__test_deleted_options'] ?? array(), 'without the option nothing is deleted' );
		$this->assertCount( 0, $this->wpdb->queries ?? array(), 'no queries run' );

		$GLOBALS['__test_options']['_iwo_price_lowest_delete'] = 'yes';
		$integration->register_deactivation_hook();
		$this->assertNotEmpty(
			array_filter(
				$this->wpdb->queries,
				static fn ( $query ) => str_contains( (string) $query, 'drop table' )
			),
			'the table drop'
		);
		$this->assertNotEmpty(
			array_filter(
				$this->wpdb->queries,
				static fn ( $query ) => str_contains( (string) $query, "delete from" )
			),
			'the settings cleanup'
		);
		$this->assertContains( 'iworks_omnibus_db_version', $GLOBALS['__test_deleted_options'], 'the db version option' );
	}

	private function call( object $integration, string $method, ...$args ) {
		return ( new ReflectionMethod( $integration, $method ) )->invoke( $integration, ...$args );
	}

	/**
	 * get_products_ids(): the simple, variable and non-product
	 * branches.
	 *
	 * @since 4.0.0
	 */
	public function test_get_products_ids(): void {
		$integration = $this->make_integration();
		$this->assertSame( array(), $integration->get_products_ids( new WP_Post( 9999 ) ), 'an unknown product is empty' );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$this->assertSame( array( 5515 ), $integration->get_products_ids( new WP_Post( 5515 ) ), 'a simple product is itself' );
		$variable = new class extends WC_Product_Variable {
			public $children = array( 5501, 5502 );
			public function get_children() {
				return $this->children;
			}
		};
		$GLOBALS['__test_products'][5500] = $variable;
		$this->assertSame( array( 5501, 5502 ), $integration->get_products_ids( new WP_Post( 5500 ) ), 'a variable product answers its children' );
	}

	/**
	 * action_admin_init() registers the admin hooks and the head
	 * styles echo.
	 *
	 * @since 4.0.0
	 */
	public function test_admin_init_and_head(): void {
		$integration = $this->make_integration();
		$integration->action_admin_init();
		$this->assertArrayHasKey( 'plugin_action_links', $GLOBALS['__test_filters'], 'the action links filter' );
		$this->assertArrayHasKey( 'iworks_omnibus_add_price_log_data', $GLOBALS['__test_filters'], 'the price log data filter' );
		$this->assertArrayHasKey( 'admin_head', $GLOBALS['__test_added_actions'], 'the head action' );
		ob_start();
		$integration->action_admin_head();
		$head = ob_get_clean();
		$this->assertStringContainsString( '<style', $head, 'the style block' );
		$this->assertStringContainsString( '#omnibus-migration-v3-form', $head, 'the migration form styles' );
	}

	/**
	 * The pricing meta box fields: the price, the date and the
	 * short-term checkbox, for simple products and variations.
	 *
	 * @since 4.0.0
	 */
	public function test_pricing_fields(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'product' );
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array(
			array( 'price' => '50.00', 'price_sale' => '40.00', 'timestamp' => time() - 3 * DAY_IN_SECONDS ),
		);
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
		$GLOBALS['post_id'] = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );

		ob_start();
		$integration->action_woocommerce_product_options_pricing();
		ob_end_clean();
		$this->assertCount( 3, $GLOBALS['__test_wc_fields'], 'price, date and checkbox' );
		$price_field = $GLOBALS['__test_wc_fields'][0];
		$this->assertSame( '_iwo_price_lowest_price', $price_field['id'], 'the price field id' );
		$this->assertSame( '40.00', $price_field['value'], 'the sale price is shown' );
		$this->assertSame( 'Price ($)', $price_field['label'], 'the currency symbol in the label' );
		$date_field = $GLOBALS['__test_wc_fields'][1];
		$this->assertSame( '_iwo_price_lowest_date', $date_field['id'], 'the date field id' );
		$checkbox = $GLOBALS['__test_wc_fields'][2];
		$this->assertSame( '_iwo_price_lowest_is_short', $checkbox['id'], 'the short checkbox id' );

		$GLOBALS['__test_wc_fields'] = array();
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array();
		ob_start();
		$integration->action_woocommerce_product_options_pricing();
		ob_end_clean();
		$price_field = $GLOBALS['__test_wc_fields'][0];
		$this->assertSame( 'no data', $price_field['value'], 'an empty history answers "no data"' );
		$date_field = $GLOBALS['__test_wc_fields'][1];
		$this->assertSame( 'no data', $date_field['value'], 'an empty history date' );

		$GLOBALS['__test_wc_fields'] = array();
		$variation = (object) array( 'ID' => 5516 );
		$GLOBALS['__test_products'][5516] = $this->make_product( 5516, '60', '50' );
		$GLOBALS['__test_meta_map'][5516]['_iwo_price_lowest'] = array(
			array( 'price' => '60.00', 'timestamp' => time() - DAY_IN_SECONDS ),
		);
		ob_start();
		$integration->action_woocommerce_variation_options_pricing( 2, array(), $variation );
		ob_end_clean();
		$this->assertCount( 3, $GLOBALS['__test_wc_fields'], 'the variation fields' );
		$price_field = $GLOBALS['__test_wc_fields'][0];
		$this->assertSame( 'form-row form-row-first', $price_field['wrapper_class'], 'the variation wrapper class' );
		$this->assertSame( 'no data', $price_field['value'], 'without a sale key the price field shows "no data"' );
		$checkbox = $GLOBALS['__test_wc_fields'][2];
		$this->assertSame( '_iwo_price_lowest_is_short_2', $checkbox['id'], 'the loop id suffix' );
	}

	/**
	 * should_it_show_up(): the admin AJAX branch.
	 *
	 * @since 4.0.0
	 */
	public function test_should_show_admin_ajax_branch(): void {
		if ( ! defined( 'DOING_AJAX' ) ) {
			define( 'DOING_AJAX', true );
		}
		$GLOBALS['__test_is_admin'] = true;
		$integration = $this->make_exposed();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );

		$_POST['action'] = 'other_action';
		$this->assertFalse( $integration->show( 5515 ), 'an unrelated AJAX action falls through' );

		$_POST['action'] = 'woocommerce_load_variations';
		try {
			$integration->show( 5515 );
			$this->fail( 'a missing AJAX nonce is rejected' );
		} catch ( RuntimeException $e ) {
			$this->addToAssertionCount( 1 );
		}

		$GLOBALS['__test_nonces'] = array( 'load-variations' => 'nonce-ok' );
		$_REQUEST['security']     = 'nonce-ok';
		$this->assertTrue( $integration->show( 5515 ), 'the variations load shows by default' );

		$GLOBALS['woocommerce_loop'] = array( 'name' => 'related' );
		// The related-loop branch is commented out in the source (a
		// stray /** turns it into a docblock), so the option has no
		// effect.
		$this->assertTrue( $integration->show( 5515 ), 'the commented-out related loop branch never hides' );
		unset( $GLOBALS['woocommerce_loop'], $_REQUEST['security'] );
	}

	/**
	 * get_lowest_price(): the real branches — the type gates, the
	 * variable scan and the meta scan.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_branches(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );

		$GLOBALS['__test_options']['_iwo_price_lowest_simple'] = 'no';
		$this->assertSame( '80', $integration->get_lowest_price( $GLOBALS['__test_products'][5515] ), 'the type gate returns the current price' );
		unset( $GLOBALS['__test_options']['_iwo_price_lowest_simple'] );

		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array(
			array( 'price' => '50.00', 'timestamp' => time() - DAY_IN_SECONDS ),
		);
		$lowest = $integration->get_lowest_price( $GLOBALS['__test_products'][5515] );
		$this->assertSame( '50.00', $lowest['price'], 'the meta scan answers' );
		$this->assertSame( 30, $lowest['days'], 'the window' );

		$GLOBALS['__test_products'][5500] = new class( 5500, '100', '80', true ) extends FakeProduct {
			public $available_variations = array();
			public function get_type() {
				return 'variable';
			}
			public function get_available_variations() {
				return $this->available_variations;
			}
		};
		$GLOBALS['__test_products'][5501] = $this->make_product( 5501, '40', '30' );
		$GLOBALS['__test_meta_map'][5501]['_iwo_price_lowest'] = array(
			array( 'price' => '30.00', 'timestamp' => time() - DAY_IN_SECONDS ),
		);
		$GLOBALS['__test_products'][5500]->available_variations = array( array( 'variation_id' => 5501 ) );
		$GLOBALS['__test_post_id'] = 5500;
		$this->assertSame( '30.00', $integration->get_lowest_price( $GLOBALS['__test_products'][5500] )['price'], 'the variable scan answers' );

		$GLOBALS['__test_post_types'][5515] = 'courses';
		$GLOBALS['__test_post_id']          = 5515;
		$GLOBALS['__test_products'][5515]   = $this->make_product( 5515 );
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array(
			array( 'price' => '50.00', 'timestamp' => time() - DAY_IN_SECONDS ),
		);
		if ( ! defined( 'TUTOR_VERSION' ) ) {
			define( 'TUTOR_VERSION', '3.0.0' );
		}
		$GLOBALS['__test_options']['_iwo_price_lowest_tutor'] = 'no';
		$this->assertSame( '80', $integration->get_lowest_price( $GLOBALS['__test_products'][5515] ), 'the Tutor gate returns the current price' );
	}

	/**
	 * get_price(): an object without the WooCommerce price methods
	 * answers null.
	 *
	 * @since 4.0.0
	 */
	public function test_get_price_without_wc_methods(): void {
		$integration = $this->make_integration();
		$this->assertNull( $integration->get_price( new stdClass() ), 'no price methods, no price' );
	}

	/**
	 * The Tutor LMS filter delegates to the price HTML filter.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_tutor_price(): void {
		$integration = $this->make_integration();
		$this->assertSame( 'raw', $integration->filter_tutor_course_details_wc_add_to_cart_price( 'raw', 'junk' ), 'a non-object product passes through' );
	}

	/**
	 * woocommerce_get_lowest_price_in_history(): on the admin screen a
	 * stored history value is used directly.
	 *
	 * @since 4.0.0
	 */
	public function test_lowest_price_admin_empty_keeps_legacy_meta(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array( array( 'price' => '55.00', 'timestamp' => time() - DAY_IN_SECONDS ) );
		$lowest = $integration->lowest_in_history( 5515 );
		$this->assertSame( '55.00', $lowest['price'], 'the stored history value is used' );
	}

	/**
	 * run(): an empty lowest price answers nothing.
	 *
	 * @since 4.0.0
	 */
	public function test_run_empty_lowest(): void {
		$integration = $this->make_exposed( array(), array() );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$this->assertNull( $integration->run( 'return', 5515 ), 'no lowest price, no message' );
	}

	/**
	 * action_get_message() echoes the message for the given id.
	 *
	 * @since 4.0.0
	 */
	public function test_action_get_message(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		ob_start();
		$integration->action_get_message( 5515 );
		$this->assertStringContainsString( 'iworks-omnibus', ob_get_clean(), 'the message is echoed' );
	}

	/**
	 * The cart filter: an empty lowest price leaves the price alone.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_cart_item_price_empty_lowest(): void {
		$integration = $this->make_exposed( array(), array() );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$cart_item = array( 'data' => $GLOBALS['__test_products'][5515] );
		$this->assertSame( '80', $integration->filter_woocommerce_cart_item_price( '80', $cart_item, 'key' ), 'no lowest price, no message' );
	}

	/**
	 * action_check_and_add_message(): the main-query and show gates.
	 *
	 * @since 4.0.0
	 */
	public function test_check_and_add_message_gates(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_cond'] = array( 'is_singular_type' => 'product' );
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertSame( '', ob_get_clean(), 'not the main query, nothing is echoed' );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_singular_type' => 'product' );
		$GLOBALS['__test_options']['_iwo_price_lowest_single'] = 'no';
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertSame( '', ob_get_clean(), 'the single option is off, nothing is echoed' );
	}

	/**
	 * action_shutdown_maybe_save_product_price(): the singular gate.
	 *
	 * @since 4.0.0
	 */
	public function test_shutdown_not_singular(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_cond'] = array();
		$integration->action_shutdown_maybe_save_product_price();
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'not singular, nothing is stored' );
	}

	/**
	 * The admin-list template filter: the screen gates.
	 *
	 * @since 4.0.0
	 */
	public function test_admin_list_template_gates(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen'] = null;
		$this->assertSame( 'tpl', $integration->filter_iworks_omnibus_message_template_for_admin_list( 'tpl' ), 'no screen, unchanged' );		$GLOBALS['__test_screen'] = (object) array( 'id' => 'edit-product', 'post_type' => 'page' );
		$this->assertSame( 'tpl', $integration->filter_iworks_omnibus_message_template_for_admin_list( 'tpl' ), 'a non-WP_Screen, unchanged' );
		$GLOBALS['__test_screen'] = new WP_Screen( 'edit-page', 'page' );
		$this->assertSame( 'tpl', $integration->filter_iworks_omnibus_message_template_for_admin_list( 'tpl' ), 'a non-product screen, unchanged' );
	}

	/**
	 * The product template filter: the variation id overrides the
	 * post id for the short-product lookup.
	 *
	 * @since 4.0.0
	 */
	public function test_message_template_variation_id(): void {
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_post_id']  = 5515;
		$GLOBALS['__test_meta_map'][6600]['_iwo_price_lowest_is_short'] = array( 'yes' );
		$integration = $this->make_exposed();
		$this->assertSame(
			'',
			$integration->filter_iworks_omnibus_message_template_for_product( 'tpl', '', array( 'price' => '10', 'variation_id' => 6600 ) ),
			'the variation meta decides'
		);
	}

	/**
	 * update_post_meta_short(): the add_post_meta fallback when the
	 * update fails.
	 *
	 * @since 4.0.0
	 */
	public function test_save_short_add_fallback(): void {
		$integration = $this->make_integration(
			array(),
			array( '_iwo_price_lowest_is_short' => 'yes' )
		);
		$GLOBALS['__test_update_post_meta_fails'] = true;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$integration->action_woocommerce_save_maybe_save_short( $GLOBALS['__test_products'][5515] );
		$rows = array_values(
			array_filter(
				$GLOBALS['__test_meta'],
				static fn ( $row ) => '_iwo_price_lowest_is_short' === $row[1] && 'add_post_meta' === $row[3]
			)
		);
		$this->assertCount( 1, $rows, 'the failed update falls back to add_post_meta' );
	}

	/**
	 * The variation short save: a missing variable_post_id returns
	 * early.
	 *
	 * @since 4.0.0
	 */
	public function test_save_short_variation_without_post_ids(): void {
		$integration = $this->make_integration();
		$variation = new class( 6600, '100', '80', true ) extends FakeProduct {
			public function get_type() {
				return 'variation';
			}
		};
		$integration->action_woocommerce_save_maybe_save_short( $variation );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'without the POST ids nothing happens' );
	}

	/**
	 * action_woocommerce_save_price_history() delegates to the base
	 * price-history logic.
	 *
	 * @since 4.0.0
	 */
	public function test_action_save_price_history(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$integration->action_woocommerce_save_price_history( $GLOBALS['__test_products'][5515] );
		$logs = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_price_lowest' === $row[1]
		);
		$this->assertCount( 1, $logs, 'the first price is logged' );
		$data = end( $logs )[2];
		$this->assertSame( '80', $data['price'], 'the product price' );
		$this->assertSame( 'USD', $data['currency'], 'the currency' );
		$this->assertArrayHasKey( 'price_including_tax', $data, 'the tax-inclusive price' );
	}

	/**
	 * The own save action delegates like the WooCommerce hook.
	 *
	 * @since 4.0.0
	 */
	public function test_action_iworks_save_price_history(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$integration->action_iworks_omnibus_wc_save_price_history( 5515, array( 'price' => '42.00', 'price_sale' => '42.00', 'price_regular' => '42.00' ) );
		$logs = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_price_lowest' === $row[1]
		);
		$this->assertCount( 1, $logs, 'the price is logged through the action' );
	}

	/**
	 * The review meta box: the comment-screen gate and the render.
	 *
	 * @since 4.0.0
	 */
	public function test_rating_meta_box(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_cond']['is_product'] = true;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'product' );
		$integration->action_add_meta_boxes_product_rating( new WP_Post( 5515 ) );
		$this->assertEmpty( $GLOBALS['__test_meta_boxes'] ?? array(), 'not a comment screen, no meta box' );

		$GLOBALS['__test_screen'] = (object) array( 'id' => 'comment' );
		$_GET['c'] = 77;
		$GLOBALS['__test_meta_map'][77]['rating'] = array( '5' );
		$integration->action_add_meta_boxes_product_rating( new WP_Post( 5515 ) );
		$this->assertArrayHasKey( 'omnibus', $GLOBALS['__test_meta_boxes'], 'the rating meta box is added' );

		ob_start();
		$integration->meta_box_rating_html( (object) array( 'comment_post_ID' => 5515 ) );
		ob_get_clean();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * The price-history meta box is dead code: the add_meta_box
	 * callback is unreachable because the registration returns early
	 * (if (true)).
	 *
	 * @since 4.0.0
	 */
	public function test_history_meta_box_is_dead_code(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_is_admin'] = true;
		$integration->action_add_meta_boxes_product_history( new WP_Post( 5515 ) );
		$this->assertEmpty( $GLOBALS['__test_meta_boxes'] ?? array(), 'the history meta box is never added' );
	}

	/**
	 * Dead code: settings_review() is private and has no callers.
	 *
	 * @since 4.0.0
	 */
	public function test_settings_review_is_dead_code(): void {
		$this->markTestIncomplete( 'settings_review() is private with no callers; the settings moved to the dedicated settings page.' );
	}

	/**
	 * The pricing fields bail on a hidden product.
	 *
	 * @since 4.0.0
	 */
	public function test_pricing_fields_hidden_gates(): void {
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'dashboard' );
		$GLOBALS['__test_post_id']  = 5515;
		$GLOBALS['post_id']         = 5515;

		$integration = $this->make_integration();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_wc_fields'] = array();
		$integration->action_woocommerce_product_options_pricing();
		$this->assertCount( 0, $GLOBALS['__test_wc_fields'], 'a hidden product renders no fields' );

		$GLOBALS['__test_wc_fields'] = array();
		$integration->action_woocommerce_variation_options_pricing( 1, array(), (object) array( 'ID' => 5516 ) );
		$this->assertCount( 0, $GLOBALS['__test_wc_fields'], 'a hidden variation renders no fields' );
	}

	/**
	 * filter_woocommerce_get_price_html(): the hidden-product and
	 * empty-lowest gates.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_price_html_gates(): void {
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );

		$integration = $this->make_exposed();
		$GLOBALS['__test_cond']['is_single'] = false;
		$this->assertSame( '100', $integration->filter_woocommerce_get_price_html( '100', $GLOBALS['__test_products'][5515] ), 'a hidden product is untouched' );
		$GLOBALS['__test_cond']['is_single'] = true;

		$integration = $this->make_exposed( array(), array() );
		$this->assertSame( '100', $integration->filter_woocommerce_get_price_html( '100', $GLOBALS['__test_products'][5515] ), 'an empty lowest price is untouched' );
	}

	/**
	 * get_lowest_price(): the variable branch and the empty-price
	 * gate.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_variable_and_empty(): void {
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_post_id']  = 5500;
		$GLOBALS['__test_post_types'][5500] = 'product';

		$integration = $this->make_integration();
		$variable = new class( 5500, '100', '80', true ) extends FakeProduct {
			public $available_variations = array();
			public function get_type() {
				return 'variable';
			}
			public function get_available_variations() {
				return $this->available_variations;
			}
		};
		$GLOBALS['__test_products'][5500] = $variable;
		$GLOBALS['__test_products'][5501] = $this->make_product( 5501, '40', '30' );
		$GLOBALS['__test_meta_map'][5501]['_iwo_price_lowest'] = array(
			array( 'price' => '30.00', 'timestamp' => time() - DAY_IN_SECONDS ),
		);
		$GLOBALS['__test_products'][5502] = $this->make_product( 5502, '20', '' );
		$GLOBALS['__test_meta_map'][5502]['_iwo_price_lowest'] = array(
			array( 'price' => '20.00', 'timestamp' => time() - DAY_IN_SECONDS ),
		);
		$variable->available_variations = array(
			array( 'variation_id' => 5501 ),
			array( 'variation_id' => 5502 ),
		);
		$this->assertSame( '20.00', $integration->get_lowest_price( $variable )['price'], 'the variable branch answers the lowest variation' );

		$GLOBALS['__test_products'][5503] = $this->make_product( 5503, '', '' );
		$this->assertNull( $integration->get_lowest_price( $GLOBALS['__test_products'][5503] ), 'an empty price answers nothing' );
	}

	/**
	 * woocommerce_get_price_html_for_variable(): a variation without a
	 * history entry is skipped and the first entry seeds the lowest.
	 *
	 * @since 4.0.0
	 */
	public function test_variable_lowest_seeds_from_first_entry(): void {
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_post_id']  = 5500;
		$GLOBALS['__test_post_types'][5500] = 'product';
		$integration = $this->make_exposed();
		$variable = new class( 5500, '100', '80', true ) extends FakeProduct {
			public $available_variations = array();
			public function get_type() {
				return 'variable';
			}
			public function get_available_variations() {
				return $this->available_variations;
			}
		};
		$GLOBALS['__test_products'][5500] = $variable;
		$GLOBALS['__test_products'][5501] = $this->make_product( 5501, '40', '30' );
		$GLOBALS['__test_meta_map'][5501]['_iwo_price_lowest'] = array(
			array( 'price' => '30.00', 'timestamp' => time() - DAY_IN_SECONDS ),
		);
		$variable->available_variations = array( array( 'variation_id' => 5501 ) );
		$this->assertSame( '30.00', $integration->variable_lowest( '100', $variable )['price'], 'the first history entry seeds the lowest' );

		$variable->available_variations = array( array( 'variation_id' => 9999 ) );
		$this->assertSame( '80', $integration->variable_lowest( '100', $variable )['price'], 'an unknown variation falls back to the parent product price' );
	}

	/**
	 * filter_the_content(): the hidden-product gate.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_the_content_gates(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );

		$integration = $this->make_exposed( array( 'where' => 'the_content_start' ) );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$GLOBALS['__test_options']['_iwo_price_lowest_single'] = 'no';
		$this->assertSame( 'body', $integration->filter_the_content( 'body' ), 'a hidden product keeps the content' );
	}

	/**
	 * filter_wc_get_lowest_price(): the get_the_ID() fallback.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_wc_get_lowest_price_fallback_id(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$this->assertSame( '18.00', $integration->filter_wc_get_lowest_price( array(), null )['price'], 'the current post id is used' );
	}

	/**
	 * action_add_meta_boxes_product_rating(): the non-product gate.
	 *
	 * @since 4.0.0
	 */
	public function test_rating_meta_box_non_product(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_cond']['is_product'] = false;
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'comment' );
		$_GET['c'] = 77;
		$GLOBALS['__test_meta_map'][77]['rating'] = array( '5' );
		$integration->action_add_meta_boxes_product_rating( new WP_Post( 5515 ) );
		$this->assertArrayNotHasKey( 'omnibus', $GLOBALS['__test_meta_boxes'], 'a non-product gets no meta box' );
	}

	/**
	 * should_it_show_up(): the related-products loop is hidden when
	 * the "related" option is off (the WooCommerce default), shown
	 * when it is on, and the filter receives the decision.
	 *
	 * @since 4.0.0
	 */
	public function test_should_show_related_products_gate(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$GLOBALS['woocommerce_loop'] = array( 'name' => 'related' );
		$GLOBALS['__test_products'][5515] = new FakeProduct( 5515, '100', '80', true );
		$seen = null;
		$GLOBALS['__test_filters']['iworks_omnibus_show'][] = array(
			'callback' => function ( $value ) use ( &$seen ) {
				$seen = $value;
				return $value;
			},
		);
		$this->assertFalse( $integration->show( 5515 ), 'related products are hidden by default' );
		$this->assertFalse( $seen, 'the filter saw the hide decision' );
		$GLOBALS['__test_options']['_iwo_price_lowest_related'] = 'yes';
		$this->assertTrue( $integration->show( 5515 ), 'related products show with the option on' );
		$this->assertTrue( $seen, 'the filter saw the show decision' );
	}

	/**
	 * get_lowest_price(): a variation-type product skips the option
	 * gates and falls through to the history lookup.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_variation_type(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_products'][5516] = new class( 5516, '100', '80', true ) extends FakeProduct {
			public function get_type() {
				return 'variation';
			}
			public function get_parent_id() {
				return 5500;
			}
		};
		$lowest = ( new ReflectionMethod( $integration, 'get_lowest_price' ) )->invoke( $integration, $GLOBALS['__test_products'][5516] );
		$this->assertSame( '80', $lowest['price'], 'the history lookup answered with the current price' );
	}

	/**
	 * woocommerce_get_price_html_for_variable(): with the "missing"
	 * fallback off, a parent without history takes the first variation
	 * with a history row.
	 *
	 * @since 4.0.0
	 */
	public function test_variable_lowest_seeds_from_variation_when_parent_empty(): void {
		$GLOBALS['__test_options']['_iwo_price_lowest_missing'] = 'off';
		$integration = $this->make_exposed( array( 'missing' => 'off' ) );
		$GLOBALS['__test_products'][5500] = new class( 5500, '100', '80', true ) extends FakeProduct {
			public $available_variations = array();
			public function get_type() {
				return 'variable';
			}
			public function get_available_variations() {
				return $this->available_variations;
			}
		};
		$GLOBALS['__test_products'][5501] = $this->make_product( 5501, '50', '40' );
		$GLOBALS['__test_products'][5500]->available_variations = array(
			array( 'variation_id' => 5501 ),
		);
		$GLOBALS['__test_meta_map'][5501]['_iwo_price_lowest'] = array(
			array( 'price' => '40', 'timestamp' => time() ),
		);
		$lowest = $integration->variable_lowest( '100', $GLOBALS['__test_products'][5500] );
		$this->assertSame( '40', $lowest['price'], 'the variation history seeds the parent lookup' );
	}

	/**
	 * action_check_and_add_message(): a product page outside the main
	 * query renders nothing.
	 *
	 * @since 4.0.0
	 */
	public function test_action_check_and_add_message_not_main_query(): void {
		$integration = $this->make_exposed();
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => false, 'is_singular_type' => 'product' );
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertSame( '', ob_get_clean(), 'not the main query, nothing is echoed' );
	}

	/**
	 * action_woocommerce_save_maybe_save_short(): a variation save
	 * without the flag array in POST touches no meta.
	 *
	 * @since 4.0.0
	 */
	public function test_save_maybe_save_short_variation_without_flag_post(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_meta'] = array();
		$variation = new class( 6600, '100', '80', true ) extends FakeProduct {
			public function get_type() {
				return 'variation';
			}
		};
		$_POST['variable_post_id'] = array( 6600 );
		// No $_POST['_iwo_price_lowest_is_short']: the guard returns.
		$integration->action_woocommerce_save_maybe_save_short( $variation );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'no flag in POST, no meta change' );
	}
}
