<?php
/**
 * Log-source tests.
 *
 * Every log row records the source of the change (cron, api, ajax,
 * edit, system) so the history is audit-grade.
 *
 * The v4 storage class collides in name with the v3 one, so these run
 * in separate processes with OMNIBUS_TEST_VARIANT=v4.
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

final class SaleStartAndSourceTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	protected function setUp(): void {
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_is_cron']  = false;
		$GLOBALS['__test_is_ajax']  = false;
	}

	private function integration(): object {
		return new iworks_omnibus_integration_woocommerce();
	}

	private function invoke( object $object, string $method, ...$args ) {
		$ref = new ReflectionMethod( $object, $method );
		return $ref->invoke( $object, ...$args );
	}

	#[RunInSeparateProcess]
	public function test_source_defaults_to_system_on_frontend(): void {
		$GLOBALS['__test_is_admin'] = false;
		$this->assertSame( 'system', $this->invoke( $this->integration(), 'detect_source' ) );
	}

	#[RunInSeparateProcess]
	public function test_source_is_edit_in_admin(): void {
		$GLOBALS['__test_is_admin'] = true;
		$this->assertSame( 'edit', $this->invoke( $this->integration(), 'detect_source' ) );
	}

	#[RunInSeparateProcess]
	#[TestDox('Source is WP-Cron')]
	public function test_source_is_WP_Cron(): void {
		$GLOBALS['__test_is_cron'] = true;
		$this->assertSame( 'cron', $this->invoke( $this->integration(), 'detect_source' ) );
	}

	#[RunInSeparateProcess]
	public function test_source_is_AJAX(): void {
		$GLOBALS['__test_is_ajax'] = true;
		$this->assertSame( 'ajax', $this->invoke( $this->integration(), 'detect_source' ) );
	}

	#[RunInSeparateProcess]
	public function test_source_is_api_on_rest_request(): void {
		$GLOBALS['__test_is_admin'] = true;
		define( 'REST_REQUEST', true );
		$this->assertSame( 'api', $this->invoke( $this->integration(), 'detect_source' ) );
	}

	#[RunInSeparateProcess]
	public function test_log_row_receives_source(): void {
		$GLOBALS['__test_is_admin'] = true;
		$wpdb                       = new SpyWpdb();
		$GLOBALS['wpdb']            = $wpdb;
		$int                        = $this->integration();
		$this->invoke( $int, 'maybe_add_last_saved_prices', array(
			'post_id'         => 1,
			'product_origin'  => 'woocommerce',
			'product_type'    => 'simple',
			'price_regular'   => '19.99',
			'price_sale'      => '15.00',
			'price_sale_from' => 'now',
			'currency'        => 'PLN',
			'user_id'         => 1,
		) );
		$this->assertNotEmpty( $wpdb->inserts );
		$this->assertSame( 'edit', end( $wpdb->inserts )['data']['source'] ?? null );
		$this->assertSame( 'woocommerce', end( $wpdb->inserts )['data']['origin'] ?? null, 'the row is stamped with the integration origin' );
	}

	/**
	 * The insert format array is keyed by column and covers the origin
	 * column.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_log_row_format_covers_origin(): void {
		$GLOBALS['__test_is_admin'] = true;
		$wpdb                       = new SpyWpdb();
		$GLOBALS['wpdb']            = $wpdb;
		$int                        = $this->integration();
		$this->invoke( $int, 'maybe_add_last_saved_prices', array(
			'post_id'         => 1,
			'product_origin'  => 'woocommerce',
			'product_type'    => 'simple',
			'price_regular'   => '19.99',
			'price_sale'      => '15.00',
			'price_sale_from' => 'now',
			'currency'        => 'PLN',
			'user_id'         => 1,
		) );
		$this->assertSame( '%s', end( $wpdb->inserts )['format']['origin'] ?? null, 'origin is bound as a string' );
	}
}
