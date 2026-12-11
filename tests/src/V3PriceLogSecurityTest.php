<?php
/**
 * Security test: hostile data through the v3 price log path.
 *
 * Runs under the v3 bootstrap variant (default OMNIBUS_TEST_VARIANT) so
 * the abstract iworks_omnibus_integration base with the post-meta storage
 * path is loaded. Asserts hostile input is stored verbatim as post meta
 * (the storage layer's job to persist safely) and never reaches SQL.
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class V3PriceLogSecurityTest extends TestCase {

	public static function setUpBeforeClass(): void {
		// Other suites' setUpBeforeClass runs in the parent process and
		// leaks OMNIBUS_TEST_VARIANT=v4 into the environment; pin the v3
		// variant explicitly so the separate process loads the v3 base.
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	private ?FakeWpdb $original_wpdb = null;

	protected function setUp(): void {
		$GLOBALS['__test_meta'] = array();
		$this->original_wpdb    = $GLOBALS['wpdb'];
		$GLOBALS['wpdb']        = new SpyWpdb();
		unset( $_POST['_sale_price_dates_from'] );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		unset( $_POST['_sale_price_dates_from'] );
	}

	#[RunInSeparateProcess]
	public function test_v3_add_price_log_stores_hostile_data_as_meta_without_sql(): void {
		$payload = "x'; DROP TABLE wp_iworks_omnibus;--";
		$_POST['_sale_price_dates_from'] = $payload;

		$integration = new class() extends iworks_omnibus_integration {
			public function save_price_history_public( $post_id, $price ) {
				$this->save_price_history( $post_id, $price );
			}
		};
		$integration->save_price_history_public( 123, '99.99 OR 1=1' );

		// Hostile data must end up stored as post meta (verbatim, the
		// storage layer's job to keep), not executed as SQL.
		$written = $GLOBALS['__test_meta'];
		$this->assertNotEmpty( $written, 'price log must be written via add_post_meta' );
		$log = null;
		foreach ( $written as $row ) {
			if ( '_iwo_price_lowest' === $row[1] ) {
				$log = $row[2];
			}
		}
		$this->assertIsArray( $log );
		$this->assertSame( '99.99 OR 1=1', $log['price'], 'hostile price must be stored verbatim in meta, never altered or executed' );

		// Timestamp must remain an integer even with a hostile $_POST date
		// (strtotime() on garbage returns false, which must not be stored
		// as the timestamp for a real price change).
		$this->assertIsInt( $log['timestamp'] );
		$this->assertIsString( $log['human'] );

		// The v3 (pre-migration) path must not touch the database directly.
		$wpdb = $GLOBALS['wpdb'];
		assert( $wpdb instanceof SpyWpdb );
		$this->assertCount( 0, $wpdb->inserts, 'v3 meta path must not issue raw inserts' );
		$this->assertCount( 0, $wpdb->queries, 'v3 meta path must not issue raw queries' );
	}

	#[RunInSeparateProcess]
	public function test_v3_valid_post_date_is_still_used_as_timestamp(): void {
		$_POST['_sale_price_dates_from'] = '2026-01-15 10:00:00';

		$integration = new class() extends iworks_omnibus_integration {
			public function save_price_history_public( $post_id, $price ) {
				$this->save_price_history( $post_id, $price );
			}
		};
		$integration->save_price_history_public( 123, '10.00' );

		$log = null;
		foreach ( $GLOBALS['__test_meta'] as $row ) {
			if ( '_iwo_price_lowest' === $row[1] ) {
				$log = $row[2];
			}
		}
		$this->assertSame( strtotime( '2026-01-15 10:00:00' ), $log['timestamp'], 'a valid sale-start date must be used as the log timestamp' );
	}
}
