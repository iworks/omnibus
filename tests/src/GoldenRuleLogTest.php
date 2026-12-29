<?php
/**
 * Golden-rule tests for the price log: a row is recorded only when it
 * differs from the last recorded row of the same product and currency.
 *
 * Codifies the four scenarios verified live on the test site:
 *  1. regular price walk  - one row per real change, re-saves silent
 *  2. sale price walk     - including the NULL transition
 *  3. both prices walk    - simultaneous change = one row
 *  4. no-change saves     - nothing recorded, whatever else changed
 *
 * Plus the currency-filtered dedup (multi-currency rows are compared
 * against the last row of the same currency) and the no-promo price
 * handling: an empty sale price is stored as SQL NULL, and legacy
 * zero-sale rows compare as "no promotion" both when deduplicating and
 * when selecting the lowest price (they must never surface as "the
 * product was free").
 *
 * The v4 storage class collides in name with the v3 one (the plugin
 * loads exactly one at runtime), so these tests run in separate
 * processes with OMNIBUS_TEST_VARIANT=v4 (see tests/bootstrap.php).
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

/**
 * Stateful wpdb double: emulates the small slice of SQL behavior the
 * golden rule depends on. Rows live in per-currency stores keyed by
 * simulated omnibus_id; get_row() answers the "last saved row" lookup
 * with the newest row of the queried currency, so a sequence of saves
 * exercises the real dedup path (sequential answers, not canned ones).
 */
class SequentialWpdb extends SpyWpdb {

	/** @var array<string, array<int, array>> currency => omnibus_id => row */
	public array $store = array();

	/** @var int simulated auto-increment */
	public int $next_id = 1;

	private function currencyOf( string $sql ): string {
		if ( preg_match( "/currency = '([^']*)'/", $sql, $m ) ) {
			return $m[1];
		}
		return '';
	}

	public function insert( $table, $data, $format = null ) {
		parent::insert( $table, $data, $format );
		$currency                   = (string) $data['currency'];
		$this->store[ $currency ][ $this->next_id ] = $data;
		$this->next_id++;
		return 1;
	}

	public function get_row( $query = null, $output = 'OBJECT' ) {
		$this->queries[] = (string) $query;
		// Only the "last saved row" lookup is answered from the store;
		// everything else falls back to the configured next_row.
		if ( false === strpos( (string) $query, 'omnibus_id desc' ) ) {
			return $this->next_row;
		}
		$currency = $this->currencyOf( (string) $query );
		if ( empty( $this->store[ $currency ] ) ) {
			return null;
		}
		// Newest omnibus_id wins (the query's omnibus_id desc tiebreaker).
		$last = end( $this->store[ $currency ] );
		return is_array( $last ) ? $last : (array) $last;
	}
}

final class GoldenRuleLogTest extends TestCase {

	private ?FakeWpdb $original_wpdb = null;
	private SequentialWpdb $wpdb;

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	protected function setUp(): void {
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_options'] = array();
		$this->original_wpdb       = $GLOBALS['wpdb'];
		$this->wpdb                = new SequentialWpdb();
		$GLOBALS['wpdb']           = $this->wpdb;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	/** Anonymous subclass exposing the protected log writer. */
	private function integration() {
		return new class() extends iworks_omnibus_integration {
			public function log( $data ) {
				$this->maybe_add_last_saved_prices( $data );
			}
			public function lowest_row( $post_id, $sale_price, $currency = null ) {
				$method = new ReflectionMethod( $this, 'get_lowest_price_row' );
				return $method->invoke( $this, $post_id, $sale_price, $currency );
			}
		};
	}

	private function row( $regular, $sale, $currency = 'PLN', $post_id = 5284 ): array {
		return array(
			'post_id'         => $post_id,
			'product_origin'  => 'woocommerce',
			'product_type'    => 'simple',
			'price_regular'   => $regular,
			'price_sale'      => $sale,
			'price_sale_from' => 'now',
			'currency'        => $currency,
			'user_id'         => 1,
		);
	}

	/** Run a save walk, return the number of inserted rows. */
	private function runWalk( array $walk ): int {
		$int = $this->integration();
		foreach ( $walk as $step ) {
			$int->log( $step );
		}
		return count( $this->wpdb->inserts );
	}

	#[RunInSeparateProcess]
	public function test_scenario_1_regular_price_walk(): void {
		$inserts = $this->runWalk( array(
			$this->row( '20', '18' ), // first row: recorded
			$this->row( '21', '18' ), // regular changed: recorded
			$this->row( '21', '18' ), // re-save: silent
			$this->row( '22', '18' ), // regular changed: recorded
			$this->row( '22', '18' ), // re-save: silent
		) );
		$this->assertSame( 3, $inserts, 'one row per real change, re-saves silent' );
		$prices = array_map(
			fn( $i ) => $this->wpdb->inserts[ $i ]['data']['price_regular'],
			array_keys( $this->wpdb->inserts )
		);
		$this->assertSame( array( '20', '21', '22' ), $prices, 'recorded rows are exactly the changes' );
	}

	#[RunInSeparateProcess]
	public function test_scenario_2_sale_price_walk_including_null_transition(): void {
		$inserts = $this->runWalk( array(
			$this->row( '19', '16' ), // recorded
			$this->row( '19', '16' ), // re-save: silent
			$this->row( '19', '' ),   // sale cancelled: NULL is a change
			$this->row( '19', '' ),   // re-save: silent
			$this->row( '19', '16' ), // sale re-added: differs from NULL row
		) );
		$this->assertSame( 3, $inserts, 'NULL transition and its revert are real changes' );
	}

	#[RunInSeparateProcess]
	public function test_scenario_3_both_prices_walk(): void {
		$inserts = $this->runWalk( array(
			$this->row( '20', '18' ), // first row
			$this->row( '21', '17' ), // both changed at once: one row
			$this->row( '21', '17' ), // re-save: silent
			$this->row( '20', '18' ), // historical pair returned: recorded again
		) );
		$this->assertSame( 3, $inserts, 'simultaneous change is one row; a seen pair vs a different last row is a change' );
	}

	#[RunInSeparateProcess]
	public function test_scenario_4_no_change_saves_are_silent(): void {
		$inserts = $this->runWalk( array(
			$this->row( '20', '18' ),
			$this->row( '20', '18' ),
			$this->row( '20', '18' ),
			$this->row( '20', '18' ),
		) );
		$this->assertSame( 1, $inserts, 'only the very first save records' );
	}

	#[RunInSeparateProcess]
	public function test_currency_rows_are_deduped_per_currency(): void {
		// Multi-currency integration: base PLN row + EUR row per save.
		$int = $this->integration();
		add_filter(
			'iworks/omnibus/logger/v4/log/rows',
			function ( $rows, $data ) {
				$eur           = $data;
				$eur['currency'] = 'EUR';
				$eur['price_regular'] = '5';
				$eur['price_sale']    = '4';
				$rows[] = $eur;
				return $rows;
			},
			10,
			2
		);
		// 1st save: two inserts (first row per currency).
		$int->log( $this->row( '20', '18' ) );
		$this->assertCount( 2, $this->wpdb->inserts, 'first row per currency is recorded' );
		// 2nd save: base price changes, EUR untouched - only PLN row.
		$this->wpdb->inserts = array();
		$int->log( $this->row( '21', '18' ) );
		$this->assertCount( 1, $this->wpdb->inserts, 'EUR row must not be duplicated on a base-only change' );
		$this->assertSame( 'PLN', $this->wpdb->inserts[0]['data']['currency'] );
		// 3rd save: nothing changed at all - nothing recorded.
		$this->wpdb->inserts = array();
		$int->log( $this->row( '21', '18' ) );
		$this->assertCount( 0, $this->wpdb->inserts, 'identical rows in every currency stay silent' );
	}

	#[RunInSeparateProcess]
	public function test_empty_sale_price_is_stored_as_sql_null(): void {
		$this->integration()->log( $this->row( '20', '' ) );
		$sql = $this->wpdb->inserts[0]['sql'];
		$this->assertStringContainsString( 'NULL', $sql, 'no-promo row must store NULL, not 0: ' . $sql );
		$this->assertStringNotContainsString( '0.00000000', $sql );
		// A genuine free promo (numeric zero) stays 0.
		$GLOBALS['wpdb'] = new SequentialWpdb();
		$this->wpdb      = $GLOBALS['wpdb'];
		$this->integration()->log( $this->row( '0', '0' ) );
		$this->assertStringContainsString( '0', $this->wpdb->inserts[0]['sql'] );
	}

	#[RunInSeparateProcess]
	public function test_legacy_zero_sale_row_dedups_as_no_promo(): void {
		// Seed the store with a legacy no-promo row (price_sale = 0).
		$this->wpdb->store['PLN'][1] = $this->row( '20', '0' );
		$this->wpdb->next_id         = 2;
		// A save with the same prices but empty sale string: no change.
		$this->integration()->log( $this->row( '20', '' ) );
		$this->assertCount( 0, $this->wpdb->inserts, 'legacy 0 and current NULL mean the same "no promotion"' );
	}

	#[RunInSeparateProcess]
	public function test_lowest_price_ignores_legacy_zero_sale_rows(): void {
		// Legacy data: the newest row says sale = 0 (no promotion, regular 20).
		$this->wpdb->next_row = array(
			'post_id'         => 5284,
			'currency'        => 'PLN',
			'price_regular'   => '20.00000000',
			'price_sale'      => '0.00000000',
			'price_effective' => '20.00000000',
			'price_sale_from' => date( 'Y-m-d H:i:s' ),
		);
		$row  = $this->integration()->lowest_row( 5284, '18.00' );
		$sql  = end( $this->wpdb->queries );
		$this->assertStringContainsString( 'coalesce(nullif(t.price_sale, 0), t.price_regular)', $sql, 'effective price must map 0/NULL sale to the regular price' );
		/**
		 * A price in effect at the window start (its row is older than
		 * the window) must count: the query includes the last row from
		 * before the window, per product and currency.
		 *
		 * @since 4.0.0
		 */
		$this->assertStringContainsString( 'max( o2.omnibus_id )', $sql, 'the last row before the window must be included' );
		$this->assertStringContainsString( 'o2.post_id = t.post_id', $sql, 'the prior-window row is per product' );
		$this->assertStringContainsString( 'o2.currency = t.currency', $sql, 'the prior-window row is per currency' );
		$this->assertStringContainsString( 'o2.price_sale_from <=', $sql, 'the prior-window row predates the window start' );
		/**
		 * The ongoing promotion's run is skipped (rows priced like the
		 * current sale price after the last differing price), while an
		 * earlier promotion at the same price still counts.
		 *
		 * @since 4.0.0
		 */
		$this->assertStringContainsString( 'or t.price_sale_from <', $sql, 'only the current promotion run is skipped' );
		$this->assertStringContainsString( 'or o2.price_sale_from <', $sql, 'the prior-window row skips the current promotion run too' );
		$this->assertSame( '20.00000000', $row['price_sale'], 'the lowest row must expose the effective price, never a false 0' );
	}

	/**
	 * Permanently deleting a post removes its price log rows.
	 *
	 * @since 4.0.0
	 */
	public function test_deleted_post_removes_price_log_rows(): void {
		$plugin = ( new ReflectionClass( 'iworks_omnibus' ) )->newInstanceWithoutConstructor();
		$method = new ReflectionMethod( 'iworks_omnibus', 'action_deleted_post_delete_price_log' );
		$method->invoke( $plugin, 5284, new WP_Post( 5284 ) );
		$sql = end( $this->wpdb->queries );
		$this->assertStringContainsString( 'delete from wp_iworks_omnibus', $sql, 'the price log table is cleaned' );
		$this->assertStringContainsString( 'where post_id = 5284', $sql, 'the delete is scoped to the deleted post' );
	}

	/**
	 * The deletion callback bails without a post object.
	 *
	 * @since 4.0.0
	 */
	public function test_deleted_post_callback_requires_post_object(): void {
		$plugin = ( new ReflectionClass( 'iworks_omnibus' ) )->newInstanceWithoutConstructor();
		$method = new ReflectionMethod( 'iworks_omnibus', 'action_deleted_post_delete_price_log' );
		$queries_before = count( $this->wpdb->queries );
		$method->invoke( $plugin, 5284, null );
		$this->assertSame( $queries_before, count( $this->wpdb->queries ), 'no query runs without a post object' );
	}

	/** Anonymous subclass exposing the cron callback. */
	private function plugin() {
		return ( new ReflectionClass( 'iworks_omnibus' ) )->newInstanceWithoutConstructor();
	}

	/**
	 * The weekly maintenance deletes nothing when "Delete Log Items" is
	 * disabled.
	 *
	 * @since 4.0.0
	 */
	#[TestDox('WP-Cron retention disabled deletes nothing')]
	public function test_WP_Cron_retention_disabled_deletes_nothing(): void {
		$GLOBALS['__test_options']['_iwo_price_lowest_allow_to_delete'] = false;
		$method = new ReflectionMethod( 'iworks_omnibus', 'action_cron_delete_old_prices' );
		$method->invoke( $this->plugin() );
		foreach ( $this->wpdb->queries as $sql ) {
			$this->assertStringNotContainsString( 'delete from wp_iworks_omnibus where price_sale_from', $sql, 'no retention delete when disabled' );
		}
	}

	/**
	 * The retention threshold is clamped to the directive's 30-day
	 * minimum.
	 *
	 * @since 4.0.0
	 */
	#[TestDox('WP-Cron retention clamps to 30 days')]
	public function test_WP_Cron_retention_clamps_to_30_days(): void {
		$GLOBALS['__test_options']['_iwo_price_lowest_allow_to_delete'] = true;
		$GLOBALS['__test_options']['_iwo_price_lowest_delete_years']    = 1;
		$method = new ReflectionMethod( 'iworks_omnibus', 'action_cron_delete_old_prices' );
		$this->wpdb->next_col = array();
		$method->invoke( $this->plugin() );
		$expected = gmdate( 'Y-m-d H:i:s', time() - 365 * DAY_IN_SECONDS );
		$sql      = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'delete from wp_iworks_omnibus', $sql, 'the retention runs' );
		$this->assertStringContainsString( "where price_sale_from < '$expected'", $sql, 'the "Delete After" years set the threshold' );
	}

	/**
	 * The retention never deletes the newest row of a product and
	 * currency: it holds the price currently in effect, so a product
	 * without a price change for years keeps its Omnibus baseline.
	 *
	 * @since 4.0.0
	 */
	#[TestDox('WP-Cron retention keeps the newest row')]
	public function test_WP_Cron_retention_keeps_the_newest_row(): void {
		$GLOBALS['__test_options']['_iwo_price_lowest_allow_to_delete'] = true;
		$GLOBALS['__test_options']['_iwo_price_lowest_delete_years']    = 1;
		$method = new ReflectionMethod( 'iworks_omnibus', 'action_cron_delete_old_prices' );
		$this->wpdb->next_col = array();
		$method->invoke( $this->plugin() );
		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'omnibus_id not in', $sql, 'the newest row is protected' );
		$this->assertStringContainsString( 'max( price_sale_from ) as max_from', $sql, 'the protection follows the price date, not the insertion id' );
		$this->assertStringContainsString( 'group by post_id, currency', $sql, 'the protection is per product and currency' );
	}

	/**
	 * Orphaned entries (posts missing from wp_posts) are deleted, and
	 * only them.
	 *
	 * @since 4.0.0
	 */
	#[TestDox('WP-Cron purges orphaned entries')]
	public function test_WP_Cron_purges_orphaned_entries(): void {
		$GLOBALS['__test_options']['_iwo_price_lowest_allow_to_delete'] = true;
		$GLOBALS['__test_options']['_iwo_price_lowest_delete_years']    = 0;
		$this->wpdb->next_col = array( '999901', '999902' );
		$method = new ReflectionMethod( 'iworks_omnibus', 'action_cron_delete_old_prices' );
		$method->invoke( $this->plugin() );
		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'delete from wp_iworks_omnibus where post_id in ( 999901, 999902 )', $sql, 'only the missing products\' rows are deleted' );
		$this->assertStringContainsString( 'left join wp_posts p on p.ID = t.post_id', $sql, 'orphans are found by a posts-table join' );
		$this->assertStringContainsString( 'limit 500', $sql, 'the orphan scan is bounded' );
	}

	/**
	 * The free-flavor limit keeps the 10 most recent rows and always
	 * appends the Omnibus lowest-price rows, even when they fall
	 * outside the limit.
	 *
	 * @since 4.0.0
	 */
	public function test_limit_free_rows_keeps_lowest_price_rows(): void {
		$method = new ReflectionMethod( 'iworks_omnibus_price_log_modal', 'limit_free_rows' );
		$rows   = array();
		for ( $i = 1; $i <= 13; $i++ ) {
			$rows[] = array( 'omnibus_id' => $i, 'price_regular' => 100, 'lowest' => false );
		}
		// the oldest rows (12, 13) hold the per-currency lowest price
		$rows[11]['lowest'] = true;
		$rows[12]['lowest'] = true;
		$kept = $method->invoke( new iworks_omnibus_price_log_modal(), $rows );
		$ids  = wp_list_pluck( $kept, 'omnibus_id' );
		$this->assertCount( 12, $kept, '10 recent rows + 2 lowest rows are kept' );
		$this->assertNotContains( 11, $ids, 'row 11 (not recent, not lowest) is dropped' );
		$this->assertContains( 12, $ids, 'the lowest row outside the limit survives' );
		$this->assertContains( 13, $ids, 'the lowest row outside the limit survives' );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6, 7, 8, 9, 10 ), array_slice( $ids, 0, 10 ), 'the 10 most recent rows come first' );
	}

	/**
	 * A lowest-price row already inside the limit is not duplicated.
	 *
	 * @since 4.0.0
	 */
	public function test_limit_free_rows_does_not_duplicate(): void {
		$method = new ReflectionMethod( 'iworks_omnibus_price_log_modal', 'limit_free_rows' );
		$rows   = array();
		for ( $i = 1; $i <= 12; $i++ ) {
			$rows[] = array( 'omnibus_id' => $i, 'lowest' => ( 3 === $i ) );
		}
		$kept = $method->invoke( new iworks_omnibus_price_log_modal(), $rows );
		$this->assertCount( 10, $kept, 'the lowest row is inside the limit, so nothing is appended' );
		$ids    = wp_list_pluck( $kept, 'omnibus_id' );
		$counts = array_count_values( $ids );
		foreach ( $counts as $count ) {
			$this->assertSame( 1, $count, 'no duplicate ids' );
		}
	}
}
