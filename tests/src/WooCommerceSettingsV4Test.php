<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the v4 WooCommerce settings page: the section list and
 * the third-party product-type entries (Tutor LMS, YITH Product
 * Bundles). The v3 counterpart lives in
 * WooCommerceSettingsV3Test; the class name is shared, so these
 * tests run in separate processes with the default v4 settings
 * variant.
 *
 * @since 4.0.0
 */
class WooCommerceSettingsV4Test extends TestCase {

	private $settings;

	protected function setUp(): void {
		$GLOBALS['__test_options']       = array();
		$GLOBALS['__test_filters']       = array();
		$GLOBALS['__test_added_actions'] = array();
		add_filter(
			'iworks_omnibus_get_name',
			function () {
				return '_iwo_price_lowest';
			}
		);
		$this->settings = new iworks_omnibus_integration_woocommerce_settings();
	}

	private function invoke( string $method, ...$args ) {
		$m = new ReflectionMethod( $this->settings, $method );
		return $m->invoke( $this->settings, ...$args );
	}

	/**
	 * The sections: display price, where, messages, admin dashboard
	 * and advanced.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_own_sections(): void {
		$this->assertSame(
			array(
				''         => 'Display Price',
				'where'    => 'Where on site',
				'messages' => 'Messages',
				'admin'    => 'Admin Dashboard',
				'advanced' => 'Advanced',
			),
			$this->invoke( 'get_own_sections' ),
			'the section list'
		);
	}

	/**
	 * The default section: the Tutor LMS checkbox appears only when
	 * Tutor monetizes through WooCommerce.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_default_section_tutor(): void {
		if ( ! defined( 'TUTOR_VERSION' ) ) {
			define( 'TUTOR_VERSION', '3.0.0' );
		}
		$GLOBALS['__test_options']['tutor_option'] = array( 'monetize_by' => 'wc' );
		$settings = $this->invoke( 'get_settings_for_default_section' );
		$ids      = wp_list_pluck( $settings, 'id' );
		$this->assertContains( '_iwo_price_lowest_tutor', $ids, 'the Tutor checkbox with wc monetization' );

		$GLOBALS['__test_options']['tutor_option'] = array( 'monetize_by' => 'other' );
		$settings = $this->invoke( 'get_settings_for_default_section' );
		$ids      = wp_list_pluck( $settings, 'id' );
		$this->assertNotContains( '_iwo_price_lowest_tutor', $ids, 'no Tutor checkbox with another monetization' );
	}

	/**
	 * The default section: the YITH bundle checkbox appears when the
	 * YITH Product Bundles plugin ships.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_default_section_yith(): void {
		if ( ! defined( 'YITH_WCPB_VERSION' ) ) {
			define( 'YITH_WCPB_VERSION', '2.0.0' );
		}
		$settings = $this->invoke( 'get_settings_for_default_section' );
		$ids      = wp_list_pluck( $settings, 'id' );
		$this->assertContains( '_iwo_price_lowest_yith_bundle', $ids, 'the YITH bundle checkbox' );
	}
}
