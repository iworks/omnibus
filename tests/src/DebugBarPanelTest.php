<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the Debug Bar panel: init/prerender wiring, the render
 * branches (no product, product found, product types, migrated
 * state), the plugin info block and the currency helper.
 *
 * @since 4.0.0
 */
class DebugBarPanelTest extends TestCase {

	private $panel;

	protected function setUp(): void {
		$GLOBALS['wpdb']                 = new SpyWpdb();
		$GLOBALS['wpdb']->iworks_omnibus = 'wp_iworks_omnibus';
		$GLOBALS['wpdb']->next_results   = array();
		$GLOBALS['__test_options']       = array();
		$GLOBALS['__test_filters']       = array();
		$GLOBALS['__test_posts']         = array();
		$GLOBALS['__test_post_types']    = array();
		$GLOBALS['__test_products']      = array();
		$GLOBALS['__test_titles']        = array();
		$GLOBALS['__test_is_admin']      = false;
		$GLOBALS['__test_cond']          = array();
		$GLOBALS['__test_screen']        = null;
		$GLOBALS['__test_post_id']       = 0;
		$_GET                            = array();
		$GLOBALS['iworks_omnibus']       = new class() {
			public function is_pro() {
				return false;
			}
		};
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-debug-bar-panel.php';
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/class-iworks-license-gate-client.php';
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
	private function make_product( $id, $type = 'simple', $children = array() ) {
		return new class( $id, $type, $children ) extends WC_Product {
			public $id;
			public $type;
			public $children;
			public function __construct( $id, $type, $children ) {
				$this->id       = $id;
				$this->type     = $type;
				$this->children = $children;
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
			public function get_children() {
				return $this->children;
			}
		};
	}

	/**
	 * init() sets the panel title, prerender() makes the panel
	 * visible.
	 *
	 * @since 4.0.0
	 */
	public function test_init_and_prerender(): void {
		$this->panel->init();
		$this->assertSame( 'Omnibus', end( $GLOBALS['__test_debug_bar_titles'] ), 'the panel title is set' );
		$this->panel->prerender();
		$this->assertTrue( $GLOBALS['__test_debug_bar_visible'], 'the panel is visible' );
	}

	/**
	 * The plugin info block: version, dev build marker, flavor and
	 * multi-currency status for the Free flavor.
	 *
	 * @since 4.0.0
	 */
	public function test_show_plugin_info(): void {
		ob_start();
		$this->invoke( 'show_plugin_info' );
		$out = ob_get_clean();
		$this->assertStringContainsString( '<h3>Omnibus</h3>', $out, 'the info block has its heading' );
		$this->assertStringContainsString( '<dt>Version</dt>', $out, 'the version row is printed' );
		$this->assertStringContainsString( 'PLUGIN_VERSION', $out, 'the version constant is printed' );
		$this->assertStringContainsString( 'development checkout', $out, 'an unbaked build shows the dev marker' );
		$this->assertStringContainsString( '<dt>Flavor</dt>', $out, 'the flavor row is printed' );
		$this->assertStringContainsString( 'Free', $out, 'the free flavor is shown' );
		$this->assertStringContainsString( 'Multi-currency', $out, 'the multi-currency row is printed' );
		$this->assertStringContainsString( 'Not available in the Free flavor.', $out, 'the free flavor multi-currency status' );
	}

	/**
	 * The Pro flavor prints the Pro flavor label; the license key row
	 * appears when the license gate client ships.
	 *
	 * @since 4.0.0
	 */
	public function test_show_plugin_info_pro(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return true;
			}
		};
		ob_start();
		$this->invoke( 'show_plugin_info' );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'Pro', $out, 'the Pro flavor is shown' );
		if ( class_exists( 'iworks_license_gate_client' ) ) {
			$this->assertStringContainsString( 'License key', $out, 'the license key row is printed' );
			$this->assertStringContainsString( 'not set', $out, 'an empty license key shows as not set' );
			$this->assertStringContainsString( 'Update URL', $out, 'the update URL row is printed' );
		}
	}

	/**
	 * On the product edit screen without a saved product the panel
	 * explains that the price log needs the product to exist.
	 *
	 * @since 4.0.0
	 */
	public function test_render_on_new_product_screen(): void {
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'post_type' => 'product', 'base' => 'post-new' );
		$out                        = $this->render();
		$this->assertStringContainsString( '<div id="debug-bar-omnibus">', $out, 'the panel wrapper is printed' );
		$this->assertStringContainsString( 'Save the product first', $out, 'the new-product hint is printed' );
		$this->assertStringNotContainsString( 'Product info', $out, 'no product info without a product' );
	}

	/**
	 * Outside a product screen the panel points at the product edit
	 * screen.
	 *
	 * @since 4.0.0
	 */
	public function test_render_outside_product_screen(): void {
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'base' => 'dashboard' );
		$out                        = $this->render();
		$this->assertStringContainsString( 'The price log is available on the product edit screen', $out, 'the generic hint is printed' );
	}

	/**
	 * With a post id of a non-product post type the panel shows the
	 * generic hint too.
	 *
	 * @since 4.0.0
	 */
	public function test_render_with_non_product_post(): void {
		$GLOBALS['__test_is_admin']     = true;
		$_GET['post']                   = '42';
		$GLOBALS['__test_post_types'][42] = 'post';
		$out                            = $this->render();
		$this->assertStringContainsString( 'The price log is available on the product edit screen', $out, 'the generic hint is printed' );
	}

	/**
	 * A product id without a product record renders an empty panel:
	 * the hints above do not apply on a product screen.
	 *
	 * @since 4.0.0
	 */
	public function test_render_with_unknown_product(): void {
		$GLOBALS['__test_is_admin']       = true;
		$_GET['post']                     = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		$out                              = $this->render();
		$this->assertStringContainsString( '<div id="debug-bar-omnibus">', $out, 'the panel wrapper is printed' );
		$this->assertStringNotContainsString( 'Product info', $out, 'no product info for a missing product' );
	}

	/**
	 * A simple product renders the full panel: product info, the
	 * price-log button and the legacy saved-prices section.
	 *
	 * @since 4.0.0
	 */
	public function test_render_simple_product(): void {
		$GLOBALS['__test_is_admin']         = true;
		$_GET['post']                       = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515]   = $this->make_product( 5515 );
		$GLOBALS['__test_options']['woocommerce_currency'] = 'USD';
		$GLOBALS['wpdb']->next_results = array(
			array( 'origin' => 'woocommerce', 'rows_count' => 7 ),
			array( 'origin' => null, 'rows_count' => 2 ),
		);
		$out = $this->render();
		$this->assertStringContainsString( '<h3>Product info</h3>', $out, 'the product info block is printed' );
		$this->assertStringContainsString( '<dd>5515</dd>', $out, 'the product id is printed' );
		$this->assertStringContainsString( '<dd>simple</dd>', $out, 'the product type is printed' );
		$this->assertStringContainsString( '<dd>Test product 5515</dd>', $out, 'the product title is printed' );
		$this->assertStringContainsString( '<dd>USD</dd>', $out, 'the currency is printed' );
		$this->assertStringContainsString( 'data-iwo-price-log="5515"', $out, 'the price log button targets the product' );
		$this->assertStringContainsString( 'Product saved prices', $out, 'the legacy section is printed before migration' );
		$this->assertStringContainsString( 'There is no price history recorded.', $out, 'the empty legacy log is reported' );
		$this->assertStringContainsString( 'Omnibus</h3>', $out, 'the plugin info is printed' );
		$this->assertStringContainsString( 'Price log rows by origin', $out, 'the origin stats are printed' );
		$this->assertStringContainsString( 'WooCommerce: 7', $out, 'the origin stats rows are printed' );
		$this->assertStringContainsString( '(unknown): 2', $out, 'unattributed rows are in the (unknown) bucket' );
		$this->assertStringContainsString( '</div>', $out, 'the panel wrapper is closed' );
	}

	/**
	 * A variable product renders the saved prices per variation.
	 *
	 * @since 4.0.0
	 */
	public function test_render_variable_product(): void {
		$GLOBALS['__test_is_admin']         = true;
		$_GET['post']                       = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515]   = $this->make_product( 5515, 'variable', array( 6001, 6002 ) );
		$GLOBALS['__test_titles'][6001]     = 'Variation One';
		$GLOBALS['__test_titles'][6002]     = 'Variation Two';
		$out = $this->render();
		$this->assertStringContainsString( 'Variation One (id: 6001)', $out, 'the first variation is listed' );
		$this->assertStringContainsString( 'Variation Two (id: 6002)', $out, 'the second variation is listed' );
		$this->assertSame( 2, substr_count( $out, 'There is no price history recorded.' ), 'each variation renders its own log table' );
	}

	/**
	 * An unsupported product type gets the dedicated message.
	 *
	 * @since 4.0.0
	 */
	public function test_render_unsupported_product_type(): void {
		$GLOBALS['__test_is_admin']         = true;
		$_GET['post']                       = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515]   = $this->make_product( 5515, 'external' );
		$out = $this->render();
		$this->assertStringContainsString( 'The selected product type is not supported.', $out, 'the unsupported message is printed' );
	}

	/**
	 * After the v3 migration the legacy saved-prices section is gone.
	 *
	 * @since 4.0.0
	 */
	public function test_render_migrated_hides_legacy_section(): void {
		$GLOBALS['__test_is_admin']         = true;
		$_GET['post']                       = '5515';
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_products'][5515]   = $this->make_product( 5515 );
		$GLOBALS['__test_filters']['iworks/omnibus/v3/get/migration/status'] = array(
			array( 'callback' => fn () => 'migrated' ),
		);
		$out = $this->render();
		$this->assertStringContainsString( '<h3>Product info</h3>', $out, 'the product info is still printed' );
		$this->assertStringNotContainsString( 'Product saved prices', $out, 'the legacy section is hidden after migration' );
	}

	/**
	 * The currency helper: the base currency alone, or the base with
	 * the active (multi-currency) currency in parentheses.
	 *
	 * @since 4.0.0
	 */
	public function test_get_currency(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'USD';
		$this->assertSame( 'USD', $this->invoke( 'get_currency', 5515 ), 'no filter: the base currency' );
		$GLOBALS['__test_filters']['iworks/omnibus/logger/v4/get/currency'] = array(
			array( 'callback' => fn ( $value, $post_id ) => 'EUR' ),
		);
		$this->assertSame( 'USD (active: EUR)', $this->invoke( 'get_currency', 5515 ), 'a different active currency is annotated' );
		$GLOBALS['__test_filters']['iworks/omnibus/logger/v4/get/currency'] = array(
			array( 'callback' => fn ( $value, $post_id ) => 'USD' ),
		);
		$this->assertSame( 'USD', $this->invoke( 'get_currency', 5515 ), 'the same currency is not annotated' );
		$GLOBALS['__test_filters']['iworks/omnibus/logger/v4/get/currency'] = array(
			array( 'callback' => fn ( $value, $post_id ) => 0 ),
		);
		$this->assertSame( 'USD', $this->invoke( 'get_currency', 5515 ), 'a non-string active currency falls back to the base' );
	}

	/**
	 * Without the price log table registered on wpdb the origin stats
	 * stay silent.
	 *
	 * @since 4.0.0
	 */
	public function test_show_origin_stats_without_table(): void {
		// A wpdb without the plugin table property, unlike SpyWpdb.
		$GLOBALS['wpdb'] = new class() {};
		ob_start();
		$this->invoke( 'show_origin_stats' );
		$this->assertSame( '', ob_get_clean(), 'no table property: no stats' );
		$GLOBALS['wpdb'] = new SpyWpdb();
		$GLOBALS['wpdb']->iworks_omnibus = 'wp_iworks_omnibus';
		$GLOBALS['wpdb']->next_results   = array();
	}

	/**
	 * The license rows: an empty key shows as "not set", the update
	 * URL from the client config is printed.
	 *
	 * @since 4.0.0
	 */
	public function test_show_plugin_info_license_rows(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return true;
			}
		};
		ob_start();
		$this->invoke( 'show_plugin_info' );
		$out = ob_get_clean();
		$this->assertStringContainsString( '<dt>License key</dt>', $out, 'the license key row is printed' );
		$this->assertStringContainsString( 'not set', $out, 'an empty license key shows as not set' );
		$this->assertStringContainsString( '<dt>Update URL</dt>', $out, 'the update URL row is printed' );
	}

	/**
	 * The Pro multi-currency status when the loader class does not
	 * ship at all. Runs before the stub is defined (test order).
	 *
	 * @since 4.0.0
	 */
	public function test_get_multicurrency_status_not_shipped(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return true;
			}
		};
		$this->assertFalse(
			class_exists( 'iworks_omnibus_multi_currency', false ),
			'this test must run before the stub is defined'
		);
		$this->assertSame(
			'No multi-currency integrations shipped.',
			(string) $this->invoke( 'get_multicurrency_status' ),
			'without the loader class the status says it is not shipped'
		);
	}

	/**
	 * The Pro multi-currency status: none detected, and the detected
	 * list with prettified names.
	 *
	 * @since 4.0.0
	 */
	public function test_get_multicurrency_status_branches(): void {
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return true;
			}
		};
		if ( ! class_exists( 'iworks_omnibus_multi_currency', false ) ) {
			eval( '
				class iworks_omnibus_multi_currency {
					public static $integrations = array();
					public function __construct() {}
					public function get_active_integrations(): array {
						return self::$integrations;
					}
				}
			' );
		}
		iworks_omnibus_multi_currency::$integrations = array();
		$this->assertSame(
			'No multi-currency plugin detected.',
			(string) $this->invoke( 'get_multicurrency_status' ),
			'the loader reports no active integrations'
		);
		iworks_omnibus_multi_currency::$integrations = array(
			new iworks_omnibus_multi_currency_wpml(),
		);
		$this->assertSame(
			'Active (wpml).',
			(string) $this->invoke( 'get_multicurrency_status' ),
			'the detected integrations are prettified into the status'
		);
	}

	/**
	 * A baked build (the IWORKS_OMNIBUS_BUILDTIME constant replaced by
	 * the release pipeline) prints the build date instead of the dev
	 * marker. The constant cannot be redefined, so this runs in a
	 * separate process.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_show_plugin_info_baked_build(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
		define( 'IWORKS_OMNIBUS_BUILDTIME', '2026-01-02 03:04:05' );
		$GLOBALS['iworks_omnibus'] = new class() {
			public function is_pro() {
				return false;
			}
		};
		ob_start();
		$this->invoke( 'show_plugin_info' );
		$out = ob_get_clean();
		$this->assertStringContainsString( '<dt>Build</dt>', $out, 'the build row is printed' );
		$this->assertStringNotContainsString( 'development checkout', $out, 'a baked build shows no dev marker' );
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}
}

/**
 * A fake multi-currency integration named so the panel's class-name
 * prettifier maps it to the "wpml" label.
 *
 * @since 4.0.0
 */
if ( ! class_exists( 'iworks_omnibus_multi_currency_wpml' ) ) {
	class iworks_omnibus_multi_currency_wpml {
	}
}
