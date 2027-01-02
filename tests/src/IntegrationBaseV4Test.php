<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the v4 integration base class: the on/off option reader,
 * the log-array bridge filter, the settings-array builders, the
 * currency-aware lowest-price lookup, the promotion-start query and
 * the message rendering paths.
 *
 * The class name is shared with the v3 tree, so every test runs in a
 * separate process with OMNIBUS_TEST_VARIANT=v4 (see
 * tests/bootstrap.php). The abstract base is exercised through an
 * anonymous subclass; the wpdb double answers the three queries the
 * lookup makes from a pattern script.
 *
 * @since 4.0.0
 */
final class IntegrationBaseV4Test extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	protected function setUp(): void {
		$GLOBALS['wpdb']                 = new ScriptedWpdb();
		$GLOBALS['wpdb']->iworks_omnibus = 'wp_iworks_omnibus';
		$GLOBALS['__test_options']       = array();
		$GLOBALS['__test_filters']       = array();
		update_option( 'woocommerce_currency', 'PLN' );
	}

	/**
	 * An integration instance exposing the protected API.
	 *
	 * @since 4.0.0
	 */
	private function make_integration(): object {
		return new class extends iworks_omnibus_integration {
			public function call( string $method, ...$args ) {
				$m = new ReflectionMethod( $this, $method );
				return $m->invoke( $this, ...$args );
			}
		};
	}

	private function wpdb(): ScriptedWpdb {
		return $GLOBALS['wpdb'];
	}

	/** is_on(): every value shape. */
	#[RunInSeparateProcess]
	public function test_is_on_matrix(): void {
		$int = $this->make_integration();
		$this->assertFalse( $int->call( 'is_on', null ), 'null is off' );
		$this->assertFalse( $int->call( 'is_on', 0 ), 'zero is off' );
		$this->assertFalse( $int->call( 'is_on', '' ), 'empty string is off' );
		$this->assertFalse( $int->call( 'is_on', 'no' ), 'unknown string is off' );
		$this->assertTrue( $int->call( 'is_on', true ), 'true is on' );
		$this->assertFalse( $int->call( 'is_on', false ), 'false is off' );
		$this->assertTrue( $int->call( 'is_on', 1 ), 'numeric one is on' );
		$this->assertTrue( $int->call( 'is_on', '1' ), 'string one is on' );
		$this->assertTrue( $int->call( 'is_on', 'yes' ), 'yes is on' );
		$this->assertTrue( $int->call( 'is_on', 'on' ), 'on is on' );
	}

	/**
	 * filter_get_log_array(): always an empty base, the real rows come
	 * from the v4 logger filter, and the product id is passed through.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_get_log_array(): void {
		$int = $this->make_integration();
		$this->assertSame( array(), $int->call( 'filter_get_log_array', array( 'legacy' ), 42 ), 'the legacy rows are dropped' );
		$GLOBALS['__test_filters']['iworks/omnibus/logger/v4/get/log/array'][] = array(
			'callback' => function ( $value, $id ) {
				$GLOBALS['__test_log_array_id'] = $id;
				return array( array( 'price' => '18.00' ) );
			},
		);
		$this->assertSame( array( array( 'price' => '18.00' ) ), $int->call( 'filter_get_log_array', array(), 42 ), 'the filter rows win' );
		$this->assertSame( 42, $GLOBALS['__test_log_array_id'], 'the product id is passed to the filter' );
	}

	/**
	 * settings_messages(): the four-part message settings array.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_settings_messages_structure(): void {
		$int   = $this->make_integration();
		$parts = $int->call( 'settings_messages' );
		$this->assertCount( 4, $parts, 'title, two field groups, section end' );
		$this->assertSame( 'title', $parts[0]['type'], 'the section title' );
		$this->assertSame( 'Messages', $parts[0]['title'], 'the section title text' );
		$this->assertSame( 'sectionend', $parts[3]['type'], 'the section end' );
		$this->assertSame( '_iwo_price_lowest_sectionend', $parts[3]['id'], 'the section id' );
	}

	/**
	 * get_lowest_price_by_post_id(): no currency preference and no
	 * history at all answers with a WP_Error.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_lowest_price_without_history_is_wp_error(): void {
		$int = $this->make_integration();
		$result = $int->call( 'get_lowest_price_by_post_id', 7, '18.00' );
		$this->assertInstanceOf( WP_Error::class, $result, 'no history is an error' );
		$this->assertSame( 'no_price', $result->get_error_code(), 'the error code' );
	}

	/**
	 * get_lowest_price_by_post_id(): a preferred currency is tried
	 * first, and an empty answer falls back to the shop base currency.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_lowest_price_prefers_currency_and_falls_back(): void {
		$GLOBALS['__test_filters']['iworks/omnibus/logger/v4/get/currency'][] = array(
			'callback' => static fn( $value, $id ) => 'USD',
		);
		$this->wpdb()->script = array(
			'datediff'                  => 0,
			'min( t2.price_sale_from )' => null,
			"currency = 'USD'"          => null,
			"currency = 'PLN'"          => array(
				'post_id'         => 7,
				'price_regular'   => '20.00',
				'price_sale'      => '17.00',
				'price_effective' => '17.00',
				'price_sale_from' => '2026-12-01 00:00:00',
			),
		);
		$int    = $this->make_integration();
		$result = $int->call( 'get_lowest_price_by_post_id', 7, '18.00' );
		$this->assertIsArray( $result, 'the fallback row is returned' );
		$this->assertSame( '17.00', $result['price_sale'], 'the effective price is exposed as price_sale' );
		$this->assertSame( strtotime( '2026-12-01 00:00:00' ), $result['timestamp'], 'the date is converted to a timestamp' );
		// The two lookups asked for different currencies.
		$sql = implode( "\n", $this->wpdb()->queries );
		$this->assertStringContainsString( "t.currency = 'USD'", $sql, 'the preferred currency was asked first' );
		$this->assertStringContainsString( "t.currency = 'PLN'", $sql, 'the base currency was the fallback' );
	}

	/**
	 * get_current_promotion_start(): no promotion (empty, null or zero
	 * sale price) answers with the far-future date.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_current_promotion_start_without_promotion(): void {
		$int = $this->make_integration();
		$this->assertSame( '9999-12-31 23:59:59', $int->call( 'get_current_promotion_start', 7, '' ), 'empty sale price' );
		$this->assertSame( '9999-12-31 23:59:59', $int->call( 'get_current_promotion_start', 7, null ), 'null sale price' );
		$this->assertSame( '9999-12-31 23:59:59', $int->call( 'get_current_promotion_start', 7, 0.0 ), 'zero sale price' );
		$this->assertCount( 0, $this->wpdb()->queries, 'no query is run' );
	}

	/**
	 * get_current_promotion_start(): the currency is bound into the
	 * query, twice (both the run window and the differing-row subquery).
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_current_promotion_start_binds_currency(): void {
		$this->wpdb()->script = array( 'datediff' => 0, 'min( t2.price_sale_from )' => '2026-12-10 00:00:00' );
		$int = $this->make_integration();
		$this->assertSame( '2026-12-10 00:00:00', $int->call( 'get_current_promotion_start', 7, '18.00', 'USD' ), 'the promotion start' );
		$sql = implode( "\n", $this->wpdb()->queries );
		$this->assertStringContainsString( 't2.currency = \'USD\'', $sql, 'the run-window condition' );
		$this->assertStringContainsString( 'o3.currency = \'USD\'', $sql, 'the differing-row condition' );
	}

	/**
	 * add_message(): every early-return path for unusable price data.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_add_message_rejects_unusable_price_data(): void {
		$int = $this->make_integration();
		// A WP_Error with no admin-configured notice: unchanged html.
		update_option( '_iwo_price_lowest_missing', 'off' );
		$this->assertSame(
			'<p>price</p>',
			$int->call( 'add_message', '<p>price</p>', '20', '18', new WP_Error( 'no_price', 'x' ) ),
			'an error without a notice setting is silent'
		);
		// A non-array lowest price.
		$this->assertSame(
			'<p>price</p>',
			$int->call( 'add_message', '<p>price</p>', '20', '18', 'garbage' ),
			'garbage is silent'
		);
		// An array without the sale-price key.
		$this->assertSame(
			'<p>price</p>',
			$int->call( 'add_message', '<p>price</p>', '20', '18', array( 'price_regular' => '20' ) ),
			'a row without price_sale is silent'
		);
		// An empty sale price (free product is handled elsewhere).
		$this->assertSame(
			'<p>price</p>',
			$int->call( 'add_message', '<p>price</p>', '20', '18', array( 'price_sale' => '' ) ),
			'an empty sale price is silent'
		);
	}

	/**
	 * add_message(): a WP_Error with the "inform" notice renders the
	 * no-data message, and an emptied template renders nothing.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_add_message_inform_notice(): void {
		update_option( '_iwo_price_lowest_missing', 'inform' );
		$int = $this->make_integration();
		$html = $int->call( 'add_message', '<p>price</p>', '20', '18', new WP_Error( 'no_price', 'x' ) );
		$this->assertStringContainsString( '<p>price</p>', $html, 'the original html' );
		$this->assertStringContainsString( 'no recorded price', $html, 'the no-data message' );
		// The template filter can silence the notice entirely.
		$GLOBALS['__test_filters']['iworks_omnibus_message_template'][] = array(
			'callback' => static fn( $message ) => '',
		);
		$html = $int->call( 'add_message', '<p>price</p>', '20', '18', new WP_Error( 'no_price', 'x' ) );
		$this->assertSame( '<p>price</p>', $html, 'an empty template is silent' );
	}

	/**
	 * get_message_text(): the custom-message option replaces the
	 * built-in template when message_settings is on; the {price}
	 * placeholder is replaced for current/regular and the callback is
	 * applied.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_message_text_custom_and_price_placeholder(): void {
		$int = $this->make_integration();
		// Default template with the sale price placeholder.
		$html = $int->call( 'get_message_text', 'current', '20', '18' );
		$this->assertStringContainsString( '18', $html, 'the sale price placeholder' );
		$this->assertStringContainsString( '30', $html, 'the default day window' );
		// The custom message option wins when message_settings is on.
		update_option( '_iwo_price_lowest_message_settings', 'yes' );
		update_option( '_iwo_price_lowest_message', 'Now {price}!' );
		$html = $int->call( 'get_message_text', 'current', '20', '18', fn( $p ) => '18,00 zł' );
		$this->assertStringContainsString( 'Now 18,00 zł!', $html, 'the custom message with the formatted price' );
		// The regular type uses the regular price.
		$html = $int->call( 'get_message_text', 'regular', '20', '18' );
		$this->assertStringContainsString( '20', $html, 'the regular price placeholder' );
	}

	/**
	 * add_message_runner(): a literal percent sign in a custom message
	 * must not reach sprintf() as a conversion specification - in PHP 8
	 * that throws a ValueError and fatals the product page.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_add_message_runner_literal_percent_is_safe(): void {
		$int = $this->make_integration();
		$html = $int->call(
			'add_message_runner',
			'<p>price</p>',
			'20',
			'18',
			array( 'price_sale' => '15.00', 'post_id' => 7 ),
			null,
			'Lowest price: 100% sure, {price} from {days} days'
		);
		$this->assertStringContainsString( '100% sure', $html, 'the literal percent survived' );
		$this->assertStringContainsString( '15', $html, 'the price placeholder was replaced' );
		$this->assertStringContainsString( '30', $html, 'the days placeholder was replaced' );
	}

	/**
	 * get_lowest_price_row(): with an ongoing promotion the window is
	 * anchored at the promotion start (end = start, start = start
	 * minus the day setting), not shifted by the age of the last log
	 * entry - a regular-price change during the promotion must not
	 * move the window.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_lowest_price_row_window_anchored_to_promotion_start(): void {
		$this->wpdb()->script = array(
			'min( t2.price_sale_from )' => '2027-01-01 00:00:00',
		);
		$int = $this->make_integration();
		$int->call( 'get_lowest_price_row', 7, '18.00' );
		$sql = implode( "\n", $this->wpdb()->queries );
		// The window ends at the promotion start...
		$this->assertStringContainsString(
			"price_sale_from <= '2027-01-01 00:00:00'",
			$sql,
			'the window ends at the promotion start'
		);
		// ...and starts promotion_start - 30 days.
		$this->assertStringContainsString(
			"price_sale_from > '" . date( 'Y-m-d H:i:s', strtotime( '2027-01-01 00:00:00 -30 days' ) ) . "'",
			$sql,
			'the window starts 30 days before the promotion start'
		);
	}

	/**
	 * get_lowest_price_row(): without a promotion the window falls
	 * back to being anchored at "now".
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_lowest_price_row_window_without_promotion_is_now_anchored(): void {
		$int = $this->make_integration();
		$int->call( 'get_lowest_price_row', 7, '' );
		$sql = implode( "\n", $this->wpdb()->queries );
		$this->assertStringContainsString(
			"price_sale_from <= '" . date( 'Y-m-d H:i:s' ) . "'",
			$sql,
			'the window ends at now'
		);
	}
}

/**
 * Spy wpdb with a pattern script: each of the three queries the
 * lowest-price lookup makes is answered by the first script key
 * contained in the SQL.
 *
 * @since 4.0.0
 */
class ScriptedWpdb extends SpyWpdb {

	/** @var array<string, mixed> substring of the SQL => answer */
	public array $script = array();

	private function answer( ?string $query, $fallback ) {
		foreach ( $this->script as $pattern => $value ) {
			if ( '' !== $pattern && str_contains( (string) $query, $pattern ) ) {
				return $value;
			}
		}
		return $fallback;
	}

	public function get_var( $query = null ) {
		$this->queries[] = (string) $query;
		return $this->answer( $query, $this->next_var );
	}

	public function get_row( $query = null, $output = 'OBJECT' ) {
		$this->queries[] = (string) $query;
		return $this->answer( $query, $this->next_row );
	}
}
