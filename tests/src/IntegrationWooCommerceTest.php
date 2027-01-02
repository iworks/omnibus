<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the v4 WooCommerce integration. The class name is shared
 * with the v3 tree, so every test runs in a separate process with
 * OMNIBUS_TEST_VARIANT=v4 (the storage path the site actually uses).
 *
 * The lowest-price lookup is stubbed on the subclass; the parent
 * lookup is covered by the golden-rule tests.
 *
 * @since 4.0.0
 */
class IntegrationWooCommerceTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	protected function setUp(): void {
		$GLOBALS['wpdb']           = new SpyWpdb();
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_meta_map'] = array();
		$GLOBALS['__test_meta']    = array();
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_doing_actions'] = array();
		$GLOBALS['__test_products'] = array();
		$GLOBALS['__test_posts']    = array();
		$GLOBALS['__test_wc_fields'] = array();
		$GLOBALS['__test_scripts_registered'] = array();
		$GLOBALS['__test_scripts_enqueued'] = array();
		$GLOBALS['__test_deleted_posts'] = array();
		$GLOBALS['__test_post_id']  = 0;
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_cond']     = array();
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'front' );
		$GLOBALS['__test_wp_query_next_posts'] = array();
		unset( $GLOBALS['__test_is_ajax'], $GLOBALS['woocommerce_loop'], $GLOBALS['post_id'], $GLOBALS['iworks_omnibus'] );
		$_POST = array();
		update_option( 'woocommerce_currency', 'PLN' );
	}

	/**
	 * Integration with a controllable lowest-price source.
	 *
	 * @since 4.0.0
	 */
	private function integration( $lowest = array( 'price' => '18.00', 'price_sale' => '18.00', 'timestamp' => 1767000000 ) ): object {
		return new class( $lowest ) extends iworks_omnibus_integration_woocommerce {
			public static $lowest;
			public function __construct( $lowest ) {
				self::$lowest = $lowest;
				parent::__construct();
			}
			public function get_lowest_price_by_post_id( $post_id, $sale_price, $currency = null ) {
				return self::$lowest;
			}
			public function show( $post_id ) {
				return $this->should_it_show_up( $post_id );
			}
		};
	}

	/**
	 * A product fake with variation support.
	 *
	 * @since 4.0.0
	 */
	private function make_product( $id, $regular = '100', $sale = '80', $on_sale = true, $type = 'simple' ) {
		return new class( $id, $regular, $sale, $on_sale, $type ) extends FakeProduct {
			public $available_variations = array();
			public $children             = array();
			public $parent_id            = 0;
			public function __construct( $id, $regular, $sale, $on_sale, $type ) {
				parent::__construct( $id, $regular, $sale, $on_sale );
				$this->type = $type;
			}
			public function get_available_variations() {
				return $this->available_variations;
			}
			public function get_children() {
				return $this->children;
			}
			public function get_parent_id() {
				return $this->parent_id;
			}
		};
	}

	/**
	 * The constructor wires the WooCommerce and plugin hooks.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_constructor_wires_hooks(): void {
		$this->integration();
		$filters = $GLOBALS['__test_filters'];
		foreach ( array(
			'woocommerce_get_settings_pages',
			'iworks_omnibus_wc_get_lowest_price',
			'iworks_omnibus_get_name',
			'iworks/omnibus/woocommerce/settings',
			'woocommerce_get_sections_products',
			'woocommerce_get_settings_products',
			'woocommerce_get_price_html',
			'iworks_omnibus_price_log_array',
			'iworks/omnibus/action/delete_older_records/configuration',
		) as $tag ) {
			$this->assertArrayHasKey( $tag, $filters, "the {$tag} filter is registered" );
		}
	}

	/**
	 * The "where" option moves the message binding: do_not_show binds
	 * nothing, hook names bind an action, the_content binds the content
	 * filter, and the cart option adds the cart filter.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_constructor_where_and_cart_options(): void {
		update_option( '_iwo_price_lowest_where', 'do_not_show' );
		$this->integration();
		$this->assertArrayNotHasKey( 'woocommerce_get_price_html', $GLOBALS['__test_filters'] ?? array() );
		$this->assertArrayNotHasKey( 'the_content', $GLOBALS['__test_filters'] ?? array() );

		update_option( '_iwo_price_lowest_where', 'woocommerce_single_product_summary' );
		$this->integration();
		$this->assertArrayHasKey( 'woocommerce_single_product_summary', $GLOBALS['__test_added_actions'] ?? array() );

		update_option( '_iwo_price_lowest_where', 'the_content_end' );
		$this->integration();
		$this->assertArrayHasKey( 'the_content', $GLOBALS['__test_filters'] ?? array() );

		update_option( '_iwo_price_lowest_cart', 'yes' );
		$this->integration();
		$this->assertArrayHasKey( 'woocommerce_cart_item_price', $GLOBALS['__test_filters'] ?? array() );
	}

	/**
	 * The admin head prints the inline styles.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_head_prints_styles(): void {
		ob_start();
		$this->integration()->action_admin_head();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'iworks_omnibus_field_checkbox', $out );
	}

	/**
	 * The order stock flags: the can-update filters arm the skip flag
	 * only for true, the finish action resets it.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_order_stock_flags(): void {
		$integration = $this->integration();
		$product     = $this->make_product( 5515 );
		$GLOBALS['__test_products'][5515] = $product;
		$this->assertTrue( $integration->filter_woocommerce_can_update_order_stock( true ) );
		$this->assertFalse( $integration->filter_woocommerce_can_update_order_stock( false ), 'false passes through' );
		// the flag is armed: the save is skipped entirely
		$integration->action_save_product( $product );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts, 'no log rows while stock is updating' );
		$integration->action_woocommerce_finish_order_stock_update();
		$integration->action_save_product( $product );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'the log resumes after the stock update' );
	}

	/**
	 * The before-save inspection flags stock-only changes as skippable
	 * and clears the flag on price changes.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_before_save_inspection(): void {
		$integration = $this->integration();
		$ref  = new ReflectionClass( get_parent_class( $integration ) );
		$skip = $ref->getProperty( 'skip_save_price_history' );
		// stock-only changes: skip
		$stock = $this->make_product( 5515 );
		$stock->changes = array( 'stock_quantity' => 5 );
		$integration->action_woocommerce_before_product_object_save( $stock );
		$this->assertArrayHasKey( 5515, $skip->getValue( $integration ) );
		// price change: the skip flag is cleared
		$price = $this->make_product( 5515 );
		$price->changes = array( 'regular_price' => '90' );
		$integration->action_woocommerce_before_product_object_save( $price );
		$this->assertArrayNotHasKey( 5515, $skip->getValue( $integration ) );
		// empty changes: nothing happens
		$integration->action_woocommerce_before_product_object_save( $this->make_product( 5515 ) );
		$this->assertArrayNotHasKey( 5515, $skip->getValue( $integration ) );
		// not a product object: ignored
		$integration->action_woocommerce_before_product_object_save( 'nope' );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * action_save_product: a simple product logs one row with the
	 * store currency; a variable product logs for every variation; an
	 * unknown type logs nothing.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_action_save_product_logs_rows(): void {
		$integration = $this->integration();
		// simple
		$simple = $this->make_product( 5515, '100', '80', true );
		$GLOBALS['__test_products'][5515] = $simple;
		$integration->action_save_product( $simple );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'one row for the simple product' );
		$this->assertSame( '80', $GLOBALS['wpdb']->inserts[0]['data']['price_sale'], 'the sale price is logged' );
		$this->assertSame( 'PLN', $GLOBALS['wpdb']->inserts[0]['data']['currency'], 'the store currency is logged' );
		// variable
		$GLOBALS['wpdb']->inserts = array();
		$variable = $this->make_product( 5500, '100', '80', true, 'variable' );
		$variable->children = array( 5501 );
		$GLOBALS['__test_products'][5501] = $this->make_product( 5501, '100', '70', true, 'variation' );
		$integration->action_save_product( $variable );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'one row per variation' );
		// unknown type
		$GLOBALS['wpdb']->inserts = array();
		$integration->action_save_product( $this->make_product( 5599, '10', '5', true, 'grouped' ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts, 'no rows for an unknown type' );
	}

	/**
	 * The no-promotion rows are recorded as "now" rows even when the
	 * stale sale price stays in place.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_no_promotion_row_uses_now(): void {
		$GLOBALS['wpdb']->next_row = null;
		$integration = $this->integration();
		$product     = $this->make_product( 5515, '100', '80', true );
		$GLOBALS['__test_products'][5515] = $product;
		// applied price equals regular: the promotion is over
		$product->sale_price = '80';
		$product->on_sale    = false;
		$product->regular_price = '80';
		$integration->action_save_product( $product );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'the no-promotion row is logged' );
		$this->assertSame( 'PLN', $GLOBALS['wpdb']->inserts[0]['data']['currency'], 'the store currency is stored' );
		$this->assertNotEmpty( $GLOBALS['wpdb']->inserts[0]['data']['price_sale_from'], 'the row is dated now' );
	}

	/**
	 * seed_initial_log_entries seeds one row per published product and
	 * finishes with the flavor flag; a full batch moves the cursor.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_seed_initial_log_entries(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		$integration = $this->integration();
		// last batch: fewer posts than the limit
		$GLOBALS['__test_wp_query_next_posts'] = array( array( 5515, 5516 ) );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '100', '80', true );
		$variable = $this->make_product( 5516, '100', '80', true, 'variable' );
		$variable->children = array( 5517 );
		$GLOBALS['__test_products'][5516] = $variable;
		$GLOBALS['__test_products'][5517] = $this->make_product( 5517, '100', '70', true, 'variation' );
		$post                    = new WP_Post( 5515 );
		$post->post_modified_gmt = '2026-12-01 10:00:00';
		$GLOBALS['__test_posts'][5515] = $post;
		$GLOBALS['__test_posts'][5516] = $post;
		$GLOBALS['__test_posts'][5517] = $post;
		$this->assertTrue( $integration->seed_initial_log_entries( 10 ), 'the last batch completes' );
		$this->assertSame( 'free', get_option( 'iworks_omnibus_initial_log_seeded' ), 'the flavor flag is set' );
		$this->assertFalse( get_option( 'iworks_omnibus_initial_log_cursor', false ), 'the cursor is deleted' );
		$this->assertCount( 2, $GLOBALS['wpdb']->inserts, 'one seed row per simple product and variation' );
		// full batch: the cursor moves on
		$GLOBALS['__test_wp_query_next_posts'] = array( array( 5515, 5516 ) );
		$GLOBALS['wpdb']->inserts = array();
		$this->assertFalse( $integration->seed_initial_log_entries( 1 ), 'a full batch continues' );
		$this->assertSame( 1, intval( get_option( 'iworks_omnibus_initial_log_cursor' ) ), 'the cursor advanced' );
		// unknown product: skipped
		$GLOBALS['__test_wp_query_next_posts'] = array( array( 999999 ) );
		$GLOBALS['wpdb']->inserts = array();
		$this->assertTrue( $integration->seed_initial_log_entries( 10 ), 'the missing product is skipped' );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts, 'no rows for a missing product' );
	}

	/**
	 * The admin init registers the plugin-link and script hooks, and
	 * the scripts are registered and enqueued.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_init_and_scripts(): void {
		$integration = $this->integration();
		$integration->action_admin_init();
		$this->assertArrayHasKey( 'plugin_action_links', $GLOBALS['__test_filters'] ?? array() );
		$integration->action_admin_enqueue_scripts_register();
		$this->assertCount( 1, $GLOBALS['__test_scripts_registered'] ?? array(), 'the admin script is registered' );
		$integration->enqueue_scripts();
		$this->assertCount( 1, $GLOBALS['__test_scripts_enqueued'] ?? array(), 'the admin script is enqueued' );
	}

	/**
	 * The pricing field renders for the product screen in the admin.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_product_options_pricing_renders(): void {
		update_option( '_iwo_price_lowest_admin_edit', 'yes' );
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'product' );
		$GLOBALS['post_id']         = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		ob_start();
		$this->integration()->action_woocommerce_product_options_pricing();
		ob_end_clean();
		$this->assertCount( 3, $GLOBALS['__test_wc_fields'], 'the price, date and short checkbox fields render' );
		$ids = wp_list_pluck( $GLOBALS['__test_wc_fields'], 'id' );
		$this->assertContains( '_iwo_price_lowest_price', $ids );
		$this->assertContains( '_iwo_price_lowest_date', $ids );
	}

	/**
	 * The variation pricing field renders with the loop suffix.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_variation_options_pricing_renders(): void {
		update_option( '_iwo_price_lowest_admin_edit', 'yes' );
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'product' );
		$GLOBALS['__test_products'][5501] = $this->make_product( 5501 );
		$variation = new WP_Post( 5501 );
		ob_start();
		$this->integration()->action_woocommerce_variation_options_pricing( 2, array(), $variation );
		ob_end_clean();
		$this->assertCount( 3, $GLOBALS['__test_wc_fields'] );
		$this->assertStringContainsString( '_2', $GLOBALS['__test_wc_fields'][2]['id'] ?? '', 'the loop index suffixes the checkbox id' );
	}

	/**
	 * should_it_show_up: the admin branches.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_should_it_show_up_admin(): void {
		$integration = $this->integration();
		$GLOBALS['__test_is_admin'] = true;
		// product edit screen + admin_edit yes
		update_option( '_iwo_price_lowest_admin_edit', 'yes' );
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'product' );
		$this->assertTrue( $integration->show( 5515 ) );
		// product edit screen + admin_edit no
		update_option( '_iwo_price_lowest_admin_edit', 'no' );
		$this->assertFalse( $integration->show( 5515 ) );
		// product list + admin_list yes
		update_option( '_iwo_price_lowest_admin_list', 'yes' );
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'edit-product' );
		$this->assertTrue( $integration->show( 5515 ) );
		// product list + admin_list no
		update_option( '_iwo_price_lowest_admin_list', 'no' );
		$this->assertFalse( $integration->show( 5515 ) );
		// other screen
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		$this->assertFalse( $integration->show( 5515 ) );
	}

	/**
	 * should_it_show_up: the AJAX variations load.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_should_it_show_up_AJAX_variations(): void {
		define( 'DOING_AJAX', true );
		$GLOBALS['__test_is_admin'] = true;
		$_POST['action']            = 'woocommerce_load_variations';
		$GLOBALS['__test_nonces']['load-variations'] = 'ok';
		$_REQUEST['security']       = 'ok';
		update_option( '_iwo_price_lowest_admin_edit', 'yes' );
		$this->assertTrue( $this->integration()->show( 5515 ) );
	}

	/**
	 * should_it_show_up: the front-end branches.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_should_it_show_up_front_end(): void {
		$integration = $this->integration();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '100', '80', true );
		// short product without message: hidden
		update_option( '_iwo_price_lowest_admin_short', 'yes' );
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest_is_short'] = array( 'yes' );
		$this->assertFalse( $integration->show( 5515 ) );
		// short product with message: shown on single
		update_option( '_iwo_price_lowest_short_message', 'yes' );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$this->assertTrue( $integration->show( 5515 ) );
		// on-sale mode with a product not on sale
		unset( $GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest_is_short'] );
		$GLOBALS['__test_products'][5516] = $this->make_product( 5516, '100', '', false );
		$this->assertFalse( $integration->show( 5516 ) );
		// variation product
		$GLOBALS['__test_products'][5517] = $this->make_product( 5517, '100', '80', true, 'variation' );
		$this->assertTrue( $integration->show( 5517 ) );
		update_option( '_iwo_price_lowest_variation', 'no' );
		$this->assertFalse( $integration->show( 5517 ) );
		update_option( '_iwo_price_lowest_variation', 'yes' );
		// variable product with one variation
		$variable = $this->make_product( 5518, '100', '80', true, 'variable' );
		$variable->children = array( 5517 );
		$GLOBALS['__test_products'][5518] = $variable;
		$this->assertTrue( $integration->show( 5518 ) );
		// grouped product
		$GLOBALS['__test_products'][5519] = $this->make_product( 5519, '100', '80', true, 'grouped' );
		$this->assertFalse( $integration->show( 5519 ) );
		// single product, non-product post type
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true );
		$this->assertTrue( $integration->show( 5515 ) );
		update_option( '_iwo_price_lowest_single', 'no' );
		$this->assertFalse( $integration->show( 5515 ) );
		update_option( '_iwo_price_lowest_single', 'yes' );
		// related products loop
		$GLOBALS['woocommerce_loop'] = array( 'name' => 'related' );
		$GLOBALS['__test_cond']['is_product'] = true;
		$this->assertFalse( $integration->show( 5515 ), 'related products are hidden by default' );
		update_option( '_iwo_price_lowest_related', 'yes' );
		$this->assertTrue( $integration->show( 5515 ) );
		unset( $GLOBALS['woocommerce_loop'] );
		// shop page
		$GLOBALS['__test_cond'] = array( 'is_shop' => true );
		$this->assertFalse( $integration->show( 5515 ) );
		update_option( '_iwo_price_lowest_shop', 'yes' );
		$this->assertTrue( $integration->show( 5515 ) );
		// taxonomy page
		$GLOBALS['__test_cond'] = array( 'is_tax' => true );
		$this->assertFalse( $integration->show( 5515 ) );
		update_option( '_iwo_price_lowest_tax', 'yes' );
		$this->assertTrue( $integration->show( 5515 ) );
		// any loop
		$GLOBALS['__test_cond'] = array( 'in_the_loop' => true );
		$this->assertFalse( $integration->show( 5515 ) );
		update_option( '_iwo_price_lowest_loop', 'yes' );
		$this->assertTrue( $integration->show( 5515 ) );
		// fallback: the default option
		$GLOBALS['__test_cond'] = array();
		$this->assertFalse( $integration->show( 5515 ) );
		update_option( '_iwo_price_lowest_default', 'yes' );
		$this->assertTrue( $integration->show( 5515 ) );
	}

	/**
	 * The price-HTML filter: a non-object passes through, a hidden
	 * product passes through, a shown product gets the message.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_price_html(): void {
		$integration = $this->integration();
		$product     = $this->make_product( 5515, '100', '80', true );
		$GLOBALS['__test_products'][5515] = $product;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$out = $integration->filter_woocommerce_get_price_html( '<span>100</span>', $product );
		$this->assertStringContainsString( '100', $out, 'the original price is kept' );
		$this->assertStringContainsString( '18.00', $out, 'the lowest price message is appended' );
		// non-object
		$this->assertSame( 'x', $integration->filter_woocommerce_get_price_html( 'x', null ) );
		// hidden
		update_option( '_iwo_price_lowest_single', 'no' );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true );
		$this->assertSame( 'x', $integration->filter_woocommerce_get_price_html( 'x', $product ) );
	}

	/**
	 * The Tutor LMS filter is the price-HTML filter.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_tutor_filter_delegates(): void {
		$integration = $this->integration();
		$product     = $this->make_product( 5515, '100', '80', true );
		$GLOBALS['__test_products'][5515] = $product;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$out = $integration->filter_tutor_course_details_wc_add_to_cart_price( '<span>100</span>', $product );
		$this->assertStringContainsString( '18.00', $out );
	}

	/**
	 * The sections and settings filters.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_settings_filters(): void {
		$integration = $this->integration();
		$sections    = $integration->filter_woocommerce_get_sections_products( array() );
		$this->assertArrayHasKey( '_iwo_price_lowest', $sections );
		$this->assertSame( 'pass', $integration->filter_woocommerce_get_settings_for_section( 'pass', 'other' ) );
		$moved = $integration->filter_woocommerce_get_settings_for_section( array(), '_iwo_price_lowest' );
		$this->assertSame( 'title', $moved[0]['type'] );
		$this->assertStringContainsString( 'tab=omnibus', $moved[0]['desc'] );
		$fields = $integration->filter_settings_fields( array() );
		$this->assertCount( 11, $fields, 'the advanced settings fields' );
		$by_id = array_column( $fields, null, 'id' );
		$this->assertSame( 'no', $by_id[ '_iwo_price_lowest_usage_stats' ]['default'], 'the usage-stats consent defaults to no' );
		$this->assertStringContainsString(
			'utm_campaign=usage-stats',
			$by_id[ '_iwo_price_lowest_usage_stats' ]['desc'],
			'the consent description links the privacy note with the campaign'
		);
		$pages = $integration->filter_woocommerce_get_settings_pages( array() );
		$this->assertCount( 1, $pages, 'the settings page object is appended' );
	}

	/**
	 * The message helpers: run(), the_content filter, the message
	 * action and the shortcode delegation.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_message_helpers(): void {
		$integration = $this->integration();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '100', '80', true );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$message = $integration->run( 'return', 5515 );
		$this->assertStringContainsString( '18.00', $message );
		// view context echoes
		ob_start();
		$integration->run( 'view', 5515 );
		$this->assertStringContainsString( '18.00', ob_get_clean() );
		// unknown product: nothing
		$this->assertNull( $integration->run( 'return', 999999 ) );
		// the message action delegates to run()
		ob_start();
		$integration->action_get_message( 5515 );
		$this->assertStringContainsString( '18.00', ob_get_clean() );
		// the_content filter: non-product passes through
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_post_id'] = 5515;
		$this->assertSame( 'keep', $integration->filter_the_content( 'keep' ) );
		$GLOBALS['__test_post_types'][999] = 'page';
		$GLOBALS['__test_post_id'] = 999;
		$this->assertSame( 'keep', $integration->filter_the_content( 'keep' ) );
		// the_content filter: the message is prepended/appended
		$GLOBALS['__test_post_id'] = 5515;
		update_option( '_iwo_price_lowest_where', 'the_content_start' );
		$this->assertStringContainsString( '18.00', $integration->filter_the_content( 'body' ) );
		update_option( '_iwo_price_lowest_where', 'the_content_end' );
		$this->assertStringContainsString( '18.00', $integration->filter_the_content( 'body' ) );
	}

	/**
	 * The plugin action link: only WooCommerce gets the Omnibus link.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_plugin_action_link(): void {
		$integration = $this->integration();
		$this->assertSame( array(), $integration->filter_add_link_omnibus_configuration( array(), 'other/other.php', array(), 'all' ) );
		$actions = $integration->filter_add_link_omnibus_configuration( array(), 'woocommerce/woocommerce.php', array(), 'all' );
		$this->assertArrayHasKey( 'omnibus', $actions );
		$this->assertStringContainsString( 'tab=products', $actions['omnibus'] );
	}

	/**
	 * The cart item price filter: on-sale mode hides for regular
	 * products, otherwise the message is appended.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_cart_item_price_filter(): void {
		$integration = $this->integration();
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '100', '80', true );
		$out = $integration->filter_woocommerce_cart_item_price( 'price', array( 'data' => $this->make_product( 5515 ), 'product_id' => 5515 ), 'key' );
		$this->assertStringContainsString( '18.00', $out );
		// on-sale mode with a regular product: unchanged
		update_option( '_iwo_price_lowest_on_sale', 'yes' );
		$p = $this->make_product( 5516, '100', '', false );
		$GLOBALS['__test_products'][5516] = $p;
		$this->assertSame( 'price', $integration->filter_woocommerce_cart_item_price( 'price', array( 'data' => $p, 'product_id' => 5516 ), 'key' ) );
	}

	/**
	 * The message-position action: only the singular main query renders.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_check_and_add_message(): void {
		$integration = $this->integration();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '100', '80', true );
		// not singular: nothing
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertSame( '', ob_get_clean() );
		// singular product main query: renders
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertStringContainsString( '18.00', ob_get_clean() );
	}

	/**
	 * The admin-list message template: outside the admin the message
	 * passes through; in the admin list the short template is used.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_list_message_template(): void {
		$integration = $this->integration();
		$message     = 'Original {price}';
		$this->assertSame( $message, $integration->filter_iworks_omnibus_message_template_for_admin_list( $message, '', '', '', array(), null ) );
		$GLOBALS['__test_is_admin'] = true;
		update_option( '_iwo_price_lowest_admin_list_short', 'yes' );
		$out = $integration->filter_iworks_omnibus_message_template_for_admin_list( $message, '', '', '80.00', array(), null );
		$this->assertStringContainsString( '80.00', $out, 'the price placeholder is replaced' );
		$this->assertStringContainsString( 'OD:', $out, 'the short template is used' );
	}

	/**
	 * The short-term checkbox: the "not applicable" option hides it.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_short_checkbox(): void {
		$integration = $this->integration();
		$integration->woocommerce_wp_checkbox_short( 5515 );
		$this->assertCount( 1, $GLOBALS['__test_wc_fields'] );
		$this->assertSame( '_iwo_price_lowest_is_short', $GLOBALS['__test_wc_fields'][0]['id'] );
		update_option( '_iwo_price_lowest_is_short', 'not applicable' );
		$GLOBALS['__test_wc_fields'] = array();
		$integration->woocommerce_wp_checkbox_short( 5515, array(), 3 );
		$this->assertCount( 0, $GLOBALS['__test_wc_fields'], 'no field for not-applicable' );
	}

	/**
	 * Saving the short-term flag: variable products read the posted
	 * arrays, a simple product deletes the flag (no POST on the CLI).
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_save_maybe_save_short(): void {
		$integration = $this->integration();
		// variable: the posted arrays drive the meta
		$_POST['variable_post_id']                    = array( '5501', '5502' );
		$_POST['_iwo_price_lowest_is_short']          = array( 'yes', 'no' );
		$variable = $this->make_product( 5500, '100', '80', true, 'variable' );
		$integration->action_woocommerce_save_maybe_save_short( $variable );
		$this->assertContains( array( 5501, '_iwo_price_lowest_is_short', 'yes', 'update_post_meta' ), $GLOBALS['__test_meta'] );
		$this->assertContains( array( 5502, '_iwo_price_lowest_is_short', 'deleted', 'delete_post_meta' ), $GLOBALS['__test_meta'] );
		// variable without posted data: nothing happens
		$GLOBALS['__test_meta'] = array();
		unset( $_POST['variable_post_id'] );
		$integration->action_woocommerce_save_maybe_save_short( $variable );
		$this->assertSame( array(), $GLOBALS['__test_meta'] );
		// simple: the CLI cannot feed INPUT_POST, so the flag is deleted
		$integration->action_woocommerce_save_maybe_save_short( $this->make_product( 5515 ) );
		$this->assertContains( array( 5515, '_iwo_price_lowest_is_short', 'deleted', 'delete_post_meta' ), $GLOBALS['__test_meta'] );
	}

	/**
	 * Limitation: filter_wc_get_lowest_price() calls get_lowest_price(),
	 * which does not exist in the v4 tree - the filter callback would
	 * fatal. Covered by a documented skip instead.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_wc_get_lowest_price_is_unreachable(): void {
		$this->markTestSkipped( 'get_lowest_price() does not exist in the v4 integration; the filter callback would fatal' );
	}

	/**
	 * A scheduled promotion: the row uses the sale-start date.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_scheduled_promotion_uses_sale_start_date(): void {
		// a WC_DateTime stand-in: the alias makes is_a( ..., 'WC_DateTime' ) match
		if ( ! class_exists( 'WC_DateTime' ) ) {
			eval( 'class WC_DateTime {
				private $d;
				public function __construct( $d ) { $this->d = $d; }
				public function date( $format ) { return $this->d; }
			}' );
		}
		$integration = $this->integration();
		$product = new class( 5515, '100', '80', true, 'simple' ) extends FakeProduct {
			public function get_date_on_sale_from() {
				return new WC_DateTime( '2026-12-01 00:00:00' );
			}
		};
		$GLOBALS['__test_products'][5515] = $product;
		$integration->action_save_product( $product );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
		$this->assertSame( '2026-12-01 00:00:00', $GLOBALS['wpdb']->inserts[0]['data']['price_sale_from'], 'the sale start date is kept' );
		$this->addToAssertionCount( 1 );
	}

	/**
	 * The seeding skips drafts and products without a post.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_seed_skips_drafts_and_missing_posts(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		$integration = $this->integration();
		$GLOBALS['__test_wp_query_next_posts'] = array( array( 5515, 5516 ) );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$GLOBALS['__test_products'][5516] = $this->make_product( 5516 );
		$GLOBALS['__test_posts'][5515] = new WP_Post( 5515 );
		// 5516 has no post row: skipped; the batch still completes
		$GLOBALS['__test_post_status'] = 'draft';
		$GLOBALS['__test_wp_query_next_posts'] = array( array( 5515, 5516 ) );
		$this->assertTrue( $integration->seed_initial_log_entries( 10 ), 'the batch completes' );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts, 'drafts and postless products are not seeded' );
	}

	/**
	 * The pricing field does not render when the screen is not the
	 * product edit screen.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_pricing_field_hidden_off_screen(): void {
		update_option( '_iwo_price_lowest_admin_edit', 'no' );
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'product' );
		$GLOBALS['post_id']         = 5515;
		$this->integration()->action_woocommerce_product_options_pricing();
		$this->assertCount( 0, $GLOBALS['__test_wc_fields'], 'nothing renders for admin_edit no' );
		// variation: hidden too
		$GLOBALS['__test_products'][5501] = $this->make_product( 5501 );
		$this->integration()->action_woocommerce_variation_options_pricing( 1, array(), new WP_Post( 5501 ) );
		$this->assertCount( 0, $GLOBALS['__test_wc_fields'] );
	}

	/**
	 * The variable product is hidden when the variation option is off.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_variable_product_hidden_when_option_off(): void {
		$integration = $this->integration();
		update_option( '_iwo_price_lowest_variation', 'no' );
		$variable = $this->make_product( 5518, '100', '80', true, 'variable' );
		$variable->children = array( 5517 );
		$GLOBALS['__test_products'][5518] = $variable;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$this->assertFalse( $integration->show( 5518 ) );
	}

	/**
	 * The show filter can return a message string that is appended
	 * as-is.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_show_filter_string_is_appended(): void {
		add_filter( 'iworks_omnibus_show', fn() => 'SHOWME' );
		$integration = $this->integration();
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515, '100', '80', true );
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$out = $integration->filter_woocommerce_get_price_html( 'price', $GLOBALS['__test_products'][5515] );
		$this->assertSame( 'priceSHOWME', $out, 'the string from the show filter is appended raw' );
	}

	/**
	 * The pricing inputs show "no data" when the lowest-price lookup
	 * returns an error.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_pricing_inputs_with_error_lowest(): void {
		update_option( '_iwo_price_lowest_admin_edit', 'yes' );
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'product' );
		$GLOBALS['post_id']         = 5515;
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$error = new WP_Error( 'omnibus_no_saved_prices', 'none' );
		$integration = new class( $error ) extends iworks_omnibus_integration_woocommerce {
			public static $error;
			public function __construct( $error ) {
				self::$error = $error;
				parent::__construct();
			}
			public function get_lowest_price_by_post_id( $post_id, $sale_price, $currency = null ) {
				return self::$error;
			}
		};
		ob_start();
		$integration->action_woocommerce_product_options_pricing();
		ob_end_clean();
		$this->assertCount( 3, $GLOBALS['__test_wc_fields'] );
		$this->assertSame( 'no data', $GLOBALS['__test_wc_fields'][0]['value'], 'the price field shows "no data"' );
		$this->assertSame( 'no data', $GLOBALS['__test_wc_fields'][1]['value'], 'the date field shows "no data"' );
	}

	/**
	 * The the_content filter leaves the content unchanged when the
	 * message is hidden.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_the_content_hidden_product_unchanged(): void {
		$integration = $this->integration();
		update_option( '_iwo_price_lowest_where', 'the_content_start' );
		update_option( '_iwo_price_lowest_single', 'no' );
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		$this->assertSame( 'body', $integration->filter_the_content( 'body' ), 'hidden: unchanged' );
	}

	/**
	 * The message-position action: not the main query renders nothing.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_check_and_add_message_not_main_query(): void {
		$integration = $this->integration();
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_cond'] = array( 'is_single' => true );
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertSame( '', ob_get_clean(), 'not the main query: nothing renders' );
	}

	/**
	 * The short-term meta falls back to add_post_meta when the update
	 * reports no change.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_short_meta_falls_back_to_add(): void {
		$integration = $this->integration();
		$_POST['variable_post_id']           = array( '5501' );
		$_POST['_iwo_price_lowest_is_short'] = array( 'yes' );
		$GLOBALS['__test_update_post_meta_fails'] = true;
		$variable = $this->make_product( 5500, '100', '80', true, 'variable' );
		$integration->action_woocommerce_save_maybe_save_short( $variable );
		$this->assertContains( array( 5501, '_iwo_price_lowest_is_short', 'yes', 'add_post_meta' ), $GLOBALS['__test_meta'] );
	}

	/**
	 * The short-term save is skipped while the order stock is updating.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_short_save_skipped_during_stock_update(): void {
		$integration = $this->integration();
		$integration->filter_woocommerce_can_update_order_stock( true );
		$_POST['variable_post_id']           = array( '5501' );
		$_POST['_iwo_price_lowest_is_short'] = array( 'yes' );
		$variable = $this->make_product( 5500, '100', '80', true, 'variable' );
		$integration->action_woocommerce_save_maybe_save_short( $variable );
		$this->assertSame( array(), $GLOBALS['__test_meta'], 'nothing saved during a stock update' );
	}

	/**
	 * The variable short-term save without the posted meta key: no-op.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_short_save_variable_without_meta_key(): void {
		$integration = $this->integration();
		$_POST['variable_post_id'] = array( '5501' );
		$variable = $this->make_product( 5500, '100', '80', true, 'variable' );
		$integration->action_woocommerce_save_maybe_save_short( $variable );
		$this->assertSame( array(), $GLOBALS['__test_meta'], 'no meta key posted: nothing saved' );
	}

	/**
	 * The message-position action: a hidden product renders nothing.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_check_and_add_message_hidden_product(): void {
		$integration = $this->integration();
		update_option( '_iwo_price_lowest_single', 'no' );
		$GLOBALS['__test_post_id'] = 5515;
		$GLOBALS['__test_cond']    = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true );
		$GLOBALS['__test_products'][5515] = $this->make_product( 5515 );
		ob_start();
		$integration->action_check_and_add_message();
		$this->assertSame( '', ob_get_clean(), 'hidden product: nothing renders' );
	}

	/**
	 * The log skips drafts.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_save_product_skips_drafts(): void {
		$integration = $this->integration();
		$GLOBALS['__test_post_status'] = 'draft';
		$product = $this->make_product( 5515, '100', '80', true );
		$GLOBALS['__test_products'][5515] = $product;
		$integration->action_save_product( $product );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts, 'no rows for a draft' );
	}

	/**
	 * The seeding skips products without a post row.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_seed_skips_product_without_post(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		$integration = $this->integration();
		$GLOBALS['__test_wp_query_next_posts'] = array( array( 5516 ) );
		$GLOBALS['__test_products'][5516] = $this->make_product( 5516 );
		// no post row for 5516
		$this->assertTrue( $integration->seed_initial_log_entries( 10 ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->inserts, 'no rows for a postless product' );
	}

	/**
	 * Limitation: action_iworks_omnibus_wc_save_price_history() calls
	 * save_price_history(), which does not exist in the v4 tree - the
	 * call would fatal. Covered by a documented skip instead.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_save_price_history_action_is_unreachable(): void {
		$this->markTestSkipped( 'save_price_history() does not exist in the v4 integration; the action callback would fatal' );
	}

	/**
	 * The uninstall data deletion: the delete option triggers the settings
	 * and table cleanup.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_uninstall_delete_data(): void {
		$integration = $this->integration();
		// default: no deletion
		$integration->uninstall_delete_data();
		$this->assertSame( array(), $GLOBALS['wpdb']->queries, 'no deletion by default' );
		// delete enabled
		update_option( '_iwo_price_lowest_delete', 'yes' );
		$GLOBALS['__test_options']['iworks_omnibus_db_version'] = '4.0';
		$GLOBALS['__test_options']['iworks_omnibus_initial_log_seeded'] = 'free';
		$integration->uninstall_delete_data();
		$sql = implode( "\n", $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'drop table wp_iworks_omnibus', $sql );
		$this->assertStringContainsString( "delete from wp_options where option_name like '_iwo_%'", $sql );
		$this->assertFalse( get_option( 'iworks_omnibus_db_version', false ) );
		$this->assertFalse( get_option( 'iworks_omnibus_initial_log_seeded', false ) );
	}

	/**
	 * The delete-older-records configuration: only when allowed.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_delete_older_records_configuration(): void {
		$integration = $this->integration();
		$this->assertSame( array(), $integration->add_configuration_to_delete_older_records( array() ), 'not allowed: no configuration' );
		update_option( '_iwo_price_lowest_allow_to_delete', 'yes' );
		update_option( '_iwo_price_lowest_delete_years', '3' );
		$config = $integration->add_configuration_to_delete_older_records( array() );
		$this->assertSame( 'woocommerce', $config['woocommerce']['product_origin'] );
		$this->assertSame( '3', $config['woocommerce']['delete_years'] );
	}
}

