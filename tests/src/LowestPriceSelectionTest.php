<?php
/**
 * Selection-logic tests for _get_lowest_price_in_history().
 *
 * The method decides which historical price becomes the displayed
 * "previous lowest price" - the number a customer legally relies on. Tests
 * cover the three storage backends (v4 filter delegation, v3 filter
 * delegation, raw post-meta selection) and the edge cases: window
 * boundaries, last-price-drop exclusion, missing data, and the hostile
 * "days" option being clamped to the 30-day legal minimum.
 *
 * Runs in a separate process pinned to the v3 variant: the raw post-meta
 * selection path lives in the v3 base class, and OMNIBUS_TEST_VARIANT may
 * have been leaked as 'v4' by another suite's setUpBeforeClass.
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class LowestPriceSelectionTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	protected function setUp(): void {
		$GLOBALS['__test_filters']   = array();
		$GLOBALS['__test_options']   = array();
		$GLOBALS['__test_meta_map']  = array();
		$GLOBALS['__test_post_meta'] = array();
	}

	private function integration(): object {
		return new class() extends iworks_omnibus_integration {
			public function get_lowest_in_history( $lowest, $post_id ) {
				return $this->_get_lowest_price_in_history( $lowest, $post_id );
			}
		};
	}

	private function setMeta( $post_id, array $entries, $last_drop = 0 ): void {
		$GLOBALS['__test_meta_map'][ $post_id ]['_iwo_price_lowest'] = $entries;
		if ( $last_drop ) {
			$GLOBALS['__test_meta_map'][ $post_id ]['_iwo_last_price_drop_timestamp'] = array( $last_drop );
		}
	}

	private function entry( $price, $days_ago ): array {
		return array(
			'price'     => (string) $price,
			'timestamp' => time() - ( $days_ago * DAY_IN_SECONDS ),
		);
	}

	#[RunInSeparateProcess]
	public function test_v4_migrated_delegates_to_v4_filter(): void {
		add_filter( 'iworks/omnibus/v4/get/migration/status', fn() => 'migrated' );
		add_filter( 'iworks/omnibus/v4/get/lowest/price/array', fn( $v ) => array( 'price_sale' => '9.99' ), 10, 2 );
		$this->assertSame( array( 'price_sale' => '9.99' ), $this->integration()->get_lowest_in_history( 'initial', 5 ) );
	}

	#[RunInSeparateProcess]
	public function test_v3_migrated_delegates_to_v3_filter(): void {
		add_filter( 'iworks/omnibus/v3/get/migration/status', fn() => 'migrated' );
		add_filter( 'iworks/omnibus/v3/get/lowest/price/array', fn( $v ) => array( 'price' => '12.34', 'timestamp' => time() ), 10, 2 );
		$result = $this->integration()->get_lowest_in_history( 'initial', 5 );
		$this->assertSame( '12.34', $result['price'] );
		$this->assertArrayHasKey( 'diff-in-days', $result, 'the delegated result must be enriched with the day diff' );
	}

	#[RunInSeparateProcess]
	public function test_no_meta_returns_empty_array(): void {
		$this->assertSame( array(), $this->integration()->get_lowest_in_history( 'initial', 5 ) );
	}

	#[RunInSeparateProcess]
	public function test_picks_lowest_price_within_window(): void {
		$this->setMeta( 5, array( $this->entry( 20.00, 5 ), $this->entry( 15.00, 10 ), $this->entry( 18.00, 8 ) ) );
		$result = $this->integration()->get_lowest_in_history( 'initial', 5 );
		$this->assertSame( '15', (string) $result['price'], 'the lowest in-window price must win' );
	}

	#[RunInSeparateProcess]
	public function test_entries_older_than_window_are_ignored(): void {
		$this->setMeta( 5, array( $this->entry( 5.00, 45 ), $this->entry( 19.00, 10 ) ) );
		$result = $this->integration()->get_lowest_in_history( 'initial', 5 );
		$this->assertSame( '19', (string) $result['price'], 'a 45-day-old cheaper price must be ignored (40+ day rule via 30-day window)' );
	}

	#[RunInSeparateProcess]
	public function test_last_price_drop_entry_is_excluded(): void {
		$drop = time() - ( 5 * DAY_IN_SECONDS );
		$this->setMeta(
			5,
			array( array( 'price' => '7.00', 'timestamp' => $drop ), $this->entry( 19.00, 10 ) ),
			$drop
		);
		$result = $this->integration()->get_lowest_in_history( 'initial', 5 );
		$this->assertSame( '19', (string) $result['price'], 'the entry at the last price-drop timestamp must be excluded' );
	}

	#[RunInSeparateProcess]
	public function test_last_price_drop_shifts_the_window(): void {
		// With a last-price-drop 3 days ago the window extends to 33 days,
		// so a cheap entry at 32 days becomes eligible again - but the
		// entry sitting exactly at the drop is still excluded.
		$drop = time() - ( 3 * DAY_IN_SECONDS );
		$this->setMeta(
			5,
			array(
				array( 'price' => '5.00', 'timestamp' => $drop ),
				array( 'price' => '8.00', 'timestamp' => time() - ( 32 * DAY_IN_SECONDS ) ),
				$this->entry( 21.00, 1 ),
			),
			$drop
		);
		$result = $this->integration()->get_lowest_in_history( 'initial', 5 );
		// The selection window extends to 33 days and picks the 8.00 entry,
		// but the final diff-in-days check (>30 days since the entry) drops
		// it again - so despite the shifted window nothing older than the
		// configured days ever surfaces.
		$this->assertSame( array(), $result, 'the diff-in-days check must neutralize the shifted selection window' );
	}

	#[RunInSeparateProcess]
	public function test_all_entries_outside_window_returns_empty(): void {
		$this->setMeta( 5, array( $this->entry( 9.00, 60 ), $this->entry( 12.00, 90 ) ) );
		$this->assertSame( array(), $this->integration()->get_lowest_in_history( 'initial', 5 ) );
	}

	#[RunInSeparateProcess]
	public function test_stale_result_beyond_days_option_is_dropped_after_selection(): void {
		// The last-price-drop shifts the selection window to 40 days, so a
		// 35-day-old cheap price is selected - but the final check drops it
		// again because it is older than the configured 30 days.
		$drop = time() - ( 10 * DAY_IN_SECONDS );
		$this->setMeta(
			5,
			array(
				$this->entry( 8.00, 35 ),
				$this->entry( 21.00, 1 ),
			),
			$drop
		);
		$this->assertSame( array(), $this->integration()->get_lowest_in_history( 'initial', 5 ) );
	}

	#[RunInSeparateProcess]
	public function test_hostile_days_option_is_clamped_to_legal_minimum(): void {
		update_option( '_iwo_price_lowest_days', '-100' );
		$this->setMeta( 5, array( $this->entry( 15.00, 10 ) ) );
		$result = $this->integration()->get_lowest_in_history( 'initial', 5 );
		$this->assertSame( 30, $result['days'], 'a hostile days option must never go below the 30-day minimum' );
	}
}
