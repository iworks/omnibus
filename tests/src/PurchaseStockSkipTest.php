<?php
/**
 * Port of issue #52 (main-branch commit 1a836eb) to the v4 integration:
 * checkout, payment webhooks and stock updates call
 * $product->save() which fires woocommerce_after_product_object_save -
 * such saves must never write price log rows.
 *
 * The v4 guard is tested here end to end: the before-save hook flags
 * stock/sales-only changes, order-stock filters/actions set a global
 * flag, and the order-flow actions are detected via doing_action(). The
 * custom `iworks_omnibus/wc/skip_save_price_history` filter must also
 * win.
 *
 * Runs in a separate process with OMNIBUS_TEST_VARIANT=v4.
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class PurchaseStockSkipTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	private $original_wpdb = null;

	protected function setUp(): void {
		$this->original_wpdb           = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']               = new SpyWpdb();
		$GLOBALS['__test_filters']     = array();
		$GLOBALS['__test_options']     = array();
		$GLOBALS['__test_doing_actions'] = array();
		update_option( 'woocommerce_currency', 'USD' );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		$GLOBALS['__test_doing_actions'] = array();
	}

	private function integration(): iworks_omnibus_integration_woocommerce {
		return new iworks_omnibus_integration_woocommerce();
	}

	private function product( array $changes = array() ): FakeProduct {
		return new FakeProduct( 5, '25.00', '18.00', true, $changes );
	}

	#[RunInSeparateProcess]
	public function test_stock_only_change_skips_logging(): void {
		$integration = $this->integration();
		$integration->action_woocommerce_before_product_object_save( $this->product( array( 'stock_quantity' => 9 ) ) );
		$integration->action_save_product( $this->product( array( 'stock_quantity' => 9 ) ) );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts, 'a stock-only save must not write a price log row' );
	}

	#[RunInSeparateProcess]
	public function test_price_change_is_still_logged(): void {
		$integration = $this->integration();
		$integration->action_woocommerce_before_product_object_save( $this->product( array( 'sale_price' => '18.00' ) ) );
		$integration->action_save_product( $this->product( array( 'sale_price' => '18.00' ) ) );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'a price change must still be logged' );
	}

	#[RunInSeparateProcess]
	public function test_direct_save_without_changes_is_still_logged(): void {
		// Admin quick/bulk edit hooks call action_save_product() without
		// the before-save inspection; default behavior must be unchanged.
		$integration = $this->integration();
		$integration->action_save_product( $this->product() );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
	}

	#[RunInSeparateProcess]
	public function test_order_flow_actions_skip_logging(): void {
		$GLOBALS['__test_doing_actions']['woocommerce_payment_complete'] = true;
		$integration = $this->integration();
		$integration->action_save_product( $this->product() );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts, 'a save during checkout must not be logged' );
	}

	#[RunInSeparateProcess]
	public function test_reduce_order_stock_action_skips_logging(): void {
		$GLOBALS['__test_doing_actions']['woocommerce_reduce_order_stock'] = true;
		$integration = $this->integration();
		$integration->action_save_product( $this->product() );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts );
	}

	#[RunInSeparateProcess]
	public function test_updating_order_stock_flag_skips_logging(): void {
		$integration = $this->integration();
		$this->assertTrue( $integration->filter_woocommerce_can_update_order_stock( true ), 'the filter must not veto stock updates' );
		$integration->action_save_product( $this->product() );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts );
	}

	#[RunInSeparateProcess]
	public function test_finish_order_stock_update_resets_flag(): void {
		$integration = $this->integration();
		$integration->filter_woocommerce_can_update_order_stock( true );
		$integration->action_woocommerce_finish_order_stock_update();
		$integration->action_save_product( $this->product() );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'after the stock update finishes, logging must work again' );
	}

	#[RunInSeparateProcess]
	public function test_declined_stock_update_does_not_set_flag(): void {
		$integration = $this->integration();
		$this->assertFalse( $integration->filter_woocommerce_can_update_order_stock( false ), 'the filter must pass the veto through' );
		$integration->action_save_product( $this->product() );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
	}

	#[RunInSeparateProcess]
	public function test_skip_filter_is_respected(): void {
		add_filter( 'iworks_omnibus/wc/skip_save_price_history', fn() => true, 10, 2 );
		$integration = $this->integration();
		$integration->action_save_product( $this->product() );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts, 'the skip filter must win' );
	}

	#[RunInSeparateProcess]
	public function test_non_object_product_skips_logging(): void {
		$integration = $this->integration();
		$integration->action_save_product( null );
		$integration->action_save_product( 'not-a-product' );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts, 'invalid product objects must not be logged' );
	}
}
