<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the multi-currency integration loader and the four
 * placeholder adapters (FOX, CURCY, Price Based on Country, YayCurrency).
 *
 * The code lives in a separate git submodule; the tests skip when it
 * has not been fetched.
 *
 * @since 4.0.0
 */
class MultiCurrencyTest extends TestCase {

	/** Absolute path to the submodule loader file. */
	private const LOADER = __DIR__ . '/../../includes/iworks/omnibus/multi-currency/class-iworks-omnibus-multi-currency.php';

	protected function setUp(): void {
		if ( ! file_exists( self::LOADER ) ) {
			$this->markTestSkipped( 'the multi-currency submodule is not fetched' );
		}
		$GLOBALS['__test_options'] = array();
		require_once self::LOADER;
		new iworks_omnibus_multi_currency(); // defines the adapter classes
	}

	/**
	 * The adapters: identifier → expected class name.
	 *
	 * @since 4.0.0
	 */
	public static function provideAdapters(): array {
		return array(
			'fox'                     => array( 'iworks_omnibus_multi_currency_fox' ),
			'wpml'                    => array( 'iworks_omnibus_multi_currency_wpml' ),
			'curcy'                   => array( 'iworks_omnibus_multi_currency_curcy' ),
			'price-based-on-country'  => array( 'iworks_omnibus_multi_currency_price_based_on_country' ),
			'yaycurrency'             => array( 'iworks_omnibus_multi_currency_yaycurrency' ),
		);
	}

	/**
	 * The loader instantiates all five integrations.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_loader_instantiates_all_integrations(): void {
		$loader = new iworks_omnibus_multi_currency();
		$ref    = new ReflectionProperty( iworks_omnibus_multi_currency::class, 'integrations' );
		$this->assertCount( 5, $ref->getValue( $loader ), 'all five integrations are instantiated' );
	}

	/**
	 * With no multi-currency plugin available, no integration is
	 * active.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_loader_no_active_integrations(): void {
		$loader = new iworks_omnibus_multi_currency();
		$this->assertSame( array(), $loader->get_active_integrations(), 'nothing available: no active integrations' );
	}

	/**
	 * Each placeholder adapter reports unavailable, returns the shop
	 * base currency and passes amounts through unchanged.
	 *
	 * @dataProvider provideAdapters
	 * @since 4.0.0
	 */
	#[DataProvider( 'provideAdapters' )]
	#[RunInSeparateProcess]
	public function test_adapter( string $class ): void {
		if ( 'iworks_omnibus_multi_currency_wpml' === $class ) {
			// The WPML adapter is covered by MultiCurrencyWpmlTest.
			$this->markTestSkipped( 'covered by MultiCurrencyWpmlTest' );
		}
		$GLOBALS['__test_options']['woocommerce_currency'] = 'PLN';
		$adapter = new $class();
		$this->assertFalse( $adapter->is_available(), 'no plugin: unavailable' );
		$this->assertSame( 'PLN', $adapter->get_active_currency(), 'the base currency' );
		$this->assertSame( 42.5, $adapter->convert( 42.5 ), 'the amount passes through' );
		$this->assertSame( 42.5, $adapter->convert( 42.5, 'EUR' ), 'an explicit target currency changes nothing' );
	}

	/**
	 * The adapters extend the common abstract base.
	 *
	 * @dataProvider provideAdapters
	 * @since 4.0.0
	 */
	#[DataProvider( 'provideAdapters' )]
	#[RunInSeparateProcess]
	public function test_adapter_extends_base( string $class ): void {
		$this->assertTrue(
			is_subclass_of( $class, 'iworks_omnibus_multi_currency_integration' ),
			'the adapter extends the integration base'
		);
	}
}
