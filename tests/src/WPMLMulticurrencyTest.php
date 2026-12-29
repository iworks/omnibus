<?php
/**
 * WPML Multilingual & Multicurrency detection tests.
 *
 * The free flavor does not handle multiple currencies: it only detects
 * the WPML multi-currency setup, shows an admin notice when more than
 * one currency is configured, and keeps frontend messages in the
 * default currency only.
 */

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[TestDox('WPML Multilingual & Multicurrency for WooCommerce')]
final class WPMLMulticurrencyTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__test_options']   = array();
		$GLOBALS['__test_filters']   = array();
		$GLOBALS['__test_screen']    = null;
		$GLOBALS['__test_file_data'] = array(
			'Version' => '4.0.0',
		);
		unset( $GLOBALS['woocommerce_wpml'] );
	}

	private function detector(): iworks_omnibus_wpml_multicurrency {
		return new iworks_omnibus_wpml_multicurrency();
	}

	/** Render the admin notice into a string. */
	private function renderNotice(): string {
		ob_start();
		$this->detector()->action_admin_notices();
		return (string) ob_get_clean();
	}

	/** Make the detector believe WPML multicurrency is active. */
	private function activateWPML( int $currencies = 3, string $client = '' ): void {
		if ( ! defined( 'WCML_VERSION' ) ) {
			define( 'WCML_VERSION', '5.0' );
		}
		if ( ! class_exists( 'WCML_Multi_Currency' ) ) {
			eval( 'class WCML_Multi_Currency {}' );
		}
		$GLOBALS['woocommerce_wpml'] = new class( $currencies, $client ) {
			private $currencies;
			private $client;
			public function __construct( $currencies, $client ) {
				$this->currencies = $currencies;
				$this->client     = $client;
			}
			public function get_settings() {
				$options = array();
				$codes   = array( 'PLN', 'EUR', 'USD', 'GBP' );
				for ( $i = 0; $i < $this->currencies; $i++ ) {
					$options[ $codes[ $i ] ] = array( 'languages' => array( 'en' => 1 ) );
				}
				return array(
					'enable_multi_currency' => 'yes',
					'currency_options'      => $options,
				);
			}
			public function get_multi_currency() {
				return new class( $this->client ) {
					private $client;
					public function __construct( $client ) {
						$this->client = $client;
					}
					public function get_client_currency() {
						return $this->client;
					}
				};
			}
		};
	}

	public function test_inactive_without_WPML(): void {
		$this->assertFalse( $this->detector()->is_active() );
	}

	public function test_active_with_WPML_multicurrency(): void {
		$this->activateWPML();
		$this->assertTrue( $this->detector()->is_active() );
	}

	public function test_currencies_count_and_default(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$this->assertSame( 3, $this->detector()->get_currencies_count() );
		$this->assertSame( 'PLN', $this->detector()->get_default_currency() );
	}

	public function test_client_currency_falls_back_to_default(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$this->assertSame( 'PLN', $this->detector()->get_client_currency() );
	}

	/** Admin notice gating. */
	public function test_admin_notice_hidden_when_WPML_inactive(): void {
		ob_start();
		$this->detector()->action_admin_notices();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_admin_notice_hidden_with_single_currency(): void {
		$this->activateWPML( 1 );
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'dashboard', 'id' => 'dashboard' );
		ob_start();
		$this->detector()->action_admin_notices();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_admin_notice_shown_on_dashboard(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'dashboard', 'id' => 'dashboard' );
		$html                     = $this->renderNotice();
		$this->assertStringContainsString( 'notice-info', $html );
		$this->assertStringContainsString( '3', $html );
		$this->assertStringContainsString( 'PLN', $html );
		$this->assertStringContainsString( 'https://premium.iworks.pl/product/omnibus-pro/', $html );
	}

	public function test_admin_notice_shown_on_woocommerce_screen(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'woocommerce_page_wc-settings', 'id' => 'woocommerce_page_wc-settings' );
		$html                     = $this->renderNotice();
		$this->assertStringContainsString( 'premium.iworks.pl', $html );
	}

	public function test_admin_notice_shown_on_product_screen(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array(
			'base'      => 'edit',
			'id'        => 'edit-product',
			'post_type' => 'product',
		);
		$this->assertStringContainsString( 'premium.iworks.pl', $this->renderNotice() );
	}

	public function test_admin_notice_hidden_on_product_edit_screen(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array(
			'base'      => 'post',
			'id'        => 'product',
			'post_type' => 'product',
		);
		$this->assertSame( '', $this->renderNotice() );
	}

	public function test_pricing_notice_shown_before_wcml_custom_prices_block(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array(
			'base'      => 'post',
			'id'        => 'product',
			'post_type' => 'product',
		);
		ob_start();
		$this->detector()->action_woocommerce_product_options_pricing();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice-info inline', $html );
		$this->assertStringContainsString( 'premium.iworks.pl/product/omnibus-pro/', $html );
	}

	public function test_pricing_notice_hidden_when_WPML_inactive(): void {
		$GLOBALS['__test_screen'] = (object) array(
			'base'      => 'post',
			'id'        => 'product',
			'post_type' => 'product',
		);
		ob_start();
		$this->detector()->action_woocommerce_product_options_pricing();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_pricing_notice_hidden_outside_product_screen(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array(
			'base'      => 'edit',
			'id'        => 'edit-shop_order',
			'post_type' => 'shop_order',
		);
		ob_start();
		$this->detector()->action_woocommerce_product_options_pricing();
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_admin_notice_shown_on_shop_order_screen(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array(
			'base'      => 'edit',
			'id'        => 'edit-shop_order',
			'post_type' => 'shop_order',
		);
		$this->assertStringContainsString( 'premium.iworks.pl', $this->renderNotice() );
	}

	public function test_admin_notice_shown_on_wc_page_slug(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array(
			'base' => 'toplevel_page_wc-admin',
			'id'   => 'toplevel_page_wc-admin',
		);
		$this->assertStringContainsString( 'premium.iworks.pl', $this->renderNotice() );
	}

	public function test_admin_notice_hidden_on_other_screens(): void {
		$this->activateWPML( 3 );
		update_option( 'woocommerce_currency', 'PLN' );
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'users', 'id' => 'users' );
		$this->assertSame( '', $this->renderNotice() );
	}

	/** Frontend message switch. */
	public function test_message_kept_for_default_currency(): void {
		$this->activateWPML( 3, 'PLN' );
		update_option( 'woocommerce_currency', 'PLN' );
		$this->assertSame( '<p>original</p>', $this->detector()->filter_message_html( '<p>original</p>', 1 ) );
	}

	public function test_message_kept_when_single_currency(): void {
		$this->activateWPML( 1, 'EUR' );
		update_option( 'woocommerce_currency', 'PLN' );
		$this->assertSame( '<p>original</p>', $this->detector()->filter_message_html( '<p>original</p>', 1 ) );
	}

	public function test_message_replaced_for_other_currency(): void {
		$this->activateWPML( 3, 'EUR' );
		update_option( 'woocommerce_currency', 'PLN' );
		$html = $this->detector()->filter_message_html( '<span class="iworks-omnibus">Poprzednia najniższa cena: 10 zł</span>', 1 );
		$this->assertStringNotContainsString( '10 zł', $html, 'no price data may leak for a non-default currency' );
		$this->assertStringContainsString( 'iworks-omnibus', $html );
		$this->assertStringContainsString( 'not available', $html );
	}
}
