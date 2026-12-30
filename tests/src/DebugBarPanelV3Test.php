<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the v3 Debug Bar panel. The class name is shared with the
 * v4 tree and the v4 panel is loaded into the main process by
 * DebugBarPanelTest, so this class runs in a separate process and
 * requires the v3 file explicitly.
 *
 * The v3 panel is simpler than v4: no plugin info block, no admin
 * hints, and it works on the front end (prerender() hides it in the
 * admin).
 *
 * @since 4.0.0
 */
class DebugBarPanelV3Test extends TestCase {

	private $panel;

	protected function setUp(): void {
		$GLOBALS['wpdb']                 = new SpyWpdb();
		$GLOBALS['wpdb']->iworks_omnibus = 'wp_iworks_omnibus';
		$GLOBALS['__test_options']       = array();
		$GLOBALS['__test_filters']       = array();
		$GLOBALS['__test_titles']        = array();
		$GLOBALS['__test_products']      = array();
		$GLOBALS['__test_is_admin']      = false;
		$GLOBALS['__test_cond']          = array();
		$GLOBALS['__test_post_id']       = 0;
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/integration/class-iworks-omnibus-integration-debug-bar-panel.php';
		$this->panel = new iworks_omnibus_integration_debug_bar_panel();
	}

	private function invoke( string $method, ...$args ) {
		$m = new ReflectionMethod( $this->panel, $method );
		return $m->invoke( $this->panel, ...$args );
	}

	private function render(): string {
		ob_start();
		$this->panel->render();
		return ob_get_clean();
	}

	/**
	 * A product fake with a title and optional variations, enough for
	 * the panel's product info block.
	 *
	 * @since 4.0.0
	 */
	private function make_product( $id, $type = 'simple', $variations = array() ) {
		return new class( $id, $type, $variations ) extends WC_Product {
			public $id;
			public $type;
			public $variations;
			public function __construct( $id, $type, $variations ) {
				$this->id         = $id;
				$this->type       = $type;
				$this->variations = $variations;
			}
			public function get_id() {
				return $this->id;
			}
			public function get_type() {
				return $this->type;
			}
			public function get_title() {
				return 'Test product ' . $this->id;
			}
			public function get_available_variations() {
				return $this->variations;
			}
			public function get_children() {
				return wp_list_pluck( $this->variations, 'variation_id' );
			}
		};
	}

	/** Put the render() context on a single product page. */
	private function on_product( $id, $product ): void {
		$GLOBALS['__test_cond']     = array( 'is_single' => true, 'is_main_query' => true, 'is_product' => true, 'is_singular_type' => 'product' );
		$GLOBALS['__test_post_id']  = $id;
		$GLOBALS['__test_products'][ $id ] = $product;
	}

	/**
	 * init() sets the panel title; prerender() shows the panel on the
	 * front end and hides it in the admin.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_init_and_prerender(): void {
		$this->panel->init();
		$this->assertSame( 'Omnibus', end( $GLOBALS['__test_debug_bar_titles'] ), 'the panel title is set' );
		$this->panel->prerender();
		$this->assertTrue( $GLOBALS['__test_debug_bar_visible'], 'the panel is visible on the front end' );
		$GLOBALS['__test_is_admin'] = true;
		$this->panel->prerender();
		$this->assertFalse( $GLOBALS['__test_debug_bar_visible'], 'the panel is hidden in the admin' );
	}

	/**
	 * Outside a single product page the panel explains the context is
	 * not a product.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_render_outside_product(): void {
		$GLOBALS['__test_cond'] = array();
		$out                    = $this->render();
		$this->assertStringContainsString( '<div id="debug-bar-omnibus">', $out, 'the panel wrapper is printed' );
		$this->assertStringContainsString( 'The selected content is not a product.', $out, 'the non-product message is printed' );
		$this->assertStringContainsString( '</div>', $out, 'the panel wrapper is closed' );
	}

	/**
	 * A simple product renders the product info block and, before the
	 * migration, both the changes log and the legacy saved prices.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_render_simple_product_before_migration(): void {
		$this->on_product( 5515, $this->make_product( 5515 ) );
		$GLOBALS['__test_options']['woocommerce_currency'] = 'USD';
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn ( $value, $post_id ) => array(
				array( 'price' => '100', 'price_sale' => '80', 'timestamp' => time() - DAY_IN_SECONDS, 'currency' => 'USD' ),
			) ),
		);
		$GLOBALS['__test_filters']['iworks_omnibus_prices_array'] = array(
			array( 'callback' => fn ( $value, $post_id ) => array(
				array( 'price' => '90', 'timestamp' => time() - 2 * DAY_IN_SECONDS ),
			) ),
		);
		$out = $this->render();
		$this->assertStringContainsString( '<h3>Product info</h3>', $out, 'the product info block is printed' );
		$this->assertStringContainsString( '<dd>5515</dd>', $out, 'the product id is printed' );
		$this->assertStringContainsString( '<dd>simple</dd>', $out, 'the product type is printed' );
		$this->assertStringContainsString( '<dd>Test product 5515</dd>', $out, 'the product title is printed' );
		$this->assertStringContainsString( '<dd>USD</dd>', $out, 'the currency is printed' );
		$this->assertStringContainsString( 'Product changes log', $out, 'the changes log section is printed' );
		$this->assertStringContainsString( '<td>100</td>', $out, 'the log row price is printed' );
		$this->assertStringContainsString( '<td>80</td>', $out, 'the log row sale price is printed' );
		$this->assertStringContainsString( '<td>USD</td>', $out, 'the log row currency is printed' );
		$this->assertStringContainsString( 'Product saved prices', $out, 'the legacy section is printed before migration' );
		$this->assertStringContainsString( '<td>90</td>', $out, 'the saved price row is printed' );
		$this->assertStringContainsString( '</div>', $out, 'the panel wrapper is closed' );
	}

	/**
	 * After the v3 migration the v3 log table (with the ID column) is
	 * used and the legacy saved-prices section is gone.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_render_simple_product_after_migration(): void {
		$this->on_product( 5515, $this->make_product( 5515 ) );
		add_filter( 'iworks/omnibus/v3/get/migration/status', fn () => 'migrated' );
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => fn ( $value, $post_id ) => array(
				array( 'ID' => 7, 'price' => '100', 'price_regular' => '100', 'timestamp' => time() - DAY_IN_SECONDS ),
			) ),
		);
		$out = $this->render();
		$this->assertStringContainsString( '<th>ID</th>', $out, 'the v3 table has the ID column' );
		$this->assertStringContainsString( '<td>7</td>', $out, 'the v3 row id is printed' );
		$this->assertStringContainsString( '<td>100</td>', $out, 'the regular price is printed' );
		$this->assertStringNotContainsString( 'Product saved prices', $out, 'the legacy section is hidden after migration' );
	}

	/**
	 * A variable product renders the changes log per variation and the
	 * saved prices per child.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_render_variable_product(): void {
		$this->on_product(
			5500,
			$this->make_product(
				5500,
				'variable',
				array(
					array( 'variation_id' => 6001 ),
					array( 'variation_id' => 6002 ),
				)
			)
		);
		$GLOBALS['__test_titles'][6001] = 'Variation One';
		$GLOBALS['__test_titles'][6002] = 'Variation Two';
		$out                            = $this->render();
		$this->assertStringContainsString( '<h5>Variation One</h5>', $out, 'the first variation heading' );
		$this->assertStringContainsString( '<h5>Variation Two</h5>', $out, 'the second variation heading' );
		$this->assertSame( 4, substr_count( $out, 'There is no price history recorded.' ), 'each variation renders its own log table, in both sections' );
		$this->assertStringContainsString( 'Variation One (id: 6001)', $out, 'the first child is listed in the legacy section' );
		$this->assertStringContainsString( 'Variation Two (id: 6002)', $out, 'the second child is listed in the legacy section' );
	}

	/**
	 * An unsupported product type gets the dedicated message.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_render_unsupported_product_type(): void {
		$this->on_product( 5515, $this->make_product( 5515, 'external' ) );
		$out = $this->render();
		$this->assertStringContainsString( 'The selected product type is not supported.', $out, 'the unsupported message is printed' );
	}

	/**
	 * show_log_table(): an empty log reports no history; missing sale
	 * prices and currencies fall back to a dash.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_show_log_table_branches(): void {
		ob_start();
		$this->invoke( 'show_log_table', array() );
		$this->assertStringContainsString( 'There is no price history recorded.', ob_get_clean(), 'an empty log is reported' );

		ob_start();
		$this->invoke(
			'show_log_table',
			array(
				array( 'price' => '100', 'timestamp' => time() - DAY_IN_SECONDS ),
				array( 'price' => '80', 'price_sale' => '60', 'timestamp' => time() - 2 * DAY_IN_SECONDS, 'currency' => 'USD' ),
			)
		);
		$out = ob_get_clean();
		$this->assertStringContainsString( '<th>Regular Price</th>', $out, 'the table head' );
		$this->assertStringContainsString( '<td>100</td>', $out, 'the first price' );
		$this->assertStringContainsString( '<td>&mdash;</td>', $out, 'a missing sale price is a dash' );
		$this->assertStringContainsString( '<td>60</td>', $out, 'the sale price' );
		$this->assertStringContainsString( '<td>&mdash;</td>', $out, 'a missing currency is a dash' );
		$this->assertStringContainsString( '<td>USD</td>', $out, 'the currency' );
		$this->assertStringNotContainsString( '<svg', $out, 'the legacy table draws no chart' );
	}

	/**
	 * show_log_table_v3(): the diff-in-days column, the faded rows for
	 * entries older than the window, and the price_regulat fallback.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_show_log_table_v3_rows(): void {
		ob_start();
		$this->invoke( 'show_log_table_v3', array() );
		$this->assertStringContainsString( 'There is no price history recorded.', ob_get_clean(), 'an empty log is reported' );

		ob_start();
		$this->invoke(
			'show_log_table_v3',
			array(
				array( 'ID' => 7, 'price' => '90', 'timestamp' => time() - 40 * DAY_IN_SECONDS ),
				array( 'ID' => 8, 'price_regular' => '100', 'price_sale' => '60', 'timestamp' => time() - DAY_IN_SECONDS ),
			)
		);
		$out = ob_get_clean();
		$this->assertStringContainsString( '<th>ID</th>', $out, 'the table head' );
		$this->assertStringContainsString( '<th>Days</th>', $out, 'the days column' );
		$this->assertStringContainsString( '<tr style="opacity:.3">', $out, 'an entry older than 30 days is faded' );
		$this->assertStringContainsString( '<td>90</td>', $out, 'the price fallback when price_regular is missing' );
		$this->assertStringContainsString( '<td>100</td>', $out, 'the regular price' );
		$this->assertStringContainsString( '<td>60</td>', $out, 'the sale price' );
		$this->assertStringContainsString( '<td>40</td>', $out, 'the diff-in-days value' );
		$this->assertStringContainsString( '<td>&mdash;</td>', $out, 'a missing sale price is a dash' );
	}

	/**
	 * show_log_table_v3(): the chart draws one polyline per price
	 * series and skips entries without usable data. The only
	 * unreachable lines are the redundant empty($timestamp) guards
	 * after the polyline loop headers already continue on empty
	 * timestamps (dead code, lines 300 and 332).
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_show_log_table_v3_chart(): void {
		$now = time();
		ob_start();
		$this->invoke(
			'show_log_table_v3',
			array(
				// Unsorted on purpose: the first row seeds the date
				// window and the second row (earlier timestamp, higher
				// prices) exercises the min/max updates.
				array( 'ID' => 1, 'price_regular' => '100', 'price_sale' => '80', 'timestamp' => $now - DAY_IN_SECONDS ),
				array( 'ID' => 2, 'price_regular' => '120', 'price_sale' => '90', 'timestamp' => $now - 3 * DAY_IN_SECONDS ),
				array( 'ID' => 3, 'price_regular' => '90', 'price_sale' => '70', 'timestamp' => $now ),
				// A sale-only and a regular-only entry: each skips one
				// polyline.
				array( 'ID' => 4, 'price' => '65', 'price_sale' => '65', 'timestamp' => $now + HOUR_IN_SECONDS ),
				array( 'ID' => 5, 'price' => '95', 'price_regular' => '95', 'timestamp' => $now + 2 * HOUR_IN_SECONDS ),
				// An entry without a timestamp is skipped by both
				// polylines.
				array( 'ID' => 6, 'price' => '70', 'timestamp' => 0 ),
			)
		);
		$out = ob_get_clean();
		$this->assertStringContainsString( '<section class="omnibus-draw">', $out, 'the chart section is printed' );
		$this->assertStringContainsString( '<svg viewBox="0 0 500 110">', $out, 'the svg viewBox' );
		$this->assertStringContainsString( 'stroke="#07d"', $out, 'the regular price polyline' );
		$this->assertStringContainsString( 'stroke="#c20"', $out, 'the sale price polyline' );
		$this->assertStringContainsString( '</svg>', $out, 'the chart is closed' );

		// A single-row log draws no chart.
		ob_start();
		$this->invoke( 'show_log_table_v3', array( array( 'ID' => 1, 'price_regular' => '100', 'timestamp' => $now ) ) );
		$this->assertStringNotContainsString( '<svg', ob_get_clean(), 'one point: no chart' );
	}

	/**
	 * get_currency(): the base currency alone, or the base with the
	 * active (multi-currency) currency in parentheses.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_currency(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'USD';
		$GLOBALS['__test_post_id']                         = 5515;
		$this->assertSame( 'USD', $this->invoke( 'get_currency' ), 'no filter: the base currency' );
		add_filter( 'iworks/omnibus/logger/v4/get/currency', fn () => 'EUR' );
		$this->assertSame( 'USD (active: EUR)', $this->invoke( 'get_currency' ), 'a different active currency is annotated' );
		$GLOBALS['__test_filters']['iworks/omnibus/logger/v4/get/currency'] = array(
			array( 'callback' => fn () => 'USD' ),
		);
		$this->assertSame( 'USD', $this->invoke( 'get_currency' ), 'the same currency is not annotated' );
		$GLOBALS['__test_filters']['iworks/omnibus/logger/v4/get/currency'] = array(
			array( 'callback' => fn () => 0 ),
		);
		$this->assertSame( 'USD', $this->invoke( 'get_currency' ), 'a non-string active currency falls back to the base' );
	}
}
