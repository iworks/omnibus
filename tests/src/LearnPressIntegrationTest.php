<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the v4 LearnPress integration: hook wiring, option-name
 * prefixes, the price-log write path driven by the _edit_lock meta
 * update, the should_it_show_up() decision matrix, the admin metabox
 * fields, the plugin action link, the delete-job configuration and
 * the settings-page class.
 *
 * v4 classes share names with the v3 tree, so the tests run in
 * separate processes with OMNIBUS_TEST_VARIANT=v4.
 *
 * @since 4.0.0
 */
final class LearnPressIntegrationTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	private $original_wpdb = null;

	protected function setUp(): void {
		$this->original_wpdb         = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']             = new SpyWpdb();
		$GLOBALS['__test_filters']   = array();
		$GLOBALS['__test_options']   = array();
		$GLOBALS['__test_meta_map']  = array();
		$GLOBALS['__test_meta']      = array();
		$GLOBALS['__test_lp_course'] = array();
		$GLOBALS['__test_lp_currency'] = 'PLN';
		$GLOBALS['__test_added_actions'] = array();
		$GLOBALS['__test_post_types'] = array();
		$GLOBALS['__test_post_status'] = 'publish';
		$GLOBALS['__test_post_id']   = 5;
		$GLOBALS['__test_is_admin']  = false;
		$GLOBALS['__test_screen']    = null;
		$GLOBALS['__test_cond']      = array();
		$GLOBALS['__test_show_filter'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	private function integration(): object {
		return new class() extends iworks_omnibus_integration_learnpress {
			public function should_it_show_up_public( $post_id ) {
				return $this->should_it_show_up( $post_id );
			}
			public function get_settings_public() {
				$m = new ReflectionMethod( $this, 'get_settings' );
				return $m->invoke( $this );
			}
			public function maybe_add_price_log_public( $id ) {
				return $this->maybe_add_price_log( $id );
			}
		};
	}

	/**
	 * The constructor wires the price-HTML filter, the admin init,
	 * the delete-job configuration and the LearnPress settings tab.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_constructor_wires_hooks(): void {
		$integration = $this->integration();
		$this->assertArrayHasKey( 'learn_press_course_price_html', $GLOBALS['__test_filters'], 'the price HTML filter is registered' );
		$this->assertArrayHasKey( 'iworks/omnibus/action/delete_older_records/configuration', $GLOBALS['__test_filters'], 'the delete-job filter is registered' );
		$this->assertArrayHasKey( 'learn-press/admin/settings-tabs-array', $GLOBALS['__test_filters'], 'the settings tab filter is registered' );
	}

	/**
	 * action_admin_init() registers the meta-update listener, the
	 * settings fields filter, the admin metabox filter and the plugin
	 * action link.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_init_wires_hooks(): void {
		$GLOBALS['__test_added_actions'] = array();
		$integration = $this->integration();
		$integration->action_admin_init();
		$this->assertArrayHasKey( 'updated_postmeta', $GLOBALS['__test_added_actions'], 'the meta-update listener is registered' );
		$this->assertArrayHasKey( 'iworks/omnibus/learn-press/settings', $GLOBALS['__test_filters'], 'the settings fields filter is registered' );
		$this->assertArrayHasKey( 'lp/course/meta-box/fields/price', $GLOBALS['__test_filters'], 'the metabox fields filter is registered' );
		$this->assertArrayHasKey( 'plugin_action_links', $GLOBALS['__test_filters'], 'the action-link filter is registered' );
	}

	/**
	 * get_name(): the option names carry the learn_press_ prefix and
	 * the lp_ prefix for the integration-scoped settings.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_name_prefixes(): void {
		$integration = $this->integration();
		$this->assertSame( 'learn_press__iwo_price_lowest_lp', $integration->get_name(), 'the empty name returns the prefixed integration base name' );
		$this->assertSame( '_iwo_price_lowest_lp', $integration->get_name( '', '' ), 'an empty prefix keeps only the integration base name' );
		$this->assertSame( '_iwo_price_lowest_lp_days', $integration->get_name( 'days', '' ), 'a named option gets the lp_ prefix' );
		$this->assertSame( 'learn_press__iwo_price_lowest_lp_days', $integration->get_name( 'days' ), 'the default prefix is learn_press_' );
	}

	/**
	 * get_settings(): the settings array contains the on-sale, show-on,
	 * admin-show checkboxes, the days block and the message fields.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_settings_fields(): void {
		$settings = $this->integration()->get_settings_public();
		$ids      = array_filter( array_column( $settings, 'id' ) );
		$this->assertContains( '_iwo_price_lowest_lp_on_sale', $ids, 'the on-sale checkbox is present' );
		$this->assertContains( '_iwo_price_lowest_lp_product', $ids, 'the single-course checkbox is present' );
		$this->assertContains( '_iwo_price_lowest_lp_admin_list', $ids, 'the admin-list checkbox is present' );
		$this->assertContains( '_iwo_price_lowest_lp_days', $ids, 'the days number field is present' );
		$this->assertContains( 'learn_press__iwo_price_lowest_lp_message', $ids, 'the message field keeps the learn_press_ prefix' );
		$this->assertSame( 'sectionend', $settings[ array_key_last( $settings ) ]['type'], 'the settings close with a sectionend' );
	}

	/**
	 * filter_learnpress_courses_settings_fields(): the configured
	 * fields are merged into the passed settings array.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_courses_settings_fields_merge(): void {
		$out = $this->integration()->filter_learnpress_courses_settings_fields( array( 'existing' => 'field' ) );
		$this->assertSame( 'field', $out['existing'], 'the original settings are kept' );
		$this->assertCount( 1 + count( $this->integration()->get_settings_public() ), $out, 'the omnibus fields are appended' );
	}

	/**
	 * add_omnibus_to_settings(): the settings page class is loaded and
	 * registered under the omnibus tab.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_add_omnibus_to_settings(): void {
		$out = $this->integration()->add_omnibus_to_settings( array() );
		$this->assertArrayHasKey( 'omnibus', $out, 'the omnibus tab is registered' );
		$this->assertTrue( class_exists( 'iworks_omnibus_integration_learnpress_settings' ), 'the settings page class is loaded' );
		if ( is_object( $out['omnibus'] ) ) {
			$this->assertInstanceOf( 'iworks_omnibus_integration_learnpress_settings', $out['omnibus'] );
		} else {
			$this->assertTrue( (bool) $out['omnibus'], 'an already-loaded settings file returns true' );
		}
	}

	/**
	 * The settings page: the tab id and label, and get_settings()
	 * applies the registered fields filter.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_settings_page(): void {
		$page = new iworks_omnibus_integration_learnpress_settings();
		$this->assertSame( 'omnibus', ( new ReflectionProperty( $page, 'id' ) )->getValue( $page ) );
		$this->assertSame( 'Omnibus', ( new ReflectionProperty( $page, 'text' ) )->getValue( $page ) );
		$GLOBALS['__test_filters']['iworks/omnibus/learn-press/settings'] = array(
			array( 'callback' => fn ( $settings ) => array( 'field' => 'value' ) ),
		);
		$this->assertSame( array( 'field' => 'value' ), $page->get_settings(), 'get_settings() applies the fields filter' );
		$this->assertSame( array( 'field' => 'value' ), $page->get_settings( 'section', 'tab' ), 'section and tab arguments are accepted' );
	}

	/**
	 * filter_add_link_omnibus_configuration(): a settings link is added
	 * for LearnPress itself, other plugins are left untouched.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_action_link(): void {
		$out = $this->integration()->filter_add_link_omnibus_configuration( array( 'edit' => 'x' ), 'learnpress/learnpress.php', array(), 'all' );
		$this->assertStringContainsString( 'page=learn-press-settings', $out['omnibus'], 'the link points at the LearnPress settings' );
		$this->assertStringContainsString( 'tab=omnibus', $out['omnibus'] );
		$this->assertStringContainsString( 'Omnibus', $out['omnibus'] );
		$this->assertSame( array( 'edit' => 'x' ), $this->integration()->filter_add_link_omnibus_configuration( array( 'edit' => 'x' ), 'other/other.php', array(), 'all' ), 'other plugins are untouched' );
	}

	/**
	 * action_updated_postmeta_maybe_add_price_log(): only the
	 * _edit_lock meta of a published course triggers the log write.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_updated_postmeta_guard(): void {
		$GLOBALS['__test_post_types'][5] = 'lp_course';
		// wrong meta key
		$GLOBALS['wpdb']->next_row = array( 'price_regular' => '100', 'price_sale' => '80' );
		$this->integration()->action_updated_postmeta_maybe_add_price_log( 1, 5, '_thumbnail_id', '7' );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts, 'a non-_edit_lock meta update logs nothing' );
		// wrong post type
		$GLOBALS['__test_post_types'][5] = 'post';
		$this->integration()->action_updated_postmeta_maybe_add_price_log( 1, 5, '_edit_lock', 'now' );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts, 'a non-course post logs nothing' );
		// a published course with a price change is logged
		$GLOBALS['__test_post_types'][5] = 'lp_course';
		$GLOBALS['__test_meta_map'][5]   = array( '_lp_price' => array( '100.00' ) );
		$this->integration()->action_updated_postmeta_maybe_add_price_log( 1, 5, '_edit_lock', 'now' );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'the _edit_lock save logs the price' );
	}

	/**
	 * maybe_add_price_log(): the row carries the LearnPress meta
	 * prices, the _lp_regular_price override, the sale start formatted
	 * for MySQL and the currency.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_maybe_add_price_log_row_shape(): void {
		$GLOBALS['__test_post_types'][5] = 'lp_course';
		$GLOBALS['__test_meta_map'][5]   = array(
			'_lp_regular_price' => array( '120.00' ),
			'_lp_sale_price'    => array( '99.00' ),
			'_lp_sale_start'    => array( '2026-01-15 10:00:00' ),
		);
		$GLOBALS['wpdb']->next_row = array( 'price_regular' => '99', 'price_sale' => '50' );
		$this->integration()->maybe_add_price_log_public( 5 );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'a changed price is logged' );
		$row = $GLOBALS['wpdb']->inserts[0]['data'];
		$this->assertSame( 5, $row['post_id'] );
		$this->assertSame( 'learnpress', $row['product_origin'] );
		$this->assertSame( 'lp_course', $row['product_type'] );
		$this->assertSame( '120.00', $row['price_regular'], 'the _lp_regular_price meta wins over the legacy _lp_price' );
		$this->assertSame( '99.00', $row['price_sale'] );
		$this->assertSame( '2026-01-15 10:00:00', $row['price_sale_from'], 'the sale start is kept as MySQL date' );
		$this->assertSame( 'PLN', $row['currency'] );
		$this->assertSame( 1, $row['user_id'] );
	}

	/**
	 * maybe_add_price_log(): an unpublished course logs nothing and a
	 * missing sale start becomes "now" (the current timestamp).
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_maybe_add_price_log_unpublished_and_now(): void {
		$GLOBALS['__test_post_types'][5] = 'lp_course';
		$GLOBALS['__test_meta_map'][5]   = array( '_lp_price' => array( '100.00' ) );
		// unpublished
		$GLOBALS['__test_post_status'] = 'draft';
		$this->integration()->maybe_add_price_log_public( 5 );
		$this->assertCount( 0, $GLOBALS['wpdb']->inserts, 'an unpublished course logs nothing' );
		// published, no sale start: "now" resolves at insert time
		$GLOBALS['__test_post_status'] = 'publish';
		$GLOBALS['wpdb']->next_row    = array( 'price_regular' => '1', 'price_sale' => null );
		$this->integration()->maybe_add_price_log_public( 5 );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts, 'a published course with a new price is logged' );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $GLOBALS['wpdb']->inserts[0]['data']['price_sale_from'], 'a missing sale start resolves to the current time' );
	}

	/**
	 * filter_learnpress_admin_show_omnibus(): a valid course gains the
	 * readonly Omnibus price and date fields fed by the lookup.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_metabox_fields(): void {
		$GLOBALS['wpdb']->next_row = array( 'price_sale' => '79.00', 'price_sale_from' => '2026-01-01 00:00:00' );
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '99.00', '120.00' );
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'lp_course' );
		global $post_id;
		$post_id = 5;
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
		$out = $this->integration()->filter_learnpress_admin_show_omnibus( array( 'existing' => 'value' ) );		$this->assertArrayHasKey( '_iwo_price_lowestprice', $out, 'the price field is added' );
		$this->assertArrayHasKey( '_iwo_price_lowestdate', $out, 'the date field is added' );
		// The lookup returns the effective price under 'price_sale'
		// (a no-promo row reports its regular price there); an error
		// object (no history) falls back to the placeholder.
		$this->assertSame( '79.00', $out['_iwo_price_lowestprice']->args[2], 'the lowest price from the lookup is shown' );
		$this->assertSame( '2026-01-01', $out['_iwo_price_lowestdate']->args[2], 'the lowest-price date is formatted from the timestamp' );
		$this->assertStringContainsString( 'readonly', $out['_iwo_price_lowestprice']->args[3]['custom_attributes']['readonly'] ?? '', 'the fields are readonly' );
	}

	/**
	 * filter_learnpress_admin_show_omnibus(): the metabox fields are
	 * skipped when the admin-edit option is off.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_metabox_fields_disabled_by_option(): void {
		update_option( 'learn_press__iwo_price_lowest_lp_admin_edit', 'no' );
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '99.00', '120.00' );
		$GLOBALS['__test_is_admin']     = true;
		$GLOBALS['__test_screen']       = (object) array( 'id' => 'lp_course' );
		$configuration                  = array( 'existing' => 'value' );
		$this->assertSame( $configuration, $this->integration()->filter_learnpress_admin_show_omnibus( $configuration ), 'the admin-edit option hides the fields' );
	}

	/**
	 * filter_learn_press_course_price_html(): a valid course gets the
	 * Omnibus message appended to the price HTML.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_price_html_message(): void {
		$GLOBALS['wpdb']->next_row = array( 'price_sale' => '79.00', 'price_sale_from' => '2026-01-01 00:00:00' );
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '99.00', '120.00' );
		$GLOBALS['__test_cond'] = array(
			'is_single'             => true,
			'is_main_query'         => true,
			'learn_press_is_course' => true,
		);
		$out = $this->integration()->filter_learn_press_course_price_html( '<span>99.00</span>', true, 5 );
		$this->assertStringStartsWith( '<span>99.00</span>', $out, 'the price HTML is kept' );
		$this->assertStringContainsString( 'iworks-omnibus', $out, 'the message wrapper is appended' );
		$this->assertStringContainsString( '79', $out, 'the lowest price is shown' );
	}

	/**
	 * should_it_show_up(): the decision matrix over the on-sale
	 * requirement, the admin screens and the front-end conditions.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_should_it_show_up_matrix(): void {
		$integration = $this->integration();
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '', '120.00' );
		// on-sale required, course not on sale
		$this->assertFalse( $integration->should_it_show_up_public( 5 ), 'a course without a sale price is hidden' );
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '99.00', '120.00' );
		// on-sale required, course on sale, but not on the course page
		$this->assertFalse( $integration->should_it_show_up_public( 5 ), 'outside the course page the default (no) applies' );
		// front-end course page
		$GLOBALS['__test_cond'] = array(
			'is_single'             => true,
			'is_main_query'         => true,
			'learn_press_is_course' => true,
		);
		$this->assertTrue( $integration->should_it_show_up_public( 5 ), 'a course on sale on its page is shown' );
		// the "single" option can hide it
		update_option( 'learn_press__iwo_price_lowest_lp_single', 'no' );
		$this->assertFalse( $integration->should_it_show_up_public( 5 ), 'the single option can hide the message' );
		// the iworks_omnibus_show filter wins
		add_filter( 'iworks_omnibus_show', fn () => true );
		$this->assertTrue( $integration->should_it_show_up_public( 5 ), 'the show filter overrides the option' );
	}

	/**
	 * should_it_show_up(): the admin screens honor the admin-edit and
	 * admin-list options.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_should_it_show_up_admin_screens(): void {
		$integration = $this->integration();
		$GLOBALS['__test_is_admin']     = true;
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '99.00', '120.00' );
		// course edit screen
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'lp_course' );
		$this->assertTrue( $integration->should_it_show_up_public( 5 ), 'the course edit screen shows the message' );
		update_option( 'learn_press__iwo_price_lowest_lp_admin_edit', 'no' );
		$this->assertFalse( $integration->should_it_show_up_public( 5 ), 'the admin-edit option hides it on the edit screen' );
		// courses list screen
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'edit-lp_course' );
		$this->assertTrue( $integration->should_it_show_up_public( 5 ), 'the courses list shows the message' );
		update_option( 'learn_press__iwo_price_lowest_lp_admin_list', 'no' );
		$this->assertFalse( $integration->should_it_show_up_public( 5 ), 'the admin-list option hides it on the list' );
	}

	/**
	 * add_configuration_to_delete_older_records(): the delete job is
	 * configured only when the allow-to-delete option is on.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_delete_configuration(): void {
		$integration = $this->integration();
		$this->assertSame( array(), $integration->add_configuration_to_delete_older_records( array() ), 'no configuration without the option' );
		update_option( 'learn_press__iwo_price_lowest_lp_allow_to_delete', 'yes' );
		update_option( 'learn_press__iwo_price_lowest_lp_delete_years', '3' );
		$out = $integration->add_configuration_to_delete_older_records( array() );
		$this->assertSame( array( 'product_origin' => 'learnpress', 'delete_years' => '3' ), $out['learnpress'], 'the delete job uses the LearnPress origin and years' );
	}

	/**
	 * filter_learnpress_admin_show_omnibus(): the metabox fields are
	 * skipped when the admin-edit option is off, even when
	 * should_it_show_up() approves the course list screen (its own
	 * admin gate only watches the editor screen).
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_metabox_fields_disabled_on_list_screen(): void {
		update_option( 'learn_press__iwo_price_lowest_lp_admin_edit', 'no' );
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '99.00', '120.00' );
		$GLOBALS['__test_is_admin']     = true;
		$GLOBALS['__test_screen']       = (object) array( 'id' => 'edit-lp_course' );
		global $post_id;
		$post_id        = 5;
		$configuration  = array( 'existing' => 'value' );
		$this->assertSame( $configuration, $this->integration()->filter_learnpress_admin_show_omnibus( $configuration ), 'the admin-edit option hides the fields' );
	}

	/**
	 * filter_learnpress_admin_show_omnibus(): the fields are skipped
	 * when the course cannot be resolved.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_metabox_fields_without_course(): void {
		update_option( 'learn_press__iwo_price_lowest_lp_on_sale', 'no' );
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'edit-lp_course' );
		global $post_id;
		$post_id       = 5;
		$configuration = array( 'existing' => 'value' );
		$this->assertSame( $configuration, $this->integration()->filter_learnpress_admin_show_omnibus( $configuration ), 'no course, no fields' );
	}

	/**
	 * filter_learn_press_course_price_html(): a course that cannot be
	 * resolved leaves the price HTML untouched.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_price_html_without_course(): void {
		update_option( 'learn_press__iwo_price_lowest_lp_on_sale', 'no' );
		$GLOBALS['__test_cond'] = array(
			'is_single'             => true,
			'is_main_query'         => true,
			'learn_press_is_course' => true,
		);
		$this->assertSame(
			'<span>99.00</span>',
			$this->integration()->filter_learn_press_course_price_html( '<span>99.00</span>', true, 5 ),
			'no course, unchanged HTML'
		);
	}
}
