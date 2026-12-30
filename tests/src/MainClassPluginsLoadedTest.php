<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for iworks_omnibus::action_plugins_loaded(): the integration
 * dispatch driven by the WooCommerce / LearnPress / Debug Bar
 * constants, in both the v3 and the v4 migration state.
 *
 * The WC_VERSION constant is process-wide (another test file defines
 * an old version for the version-notice test), so these tests run in
 * separate processes where the current version can be defined.
 *
 * @since 4.0.0
 */
class MainClassPluginsLoadedTest extends TestCase {

	#[RunInSeparateProcess]
	public function test_plugins_loaded_v3_state(): void {
		if ( ! defined( 'WC_PLUGIN_FILE' ) ) {
			define( 'WC_PLUGIN_FILE', '/tmp/woocommerce/woocommerce.php' );
		}
		if ( ! defined( 'WC_VERSION' ) ) {
			define( 'WC_VERSION', '7.0.0' );
		}
		if ( ! defined( 'LP_PLUGIN_FILE' ) ) {
			define( 'LP_PLUGIN_FILE', '/tmp/learnpress/learnpress.php' );
		}
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'] = 'migrated';
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = false;
		$GLOBALS['debug_bar'] = (object) array();

		$ref    = new ReflectionClass( 'iworks_omnibus' );
		$plugin = $ref->newInstanceWithoutConstructor();
		$root   = $ref->getProperty( 'root' );
		$root->setValue( $plugin, dirname( __DIR__ ) );
		$plugin->action_plugins_loaded();

		$objects = $ref->getProperty( 'objects' )->getValue( $plugin );
		$this->assertArrayHasKey( 'woocommerce', $objects, 'the WooCommerce integration loads on a current version' );
		$this->assertInstanceOf( 'iworks_omnibus_integration_woocommerce', $objects['woocommerce'] );
		$this->assertArrayHasKey( 'learnpress', $objects, 'the LearnPress integration loads' );
		$this->assertArrayHasKey( 'iw_omnibus_price_log', $objects, 'the v3 state keeps the log post type' );
		$this->assertArrayHasKey( 'debug-bar', $objects, 'the Debug Bar integration loads' );
		$this->assertArrayNotHasKey( 'price-log-modal', $objects, 'the admin-bar modal is v4 only' );
		$this->assertArrayHasKey( 'omnibus/loaded', $GLOBALS['__test_doing_actions'] ?? array(), 'the loaded action fires' );
	}

	#[RunInSeparateProcess]
	public function test_plugins_loaded_v4_state(): void {
		if ( ! defined( 'WC_PLUGIN_FILE' ) ) {
			define( 'WC_PLUGIN_FILE', '/tmp/woocommerce/woocommerce.php' );
		}
		if ( ! defined( 'WC_VERSION' ) ) {
			define( 'WC_VERSION', '7.0.0' );
		}
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = 'migrated';

		$ref    = new ReflectionClass( 'iworks_omnibus' );
		$plugin = $ref->newInstanceWithoutConstructor();
		$root   = $ref->getProperty( 'root' );
		$root->setValue( $plugin, dirname( __DIR__ ) );
		$plugin->action_plugins_loaded();

		$objects = $ref->getProperty( 'objects' )->getValue( $plugin );
		$this->assertInstanceOf( 'iworks_omnibus_integration_woocommerce', $objects['woocommerce'] );
		$this->assertArrayHasKey( 'price-log-modal', $objects, 'the v4 state loads the admin-bar modal' );
		$this->assertArrayNotHasKey( 'iw_omnibus_price_log', $objects, 'the v4 state does not register the log post type' );
		$this->assertArrayNotHasKey(
			'iworks/omnibus/action/migration/v4/plugins_loaded',
			$GLOBALS['__test_doing_actions'] ?? array(),
			'no v4 migration prompt once migrated'
		);
	}

	/**
	 * The constructor wires everything; the free flavor also loads the
	 * WPML multi-currency detector.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_constructor_free_flavor_loads_wpml_detector(): void {
		if ( ! defined( 'IWORKS_OMNIBUS_IS_PRO' ) ) {
			define( 'IWORKS_OMNIBUS_IS_PRO', false );
		}
		$GLOBALS['wpdb'] = new SpyWpdb();

		new iworks_omnibus();

		$this->assertTrue( class_exists( 'iworks_omnibus_wpml_multicurrency' ), 'the detector class is loaded' );
		$notices = $GLOBALS['__test_added_actions']['admin_notices'] ?? array();
		$bound   = array_filter(
			$notices,
			static fn ( $callback ) => is_array( $callback ) && $callback[0] instanceof iworks_omnibus_wpml_multicurrency
		);
		$this->assertNotEmpty( $bound, 'the detector registers its admin notices' );
	}

	/**
	 * The Pro flavor skips the WPML multi-currency detector.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_constructor_pro_flavor_skips_wpml_detector(): void {
		if ( ! defined( 'IWORKS_OMNIBUS_IS_PRO' ) ) {
			define( 'IWORKS_OMNIBUS_IS_PRO', true );
		}
		$GLOBALS['wpdb'] = new SpyWpdb();

		new iworks_omnibus();

		$notices = $GLOBALS['__test_added_actions']['admin_notices'] ?? array();
		$bound   = array_filter(
			$notices,
			static fn ( $callback ) => is_array( $callback ) && $callback[0] instanceof iworks_omnibus_wpml_multicurrency
		);
		$this->assertEmpty( $bound, 'the Pro flavor does not load the detector' );
	}

	#[RunInSeparateProcess]
	public function test_plugins_loaded_old_woocommerce_version_and_edd(): void {
		if ( ! defined( 'WC_PLUGIN_FILE' ) ) {
			define( 'WC_PLUGIN_FILE', '/tmp/woocommerce/woocommerce.php' );
		}
		if ( ! defined( 'WC_VERSION' ) ) {
			define( 'WC_VERSION', '5.0.0' );
		}
		$GLOBALS['debug_bar'] = (object) array();

		$ref    = new ReflectionClass( 'iworks_omnibus' );
		$plugin = $ref->newInstanceWithoutConstructor();
		$root   = $ref->getProperty( 'root' );
		$root->setValue( $plugin, dirname( __DIR__ ) );
		$plugin->action_plugins_loaded();

		$objects = $ref->getProperty( 'objects' )->getValue( $plugin );
		$this->assertArrayNotHasKey( 'woocommerce', $objects, 'an old WooCommerce only gets the version notice' );
		$notices = $GLOBALS['__test_added_actions']['admin_notices'] ?? array();
		$this->assertNotEmpty(
			array_filter(
				$notices,
				fn( $cb ) => is_array( $cb ) && 'action_admin_notices_show_woocommerce_version' === ( $cb[1] ?? '' )
			),
			'the version notice hook is registered'
		);
		$this->assertArrayHasKey( 'easydigitaldownloads', $objects, 'the Easy Digital Downloads integration loads' );
		$this->assertArrayHasKey( 'debug-bar', $objects, 'the Debug Bar integration loads' );
	}
}

if ( ! class_exists( 'Easy_Digital_Downloads' ) ) {
	/**
	 * Test stub for the Easy Digital Downloads detection in
	 * action_plugins_loaded().
	 *
	 * @since 4.0.0
	 */
	class Easy_Digital_Downloads {
	}
}
