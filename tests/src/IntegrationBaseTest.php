<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the (deprecated since 4.0.0) v3 integration base class:
 * the price-history comparison, the lowest-price scan, the message
 * rendering, the price log helpers and the settings-array builders.
 * The abstract class is exercised through an anonymous subclass.
 *
 * @since 4.0.0
 */
class IntegrationBaseTest extends TestCase {

	private $wpdb;

	protected function setUp(): void {
		$this->wpdb                       = new SpyWpdb();
		$GLOBALS['wpdb']                  = $this->wpdb;
		$GLOBALS['wpdb']->iworks_omnibus  = 'wp_iworks_omnibus';
		$GLOBALS['__test_options']        = array();
		$GLOBALS['__test_meta']           = array();
		$GLOBALS['__test_meta_map']       = array();
		$GLOBALS['__test_post_status']    = 'publish';
		$GLOBALS['__test_filters']        = array();
		$GLOBALS['__test_doing_actions']  = array();
		$_POST                            = array();
		unset( $GLOBALS['__test_update_post_meta_fails'] );
	}

	/**
	 * An integration instance exposing the protected API; the base is
	 * abstract and has no constructor side effects.
	 *
	 * @since 4.0.0
	 */
	private function make_integration() {
		$anon = new class extends iworks_omnibus_integration {};
		return $anon;
	}

	private function call( object $integration, string $method, ...$args ) {
		$m = new ReflectionMethod( $integration, $method );
		return $m->invoke( $integration, ...$args );
	}

	/**
	 * Seeds one lowest-price meta entry.
	 *
	 * @since 4.0.0
	 */
	private function seed_lowest( int $post_id, string $price, int $timestamp ): void {
		$GLOBALS['__test_meta_map'][ $post_id ]['_iwo_price_lowest'][] = array(
			'price'     => $price,
			'timestamp' => $timestamp,
		);
	}

	/**
	 * get_name(): the meta name passthrough and the option-name build.
	 *
	 * @since 4.0.0
	 */
	public function test_get_name(): void {
		$integration = $this->make_integration();
		$this->assertSame( '_iwo_price_lowest', $integration->get_name(), 'the empty name is the meta name' );
		$this->assertSame( '_iwo_price_lowest_days', $integration->get_name( 'days' ), 'the option name is built from the meta name' );
	}

	/**
	 * get_days(): the option value with a minimum of 30 days and the
	 * override filter.
	 *
	 * @since 4.0.0
	 */
	public function test_get_days_floor_and_filter(): void {
		$integration = $this->make_integration();
		$this->assertSame( 30, $this->call( $integration, 'get_days' ), 'the default is 30' );
		$GLOBALS['__test_options']['_iwo_price_lowest_days'] = '10';
		$this->assertSame( 30, $this->call( $integration, 'get_days' ), 'below the floor it stays 30' );
		$GLOBALS['__test_options']['_iwo_price_lowest_days'] = '90';
		$this->assertSame( 90, $this->call( $integration, 'get_days' ), 'above the floor the option wins' );
		add_filter(
			'iworks_omnibus_days',
			fn () => 60
		);
		$this->assertSame( 60, $this->call( $integration, 'get_days' ), 'the filter wins' );
	}

	/**
	 * is_on(): the truthiness table.
	 *
	 * @since 4.0.0
	 */
	public function test_is_on(): void {
		$integration = $this->make_integration();
		$is_on       = fn ( $value ) => $this->call( $integration, 'is_on', $value );
		$this->assertFalse( $is_on( '' ), 'empty is off' );
		$this->assertFalse( $is_on( null ), 'null is off' );
		$this->assertFalse( $is_on( 0 ), 'zero is off' );
		$this->assertFalse( $is_on( 'no' ), 'the string "no" is off' );
		$this->assertTrue( $is_on( true ), 'true is on' );
		$this->assertFalse( $is_on( false ), 'false is off' );
		$this->assertTrue( $is_on( 1 ), 'a positive number is on' );
		$this->assertTrue( $is_on( 'yes' ), '"yes" is on' );
		$this->assertTrue( $is_on( '1' ), '"1" is on' );
		$this->assertTrue( $is_on( 'on' ), '"on" is on' );
	}

	/**
	 * get_name() option names used below.
	 *
	 * @since 4.0.0
	 */
	private function seed_option( string $suffix, $value ): void {
		$GLOBALS['__test_options'][ '_iwo_price_lowest_' . $suffix ] = $value;
	}

	/**
	 * add_message(): the guard clauses return the price untouched.
	 *
	 * @since 4.0.0
	 */
	public function test_add_message_guards_return_price_unchanged(): void {
		$integration = $this->make_integration();
		$this->assertSame( '100 EUR', $this->call( $integration, 'add_message', '100 EUR', 'not-an-array' ), 'a non-array lowest price is ignored' );
		$this->assertSame( '100 EUR', $this->call( $integration, 'add_message', '100 EUR', array() ), 'a missing price key is ignored' );
		$this->assertSame( '100 EUR', $this->call( $integration, 'add_message', '100 EUR', array( 'price' => 0 ) ), 'an empty price is ignored' );
	}

	/**
	 * add_message(): the default message with the price shown and the
	 * data attributes.
	 *
	 * @since 4.0.0
	 */
	public function test_add_message_default_template(): void {
		$integration = $this->make_integration();
		$html        = $this->call(
			$integration,
			'add_message',
			'100 EUR',
			array( 'price' => '80.00', 'days' => 30 ),
			fn ( $price ) => $price . ' EUR'
		);
		$this->assertStringContainsString( 'Previous lowest price was', $html, 'the default template' );
		$this->assertStringContainsString( '80.00 EUR', $html, 'the formatted price is substituted' );
		$this->assertStringContainsString( 'class="iworks-omnibus"', $html, 'the message paragraph class' );
		$this->assertStringContainsString( 'data-iwo-version="PLUGIN_VERSION"', $html, 'the version attribute' );
		$this->assertStringContainsString( 'data-iwo-price="80.00"', $html, 'the price attribute' );
	}

	/**
	 * add_message(): the sale price wins over the regular one and the
	 * {price} / {days} / {timestamp} / {when} placeholders are
	 * replaced.
	 *
	 * @since 4.0.0
	 */
	public function test_add_message_placeholders_and_sale_price(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
		$this->seed_option( 'message_settings', 'yes' );
		$this->seed_option(
			'message',
			'Lowest {price} in {days} days at {when} ({timestamp})'
		);
		$ts          = time() - 5 * DAY_IN_SECONDS;
		$html        = $this->call(
			$integration,
			'add_message',
			'100',
			array(
				'price'     => '90.00',
				'price_sale' => '70.00',
				'timestamp' => $ts,
			)
		);
		$this->assertStringContainsString( 'Lowest 70.00 in 30 days at', $html, 'the sale price and the days placeholder' );
		$this->assertStringContainsString( (string) $ts, $html, 'the timestamp placeholder' );
		$this->assertStringContainsString( gmdate( 'Y-m-d', $ts ), $html, 'the when placeholder renders the date' );
	}

	/**
	 * add_message(): an empty (filtered-away) message leaves the price
	 * unchanged.
	 *
	 * @since 4.0.0
	 */
	public function test_add_message_empty_template_returns_price(): void {
		$integration = $this->make_integration();
		add_filter(
			'iworks_omnibus_message_template',
			fn () => ''
		);
		$this->assertSame( '100', $this->call( $integration, 'add_message', '100', array( 'price' => '80' ) ), 'an empty template is skipped' );
	}

	/**
	 * _get_lowest_price_in_history(): the v4 migration delegation wins
	 * first, then the v3 one.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_delegates_to_migration_filters(): void {
		$integration = $this->make_integration();
		add_filter(
			'iworks/omnibus/v4/get/migration/status',
			fn () => 'migrated'
		);
		add_filter(
			'iworks/omnibus/v4/get/lowest/price/array',
			fn ( $lowest, $post_id ) => array( 'price' => 'sentinel-v4', 'post_id' => $post_id ),
			10,
			2
		);
		$this->assertSame( 'sentinel-v4', $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 )['price'], 'the v4 filter answers' );

		$GLOBALS['__test_filters'] = array();
		add_filter(
			'iworks/omnibus/v3/get/migration/status',
			fn () => 'migrated'
		);
		add_filter(
			'iworks/omnibus/v3/get/lowest/price/array',
			fn () => array( 'price' => 'sentinel-v3' )
		);
		$this->assertSame( 'sentinel-v3', $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 )['price'], 'the v3 filter answers' );
	}

	/**
	 * _get_lowest_price_in_history(): no meta means no message.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_without_meta_is_empty(): void {
		$integration = $this->make_integration();
		$this->assertSame( array(), $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 ), 'no log, no lowest price' );
	}

	/**
	 * _get_lowest_price_in_history(): the lowest entry within the
	 * window wins and is enriched with diff-in-days, human timestamp,
	 * days and human_from.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_picks_lowest_within_window(): void {
		$integration = $this->make_integration();
		$this->seed_lowest( 5515, '20.00', time() - 10 * DAY_IN_SECONDS );
		$this->seed_lowest( 5515, '10.00', time() - 5 * DAY_IN_SECONDS );
		$price = $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 );
		$this->assertSame( '10.00', $price['price'], 'the lowest price wins' );
		$this->assertSame( 5.0, $price['diff-in-days'], 'the age in days' );
		$this->assertSame( 30, $price['days'], 'the configured window' );
		$this->assertArrayHasKey( 'human_timestamp', $price, 'the human timestamp' );
		$this->assertArrayHasKey( 'human_from', $price, 'the human window start' );
	}

	/**
	 * _get_lowest_price_in_history(): entries older than the plain
	 * window are ignored.
	 *
	 * Latent bug (documented, not fixed): the last price drop
	 * re-anchors the scan window at (drop - days), which can pull an
	 * older bargain back into the scan, but the final
	 * "diff-in-days > days" gate measures the age from *now* and
	 * rejects every such entry — a re-anchored entry is always
	 * absolutely older than `days`, so the re-anchoring can never
	 * produce a visible result.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_ignores_entries_older_than_window(): void {
		$integration = $this->make_integration();
		$this->seed_lowest( 5515, '5.00', time() - 45 * DAY_IN_SECONDS );
		$this->seed_lowest( 5515, '20.00', time() - 5 * DAY_IN_SECONDS );
		$this->assertSame( '20.00', $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 )['price'], 'the aged bargain is out of the window' );

		// The last drop at -35 days re-anchors the scan window at
		// -65 days, the -45-days entry re-enters the scan, but the
		// final age gate (45 > 30 days) rejects it — the documented
		// latent bug.
		$GLOBALS['__test_meta_map'][5515]['_iwo_last_price_drop_timestamp'] = array( time() - 35 * DAY_IN_SECONDS );
		$this->assertSame( array(), $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 ), 'the re-anchored entry is killed by the final age gate' );
	}

	/**
	 * _get_lowest_price_in_history(): the entry recorded at the last
	 * price drop is excluded from the scan.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_skips_last_drop_entry(): void {
		$integration = $this->make_integration();
		$drop        = time() - 5 * DAY_IN_SECONDS;
		$this->seed_lowest( 5515, '10.00', $drop );
		$this->seed_lowest( 5515, '20.00', $drop - DAY_IN_SECONDS );
		$GLOBALS['__test_meta_map'][5515]['_iwo_last_price_drop_timestamp'] = array( $drop );
		$this->assertSame( '20.00', $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 )['price'], 'the drop entry itself is not the answer' );
	}

	/**
	 * _get_lowest_price_in_history(): when every entry is filtered out
	 * the answer is empty.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_all_filtered_out_is_empty(): void {
		$integration = $this->make_integration();
		$this->seed_lowest( 5515, '10.00', time() - 40 * DAY_IN_SECONDS );
		$this->assertSame( array(), $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 ), 'nothing qualifies' );
	}

	/**
	 * save_price_history(): the skip filter, the post status and the
	 * empty price guards.
	 *
	 * @since 4.0.0
	 */
	public function test_save_price_history_guards(): void {
		$integration = $this->make_integration();
		add_filter(
			'iworks_omnibus_add_price_log_skip',
			fn () => true
		);
		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10' ) );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'the skip filter stops the log' );
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_post_status'] = 'draft';
		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10' ) );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'a draft is not logged' );
		$GLOBALS['__test_post_status'] = 'publish';
		// The "do not save empty price" guard checks the price value
		// itself; with a first entry in progress it receives the raw
		// value before the comparison loop runs.
		$this->call( $integration, 'save_price_history', 5515, '' );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'an empty price is not logged' );
	}

	/**
	 * save_price_history(): a first price is logged with the last-drop
	 * timestamp; the schedule field overrides the timestamp and an
	 * array price merges its keys.
	 *
	 * @since 4.0.0
	 */
	public function test_save_price_history_first_entry(): void {
		$integration = $this->make_integration();
		$_POST['_sale_price_dates_from'] = gmdate( 'Y-m-d', time() - 2 * DAY_IN_SECONDS );
		$this->call(
			$integration,
			'save_price_history',
			5515,
			array( 'price' => '10.00', 'currency' => 'PLN' )
		);
		$logs = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_price_lowest' === $row[1]
		);
		$this->assertCount( 1, $logs, 'the first price is logged' );
		$data = end( $logs )[2];
		$this->assertSame( '10.00', $data['price'], 'the price' );
		$this->assertSame( 'PLN', $data['currency'], 'the array keys are merged' );
		$this->assertSame( 1, $data['user_id'], 'the author' );
		$this->assertLessThan( time() - DAY_IN_SECONDS, $data['timestamp'], 'the promotion start overrides the timestamp' );
		$this->assertArrayHasKey( 'human', $data, 'the human timestamp' );
		$drops = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_last_price_drop_timestamp' === $row[1]
		);
		$this->assertNotEmpty( $drops, 'the first price also sets the last-drop timestamp' );
	}

	/**
	 * save_price_history(): a garbage promotion date keeps the current
	 * time instead of storing an invalid timestamp.
	 *
	 * @since 4.0.0
	 */
	public function test_save_price_history_garbage_schedule_keeps_now(): void {
		$integration = $this->make_integration();
		$_POST['_sale_price_dates_from'] = 'not-a-date';
		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10.00' ) );
		$logs = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_price_lowest' === $row[1]
		);
		$data = end( $logs )[2];
		$this->assertGreaterThan( time() - 60, $data['timestamp'], 'the timestamp stays at the current time' );
	}

	/**
	 * save_price_history(): an unchanged price is not logged again; a
	 * changed sale price is logged and refreshes the last-drop
	 * timestamp.
	 *
	 * @since 4.0.0
	 */
	public function test_save_price_history_compares_prices(): void {
		$integration = $this->make_integration();
		$old         = array(
			'price'         => '10.00',
			'price_sale'    => '8.00',
			'price_regular' => '12.00',
			'timestamp'     => time() - DAY_IN_SECONDS,
		);
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array( $old );
		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10.00', 'price_sale' => '8.00', 'price_regular' => '12.00' ) );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'an unchanged price is not logged' );

		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10.00', 'price_sale' => '7.00', 'price_regular' => '12.00' ) );
		$logs = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_price_lowest' === $row[1]
		);
		$this->assertCount( 1, $logs, 'a changed sale price is logged' );
		$drops = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_last_price_drop_timestamp' === $row[1] && 'update_post_meta' === $row[3]
		);
		$this->assertNotEmpty( $drops, 'the last-drop timestamp is refreshed' );

		$GLOBALS['__test_meta'] = array();
		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10.00', 'price_regular' => '99.00', 'price_sale' => '8.00' ) );
		$logs = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_price_lowest' === $row[1]
		);
		$this->assertCount( 1, $logs, 'a changed regular price is logged' );
		$drops = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_last_price_drop_timestamp' === $row[1]
		);
		$this->assertCount( 0, $drops, 'a regular-price change does not refresh the last drop' );
	}

	/**
	 * save_price_history(): with the v3 migration marked done the log
	 * entry is delegated to the v3 add-log action.
	 *
	 * @since 4.0.0
	 */
	public function test_save_price_history_delegates_after_migration(): void {
		$integration = $this->make_integration();
		add_filter(
			'iworks/omnibus/v3/get/migration/status',
			fn () => 'migrated'
		);
		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10.00' ) );
		$this->assertArrayHasKey( 'iworks/omnibus/v3/add/log', $GLOBALS['__test_doing_actions'], 'the v3 log action fired' );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'nothing is written to post meta anymore' );
	}

	/**
	 * filter_get_log_array(): the migrated delegation and the meta
	 * fallback sorted by timestamp.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_get_log_array(): void {
		$integration = $this->make_integration();
		add_filter(
			'iworks/omnibus/v3/get/migration/status',
			fn () => 'migrated'
		);
		add_filter(
			'iworks/omnibus/v3/get/price/log/array',
			fn () => array( array( 'price' => 'sentinel' ) )
		);
		$this->assertSame( 'sentinel', $integration->filter_get_log_array( array(), 5515 )[0]['price'], 'the migrated delegation' );

		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_log'] = array(
			array( 'price' => '20.00', 'timestamp' => 300 ),
			array( 'price' => '10.00', 'timestamp' => 100 ),
		);
		$log = $integration->filter_get_log_array( array(), 5515 );
		$this->assertSame( array( 100, 300 ), array_column( $log, 'timestamp' ), 'the log is sorted by timestamp' );
		$this->assertSame( 5515, $log[0]['post_id'], 'each entry carries the post id' );

		$GLOBALS['__test_meta_map'][5516] = array();
		$this->assertSame( array(), $integration->filter_get_log_array( array( 'junk' ), 5516 ), 'a post without log meta answers an empty array' );
	}

	/**
	 * filter_get_prices_array(): the migrated delegation and the meta
	 * fallback.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_get_prices_array(): void {
		$integration = $this->make_integration();
		add_filter(
			'iworks/omnibus/v3/get/migration/status',
			fn () => 'migrated'
		);
		add_filter(
			'iworks/omnibus/v3/get/price/log/array',
			fn () => array( 'sentinel' )
		);
		$this->assertSame( array( 'sentinel' ), $integration->filter_get_prices_array( array(), 5515 ), 'the migrated delegation' );

		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array( array( 'price' => '10.00' ) );
		$this->assertCount( 1, $integration->filter_get_prices_array( array(), 5515 ), 'the meta fallback' );
	}

	/**
	 * price_log(): the guards and the happy path.
	 *
	 * @since 4.0.0
	 */
	public function test_price_log(): void {
		$integration = $this->make_integration();
		$this->call( $integration, 'price_log', 5515, 'not-an-array' );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'a non-array payload is rejected' );
		$GLOBALS['__test_post_status'] = 'draft';
		$this->call( $integration, 'price_log', 5515, array( 'price' => '10.00' ) );
		$this->assertCount( 0, $GLOBALS['__test_meta'], 'a draft is not logged' );
		$GLOBALS['__test_post_status'] = 'publish';
		$this->call( $integration, 'price_log', 5515, array( 'price' => '10.00' ) );
		$row = end( $GLOBALS['__test_meta'] );
		$this->assertSame( '_iwo_price_log', $row[1], 'the log meta key' );
		$this->assertGreaterThan( time() - 60, $row[2]['timestamp'], 'the timestamp is set to now' );
	}

	/**
	 * usort_log_array(): the timestamp comparison with non-array
	 * fallback.
	 *
	 * @since 4.0.0
	 */
	public function test_usort_log_array(): void {
		$integration = $this->make_integration();
		$usort       = fn ( $a, $b ) => $this->call( $integration, 'usort_log_array', $a, $b );
		$this->assertSame( 1, $usort( array( 'timestamp' => 200 ), array( 'timestamp' => 100 ) ), 'newer sorts after' );
		$this->assertSame( -1, $usort( array( 'timestamp' => 100 ), array( 'timestamp' => 200 ) ), 'older sorts before' );
		$this->assertSame( 0, $usort( array( 'timestamp' => 100 ), array( 'timestamp' => 100 ) ), 'equal timestamps tie' );
		$this->assertSame( 0, $usort( 'junk', array( 'timestamp' => 100 ) ), 'a non-array is a tie' );
	}

	/**
	 * get_message_price_is_not_available(): the default and the custom
	 * message.
	 *
	 * @since 4.0.0
	 */
	public function test_get_message_price_is_not_available(): void {
		$integration = $this->make_integration();
		$this->assertSame( 'The previous price is not available.', $this->call( $integration, 'get_message_price_is_not_available' ), 'the default message' );
		$this->seed_option( 'message_settings', 'yes' );
		$this->seed_option( 'message_no_data', 'Brak danych cenowych.' );
		$this->assertSame( 'Brak danych cenowych.', $this->call( $integration, 'get_message_price_is_not_available' ), 'the custom message wins' );
	}

	/**
	 * print_header(): the optional class attribute.
	 *
	 * @since 4.0.0
	 */
	public function test_print_header(): void {
		$integration = $this->make_integration();
		ob_start();
		$this->call( $integration, 'print_header' );
		$plain = ob_get_clean();
		ob_start();
		$this->call( $integration, 'print_header', 'wide' );
		$with_class = ob_get_clean();
		$this->assertSame( '<h3>Omnibus Directive</h3>', $plain, 'the plain header' );
		$this->assertSame( '<h3 class="wide">Omnibus Directive</h3>', $with_class, 'the header with a class' );
	}

	/**
	 * save_price_history(): when the last-drop meta update fails the
	 * value is written with add_post_meta() instead.
	 *
	 * @since 4.0.0
	 */
	public function test_save_price_history_drop_fallback_on_failed_update(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_update_post_meta_fails'] = true;
		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10.00' ) );
		$fallback = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_last_price_drop_timestamp' === $row[1] && 'add_post_meta' === $row[3]
		);
		$this->assertNotEmpty( $fallback, 'the failed update falls back to add_post_meta' );
	}

	/**
	 * save_price_history(): the comparison loop contains a duplicated
	 * !isset() check (identical to the one right before it), which is
	 * unreachable dead code.
	 *
	 * @since 4.0.0
	 */
	public function test_comparison_loop_duplicate_isset_is_dead_code(): void {
		$this->markTestIncomplete( 'The second !isset( $price_last[ $key ] ) check can never fire; see the comment above.' );
	}

	/**
	 * _get_lowest_price_in_history(): an empty migration-filter answer
	 * is returned as-is.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_empty_delegation_returns_empty(): void {
		$integration = $this->make_integration();
		add_filter(
			'iworks/omnibus/v3/get/migration/status',
			fn () => 'migrated'
		);
		add_filter(
			'iworks/omnibus/v3/get/lowest/price/array',
			fn () => array()
		);
		$this->assertSame( array(), $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 ), 'an empty delegation answer stays empty' );
	}

	/**
	 * The get_last_price() scan skips entries older than the window
	 * (the unchanged price is then not logged again), and the price
	 * sort hits its equal-prices tie branch.
	 *
	 * @since 4.0.0
	 */
	public function test_get_last_price_skips_aged_entries_and_sort_ties(): void {
		$integration = $this->make_integration();
		$GLOBALS['__test_meta_map'][5515]['_iwo_price_lowest'] = array(
			array( 'price' => '10.00', 'price_sale' => '10.00', 'price_regular' => '10.00', 'timestamp' => time() - 40 * DAY_IN_SECONDS ),
			array( 'price' => '10.00', 'price_sale' => '10.00', 'price_regular' => '10.00', 'timestamp' => time() - 5 * DAY_IN_SECONDS ),
		);
		// Both entries carry the same price: the aged one is skipped
		// in the last-price scan and the equal-prices tie of the sort
		// comparator is exercised during the lowest-price scan.
		$this->call( $integration, 'save_price_history', 5515, array( 'price' => '10.00', 'price_sale' => '10.00', 'price_regular' => '10.00' ) );
		$logs = array_filter(
			$GLOBALS['__test_meta'],
			static fn ( $row ) => '_iwo_price_lowest' === $row[1]
		);
		$this->assertCount( 0, $logs, 'the newest entry matches, nothing is logged' );
		// The lowest-price scan runs the price sort, whose
		// equal-prices tie branch (return 0) fires for these two
		// identical prices.
		$this->assertSame( '10.00', $this->call( $integration, '_get_lowest_price_in_history', array(), 5515 )['price'], 'the scan still answers with the lowest price' );
	}

	/**
	 * The settings-array builders return the expected shapes and ids.
	 *
	 * @since 4.0.0
	 */
	public function test_settings_array_builders(): void {
		$integration = $this->make_integration();
		$title       = $this->call( $integration, 'settings_title' );
		$this->assertSame( 'title', $title['type'], 'the title type' );
		$days = $this->call( $integration, 'settings_days' );
		$this->assertSame( '_iwo_price_lowest_days', $days['id'], 'the days option id' );
		$this->assertSame( 30, $days['custom_attributes']['min'], 'the minimum' );
		$messages = $this->call( $integration, 'settings_messages' );
		$this->assertCount( 4, $messages, 'title, two fields, sectionend' );
		$this->assertSame( 'radio', $this->call( $integration, 'settings_message_settings' )['type'], 'the message settings type' );
		$message = $this->call( $integration, 'settings_message' );
		$this->assertStringContainsString( '<code>{price}</code>', $message['desc'], 'the placeholders are documented' );
	}
}
