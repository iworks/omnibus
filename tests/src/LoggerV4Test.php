<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the v4 logger bridge: the log-array filter backed by the
 * omnibus table.
 *
 * @since 4.0.0
 */
class LoggerV4Test extends TestCase {

	private $wpdb;

	protected function setUp(): void {
		$this->wpdb      = new SpyWpdb();
		$GLOBALS['wpdb'] = $this->wpdb;
	}

	/**
	 * An instance built without the constructor side effects.
	 *
	 * @since 4.0.0
	 */
	private function make_logger() {
		$ref = new ReflectionClass( 'iworks_omnibus_logger_v4' );
		return $ref->newInstanceWithoutConstructor();
	}

	/**
	 * The filter returns the full log of one product, ordered by the
	 * price date, with the age in days.
	 *
	 * @since 4.0.0
	 */
	public function test_get_log_array_returns_table_rows(): void {
		$this->wpdb->next_results = array(
			array(
				'post_id'         => 5515,
				'price_regular'   => '100.00000000',
				'price_sale'      => '80.00000000',
				'price_sale_from' => '2026-12-01 10:00:00',
				'days'            => '28',
			),
			array(
				'post_id'         => 5515,
				'price_regular'   => '90.00000000',
				'price_sale'      => null,
				'price_sale_from' => '2026-12-20 10:00:00',
				'days'            => '9',
			),
		);
		$log = $this->make_logger()->get_log_array( array(), 5515 );
		$this->assertCount( 2, $log, 'both table rows are returned' );
		$this->assertSame( '100.00000000', $log[0]['price_regular'] );
		$this->assertSame( '28', $log[0]['days'], 'the age in days comes from SQL' );
		$this->assertStringContainsString( 'order by price_sale_from', $this->wpdb->queries[0], 'ordered by the price date' );
		$this->assertStringContainsString( 'where post_id = 5515', $this->wpdb->queries[0], 'scoped to one product' );
	}

	/**
	 * An empty log returns an empty array, not an error.
	 *
	 * @since 4.0.0
	 */
	public function test_empty_log_returns_empty_array(): void {
		$this->assertSame( array(), $this->make_logger()->get_log_array( array(), 999999 ) );
	}
}
