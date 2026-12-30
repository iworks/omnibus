<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the Easy Digital Downloads integration: hook wiring, the
 * option-name prefix, the days setting (minimum 30), the settings-tab
 * registration, the price-HTML message, the admin price field, the
 * price-log write on edd_price meta updates, and the full
 * should_it_show_up() decision matrix.
 *
 * @since 4.0.0
 */
class EasyDigitalDownloadsIntegrationTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb']             = new SpyWpdb();
		$GLOBALS['__test_filters']   = array();
		$GLOBALS['__test_options']   = array();
		$GLOBALS['__test_meta']      = array();
		$GLOBALS['__test_meta_map']  = array();
		$GLOBALS['__test_posts']     = array();
		$GLOBALS['__test_post_types'] = array();
		$GLOBALS['__test_post_status'] = 'publish';
		$GLOBALS['__test_post_id']   = 5;
		$GLOBALS['__test_is_admin']  = false;
		$GLOBALS['__test_screen']    = null;
		$GLOBALS['__test_cond']      = array();
		$GLOBALS['__test_edd_prices'] = array();
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
	}

	private function integration(): object {
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/integration/class-iworks-omnibus-integration-class-easydigitaldownloads.php';
		return new iworks_omnibus_integration_easydigitaldownloads();
	}

	private function invoke( $object, string $method, ...$args ) {
		$m = new ReflectionMethod( $object, $method );
		return $m->invoke( $object, ...$args );
	}

	/**
	 * The lowest-price history fixture: two recorded prices for post 5.
	 *
	 * @since 4.0.0
	 */
	private function seed_price_history(): void {
		$GLOBALS['__test_meta_map'][5]['_iwo_price_lowest'] = array(
			array( 'price' => '80.00', 'timestamp' => time() - 2 * DAY_IN_SECONDS ),
			array( 'price' => '100.00', 'timestamp' => time() - 3 * DAY_IN_SECONDS ),
		);
	}

	/**
	 * The constructor wires the EDD hooks: the admin price field, the
	 * purchase-link message, the meta-based price log, the price-HTML
	 * filter, the settings tab, the days option override and the
	 * edd_settings defaults.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_wires_hooks(): void {
		$this->integration();
		foreach ( array( 'edd_after_price_field', 'edd_purchase_link_end', 'updated_postmeta' ) as $hook ) {
			$this->assertArrayHasKey( $hook, $GLOBALS['__test_added_actions'], "$hook is registered" );
		}
		foreach ( array(
			'edd_download_price_after_html',
			'edd_settings_gateways',
			'edd_settings_sections_gateways',
			'option__iwo_price_lowest_edd_days',
			'pre_option__iwo_price_lowest_edd_days',
			'option_edd_settings',
		) as $hook ) {
			$this->assertArrayHasKey( $hook, $GLOBALS['__test_filters'], "$hook is registered" );
		}
	}

	/**
	 * The option-name prefix: every option and setting lives under the
	 * _iwo_price_lowest_edd_* namespace.
	 *
	 * @since 4.0.0
	 */
	public function test_get_name_prefixes_with_edd(): void {
		$integration = $this->integration();
		$this->assertSame( '_iwo_price_lowest_edd', $integration->get_name(), 'no argument: the base prefix' );
		$this->assertSame( '_iwo_price_lowest_edd_days', $integration->get_name( 'days' ) );
		$this->assertSame( '_iwo_price_lowest_edd_admin_edit', $integration->get_name( 'admin_edit' ) );
	}

	/**
	 * The days setting comes from the EDD settings, with a hard
	 * minimum of 30, and falls back to 30 when unset.
	 *
	 * @since 4.0.0
	 */
	public function test_get_edd_days_honors_the_minimum(): void {
		$integration = $this->integration();
		$this->assertSame( 30, $integration->get_edd_days( null, 'x' ), 'no settings: the 30-day default' );
		$GLOBALS['__test_options']['edd_settings'] = array(
			'_iwo_price_lowest_edd_days' => '10',
		);
		$this->assertSame( 30, $integration->get_edd_days( null, 'x' ), 'below the minimum: clamped to 30' );
		$GLOBALS['__test_options']['edd_settings'] = array(
			'_iwo_price_lowest_edd_days' => '45',
		);
		$this->assertSame( 45, $integration->get_edd_days( null, 'x' ), 'a configured value above the minimum wins' );
	}

	/**
	 * The on/off settings read as yes/no from the EDD settings.
	 *
	 * @since 4.0.0
	 */
	public function test_get_setting_yes_no(): void {
		$integration = $this->integration();
		$this->assertSame( 'no', $this->invoke( $integration, 'get_setting', 'download' ), 'unset: no' );
		$GLOBALS['__test_options']['edd_settings'] = array(
			'_iwo_price_lowest_edd_download' => '1',
		);
		$this->assertSame( 'yes', $this->invoke( $integration, 'get_setting', 'download' ), 'set: yes' );
	}

	/**
	 * set_defaults() keeps the stored settings untouched when the days
	 * key already exists.
	 *
	 * Note: the default-adding path has a latent bug - it writes the
	 * keys through $this->get_name['days'] (property syntax on a
	 * method), which stores them under an empty key. The early-return
	 * path is the only one exercised here.
	 *
	 * @since 4.0.0
	 */
	public function test_set_defaults_keeps_existing_settings(): void {
		$integration = $this->integration();
		$value       = array( '_iwo_price_lowest_edd_days' => 60 );
		$this->assertSame( $value, $integration->set_defaults( $value, 'edd_settings' ), 'existing days key: passthrough' );
	}

	/**
	 * The settings tab: an Omnibus section is added, and the gateway
	 * settings carry the four controls keyed by the prefixed names.
	 *
	 * @since 4.0.0
	 */
	public function test_settings_registration(): void {
		$integration = $this->integration();
		$sections    = $integration->filter_edd_settings_sections_gateways( array() );
		$this->assertSame( 'Omnibus', $sections['iworks-omnibus'], 'the Omnibus tab is added' );
		$settings = $integration->filter_edd_settings_gateways( array() );
		$this->assertCount( 4, $settings['iworks-omnibus'], 'download, admin_list, admin_edit and days' );
		$this->assertArrayHasKey( '_iwo_price_lowest_edd_days', $settings['iworks-omnibus'], 'the days control uses the prefixed name' );
		$this->assertSame( 30, $settings['iworks-omnibus']['_iwo_price_lowest_edd_days']['min'], 'the days control cannot go below 30' );
	}

	/**
	 * The price-HTML filter: without history the price passes through,
	 * with history the lowest-price message is appended.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_edd_download_price_after_html(): void {
		$integration = $this->integration();
		$this->assertSame(
			'<span>$90</span>',
			$integration->filter_edd_download_price_after_html( '<span>$90</span>', 5, 90.0, 0 ),
			'no history: the price is untouched'
		);
		$this->seed_price_history();
		$out = $integration->filter_edd_download_price_after_html( '<span>$90</span>', 5, 90.0, 0 );
		$this->assertStringContainsString( '<span>$90</span>', $out, 'the original price is kept' );
		$this->assertStringContainsString( 'Previous lowest price was', $out, 'the lowest-price message is appended' );
		$this->assertStringContainsString( '80.00', $out, 'the lowest recorded price is shown' );
		$this->assertStringContainsString( 'data-iwo-price="80.00"', $out, 'the price is exposed as an attribute' );
	}

	/**
	 * The admin price field shows the lowest recorded price and its
	 * date; the gate hides it on the list screen when admin_list is
	 * off.
	 *
	 * @since 4.0.0
	 */
	public function test_action_edd_after_price_field(): void {
		$integration = $this->integration();
		ob_start();
		$integration->action_edd_after_price_field( 5 );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'edd-form-group', $out, 'the price field group renders even without history' );
		$this->assertStringContainsString( 'value=""', $out, 'no history: the fields are empty' );
		$this->seed_price_history();
		ob_start();
		$integration->action_edd_after_price_field( 5 );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'edd-form-group', $out, 'the price field group renders' );
		$this->assertStringContainsString( 'value="80.00"', $out, 'the lowest price is prefilled' );
		$this->assertStringContainsString( 'lowest price in 30 days', $out, 'the help tip mentions the configured days' );
		// the list screen with the admin_list setting off
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'edit-download' );
		$GLOBALS['__test_options']['edd_settings'] = array( '_iwo_price_lowest_edd_admin_edit' => '1' );
		ob_start();
		$integration->action_edd_after_price_field( 5 );
		$this->assertSame( '', ob_get_clean(), 'the list-screen gate hides the field' );
	}

	/**
	 * The purchase-link message: nothing outside a single download,
	 * the message inside one.
	 *
	 * @since 4.0.0
	 */
	public function test_action_edd_purchase_link_end(): void {
		$integration = $this->integration();
		ob_start();
		$integration->action_edd_purchase_link_end( 5, array() );
		$this->assertSame( '', ob_get_clean(), 'not a singular download: nothing rendered' );
		$GLOBALS['__test_cond']['is_single']       = true;
		$GLOBALS['__test_cond']['is_singular_type'] = 'download';
		$GLOBALS['__test_options']['edd_settings'] = array( '_iwo_price_lowest_edd_download' => '1' );
		ob_start();
		$integration->action_edd_purchase_link_end( 5, array() );
		$this->assertSame( '', ob_get_clean(), 'no history: nothing rendered' );
		$this->seed_price_history();
		ob_start();
		$integration->action_edd_purchase_link_end( 5, array() );
		$this->assertStringContainsString( 'Previous lowest price was', ob_get_clean(), 'the message renders on the download page' );
	}

	/**
	 * The price log is written on edd_price meta updates of published
	 * downloads only: other meta keys, missing posts, other post
	 * types and drafts are skipped.
	 *
	 * @since 4.0.0
	 */
	public function test_action_updated_postmeta_gates_and_write(): void {
		$integration = $this->integration();
		$integration->action_updated_postmeta( 1, 7, 'edd_price', '90.00' );
		$this->assertSame( array(), $GLOBALS['__test_meta'], 'a missing post: nothing is logged' );
		$GLOBALS['__test_posts'][7]     = (object) array( 'ID' => 7 );
		$GLOBALS['__test_post_types'][7] = 'post';
		$integration->action_updated_postmeta( 1, 7, 'edd_price', '90.00' );
		$this->assertSame( array(), $GLOBALS['__test_meta'], 'a non-download post type: nothing is logged' );
		$GLOBALS['__test_post_types'][7] = 'download';
		$GLOBALS['__test_post_status']  = 'draft';
		$integration->action_updated_postmeta( 1, 7, 'edd_price', '90.00' );
		$this->assertSame( array(), $GLOBALS['__test_meta'], 'an unpublished download: nothing is logged' );
		$GLOBALS['__test_post_status'] = 'publish';
		$integration->action_updated_postmeta( 1, 7, 'edd_price', '90.00' );
		$this->assertCount( 2, $GLOBALS['__test_meta'], 'a published download: the price log and the last-drop timestamp are written' );
		$this->assertSame( array( 7, '_iwo_price_lowest' ), array_slice( $GLOBALS['__test_meta'][0], 0, 2 ), 'the log row targets the download meta' );
		$this->assertSame( '90.00', $GLOBALS['__test_meta'][0][2]['price'], 'the updated price is recorded' );
		$this->assertSame( array( 7, '_iwo_last_price_drop_timestamp', 'update_post_meta' ), array( $GLOBALS['__test_meta'][1][0], $GLOBALS['__test_meta'][1][1], $GLOBALS['__test_meta'][1][3] ), 'the first record updates the last-drop timestamp' );
		$integration->action_updated_postmeta( 1, 7, '_thumbnail_id', 9 );
		$this->assertCount( 2, $GLOBALS['__test_meta'], 'other meta keys: nothing new is logged' );
	}

	/**
	 * The should_it_show_up() matrix: admin list/edit screens honor
	 * their settings, the front-end single view honors the download
	 * setting, everything else shows.
	 *
	 * @since 4.0.0
	 */
	public function test_should_it_show_up_matrix(): void {
		$integration = $this->integration();
		$this->assertTrue( $this->invoke( $integration, 'should_it_show_up' ), 'front end, archive view: shows' );
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'download' );
		$GLOBALS['__test_options']['edd_settings'] = array( '_iwo_price_lowest_edd_admin_edit' => '1' );
		$this->assertTrue( $this->invoke( $integration, 'should_it_show_up' ), 'admin edit screen, admin_edit on: shows' );
		$GLOBALS['__test_options']['edd_settings'] = array();
		$this->assertFalse( $this->invoke( $integration, 'should_it_show_up' ), 'admin edit screen, admin_edit unset (defaults to no): hidden' );
		$GLOBALS['__test_options']['edd_settings'] = array( '_iwo_price_lowest_edd_admin_edit' => '1' );
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'edit-download' );
		$this->assertFalse( $this->invoke( $integration, 'should_it_show_up' ), 'admin list screen, admin_list unset: hidden even with admin_edit on' );
		$GLOBALS['__test_options']['edd_settings'] = array( '_iwo_price_lowest_edd_admin_list' => '1' );
		$this->assertTrue( $this->invoke( $integration, 'should_it_show_up' ), 'admin list screen, admin_list on: shows' );
		$GLOBALS['__test_options']['edd_settings'] = array();
		$this->assertFalse( $this->invoke( $integration, 'should_it_show_up' ), 'admin list screen, admin_list unset (defaults to no): hidden' );
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_cond']['is_single'] = true;
		$GLOBALS['__test_options']['edd_settings'] = array();
		$this->assertFalse( $this->invoke( $integration, 'should_it_show_up' ), 'single download, download setting unset (defaults to no): hidden' );
		$GLOBALS['__test_options']['edd_settings'] = array( '_iwo_price_lowest_edd_download' => '1' );
		$this->assertTrue( $this->invoke( $integration, 'should_it_show_up' ), 'single download, download setting on: shows' );
	}

	/**
	 * The gate works for the filters too: with the download setting
	 * off on a single view the price passes through untouched.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_edd_download_price_after_html_gate(): void {
		$integration = $this->integration();
		$this->seed_price_history();
		$GLOBALS['__test_cond']['is_single'] = true;
		$GLOBALS['__test_is_admin']          = false;
		$GLOBALS['__test_options']['edd_settings'] = array( '_iwo_price_lowest_edd_download' => '1' );
		$this->assertStringContainsString(
			'Previous lowest price was',
			$integration->filter_edd_download_price_after_html( '<span>$90</span>', 5, 90.0, 0 ),
			'the setting on: the message is appended'
		);
		$GLOBALS['__test_options']['edd_settings'] = array();
		$this->assertSame(
			'<span>$90</span>',
			$integration->filter_edd_download_price_after_html( '<span>$90</span>', 5, 90.0, 0 ),
			'the setting off: the price is untouched'
		);
	}

	/**
	 * run() in its return context hands the message back instead of
	 * echoing it.
	 *
	 * @since 4.0.0
	 */
	public function test_run_return_context(): void {
		$integration = $this->integration();
		$this->seed_price_history();
		$GLOBALS['__test_cond']['is_single']       = true;
		$GLOBALS['__test_cond']['is_singular_type'] = 'download';
		$GLOBALS['__test_options']['edd_settings'] = array( '_iwo_price_lowest_edd_download' => '1' );
		ob_start();
		$this->assertNull( $this->invoke( $integration, 'run', 'view' ), 'the view context echoes and returns nothing' );
		$this->assertStringContainsString( 'Previous lowest price was', ob_get_clean(), 'the view context prints the message' );
		$this->assertStringContainsString( 'Previous lowest price was', (string) $this->invoke( $integration, 'run', 'return' ), 'the return context hands the message back' );
	}

	/**
	 * The purchase-link gate: on a hidden admin screen the message is
	 * not even attempted.
	 *
	 * @since 4.0.0
	 */
	public function test_action_edd_purchase_link_end_gate(): void {
		$integration = $this->integration();
		$this->seed_price_history();
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'edit-download' );
		ob_start();
		$integration->action_edd_purchase_link_end( 5, array() );
		$this->assertSame( '', ob_get_clean(), 'a hidden screen: nothing rendered' );
	}

	/**
	 * The lowest-price lookup goes through the EDD download's price,
	 * and an empty history yields an empty result.
	 *
	 * @since 4.0.0
	 */
	public function test_get_lowest_price_uses_the_download_price(): void {
		$integration = $this->integration();
		$GLOBALS['__test_edd_prices'][5] = '70.00';
		$this->assertSame( array(), $this->invoke( $integration, 'get_lowest_price', 5 ), 'no history: empty' );
		$this->seed_price_history();
		$lowest = $this->invoke( $integration, 'get_lowest_price', 5 );
		$this->assertSame( '80.00', $lowest['price'], 'the lowest recorded price wins' );
	}
}

/**
 * Test stand-in for the EDD download model: only the price lookup the
 * integration needs.
 *
 * @since 4.0.0
 */
class EDD_Download {
	public $id;
	public function __construct( $id ) {
		$this->id = (int) $id;
	}
	public function get_price() {
		return $GLOBALS['__test_edd_prices'][ $this->id ] ?? 0;
	}
}
