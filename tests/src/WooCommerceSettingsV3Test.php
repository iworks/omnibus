<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the v3 WooCommerce settings page. The class name is shared
 * with the v4 tree (which SettingsSecurityTest covers), so the
 * bootstrap loads the v3 file only in the
 * OMNIBUS_TEST_SETTINGS_VARIANT=v3 variant and every test runs in a
 * separate process.
 *
 * @since 4.0.0
 */
class WooCommerceSettingsV3Test extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_SETTINGS_VARIANT=v3' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_SETTINGS_VARIANT=v4' );
	}

	private $settings;

	protected function setUp(): void {
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_filters'] = array();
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
	 * A spy filter: records the value it receives and passes it
	 * through, to assert that a closing filter is applied.
	 *
	 * @since 4.0.0
	 */
	private function spy_filter( string $tag, &$received ): void {
		add_filter(
			$tag,
			function ( $value ) use ( &$received ) {
				$received = $value;
				return $value;
			}
		);
	}

	/**
	 * The constructor sets the page id/label and registers the custom
	 * field renderer.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_constructor(): void {
		$this->assertSame( 'omnibus', $this->settings->get_id(), 'the page id' );
		$this->assertArrayHasKey( 'woocommerce_admin_field_omnibus_info', $GLOBALS['__test_added_actions'], 'the custom field renderer is registered' );
	}

	/**
	 * The custom omnibus_info field renderer wraps placeholders in
	 * code tags and prints the row.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_omnibus_info_renderer(): void {
		ob_start();
		$this->settings->omnibus_info(
			array(
				'class' => 'wide',
				'info'  => array( 'Use {price} and {timestamp}.', 'Second line {days}.' ),
			)
		);
		$html = ob_get_clean();
		$this->assertStringContainsString( '<tr><td colspan="2" class="wide">', $html, 'the row wrapper' );
		$this->assertStringContainsString( '<code>{price}</code>', $html, 'the placeholder wrapped in code' );
		$this->assertStringContainsString( '<code>{days}</code>', $html, 'the second placeholder' );
	}

	/**
	 * The sections: display price, where, messages and admin.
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
			),
			$this->invoke( 'get_own_sections' ),
			'the section list'
		);
	}

	/**
	 * The default section: display radio, where select, product type
	 * checkboxes with the checkboxgroup start/end markers.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_default_section(): void {
		$settings = $this->invoke( 'get_settings_for_default_section' );
		$by_id    = array();
		foreach ( $settings as $field ) {
			if ( isset( $field['id'] ) ) {
				$by_id[ $field['id'] ] = $field;
			}
		}
		$this->assertArrayHasKey( '_iwo_price_lowest', $by_id, 'the section title' );
		$this->assertSame( 'radio', $by_id['_iwo_price_lowest_on_sale']['type'], 'the on-sale radio' );
		$this->assertSame( 'yes', $by_id['_iwo_price_lowest_on_sale']['default'], 'the on-sale default' );
		$this->assertSame( 'select', $by_id['_iwo_price_lowest_where']['type'], 'the where select' );
		$this->assertSame( 'woocommerce_get_price_html', $by_id['_iwo_price_lowest_where']['default'], 'the where default' );
		$this->assertCount( 13, $by_id['_iwo_price_lowest_where']['options'], 'the where options list' );

		$this->assertSame( 'checkbox', $by_id['_iwo_price_lowest_simple']['type'], 'the simple product checkbox' );
		$this->assertSame( 'start', $by_id['_iwo_price_lowest_simple']['checkboxgroup'], 'the group starts with the first product type' );
		$this->assertSame( 'end', $by_id['_iwo_price_lowest_variation']['checkboxgroup'], 'the group ends with the last product type' );
		$this->assertSame( 'Show for type', $by_id['_iwo_price_lowest_simple']['title'], 'the group title on the first checkbox' );

		$types = array( 'sectionend' );
		foreach ( $settings as $field ) {
			if ( in_array( $field['type'], $types, true ) ) {
				$found[] = $field['id'] ?? '';
			}
		}
		$this->assertContains( '_iwo_price_lowest_types-sectionend', $found, 'the types section end' );

		// The final filter is applied to the whole section.
		$received = null;
		$this->spy_filter( 'iworks_omnibus_settings', $received );
		$settings = $this->invoke( 'get_settings_for_default_section' );
		$this->assertSame( $settings, $received, 'the closing filter received the section' );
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

	/**
	 * The default section: the products filter can add a type, and the
	 * added entry keeps the group end marker.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_default_section_products_filter(): void {
		add_filter(
			'iworks_omnibus_integration_woocommerce_settings',
			function ( $products ) {
				$products[] = array( 'desc' => 'Custom type', 'id' => '_iwo_price_lowest_custom' );
				return $products;
			}
		);
		$settings = $this->invoke( 'get_settings_for_default_section' );
		$by_id    = array();
		foreach ( $settings as $field ) {
			if ( isset( $field['id'] ) ) {
				$by_id[ $field['id'] ] = $field;
			}
		}
		$this->assertArrayHasKey( '_iwo_price_lowest_custom', $by_id, 'the filtered product type' );
		$this->assertSame( 'end', $by_id['_iwo_price_lowest_custom']['checkboxgroup'], 'the group end moved to the added type' );
		$this->assertSame( '', $by_id['_iwo_price_lowest_variation']['checkboxgroup'], 'the previous last type lost the end marker' );
		$this->assertSame( 'yes', $by_id['_iwo_price_lowest_custom']['default'], 'the added type gets the checkbox defaults' );
	}

	/**
	 * The where section: the show-on checkboxes and their defaults.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_where_section(): void {
		$settings = $this->invoke( 'get_settings_for_where_section' );
		$by_id    = array();
		foreach ( $settings as $field ) {
			if ( isset( $field['id'] ) ) {
				$by_id[ $field['id'] ] = $field;
			}
		}
		foreach ( array( 'product', 'shop', 'cart', 'loop', 'tax', 'related', 'default' ) as $name ) {
			$this->assertArrayHasKey( '_iwo_price_lowest_' . $name, $by_id, 'the ' . $name . ' checkbox' );
			$this->assertSame( 'checkbox', $by_id[ '_iwo_price_lowest_' . $name ]['type'], 'the ' . $name . ' type' );
		}
		$this->assertSame( 'yes', $by_id['_iwo_price_lowest_product']['default'], 'the single product default' );
		$this->assertSame( 'no', $by_id['_iwo_price_lowest_shop']['default'], 'the shop default' );
		$this->assertStringContainsString( 'tab=products', $by_id['_iwo_price_lowest_shop']['desc'], 'the shop page link' );
		$this->assertStringContainsString( 'tab=advanced', $by_id['_iwo_price_lowest_cart']['desc'], 'the cart page link' );
		$received = null;
		$this->spy_filter( 'iworks_omnibus_where_settings', $received );
		$settings = $this->invoke( 'get_settings_for_where_section' );
		$this->assertSame( $settings, $received, 'the closing filter received the section' );
	}

	/**
	 * The messages section: the missing/short radios, the custom
	 * message fields and the placeholder info row.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_messages_section(): void {
		$settings = $this->invoke( 'get_settings_for_messages_section' );
		$by_id    = array();
		foreach ( $settings as $field ) {
			if ( isset( $field['id'] ) ) {
				$by_id[ $field['id'] ] = $field;
			}
		}
		$this->assertSame( 'current', $by_id['_iwo_price_lowest_missing']['default'], 'the missing default' );
		$this->assertSame( array( 'current', 'regular', 'inform', 'no' ), array_keys( $by_id['_iwo_price_lowest_missing']['options'] ), 'the missing options' );
		$this->assertSame( 'not applicable', $by_id['_iwo_price_lowest_short_message']['default'], 'the short term default' );
		$this->assertSame( 'Previous lowest price: {price}.', $by_id['_iwo_price_lowest_message']['default'], 'the omnibus message default' );
		$this->assertSame( 'The previous price is not available.', $by_id['_iwo_price_lowest_message_no_data']['default'], 'the no-data message default' );
		$this->assertSame( 'This is short term product.', $by_id['_iwo_price_lowest_message_short']['default'], 'the short message default' );

		$info = null;
		foreach ( $settings as $field ) {
			if ( 'omnibus_info' === $field['type'] ) {
				$info = $field;
			}
		}
		$this->assertNotNull( $info, 'the placeholder info row' );
		$this->assertCount( 4, $info['info'], 'price, timestamp, days and when placeholders' );
	}

	/**
	 * The admin section: the list checkboxes, the edit screen
	 * checkboxes and the days number field with its minimum.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_section(): void {
		$settings = $this->invoke( 'get_settings_for_admin_section' );
		$by_id    = array();
		foreach ( $settings as $field ) {
			if ( isset( $field['id'] ) ) {
				$by_id[ $field['id'] ] = $field;
			}
		}
		$this->assertSame( 'no', $by_id['_iwo_price_lowest_admin_list']['default'], 'the admin list default' );
		$this->assertSame( 'start', $by_id['_iwo_price_lowest_admin_list']['checkboxgroup'], 'the list group start' );
		$this->assertSame( 'end', $by_id['_iwo_price_lowest_admin_list_short']['checkboxgroup'], 'the list group end' );
		$this->assertSame( 'yes', $by_id['_iwo_price_lowest_admin_edit']['default'], 'the admin edit default' );
		$this->assertSame( 'yes', $by_id['_iwo_price_lowest_admin_short']['default'], 'the short goods default' );
		$this->assertSame( 'number', $by_id['_iwo_price_lowest_days']['type'], 'the days field' );
		$this->assertSame( '30', $by_id['_iwo_price_lowest_days']['default'], 'the days default' );
		$this->assertSame( 30, $by_id['_iwo_price_lowest_days']['custom_attributes']['min'], 'the days minimum' );
		$received = null;
		$this->spy_filter( 'iworks_omnibus_admin_settings', $received );
		$settings = $this->invoke( 'get_settings_for_admin_section' );
		$this->assertSame( $settings, $received, 'the closing filter received the section' );
	}

	/**
	 * The debug section (registered but commented out of the section
	 * list).
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_debug_section(): void {
		$settings = $this->invoke( 'get_settings_for_debug_section' );
		$by_id    = array();
		foreach ( $settings as $field ) {
			if ( isset( $field['id'] ) ) {
				$by_id[ $field['id'] ] = $field;
			}
		}
		$this->assertArrayHasKey( '_iwo_price_lowest_product_debug', $by_id, 'the product debug checkbox' );
		$received = null;
		$this->spy_filter( 'iworks_omnibus_debug_settings', $received );
		$settings = $this->invoke( 'get_settings_for_debug_section' );
		$this->assertSame( $settings, $received, 'the closing filter received the section' );
	}

	/**
	 * get_name(): the bare meta name and the sanitized compound name.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_name(): void {
		$this->assertSame( '_iwo_price_lowest', $this->invoke( 'get_name' ), 'the bare meta name' );
		$this->assertSame( '_iwo_price_lowest_on_sale', $this->invoke( 'get_name', 'on_sale' ), 'the compound option name' );
	}
}
