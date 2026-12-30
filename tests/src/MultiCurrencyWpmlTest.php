<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Fake for the WPML multilingual object ($sitepress global).
 */
if ( ! class_exists( 'FakeSitePress' ) ) {
	class FakeSitePress {
		public $current_language = 'en';
		public $default_language = 'en';
		public function get_current_language() {
			return $this->current_language;
		}
		public function get_default_language() {
			return $this->default_language;
		}
	}
}

/**
 * Fake for the WPML multicurrency object ($woocommerce_wpml global).
 */
if ( ! class_exists( 'FakeWooCommerceWpml' ) ) {
	class FakeWooCommerceWpml {
		public array $settings  = array();
		public string $client_currency = '';
		public ?object $products = null;
		private int $settings_reads = 0;
		public function get_settings() {
			$this->settings_reads++;
			return $this->settings;
		}
		public function settings_reads(): int {
			return $this->settings_reads;
		}
		public function get_multi_currency() {
			return new class( $this->client_currency ) {
				private $currency;
				public function __construct( $currency ) {
					$this->currency = $currency;
				}
				public function get_client_currency() {
					return $this->currency;
				}
			};
		}
	}
}

/**
 * Fake for WCML_Multi_Currency (only its existence is checked).
 */
if ( ! class_exists( 'WCML_Multi_Currency' ) ) {
	class WCML_Multi_Currency {}
}

/**
 * Tests for the WPML multi-currency integration from the separate
 * multi-currency submodule (the paid WPML flavor, distinct from the
 * free wpml-multicurrency detector).
 *
 * The tests skip when the submodule has not been fetched.
 *
 * @since 4.0.0
 */
class MultiCurrencyWpmlTest extends TestCase {

	private const LOADER = __DIR__ . '/../../includes/iworks/omnibus/multi-currency/class-iworks-omnibus-multi-currency.php';

	private $integration;

	/** The fake $woocommerce_wpml global. */
	private $wpml;

	protected function setUp(): void {
		if ( ! file_exists( self::LOADER ) ) {
			$this->markTestSkipped( 'the multi-currency submodule is not fetched' );
		}
		$GLOBALS['__test_options']  = array();
		$GLOBALS['__test_meta_map'] = array();
		$GLOBALS['__test_meta']     = array();
		$GLOBALS['__test_filters']  = array();
		$GLOBALS['sitepress']       = new FakeSitePress();
		$GLOBALS['woocommerce_wpml'] = $this->wpml = new FakeWooCommerceWpml();
		if ( ! defined( 'WCML_VERSION' ) ) {
			define( 'WCML_VERSION', '5.0.0' );
		}
		require_once self::LOADER;
		require_once dirname( self::LOADER ) . '/class-iworks-omnibus-multi-currency-wpml.php';
	}

	private function make_available(): void {
		$this->wpml->settings = array(
			'enable_multi_currency' => 'yes',
			'display_custom_prices' => 1,
			'currency_options'      => array(
				'PLN' => array(
					'rate'      => 1,
					'languages' => array( 'en' => 1 ),
				),
				'EUR' => array(
					'rate'         => 0.25,
					'languages'    => array( 'en' => 1 ),
					'num_decimals' => 2,
				),
				'GBP' => array(
					'rate'      => 0.2,
					'languages' => array( 'de' => 1 ),
				),
				'CHF' => array(
					'rate'      => 0,
					'languages' => array( 'en' => 1 ),
				),
			),
		);
	}

	private function make_integration(): iworks_omnibus_multi_currency_wpml {
		return new iworks_omnibus_multi_currency_wpml();
	}

	private function invoke( object $object, string $method, ...$args ) {
		$m = new ReflectionMethod( $object, $method );
		return $m->invoke( $object, ...$args );
	}

	private function estimated( iworks_omnibus_multi_currency_wpml $integration ): bool {
		$ref = new ReflectionProperty( $integration, 'estimated' );
		return $ref->getValue( $integration );
	}

	/**
	 * Without the WPML constants the integration is unavailable.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_not_available_without_constants(): void {
		// WCML_VERSION is already defined in setUp; run the class-exists
		// branch instead by using a distinct class name check is not
		// possible, so the constructor path with multi-currency off
		// covers the negative case.
		$this->wpml->settings = array();
		$integration          = $this->make_integration();
		$this->assertFalse( $integration->is_available(), 'multi-currency off: unavailable' );
		$this->assertArrayNotHasKey( 'iworks/omnibus/message/lowest_price', $GLOBALS['__test_filters'], 'no filters registered' );
	}

	/**
	 * With WPML multicurrency on, the filters are registered.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_available_registers_filters(): void {
		$this->make_available();
		$integration = $this->make_integration();
		$this->assertTrue( $integration->is_available(), 'multicurrency on: available' );
		$this->assertArrayHasKey( 'iworks/omnibus/message/lowest_price', $GLOBALS['__test_filters'], 'the lowest-price filter' );
		$this->assertArrayHasKey( 'iworks/omnibus/logger/v4/log/rows', $GLOBALS['__test_filters'], 'the log-rows filter' );
		$this->assertArrayHasKey( 'iworks/omnibus/logger/v4/get/currency', $GLOBALS['__test_filters'], 'the currency filter' );
		$this->assertArrayHasKey( 'iworks_omnibus_message_html', $GLOBALS['__test_filters'], 'the message filter' );
	}

	/**
	 * get_active_currency(): the client currency when available and
	 * non-empty, the base option otherwise.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_active_currency(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';

		// Unavailable: the base option.
		$this->wpml->settings = array();
		$integration = $this->make_integration();
		$this->assertSame( 'PLN', $integration->get_active_currency(), 'unavailable: the base currency' );

		// Available: the client currency.
		$this->make_available();
		$this->wpml->client_currency = 'EUR';
		$integration = $this->make_integration();
		$this->assertSame( 'EUR', $integration->get_active_currency(), 'available: the client currency' );

		// Available but an empty client currency: the base option.
		$this->wpml->client_currency = '';
		$integration = $this->make_integration();
		$this->assertSame( 'PLN', $integration->get_active_currency(), 'empty client currency: the base currency' );

		// The currency filter delegates to the same method.
		$this->wpml->client_currency = 'EUR';
		$integration = $this->make_integration();
		$this->assertSame( 'EUR', $integration->filter_get_currency( '' ), 'the filter returns the active currency' );
	}

	/**
	 * filter_lowest_price(): a row already in the active currency, a
	 * row in another non-base currency, and the base-currency cases.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_lowest_price_rows(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$this->make_available();
		$this->wpml->client_currency = 'EUR';
		$integration = $this->make_integration();

		// Row in the active currency: unchanged, not an estimate.
		$this->assertSame( 99.0, $integration->filter_lowest_price( 99.0, 5, array( 'currency' => 'EUR' ) ), 'a row in the active currency' );
		$this->assertFalse( $this->estimated( $integration ), 'not an estimate' );

		// Row in another non-base, non-active currency: unchanged.
		$this->assertSame( 99.0, $integration->filter_lowest_price( 99.0, 5, array( 'currency' => 'GBP' ) ), 'a row in another currency' );
		$this->assertFalse( $this->estimated( $integration ), 'not an estimate' );

		// Row in the base currency, active equal to base: unchanged.
		$this->wpml->client_currency = 'PLN';
		$integration = $this->make_integration();
		$this->assertSame( 99.0, $integration->filter_lowest_price( 99.0, 5, array( 'currency' => 'PLN' ) ), 'base row with the base active' );

		// An untagged row with the base currency active: unchanged.
		$this->assertSame( 99.0, $integration->filter_lowest_price( 99.0, 5, array() ), 'an untagged row with the base active' );

		// Row in the base currency, a different active, custom prices
		// on the product: unchanged, no estimate.
		$this->wpml->client_currency = 'EUR';
		$integration = $this->make_integration();
		$GLOBALS['__test_meta_map'][5]['_wcml_custom_prices_status'] = array( 1 );
		$this->assertSame( 99.0, $integration->filter_lowest_price( 99.0, 5, array( 'currency' => 'PLN' ) ), 'a base row with custom prices' );
		$this->assertFalse( $this->estimated( $integration ), 'not an estimate' );

		// Row in the base currency without custom prices: converted at
		// display time, flagged as an estimate.
		unset( $GLOBALS['__test_meta_map'][5]['_wcml_custom_prices_status'] );
		$integration = $this->make_integration();
		$this->assertSame( 24.75, $integration->filter_lowest_price( 99.0, 5, array( 'currency' => 'PLN' ) ), 'the converted price (99 × 0.25)' );
		$this->assertTrue( $this->estimated( $integration ), 'an estimate' );

		// A converted estimate resets on the next real row.
		$this->assertSame( 99.0, $integration->filter_lowest_price( 99.0, 5, array( 'currency' => 'EUR' ) ), 'a real row resets the estimate' );
		$this->assertFalse( $this->estimated( $integration ), 'the estimate was reset' );
	}

	/**
	 * filter_message_html(): the estimated note is appended once and
	 * the flag is reset; plain messages pass through.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_message_html(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$this->make_available();
		$this->wpml->client_currency = 'EUR';
		$integration = $this->make_integration();

		// Not estimated: unchanged.
		$this->assertSame( '<p>msg</p>', $integration->filter_message_html( '<p>msg</p>' ), 'no estimate: unchanged' );
		$this->assertFalse( $this->estimated( $integration ), 'the flag is reset' );

		// Estimated: the note is appended.
		$ref = new ReflectionProperty( $integration, 'estimated' );
		$ref->setValue( $integration, true );
		$html = $integration->filter_message_html( '<p>msg</p>' );
		$this->assertStringStartsWith( '<p>msg</p><br/>', $html, 'the note follows the message' );
		$this->assertStringContainsString( 'iworks-omnibus-estimated', $html, 'the note markup' );
		$this->assertFalse( $this->estimated( $integration ), 'the flag is consumed' );

		// Empty or non-string input: unchanged.
		$ref->setValue( $integration, true );
		$this->assertSame( '', $integration->filter_message_html( '' ), 'an empty message is unchanged' );

		// The note markup is filterable.
		$ref->setValue( $integration, true );
		add_filter( 'iworks/omnibus/message/estimated_note', fn () => '<small>custom</small>' );
		$html = $integration->filter_message_html( '<p>msg</p>' );
		$this->assertSame( '<p>msg</p><br/><small>custom</small>', $html, 'the filtered note' );
	}

	/**
	 * filter_log_rows(): one row per enabled currency, the base
	 * currency skipped, converted or custom prices.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_log_rows(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$this->make_available();
		$integration = $this->make_integration();

		$data = array(
			'post_id'       => 5,
			'price_regular' => 100.0,
			'price_sale'    => 80.0,
		);

		// Only EUR is enabled for 'en'; PLN (the base) is skipped, GBP
		// belongs to 'de', CHF has a zero rate and is still enabled.
		$rows = $integration->filter_log_rows( array( array( 'post_id' => 5 ) ), $data );
		$this->assertCount( 3, $rows, 'the base row plus EUR and CHF' );
		$this->assertSame( 25.0, $rows[1]['price_regular'], 'the converted EUR regular price' );
		$this->assertSame( 20.0, $rows[1]['price_sale'], 'the converted EUR sale price' );
		$this->assertSame( 'EUR', $rows[1]['currency'], 'the row currency' );
		$this->assertSame( 100.0, $rows[2]['price_regular'], 'the CHF row (zero rate: unchanged)' );

		// Custom prices: the manual values replace the conversion; a
		// currency without manual prices is skipped.
		$GLOBALS['__test_meta_map'][5]['_wcml_custom_prices_status'] = array( 1 );
		$GLOBALS['__test_meta_map'][5]['_regular_price_EUR'] = array( '42' );
		$GLOBALS['__test_meta_map'][5]['_sale_price_EUR']    = array( '40' );
		$rows = $integration->filter_log_rows( array(), $data );
		$this->assertCount( 1, $rows, 'CHF has no manual prices: skipped' );
		$this->assertSame( 42.0, $rows[0]['price_regular'], 'the manual EUR regular price' );
		$this->assertSame( '40', $rows[0]['price_sale'], 'the manual EUR sale price as string' );

		// An empty sale price stays empty after conversion.
		unset( $GLOBALS['__test_meta_map'][5]['_wcml_custom_prices_status'] );
		$data['price_sale'] = '';
		$rows = $integration->filter_log_rows( array(), $data );
		$this->assertCount( 2, $rows, 'EUR and CHF' );
		$this->assertSame( '', $rows[0]['price_sale'], 'the empty sale price stays empty' );
	}

	/**
	 * uses_custom_prices(): the setting gate, the null post shortcut
	 * and the per-product meta.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_uses_custom_prices(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$this->make_available();
		$integration = $this->make_integration();

		$this->assertTrue( $this->invoke( $integration, 'uses_custom_prices', null ), 'the null post shortcut' );

		$GLOBALS['__test_meta_map'][5]['_wcml_custom_prices_status'] = array( 1 );
		$this->assertTrue( $this->invoke( $integration, 'uses_custom_prices', 5 ), 'the product meta' );
		$this->assertFalse( $this->invoke( $integration, 'uses_custom_prices', 6 ), 'no meta on the product' );

		$this->wpml->settings['display_custom_prices'] = 0;
		$integration = $this->make_integration();
		$this->assertFalse( $this->invoke( $integration, 'uses_custom_prices', 5 ), 'the setting off' );
	}

	/**
	 * get_custom_prices(): the manual values or null; the original
	 * product id is resolved through WPML when available.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_custom_prices(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$this->make_available();
		$integration = $this->make_integration();

		// No manual prices: null.
		$this->assertNull( $this->invoke( $integration, 'get_custom_prices', 5, 'EUR' ), 'no manual prices' );

		// With manual prices, the variation maps to the original product.
		$this->wpml->products = new class() {
			public function get_original_product_id( $post_id ) {
				return 10;
			}
		};
		$GLOBALS['__test_meta_map'][10]['_regular_price_EUR'] = array( '42' );
		$GLOBALS['__test_meta_map'][10]['_sale_price_EUR']    = array( '40' );
		$prices = $this->invoke( $integration, 'get_custom_prices', 7, 'EUR' );
		$this->assertSame( 42.0, $prices['regular'], 'the manual regular price from the original product' );
		$this->assertSame( '40', $prices['sale'], 'the manual sale price' );
	}

	/**
	 * get_enabled_currencies(): the language fallbacks.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_enabled_currencies(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$this->make_available();
		$integration = $this->make_integration();

		$this->assertSame( array( 'PLN', 'EUR', 'CHF' ), $this->invoke( $integration, 'get_enabled_currencies' ), 'the currencies for en' );

		// The 'all' language falls back to the default language.
		$GLOBALS['sitepress']->current_language = 'all';
		$GLOBALS['sitepress']->default_language = 'de';
		$this->assertSame( array( 'GBP' ), $this->invoke( $integration, 'get_enabled_currencies' ), 'the fallback to the default language' );

		// No sitepress global: neither language resolves, so no
		// currencies match.
		unset( $GLOBALS['sitepress'] );
		$this->assertSame( array(), $this->invoke( $integration, 'get_enabled_currencies' ), 'no sitepress: no currencies' );
	}

	/**
	 * get_settings(): without the WPML object the settings are empty.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_settings_without_wpml_object(): void {
		unset( $GLOBALS['woocommerce_wpml'] );
		$this->assertSame( array(), $this->invoke( $this->make_integration(), 'get_settings' ), 'no WPML object: empty settings' );
	}

	/**
	 * convert(): the guards, the rate application and the rounding.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_convert(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';

		// Unavailable: unchanged.
		$this->wpml->settings = array();
		$integration = $this->make_integration();
		$this->assertSame( 100.0, $integration->convert( 100.0, 'EUR' ), 'unavailable: unchanged' );

		$this->make_available();
		$integration = $this->make_integration();

		// A zero amount: unchanged.
		$this->assertSame( 0.0, $integration->convert( 0.0, 'EUR' ), 'a zero amount: unchanged' );
		// The base currency: unchanged.
		$this->assertSame( 100.0, $integration->convert( 100.0, 'PLN' ), 'the base currency: unchanged' );
		// A missing rate: unchanged.
		$this->assertSame( 100.0, $integration->convert( 100.0, 'CHF' ), 'a zero rate: unchanged' );

		// The rate is applied with the default rounding (2 decimals).
		$this->assertSame( 25.0, $integration->convert( 100.0, 'EUR' ), 'the converted amount' );
		$this->assertSame( 25.13, $integration->convert( 100.52, 'EUR' ), 'the rounded amount' );

		// No explicit currency: the active one.
		$this->wpml->client_currency = 'EUR';
		$integration = $this->make_integration();
		$this->assertSame( 25.0, $integration->convert( 100.0 ), 'the active currency is the default target' );
	}

	/**
	 * round(): the disabled, up and down WPML rounding modes with
	 * their increments.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_round(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$this->make_available();
		$this->wpml->settings['currency_options']['EUR']['num_decimals'] = 2;
		$integration = $this->make_integration();

		// Disabled: plain rounding.
		$this->wpml->settings['currency_options']['EUR']['rounding'] = 'disabled';
		$this->assertSame( 25.13, $this->invoke( $this->make_integration(), 'round', 25.126, 'EUR' ), 'the disabled mode rounds to decimals' );

		// Up: ceil to the increment.
		$this->wpml->settings['currency_options']['EUR']['rounding']           = 'up';
		$this->wpml->settings['currency_options']['EUR']['rounding_increment'] = 0.5;
		$this->assertSame( 25.5, $this->invoke( $this->make_integration(), 'round', 25.126, 'EUR' ), 'the up mode ceils to the increment' );

		// Down: floor to the increment.
		$this->wpml->settings['currency_options']['EUR']['rounding'] = 'down';
		$this->assertSame( 25.0, $this->invoke( $this->make_integration(), 'round', 25.126, 'EUR' ), 'the down mode floors to the increment' );

		// A non-positive increment falls back to 1 (up mode).
		$this->wpml->settings['currency_options']['EUR']['rounding'] = 'up';
		$this->wpml->settings['currency_options']['EUR']['rounding_increment'] = 0;
		$this->assertSame( 26.0, $this->invoke( $this->make_integration(), 'round', 25.126, 'EUR' ), 'a zero increment falls back to 1' );

		// An unknown mode: plain rounding.
		$this->wpml->settings['currency_options']['EUR']['rounding'] = 'default';
		$this->assertSame( 25.13, $this->invoke( $this->make_integration(), 'round', 25.126, 'EUR' ), 'an unknown mode rounds to decimals' );
	}

	/**
	 * get_settings(): the settings are cached after the first read.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_settings_cache(): void {
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$this->make_available();
		$integration = $this->make_integration();
		$integration->convert( 100.0, 'EUR' );
		$integration->convert( 100.0, 'EUR' );
		$this->assertSame( 1, $this->wpml->settings_reads(), 'the settings are read once' );
	}
}
