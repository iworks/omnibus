<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the v3 LearnPress integration.
 *
 * The class name is shared with the v4 tree (covered by
 * LearnPressIntegrationTest), so every test runs in a separate
 * process and requires the v3 file explicitly; the bootstrap loads
 * the v3 integration base in the default variant.
 *
 * filter_iworks_omnibus_show() references an undefined $post_id and
 * would fatal when the on-sale gate is reached, so it is a latent bug
 * and is not invoked here.
 *
 * @since 4.0.0
 */
class LearnPressIntegrationV3Test extends TestCase {

	private $integration;

	protected function setUp(): void {
		$GLOBALS['wpdb']                 = new FakeWpdb();
		$GLOBALS['__test_options']       = array();
		$GLOBALS['__test_filters']       = array();
		$GLOBALS['__test_meta_map']      = array();
		$GLOBALS['__test_meta']          = array();
		$GLOBALS['__test_lp_course']     = array();
		$GLOBALS['__test_added_actions'] = array();
		$GLOBALS['__test_post_status']   = 'publish';
		$GLOBALS['__test_post_id']       = 5;
		$GLOBALS['__test_is_admin']      = false;
		$GLOBALS['__test_screen']        = null;
		$GLOBALS['__test_cond']          = array();
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/integration/class-iworks-omnibus-integration-learnpress.php';
		$this->integration = new iworks_omnibus_integration_learnpress();
	}

	private function invoke( string $method, ...$args ) {
		$m = new ReflectionMethod( $this->integration, $method );
		return $m->invoke( $this->integration, ...$args );
	}

	private function set_meta( int $post_id, array $entries ): void {
		$GLOBALS['__test_meta_map'][ $post_id ]['_iwo_price_lowest'] = $entries;
	}

	/** Log entries recorded by add_post_meta(). */
	private function logs( int $post_id ): array {
		$out = array();
		foreach ( $GLOBALS['__test_meta'] as $entry ) {
			if ( $post_id === $entry[0] && '_iwo_price_lowest' === $entry[1] ) {
				$out[] = $entry[2];
			}
		}
		return $out;
	}

	/**
	 * The constructor registers the price, pre-option, admin and
	 * shutdown hooks.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_constructor_hooks(): void {
		$this->assertArrayHasKey( 'learn_press_course_price_html', $GLOBALS['__test_filters'], 'the price filter' );
		$this->assertArrayHasKey( 'pre_option', $GLOBALS['__test_filters'], 'the pre-option filter' );
		$this->assertArrayHasKey( 'admin_init', $GLOBALS['__test_added_actions'], 'the admin init action' );
		$this->assertArrayHasKey( 'shutdown', $GLOBALS['__test_added_actions'], 'the shutdown action' );
	}

	/**
	 * get_name(): the lp prefix and the compound option names.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_name(): void {
		$this->assertSame( '_iwo_price_lowest_lp', $this->integration->get_name(), 'the bare name' );
		$this->assertSame( '_iwo_price_lowest_lp_on_sale', $this->integration->get_name( 'on_sale' ), 'the compound name' );
	}

	/**
	 * action_admin_init() registers the save, settings and admin
	 * filters.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_init(): void {
		$this->integration->action_admin_init();
		$this->assertArrayHasKey( 'save_post_lp_course', $GLOBALS['__test_added_actions'], 'the save action' );
		$this->assertArrayHasKey( 'learn-press/courses-settings-fields', $GLOBALS['__test_filters'], 'the settings filter' );
		$this->assertArrayHasKey( 'lp/course/meta-box/fields/price', $GLOBALS['__test_filters'], 'the admin metabox filter' );
		$this->assertArrayHasKey( 'plugin_action_links', $GLOBALS['__test_filters'], 'the plugin action links filter' );
		$this->assertArrayHasKey( 'iworks_omnibus_show', $GLOBALS['__test_filters'], 'the show filter' );
	}

	/**
	 * filter_pre_option(): only lp-prefixed options are translated;
	 * missing options collapse to 'no', booleans to 'yes'/'no'.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_pre_option(): void {
		$this->assertSame( 'keep', $this->integration->filter_pre_option( 'keep', 'other_option', false ), 'unrelated options pass through' );

		// Missing option: 'no'.
		$this->assertSame( 'no', $this->integration->filter_pre_option( false, '_iwo_price_lowest_lp_on_sale', false ), 'missing option: no' );

		// Boolean true: 'yes'.
		$GLOBALS['__test_options']['learn_press__iwo_price_lowest_lp_on_sale'] = true;
		$this->assertSame( 'yes', $this->integration->filter_pre_option( false, '_iwo_price_lowest_lp_on_sale', false ), 'true: yes' );

		// Boolean false: 'no'.
		$GLOBALS['__test_options']['learn_press__iwo_price_lowest_lp_on_sale'] = false;
		$this->assertSame( 'no', $this->integration->filter_pre_option( false, '_iwo_price_lowest_lp_on_sale', false ), 'false: no' );

		// Plain value: unchanged.
		$GLOBALS['__test_options']['learn_press__iwo_price_lowest_lp_on_sale'] = 'yes';
		$this->assertSame( 'yes', $this->integration->filter_pre_option( false, '_iwo_price_lowest_lp_on_sale', false ), 'plain value: unchanged' );
	}

	/**
	 * filter_add_link_omnibus_configuration(): only the LearnPress
	 * plugin row gets the link, pointing at the courses tab and the
	 * on-sale anchor.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_add_link_omnibus_configuration(): void {
		$actions = $this->integration->filter_add_link_omnibus_configuration( array(), 'other/other.php', array(), 'all' );
		$this->assertArrayNotHasKey( 'omnibus', $actions, 'other plugins: no link' );

		$actions = $this->integration->filter_add_link_omnibus_configuration( array(), 'learnpress/learnpress.php', array(), 'all' );
		$this->assertArrayHasKey( 'omnibus', $actions, 'the LearnPress link' );
		$this->assertStringContainsString( 'page=learn-press-settings', $actions['omnibus'], 'the settings page' );
		$this->assertStringContainsString( 'tab=courses', $actions['omnibus'], 'the courses tab' );
		$this->assertStringContainsString( '#learn_press__iwo_price_lowest_lp_on_sale', $actions['omnibus'], 'the on-sale anchor' );
	}

	/**
	 * filter_learnpress_courses_settings_fields(): the omnibus fields
	 * are appended to the course settings, keeping the group markers.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_learnpress_courses_settings_fields(): void {
		$fields = $this->integration->filter_learnpress_courses_settings_fields( array() );
		$by_id  = array();
		foreach ( $fields as $field ) {
			if ( isset( $field['id'] ) ) {
				$by_id[ $field['id'] ] = $field;
			}
		}
		$this->assertArrayHasKey( '_iwo_price_lowest', $by_id, 'the section title' );
		$this->assertSame( 'checkbox', $by_id['_iwo_price_lowest_lp_on_sale']['type'], 'the on-sale checkbox' );
		$this->assertSame( 'yes', $by_id['_iwo_price_lowest_lp_on_sale']['default'], 'the on-sale default' );

		$this->assertSame( 'start', $by_id['_iwo_price_lowest_lp_product']['checkboxgroup'], 'the show-on group start' );
		$this->assertSame( 'end', $by_id['_iwo_price_lowest_lp_default']['checkboxgroup'], 'the show-on group end' );

		$this->assertSame( 'start', $by_id['_iwo_price_lowest_lp_admin_list']['checkboxgroup'], 'the admin group start' );
		$this->assertSame( 'end', $by_id['_iwo_price_lowest_lp_admin_edit']['checkboxgroup'], 'the admin group end' );

		$this->assertSame( 'number', $by_id['_iwo_price_lowest_lp_days']['type'], 'the days field' );

		$types = array();
		foreach ( $fields as $field ) {
			$types[] = $field['type'];
		}
		$this->assertContains( 'sectionend', $types, 'the section end' );
	}

	/**
	 * action_learnpress_save_post_lp_course(): only published courses
	 * with an LP_Course object log the price.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_action_learnpress_save_post(): void {
		// Not published: skipped.
		$GLOBALS['__test_post_status'] = 'draft';
		$this->integration->action_learnpress_save_post_lp_course( 5, null );
		$this->assertSame( array(), $this->logs( 5 ), 'a draft course is skipped' );

		// Published but not an LP_Course: skipped.
		$GLOBALS['__test_post_status'] = 'publish';
		$GLOBALS['__test_lp_course'][5] = false;
		$this->integration->action_learnpress_save_post_lp_course( 5, null );
		$this->assertSame( array(), $this->logs( 5 ), 'a non-course post is skipped' );

		// A real course: the price is logged.
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '', '199' );
		$this->integration->action_learnpress_save_post_lp_course( 5, null );
		$logs = $this->logs( 5 );
		$this->assertCount( 1, $logs, 'one log entry' );
		$this->assertSame( '199', $logs[0]['price'], 'the logged price' );
		$this->assertArrayHasKey( 'timestamp', $logs[0], 'the timestamp' );
	}

	/**
	 * filter_learnpress_admin_show_omnibus(): the readonly price and
	 * date fields appear on the course edit screen, with the no-data
	 * fallbacks.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_learnpress_admin_show_omnibus(): void {
		// The on-sale gate is skipped: the admin filter reads an
		// undefined $post_id before globaling it, so with the gate
		// active (the default) it would fatal on a non-course.
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_on_sale'] = 'no';
		$GLOBALS['post_id']         = 5;
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'lp_course' );
		$GLOBALS['__test_options']['date_format'] = 'Y-m-d';
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '', '199' );

		// The filter reads an undefined $post_id before globaling it
		// (a production bug); swallow exactly that warning.
		set_error_handler(
			function ( $errno, $errstr ) {
				return str_contains( $errstr, 'Undefined variable $post_id' );
			}
		);
		$configuration = $this->integration->filter_learnpress_admin_show_omnibus( array() );
		// No history: the no-data placeholders.
		$this->assertArrayHasKey( '_iwo_price_lowestprice', $configuration, 'the price field' );
		$this->assertStringContainsString( 'no data available', $configuration['_iwo_price_lowestprice']->args[2], 'the no-data price' );
		$this->assertStringContainsString( 'no data available', $configuration['_iwo_price_lowestdate']->args[2], 'the no-data date' );
		$this->assertSame( 'readonly', $configuration['_iwo_price_lowestprice']->args[3]['custom_attributes']['readonly'], 'the readonly attribute' );

		// With history: the lowest price and its date.
		$this->set_meta( 5, array( array( 'price' => '99', 'timestamp' => time() - DAY_IN_SECONDS ) ) );
		$configuration = $this->integration->filter_learnpress_admin_show_omnibus( array() );
		$this->assertSame( '99', $configuration['_iwo_price_lowestprice']->args[2], 'the lowest price' );
		$this->assertNotEmpty( $configuration['_iwo_price_lowestdate']->args[2], 'the formatted date' );

		// The on-sale gate cannot be exercised: it evaluates an
		// undefined $post_id and would fatal on a non-course (see the
		// class docblock).

		// The edit-screen switch off: nothing is added (the list
		// screen still passes the gate).
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_on_sale'] = 'no';
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_admin_edit'] = 'no';
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'edit-lp_course' );
		$this->assertSame(
			array(),
			$this->integration->filter_learnpress_admin_show_omnibus( array() ),
			'the edit switch hides the fields'
		);
		restore_error_handler();
	}

	/**
	 * filter_learn_press_course_price_html(): the message is appended
	 * with the formatted lowest price; nothing shows without history
	 * or outside the allowed contexts.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_filter_learn_press_course_price_html(): void {
		$GLOBALS['__test_is_admin'] = false;

		// On-sale only (the default) without a sale price: hidden, the
		// price passes through unchanged.
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '', '199' );
		$this->assertSame(
			'<span>199</span>',
			$this->integration->filter_learn_press_course_price_html( '<span>199</span>', false, 5 ),
			'no sale price: unchanged'
		);

		// With the gate off and history present: the message with the
		// formatted lowest price.
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_on_sale'] = 'no';
		$GLOBALS['__test_cond'] = array(
			'is_single'           => true,
			'is_main_query'       => true,
			'learn_press_is_course' => true,
		);
		$this->set_meta( 5, array( array( 'price' => '99', 'timestamp' => time() - DAY_IN_SECONDS ) ) );
		$html = $this->integration->filter_learn_press_course_price_html( '<span>199</span>', false, 5 );
		$this->assertStringContainsString( '<span>199</span>', $html, 'the original price' );
		$this->assertStringContainsString( 'LP 99', $html, 'the formatted lowest price' );
	}

	/**
	 * learnpress_get_lowest_price_in_history(): the guards return
	 * nothing for a missing function-less environment and a non-course
	 * object.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_learnpress_get_lowest_price_in_history_guards(): void {
		// Not an LP_Course: an empty array.
		$GLOBALS['__test_lp_course'][5] = false;
		$this->assertSame( array(), $this->invoke( 'learnpress_get_lowest_price_in_history', 5 ), 'a non-course: empty' );
	}

	/**
	 * should_it_show_up(): the admin screens honour the list and edit
	 * switches; the single course page and the default switch drive
	 * the front end.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_should_it_show_up(): void {
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '', '199' );
		// The on-sale gate is off so the matrix below is what decides.
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_on_sale'] = 'no';

		// Admin, course edit screen.
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_screen']   = (object) array( 'id' => 'lp_course' );
		$this->assertTrue( $this->invoke( 'should_it_show_up', 5 ), 'the edit screen shows by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_admin_edit'] = 'no';
		$this->assertFalse( $this->invoke( 'should_it_show_up', 5 ), 'the edit switch can turn it off' );

		// Admin, course list screen.
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'edit-lp_course' );
		$this->assertTrue( $this->invoke( 'should_it_show_up', 5 ), 'the list screen shows by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_admin_list'] = 'no';
		$this->assertFalse( $this->invoke( 'should_it_show_up', 5 ), 'the list switch can turn it off' );

		// Admin, other screen: shown.
		$GLOBALS['__test_screen'] = (object) array( 'id' => 'dashboard' );
		$this->assertTrue( $this->invoke( 'should_it_show_up', 5 ), 'other admin screens show' );

		// Front end, single course.
		$GLOBALS['__test_is_admin']              = false;
		$GLOBALS['__test_cond']['is_single']     = true;
		$GLOBALS['__test_cond']['is_main_query'] = true;
		$GLOBALS['__test_cond']['learn_press_is_course'] = true;
		$this->assertTrue( $this->invoke( 'should_it_show_up', 5 ), 'the single course page shows by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_single'] = 'no';
		$this->assertFalse( $this->invoke( 'should_it_show_up', 5 ), 'the single switch can turn it off' );

		// Front end, elsewhere: the default switch.
		$GLOBALS['__test_cond'] = array();
		$this->assertFalse( $this->invoke( 'should_it_show_up', 5 ), 'elsewhere: off by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_default'] = 'yes';
		$this->assertTrue( $this->invoke( 'should_it_show_up', 5 ), 'elsewhere: the default switch' );
	}

	/**
	 * should_it_show_up(): the on-sale gate. With the on-sale-only
	 * option (the default) a course without a sale price hides the
	 * message; with the gate off everything shows.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_should_it_show_up_on_sale_gate(): void {
		// Without a sale price.
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '', '199' );
		$GLOBALS['__test_is_admin']     = false;
		$GLOBALS['__test_cond']         = array();
		$this->assertFalse( $this->invoke( 'should_it_show_up', 5 ), 'on-sale only: no sale price, hidden' );

		// With the gate off the default switch decides (off by default).
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_on_sale'] = 'no';
		$this->assertFalse( $this->invoke( 'should_it_show_up', 5 ), 'the gate off: the default switch (off) decides' );
		$GLOBALS['__test_options']['_iwo_price_lowest_lp_default'] = 'yes';
		$this->assertTrue( $this->invoke( 'should_it_show_up', 5 ), 'the gate off with the default switch on: shown' );
	}

	/**
	 * action_shutdown_maybe_save_price(): the initial price of a
	 * single course without history is autosaved.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_action_shutdown_maybe_save_price(): void {
		$GLOBALS['__test_cond'] = array( 'is_single' => true, 'is_singular_type' => 'lp_course' );
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '', '149' );
		$GLOBALS['__test_modified_date'] = time();

		$this->integration->action_shutdown_maybe_save_price();
		$logs = $this->logs( 5 );
		$this->assertCount( 1, $logs, 'one autosaved entry' );
		$this->assertSame( '149', $logs[0]['price'], 'the autosaved price' );
		$this->assertSame( 'autosaved', $logs[0]['type'], 'the entry type' );

		// With history under the checked key: nothing is added. Note
		// the guard checks get_name() ('_iwo_price_lowest_lp') while
		// the log is written to meta_name ('_iwo_price_lowest') — a
		// key mismatch in production.
		$GLOBALS['__test_meta_map'][5]['_iwo_price_lowest_lp'] = array( array( 'price' => '1', 'timestamp' => time() ) );
		$this->integration->action_shutdown_maybe_save_price();
		$this->assertCount( 1, $this->logs( 5 ), 'no duplicate entry' );

		// An empty price: nothing is saved.
		$GLOBALS['__test_meta']         = array();
		$GLOBALS['__test_meta_map']     = array();
		$GLOBALS['__test_lp_course'][5] = new FakeLPCourse( 5, '', '' );
		$this->integration->action_shutdown_maybe_save_price();
		$this->assertSame( array(), $this->logs( 5 ), 'an empty price is not saved' );
	}

	/**
	 * action_shutdown_maybe_save_price(): the guards for a non-single
	 * request and a non-course object.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_action_shutdown_maybe_save_price_guards(): void {
		// Not a single lp_course request.
		$GLOBALS['__test_cond'] = array();
		$this->integration->action_shutdown_maybe_save_price();
		$this->assertSame( array(), $this->logs( 5 ), 'not a single course: skipped' );

		// Single, but no course object.
		$GLOBALS['__test_cond']         = array( 'is_single' => true, 'is_singular_type' => 'lp_course' );
		$GLOBALS['__test_lp_course'][5] = false;
		$this->integration->action_shutdown_maybe_save_price();
		$this->assertSame( array(), $this->logs( 5 ), 'no course object: skipped' );
	}
}
