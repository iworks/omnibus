<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the v3 post-type price log: the log reads, the lowest and
 * last price lookups, and the golden-rule insert decision in add_log().
 *
 * @since 4.0.0
 */
class PriceLogPostTypeTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb']                    = new SpyWpdb();
		$GLOBALS['__test_meta']             = array();
		$GLOBALS['__test_meta_map']         = array();
		$GLOBALS['__test_wp_query_next_posts'] = array();
		$GLOBALS['__test_posts']            = array();
		$GLOBALS['__test_next_post_id']     = 100000;
		$GLOBALS['__test_titles']           = array( 5515 => 'Sofa' );
	}

	/**
	 * An instance without touching the global plugin object.
	 *
	 * @since 4.0.0
	 */
	private function make_logger() {
		$ref  = new ReflectionClass( 'iWorks_Omnibus_Post_Type_Price_Log' );
		$obj  = $ref->newInstanceWithoutConstructor();
		$ctor = $ref->getConstructor();
		$ctor->invoke( $obj );
		return $obj;
	}

	private function queue_query_posts( array $sets ) {
		$GLOBALS['__test_wp_query_next_posts'] = $sets;
	}

	private function last_query_args() {
		return $GLOBALS['__test_wp_query_last_args'];
	}

	/**
	 * register() registers an internal-only post type: no URLs, no
	 * rewrite, no REST.
	 *
	 * @since 4.0.0
	 */
	public function test_register_registers_internal_post_type(): void {
		$GLOBALS['__test_post_types_registered'] = array();
		$this->make_logger()->register();
		$this->assertArrayHasKey( 'iw_omnibus_price_log', $GLOBALS['__test_post_types_registered'], 'the post type is registered' );
		$args = $GLOBALS['__test_post_types_registered']['iw_omnibus_price_log'];
		foreach ( array( 'public', 'publicly_queryable', 'show_ui', 'show_in_rest' ) as $flag ) {
			$this->assertFalse( $args[ $flag ], $flag . ' must be false: internal storage only' );
		}
		$this->assertFalse( $args['rewrite'] );
		$this->assertFalse( $args['query_var'] );
	}

	/**
	 * The log array is built from the query results plus all post meta
	 * of each log entry.
	 *
	 * @since 4.0.0
	 */
	public function test_get_log_array_merges_post_meta(): void {
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
				'price_sale'    => array( '80' ),
			),
			9002 => array(
				'price_regular' => array( '90' ),
			),
		);
		$this->queue_query_posts( array( array( 9001, 9002 ) ) );
		$log = $this->make_logger()->filter_get_log_array( array(), 5515 );
		$this->assertCount( 2, $log );
		$this->assertSame( 9001, $log[0]['ID'] );
		$this->assertSame( '100', $log[0]['price_regular'] );
		$this->assertSame( '80', $log[0]['price_sale'] );
		$this->assertSame( '90', $log[1]['price_regular'] );
		$args = $this->last_query_args();
		$this->assertSame( 5515, $args['post_parent'], 'log entries are children of the product' );
		$this->assertSame( 'DESC', $args['order'], 'newest log entries first' );
	}

	/**
	 * The last price lookup returns the meta prices of the newest log
	 * entry.
	 *
	 * @since 4.0.0
	 */
	public function test_get_last_price_array_returns_newest_entry_prices(): void {
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
				'price_sale'    => array( '80' ),
			),
		);
		$this->queue_query_posts( array( array( 9001 ) ) );
		$last = $this->make_logger()->get_last_price_array( null, 5515 );
		$this->assertSame( '100', $last['price_regular'] );
		$this->assertSame( '80', $last['price_sale'] );
	}

	/**
	 * An empty log yields a WP_Error from the last price lookup.
	 *
	 * @since 4.0.0
	 */
	public function test_get_last_price_array_errors_on_empty_log(): void {
		$this->make_logger()->get_last_price_array( null, 5515 );
		$logger = $this->make_logger();
		$method = new ReflectionMethod( 'iWorks_Omnibus_Post_Type_Price_Log', 'get_last_log' );
		$error  = $method->invoke( $logger, 5515 );
		$this->assertTrue( is_wp_error( $error ), 'an empty log is an error' );
		$this->assertSame( 'empty', $error->get_error_code() );
	}

	/**
	 * The lowest price lookup queries for sale prices above zero and
	 * not equal to the current price, and returns the cheapest hit.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_array_queries_cheapest_other_price(): void {
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
				'price_sale'    => array( '70' ),
			),
		);
		$this->queue_query_posts( array( array( 9001 ) ) );
		$lowest = $this->make_logger()->get_lowest_price_array( 80, 5515 );
		$this->assertSame( '70', $lowest['price_sale'], 'the cheapest other sale price is returned' );
		$args = $this->last_query_args();
		$this->assertSame( 'price_sale', $args['orderby'] );
		$this->assertSame( 'ASC', $args['order'] );
		$this->assertSame( 1, $args['posts_per_page'] );
		$meta_query = $args['meta_query'];
		$this->assertSame( '>', $meta_query['price_sale']['compare'], 'sale price must be above zero' );
		$this->assertSame( '!=', $meta_query[0]['compare'], 'the current price is excluded' );
		$this->assertSame( 80, $meta_query[0]['value'] );
	}

	/**
	 * add_log() creates a log entry when the price changed, with all
	 * data as meta.
	 *
	 * @since 4.0.0
	 */
	public function test_add_log_inserts_entry_on_price_change(): void {
		// first query: the last log (empty) -> create the entry
		$this->queue_query_posts( array( array() ) );
		$this->make_logger()->add_log(
			5515,
			array(
				'price_regular' => 100.0,
				'price_sale'    => 80.0,
				'timestamp'     => '2026-12-29 10:00:00',
				'currency'      => 'PLN',
			)
		);
		$this->assertCount( 1, $GLOBALS['__test_posts'], 'one log entry is inserted' );
		$postarr = $GLOBALS['__test_posts'][0];
		$this->assertSame( 'iw_omnibus_price_log', $postarr['post_type'] );
		$this->assertSame( 5515, $postarr['post_parent'] );
		$this->assertSame( 'publish', $postarr['post_status'] );
		$this->assertSame( 'Sofa - 2026-12-29 10:00:00', $postarr['post_title'] );
		$metas = array_slice( $GLOBALS['__test_meta'], -4 );
		$this->assertSame( 100.0, $metas[0][2] );
		$this->assertSame( 80.0, $metas[1][2] );
		$this->assertSame( 'PLN', $metas[3][2] );
	}

	/**
	 * add_log() is a no-op when nothing changed: the golden rule of the
	 * v3 log.
	 *
	 * @since 4.0.0
	 */
	public function test_add_log_skips_when_nothing_changed(): void {
		// query 1: the last log (has the same prices); query 2: unused
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
				'price_sale'    => array( '80' ),
			),
		);
		$this->queue_query_posts( array( array( 9001 ) ) );
		$this->make_logger()->add_log(
			5515,
			array(
				'price_regular' => 100,
				'price_sale'    => 80,
				'timestamp'     => '2026-12-29 10:00:00',
			)
		);
		$this->assertCount( 0, $GLOBALS['__test_posts'], 'no log entry for unchanged prices' );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'no meta writes for unchanged prices' );
	}

	/**
	 * add_log() skips when the data has no sale price at all (the log
	 * already exists: an empty log always creates the first entry).
	 *
	 * @since 4.0.0
	 */
	public function test_add_log_skips_without_sale_price(): void {
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
			),
		);
		$this->queue_query_posts( array( array( 9001 ) ) );
		$this->make_logger()->add_log( 5515, array( 'price_regular' => 100, 'timestamp' => 'x' ) );
		$this->assertCount( 0, $GLOBALS['__test_posts'], 'no log entry without a sale price' );
	}

	/**
	 * A zero sale price means "no promotion": nothing is logged.
	 *
	 * @since 4.0.0
	 */
	public function test_add_log_skips_on_zero_sale_price(): void {
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
				'price_sale'    => array( '80' ),
			),
		);
		$this->queue_query_posts( array( array( 9001 ) ) );
		$this->make_logger()->add_log(
			5515,
			array(
				'price_regular' => 100.0,
				'price_sale'    => 0,
				'timestamp'     => 'x',
			)
		);
		$this->assertCount( 0, $GLOBALS['__test_posts'], 'a zero sale price is not logged' );
	}

	/**
	 * Non-array data never creates a log entry.
	 *
	 * @since 4.0.0
	 */
	public function test_add_log_skips_on_non_array_data(): void {
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
			),
		);
		$this->queue_query_posts( array( array( 9001 ) ) );
		$this->make_logger()->add_log( 5515, 'garbage' );
		$this->assertCount( 0, $GLOBALS['__test_posts'], 'non-array data is not logged' );
	}

	/**
	 * A price change against the last log entry creates a new entry
	 * (the golden rule: only changes are logged).
	 *
	 * @since 4.0.0
	 */
	public function test_add_log_inserts_on_changed_price(): void {
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
				'price_sale'    => array( '80' ),
			),
		);
		$this->queue_query_posts( array( array( 9001 ) ) );
		$this->make_logger()->add_log(
			5515,
			array(
				'price_regular' => 100.0,
				'price_sale'    => 70.0,
				'timestamp'     => '2026-12-29 11:00:00',
			)
		);
		$this->assertCount( 1, $GLOBALS['__test_posts'], 'a changed price is logged' );
	}

	/**
	 * A last log entry missing a price key (older format, partial
	 * migration) makes the new data worth logging.
	 *
	 * @since 4.0.0
	 */
	public function test_add_log_inserts_when_last_entry_misses_a_price_key(): void {
		$GLOBALS['__test_meta_map'] = array(
			9001 => array(
				'price_regular' => array( '100' ),
				// price_sale meta missing
			),
		);
		$this->queue_query_posts( array( array( 9001 ) ) );
		$this->make_logger()->add_log(
			5515,
			array(
				'price_regular' => 100.0,
				'price_sale'    => 80.0,
				'timestamp'     => '2026-12-29 11:00:00',
			)
		);
		$this->assertCount( 1, $GLOBALS['__test_posts'], 'an incomplete last entry is superseded' );
	}

	/**
	 * A backdated entry: when the data carries post_date, the log
	 * post is created with that date.
	 *
	 * @since 4.0.0
	 */
	public function test_add_log_uses_post_date_when_given(): void {
		$this->queue_query_posts( array( array() ) );
		$when = strtotime( '2025-06-15 09:30:00' );
		$this->make_logger()->add_log(
			5515,
			array(
				'price_regular' => 100.0,
				'price_sale'    => 80.0,
				'timestamp'     => '2025-06-15 09:30:00',
				'post_date'     => $when,
			)
		);
		$this->assertCount( 1, $GLOBALS['__test_posts'], 'the backdated entry is created' );
		$this->assertArrayHasKey( 'post_date', $GLOBALS['__test_posts'][0], 'post_date is passed through' );
		$this->assertSame( gmdate( 'c', $when ), $GLOBALS['__test_posts'][0]['post_date'] );
	}
}
