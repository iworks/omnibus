<?php
/**
 * Security tests for the v4 add_log() write path.
 *
 * add_log() is private and reached through maybe_add_last_saved_prices().
 * Hostile input can arrive from product data (multi-currency plugins,
 * user-edited sale dates), so the test follows the sql-injection-prevention
 * skill: every value must go through $wpdb->insert() with a format array
 * (parameterized), post_id must be coerced by %d, the future-date cleanup
 * query must be prepared, and hostile strings must never break out into
 * executable SQL.
 *
 * Runs in a separate process with OMNIBUS_TEST_VARIANT=v4 (class-name
 * collision with the v3 tree).
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class AddLogSecurityTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	private $original_wpdb = null;

	protected function setUp(): void {
		$this->original_wpdb    = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']        = new SpyWpdb();
		$GLOBALS['__test_meta'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	/** Base data as the WooCommerce integration builds it. */
	private function data( array $overrides = array() ): array {
		return array_merge(
			array(
				'post_id'         => 5,
				'product_origin'  => 'woocommerce',
				'product_type'    => 'simple',
				'price_regular'   => '25.00',
				'price_sale'      => '18.00',
				'price_sale_from' => 'now',
				'currency'        => 'USD',
				'user_id'         => 1,
			),
			$overrides
		);
	}

	/** Integration with the v4 base write path exposed. */
	private function integration(): object {
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_options'] = array();
		return new class() extends iworks_omnibus_integration {
			public function maybe_add_last_saved_prices_public( $data ) {
				$this->maybe_add_last_saved_prices( $data );
			}
		};
	}

	#[RunInSeparateProcess]
	public function test_hostile_data_is_parameterized_not_concatenated(): void {
		$integration = $this->integration();
		$payload     = "x'; DROP TABLE wp_iworks_omnibus;--";
		$integration->maybe_add_last_saved_prices_public(
			$this->data(
				array(
					'product_origin' => $payload,
					'currency'       => "PRO'\"); DELETE FROM wp_iworks_omnibus; --",
					'user_id'        => $payload,
				)
			)
		);
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'exactly one row must be inserted' );
		$insert = $GLOBALS['wpdb']->inserts[0];
		$this->assertCount( 10, $insert['format'], 'the format array must cover every column' );
		$this->assertSame( '%d', $insert['format']['post_id'], 'post_id must be %d' );
		$this->assertSame( '%d', $insert['format']['user_id'], 'user_id must be %d' );
		$this->assertSame( '%s', $insert['format']['source'], 'source must be %s' );
		$this->assertSame( '%s', $insert['format']['origin'], 'origin must be %s' );
		// The generated SQL keeps hostile strings as escaped quoted
		// literals - the payload never escapes into executable SQL.
		$sql = $insert['sql'];
		$this->assertStringContainsString( "x\\'; DROP TABLE wp_iworks_omnibus;--'", $sql, 'payload must be inside a quoted, quote-escaped literal' );
		$this->assertMatchesRegularExpression( '/^INSERT INTO \S+ VALUES \(/', $sql, 'the statement must be a plain parameterized INSERT' );
		$this->assertSame( 0.0, floatval( $insert['data']['user_id'] ), 'user_id must be coerced by %d' );
	}

	#[RunInSeparateProcess]
	public function test_hostile_post_id_is_coerced_to_integer(): void {
		$integration = $this->integration();
		$integration->maybe_add_last_saved_prices_public( $this->data( array( 'post_id' => '5 OR 1=1' ) ) );
		$this->assertSame( 5, intval( $GLOBALS['wpdb']->inserts[0]['data']['post_id'] ), 'post_id must be an integer after %d' );
	}

	#[RunInSeparateProcess]
	public function test_future_sale_date_triggers_prepared_cleanup_query(): void {
		$integration = $this->integration();
		$integration->maybe_add_last_saved_prices_public(
			$this->data( array( 'price_sale_from' => date( 'Y-m-d H:i:s', strtotime( '+10 days' ) ) ) )
		);
		$this->assertNotEmpty( $GLOBALS['wpdb']->queries, 'the future-log cleanup must run' );
		$sql = end( $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'delete from', strtolower( (string) $sql ) );
		$this->assertStringContainsString( 'price_sale_from >', (string) $sql, 'only future rows may be deleted' );
	}

	#[RunInSeparateProcess]
	public function test_no_price_sale_from_defaults_to_now(): void {
		$integration = $this->integration();
		$data        = $this->data();
		unset( $data['price_sale_from'] );
		$integration->maybe_add_last_saved_prices_public( $data );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
		$this->assertSame(
			date( 'Y-m-d H:i:s' ),
			$GLOBALS['wpdb']->inserts[0]['data']['price_sale_from'],
			'missing sale date must default to now, never to user input'
		);
		$this->assertEmpty(
			array_filter( $GLOBALS['wpdb']->queries, fn( $q ) => str_contains( strtolower( (string) $q ), 'delete' ) ),
			'no cleanup query without a provided sale date'
		);
	}

	#[RunInSeparateProcess]
	public function test_price_sale_from_now_is_replaced_with_current_date(): void {
		$integration = $this->integration();
		$integration->maybe_add_last_saved_prices_public( $this->data( array( 'price_sale_from' => 'now' ) ) );
		$this->assertSame( date( 'Y-m-d H:i:s' ), $GLOBALS['wpdb']->inserts[0]['data']['price_sale_from'] );
	}

	#[RunInSeparateProcess]
	public function test_unchanged_prices_are_not_logged_twice(): void {
		$integration = $this->integration();
		$GLOBALS['wpdb']->next_row = array(
			'post_id'       => 5,
			'price_regular' => '25.00',
			'price_sale'    => '18.00',
		);
		$integration->maybe_add_last_saved_prices_public( $this->data() );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts, 'identical prices must not add a duplicate log row' );
	}

	#[RunInSeparateProcess]
	public function test_changed_prices_are_logged(): void {
		$integration = $this->integration();
		$GLOBALS['wpdb']->next_row = array(
			'post_id'       => 5,
			'price_regular' => '25.00',
			'price_sale'    => '24.00',
		);
		$integration->maybe_add_last_saved_prices_public( $this->data() );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
	}
}
