<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the iWorks Rate dashboard notification module.
 *
 * The class is a singleton with a private constructor, so every test
 * runs in a separate process and fetches the instance; the persistent
 * state is reset through reflection.
 *
 * @since 4.0.0
 */
class RateTest extends TestCase {

	private $rate;

	protected function setUp(): void {
		$GLOBALS['wpdb']           = new FakeWpdb();
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_caps']    = array();
		$GLOBALS['__test_nonces']  = array();
		$GLOBALS['__test_templates'] = array();
		$GLOBALS['__test_styles_enqueued'] = array();
		$GLOBALS['__test_scripts_enqueued'] = array();
		$GLOBALS['__test_updated_site_options'] = array();
		$GLOBALS['__test_is_mobile'] = false;
		$_POST = array();
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/rate/rate.php';
		$this->rate = iworks_rate::instance();
		$this->reset_state();
	}

	/**
	 * The singleton keeps its state across tests in the same process,
	 * so the registered plugins and the stored data are reset through
	 * reflection.
	 *
	 * @since 4.0.0
	 */
	private function reset_state(): void {
		foreach ( array( 'plugins' => array(), 'stored' => array(), 'plugin_id' => null ) as $property => $value ) {
			$ref = new ReflectionProperty( iworks_rate::class, $property );
			$ref->setValue( $this->rate, $value );
		}
	}

	private function invoke( string $method, ...$args ) {
		$m = new ReflectionMethod( $this->rate, $method );
		return $m->invoke( $this->rate, ...$args );
	}

	private function stored(): array {
		$ref = new ReflectionProperty( iworks_rate::class, 'stored' );
		return $ref->getValue( $this->rate );
	}

	private function set_stored( array $stored ): void {
		$ref = new ReflectionProperty( iworks_rate::class, 'stored' );
		$ref->setValue( $this->rate, $stored );
	}

	/**
	 * A registered plugin: 'a/a.php' with sane stored data.
	 *
	 * @since 4.0.0
	 */
	private function register_plugin( string $plugin_id = 'a/a.php', string $slug = 'a' ): void {
		$this->rate->register( $plugin_id, 'Plugin A', $slug );
	}

	/**
	 * instance() returns the same singleton object.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_singleton(): void {
		$this->assertSame( $this->rate, iworks_rate::instance(), 'the singleton instance' );
	}

	/**
	 * The constructor registers the dashboard, registration, AJAX and
	 * widget hooks.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_constructor_hooks(): void {
		$this->assertArrayHasKey( 'load-index.php', $GLOBALS['__test_added_actions'] ?? array(), 'the dashboard load action' );
		$this->assertArrayHasKey( 'iworks-register-plugin', $GLOBALS['__test_added_actions'] ?? array(), 'the registration action' );
		$this->assertArrayHasKey( 'wp_ajax_iworks_rate_button', $GLOBALS['__test_added_actions'] ?? array(), 'the AJAX action' );
		$this->assertArrayHasKey( 'admin_init', $GLOBALS['__test_added_actions'] ?? array(), 'the admin init action' );
		$this->assertArrayHasKey( 'iworks_rate_assistance', $GLOBALS['__test_filters'] ?? array(), 'the assistance widget filter' );
		$this->assertArrayHasKey( 'iworks_rate_love', $GLOBALS['__test_filters'] ?? array(), 'the love widget filter' );
		$this->assertArrayHasKey( 'iworks_rate_advertising_og', $GLOBALS['__test_filters'] ?? array(), 'the advertising filter' );
	}

	/**
	 * register(): a new plugin gets the stored defaults; re-registering
	 * with the same slug updates nothing, a new slug updates.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_register(): void {
		$this->register_plugin();
		$stored = $this->stored()['a/a.php'];
		$this->assertSame( 'Plugin A', $stored['title'], 'the title' );
		$this->assertSame( 'a', $stored['slug'], 'the slug' );
		$this->assertSame( 0, $stored['rated'], 'the rated counter' );
		$this->assertSame( 0, $stored['hide'], 'the hide timestamp' );
		$this->assertSame( 0, $stored['last_anniversary'], 'the anniversary counter' );
		$this->assertGreaterThan( time() + 6 * DAY_IN_SECONDS, $stored['show_at'], 'the first prompt is 7-14 days out' );
		$this->assertLessThan( time() + 15 * DAY_IN_SECONDS, $stored['show_at'], 'the first prompt is 7-14 days out' );
		$this->assertArrayHasKey( 'iworks_rates', $GLOBALS['__test_updated_site_options'], 'the data is stored' );

		// Re-registering with the same slug: no new store.
		$GLOBALS['__test_updated_site_options'] = array();
		$this->register_plugin();
		$this->assertCount( 0, $GLOBALS['__test_updated_site_options'], 'no update for the same slug' );

		// A new slug is picked up.
		$this->rate->register( 'a/a.php', 'Plugin A', 'a2' );
		$this->assertSame( 'a2', $this->stored()['a/a.php']['slug'], 'the slug change is stored' );
		$this->assertCount( 1, $GLOBALS['__test_updated_site_options'], 'the slug change is stored' );

		// A title change (language switch) updates the title without a
		// store (title-only changes are not marked for update).
		$this->rate->register( 'a/a.php', 'Plugin A (de)', 'a2' );
		$this->assertSame( 'Plugin A (de)', $this->stored()['a/a.php']['title'], 'the title follows the registration' );
	}

	/**
	 * register(): empty arguments are ignored.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_register_ignores_invalid_arguments(): void {
		$this->rate->register( '', 'Title', 'slug' );
		$this->rate->register( 'a/a.php', '', 'slug' );
		$this->rate->register( 'a/a.php', 'Title', '' );
		$this->assertSame( array(), $this->stored(), 'nothing is stored' );
	}

	/**
	 * admin_init() and add_donate_link(): the settings link comes from
	 * the per-slug filter, the donate link carries the utm source.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_admin_init_and_donate_link(): void {
		$this->register_plugin();
		$this->rate->admin_init();
		$this->assertArrayHasKey( 'plugin_action_links_a/a.php', $GLOBALS['__test_filters'], 'the action links filter is registered' );

		$GLOBALS['__test_filters']['plugin_action_links_a/a.php'] = array();
		$actions = $this->rate->add_donate_link( array(), 'a/a.php', array(), 'all' );
		$this->assertArrayNotHasKey( 'settings', $actions, 'no settings link without the filter' );
		$this->assertStringContainsString( 'utm_source=a', $actions['donate'], 'the donate link utm source' );

		add_filter( 'iworks_rate_settings_page_url_a', fn () => 'https://example.org/settings' );
		$actions = $this->rate->add_donate_link( array(), 'a/a.php', array(), 'all' );
		$this->assertStringContainsString( 'https://example.org/settings', $actions['settings'], 'the settings link from the filter' );
	}

	/**
	 * choose_plugin(): the mobile gate and the eligibility gates.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_choose_plugin(): void {
		$this->assertFalse( $this->invoke( 'choose_plugin' ), 'nothing stored: no plugin' );

		$this->register_plugin();
		$this->assertFalse( $this->invoke( 'choose_plugin' ), 'show_at in the future: skipped' );

		$stored                       = $this->stored();
		$stored['a/a.php']['show_at'] = time() - DAY_IN_SECONDS;
		$stored['a/a.php']['hide']    = time() - 10 * DAY_IN_SECONDS;
		$this->set_stored( $stored );
		$this->assertFalse( $this->invoke( 'choose_plugin' ), 'hidden less than a year ago: skipped' );

		$stored['a/a.php']['hide'] = time() - 2 * YEAR_IN_SECONDS;
		$this->set_stored( $stored );
		$this->assertSame( 'a/a.php', $this->invoke( 'choose_plugin' ), 'eligible: chosen' );

		$GLOBALS['__test_is_mobile'] = true;
		$this->assertFalse( $this->invoke( 'choose_plugin' ), 'mobile: never chosen' );
	}

	/**
	 * choose_plugin(): stored entries without a registered plugin are
	 * cleaned up.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_choose_plugin_cleans_up_orphans(): void {
		$stored = array(
			'orphan/orphan.php' => array( 'show_at' => 1, 'hide' => 0 ),
		);
		$this->set_stored( $stored );
		$this->assertFalse( $this->invoke( 'choose_plugin' ), 'an orphan entry is not chosen' );
		$this->assertArrayNotHasKey( 'orphan/orphan.php', $this->stored(), 'the orphan entry is removed' );
		$this->assertArrayHasKey( 'iworks_rates', $GLOBALS['__test_updated_site_options'], 'the cleanup is stored' );
	}

	/**
	 * choose_anniversary_plugin(): only a crossed year boundary that
	 * was not shown yet qualifies.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_choose_anniversary_plugin(): void {
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'nothing stored: no plugin' );

		$this->register_plugin();

		$stored = $this->stored();
		$stored['a/a.php']['last_anniversary_days'] = 400;
		$stored['a/a.php']['last_anniversary']      = 0;
		$this->set_stored( $stored );
		$this->assertSame( 'a/a.php', $this->invoke( 'choose_anniversary_plugin' ), 'a crossed boundary qualifies' );

		$stored['a/a.php']['last_anniversary'] = 1;
		$this->set_stored( $stored );
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'already shown: skipped' );

		$stored['a/a.php']['last_anniversary']      = 0;
		$stored['a/a.php']['last_anniversary_days'] = 100;
		$this->set_stored( $stored );
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'before the first year: skipped' );

		$stored['a/a.php']['last_anniversary_days'] = 800;
		$this->set_stored( $stored );
		$this->assertSame( 'a/a.php', $this->invoke( 'choose_anniversary_plugin' ), 'the second year qualifies again' );

		unset( $stored['a/a.php']['last_anniversary'] );
		$this->set_stored( $stored );
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'missing counters: skipped' );

		$GLOBALS['__test_is_mobile'] = true;
		$stored['a/a.php']['last_anniversary'] = 0;
		$this->set_stored( $stored );
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'mobile: never chosen' );

		// Stored entries without a registered plugin are cleaned up.
		$GLOBALS['__test_is_mobile'] = false;
		$stored                      = array(
			'orphan/orphan.php' => array( 'last_anniversary_days' => 400, 'last_anniversary' => 0 ),
		);
		$this->set_stored( $stored );
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'an orphan entry is not chosen' );
		$this->assertArrayNotHasKey( 'orphan/orphan.php', $this->stored(), 'the orphan entry is removed' );

		// A registered plugin without the anniversary counters is skipped.
		$stored = array(
			'a/a.php' => array( 'show_at' => 1 ),
			'a2/a2.php' => array( 'last_anniversary_days' => 400 ),
		);
		$this->set_stored( $stored );
		$ref = new ReflectionProperty( iworks_rate::class, 'plugins' );
		$ref->setValue( $this->rate, array(
			'a/a.php'   => array( 'title' => 'Plugin A', 'slug' => 'a' ),
			'a2/a2.php' => array( 'title' => 'Plugin A2', 'slug' => 'a2' ),
		) );
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'missing counters: skipped' );
	}

	/**
	 * The anniversary day counter grows with the age of the
	 * installation: it is recomputed from the registered timestamp on
	 * every registration. Before the fix it was written once at first
	 * registration (0 days) and frozen there, which made the first
	 * anniversary notice unreachable.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_last_anniversary_days_is_recomputed_on_registration(): void {
		$this->register_plugin();
		$stored = $this->stored();
		$this->assertSame( 0.0, $stored['a/a.php']['last_anniversary_days'], 'a fresh install counts 0 days' );

		// One year of usage later, the same registration recomputes.
		$stored['a/a.php']['registered'] = time() - 400 * DAY_IN_SECONDS;
		$this->set_stored( $stored );
		$this->register_plugin();
		$stored = $this->stored();
		$this->assertSame( 400.0, $stored['a/a.php']['last_anniversary_days'], 'the counter grows with the install age' );
		$this->assertSame( 'a/a.php', $this->invoke( 'choose_anniversary_plugin' ), 'the first anniversary is eligible after a year' );
	}

	/**
	 * The first anniversary can never be shown before one year of
	 * usage: a fresh registration keeps the day counter at 0 and the
	 * eligibility check skips it.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_first_anniversary_never_before_one_year(): void {
		$this->register_plugin();
		$stored = $this->stored();
		$this->assertSame( 0.0, $stored['a/a.php']['last_anniversary_days'], 'the counter starts at 0 days' );
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'a fresh install is never chosen' );
	}

	/**
	 * The full anniversary timeline: the first-year notice appears
	 * after one year of usage, dismissing it marks the boundary, and
	 * the next notice (the anniversary variant) appears after the
	 * following year boundary.
	 *
	 * Quirk (documented, not fixed): hide_anniversary() sets the
	 * counter to floor( days / 365 ) + 1, so dismissing at day 400
	 * marks the second boundary (day 730) as shown as well; the
	 * anniversary notice is next eligible at day 1095, not 730.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_anniversary_timeline(): void {
		$this->register_plugin();
		$ref = new ReflectionProperty( iworks_rate::class, 'plugin_id' );
		$ref->setValue( $this->rate, 'a/a.php' );

		// Day 0: a fresh install is never chosen.
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'day 0: not eligible' );

		// Day 400: the first year is complete, the first-year notice shows.
		$stored = $this->stored();
		$stored['a/a.php']['registered'] = time() - 400 * DAY_IN_SECONDS;
		$this->set_stored( $stored );
		$this->register_plugin();
		$this->assertSame( 'a/a.php', $this->invoke( 'choose_anniversary_plugin' ), 'day 400: eligible' );
		$GLOBALS['__test_templates'] = array();
		ob_start();
		$this->rate->show_anniversary();
		ob_get_clean();
		$this->assertSame( 'first-year', basename( $GLOBALS['__test_templates'][0][0], '.php' ), 'day 400: the first-year template' );

		// Dismissing marks the current boundary.
		$this->rate->hide_anniversary( 'a/a.php' );
		$this->assertSame( 2.0, $this->stored()['a/a.php']['last_anniversary'], 'day 400: the counter jumps to the second boundary' );

		// Day 800: the second boundary is already marked, so no notice.
		$stored = $this->stored();
		$stored['a/a.php']['registered'] = time() - 800 * DAY_IN_SECONDS;
		$this->set_stored( $stored );
		$this->register_plugin();
		$this->assertFalse( $this->invoke( 'choose_anniversary_plugin' ), 'day 800: the second boundary was marked by the dismissal' );

		// Day 1200: the third boundary is crossed, the anniversary notice shows.
		$stored = $this->stored();
		$stored['a/a.php']['registered'] = time() - 1200 * DAY_IN_SECONDS;
		$this->set_stored( $stored );
		$this->register_plugin();
		$this->assertSame( 'a/a.php', $this->invoke( 'choose_anniversary_plugin' ), 'day 1200: eligible again' );
		$GLOBALS['__test_templates'] = array();
		ob_start();
		$this->rate->show_anniversary();
		ob_get_clean();
		$this->assertSame( 'anniversary', basename( $GLOBALS['__test_templates'][0][0], '.php' ), 'day 1200: the anniversary template' );
	}

	/**
	 * load(): with a rate candidate the notice hooks are registered;
	 * with only an anniversary candidate the anniversary hooks are.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_load(): void {
		$this->rate->load();
		$this->assertArrayNotHasKey( 'admin_notices', $GLOBALS['__test_added_actions'] ?? array(), 'no candidates: no notice hooks' );

		$this->register_plugin();
		$stored                       = $this->stored();
		$stored['a/a.php']['show_at'] = time() - DAY_IN_SECONDS;
		$stored['a/a.php']['hide']    = time() - 2 * YEAR_IN_SECONDS;
		$this->set_stored( $stored );
		$this->rate->load();
		$notices = $GLOBALS['__test_added_actions']['admin_notices'];
		$this->assertSame( 'show', end( $notices )[1], 'the regular notice is bound' );

		// Only the anniversary qualifies.
		$stored['a/a.php']['show_at']              = time() + DAY_IN_SECONDS;
		$stored['a/a.php']['last_anniversary_days'] = 400;
		$stored['a/a.php']['last_anniversary']      = 0;
		$GLOBALS['__test_added_actions']            = array();
		$this->set_stored( $stored );
		$this->rate->load();
		$notices = $GLOBALS['__test_added_actions']['admin_notices'];
		$this->assertSame( 'show_anniversary', end( $notices )[1], 'the anniversary notice is bound' );
	}

	/**
	 * An anonymous subclass with the POST reader override. The parent
	 * constructor is private, so the instance is created without
	 * running it; the hooks are not needed for the AJAX branches.
	 *
	 * @since 4.0.0
	 */
	private function make_rate_with_post( array $posts ): iworks_rate {
		$anon = new class() extends iworks_rate {
			public array $test_posts = array();
			public function __construct() {}
			protected function get_post_var( $name ) {
				return $this->test_posts[ $name ] ?? null;
			}
		};
		$ref  = new ReflectionClass( $anon );
		$rate = $ref->newInstanceWithoutConstructor();
		$ref->getProperty( 'test_posts' )->setValue( $rate, $posts );
		return $rate;
	}

	/**
	 * ajax_button(): the capability and nonce gates.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_ajax_button_gates(): void {
		// No capability: 403.
		try {
			$this->rate->ajax_button();
			$this->fail( 'no capability: rejected' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success, 'no capability: error' );
			$this->assertSame( 403, $e->status_code, 'the 403 status' );
		}

		$GLOBALS['__test_caps']['manage_options'] = true;

		// Bad nonce.
		try {
			$this->rate->ajax_button();
			$this->fail( 'bad nonce: rejected' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success, 'bad nonce: error' );
		}
		$GLOBALS['__test_nonces']['iworks-rate'] = 'nonce-ok';
		$_REQUEST['_wpnonce']                    = 'nonce-ok';

		// No plugin id in the request.
		try {
			$this->rate->ajax_button();
			$this->fail( 'no plugin id: rejected' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success, 'no plugin id: error' );
		}

		// Unknown plugin id.
		$rate = $this->make_rate_with_post( array( 'plugin_id' => 'nope/nope.php' ) );
		try {
			$rate->ajax_button();
			$this->fail( 'unknown plugin: rejected' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success, 'unknown plugin: error' );
		}
	}

	/**
	 * ajax_button(): every button branch on an instance with a POST
	 * reader.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_ajax_button_branches(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['iworks-rate']  = 'nonce-ok';
		$_REQUEST['_wpnonce']                     = 'nonce-ok';

		$rate = $this->make_rate_with_post( array( 'plugin_id' => 'a/a.php' ) );
		$rate->register( 'a/a.php', 'Plugin A', 'a' );

		// No button value: the prompt is postponed by weeks.
		$before = $this->stored_of( $rate )['a/a.php']['show_at'];
		try {
			$rate->ajax_button();
			$this->fail( 'success is signalled by exception' );
		} catch ( SendJsonException $e ) {
			$this->assertTrue( $e->success, 'the success response' );
		}
		$after = $this->stored_of( $rate )['a/a.php']['show_at'];
		$this->assertGreaterThan( $before, $after, 'the show_at is postponed' );
		$this->assertGreaterThan( time() + 3 * WEEK_IN_SECONDS, $after, 'the weeks delay (4-6 weeks)' );

		// donate: postponed by months.
		$_POST['button'] = 'donate';
		try {
			$rate->ajax_button();
			$this->fail( 'success is signalled by exception' );
		} catch ( SendJsonException $e ) {
			$this->assertTrue( $e->success, 'the success response' );
		}
		$this->assertGreaterThan( time() + 14 * WEEK_IN_SECONDS, $this->stored_of( $rate )['a/a.php']['show_at'], 'the months delay' );

		// hide: postponed and hidden.
		$_POST['button'] = 'hide';
		try {
			$rate->ajax_button();
			$this->fail( 'success is signalled by exception' );
		} catch ( SendJsonException $e ) {
			$this->assertTrue( $e->success, 'the success response' );
		}
		$this->assertGreaterThan( time() - HOUR_IN_SECONDS, $this->stored_of( $rate )['a/a.php']['hide'], 'the hide timestamp is set' );

		// hide-anniversary: the anniversary counter is bumped.
		$stored = $this->stored_of( $rate );
		$stored['a/a.php']['last_anniversary_days'] = 400;
		$stored['a/a.php']['last_anniversary']      = 0;
		$ref = new ReflectionProperty( iworks_rate::class, 'stored' );
		$ref->setValue( $rate, $stored );
		$_POST['button'] = 'hide-anniversary';
		try {
			$rate->ajax_button();
			$this->fail( 'success is signalled by exception' );
		} catch ( SendJsonException $e ) {
			$this->assertTrue( $e->success, 'the success response' );
		}
		$this->assertSame( 2, (int) $this->stored_of( $rate )['a/a.php']['last_anniversary'], 'the anniversary counter is bumped' );
	}

	private function stored_of( iworks_rate $rate ): array {
		$ref = new ReflectionProperty( iworks_rate::class, 'stored' );
		return $ref->getValue( $rate );
	}

	/**
	 * hide() and hide_anniversary(): unknown plugins are ignored; the
	 * anniversary counter never goes backwards.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_hide_branches(): void {
		$this->rate->hide( 'unknown/unknown.php' );
		$this->rate->hide_anniversary( 'unknown/unknown.php' );
		$this->assertSame( array(), $this->stored(), 'unknown plugins are ignored' );

		$this->register_plugin();
		$stored = $this->stored();
		$stored['a/a.php']['last_anniversary_days'] = 800;
		$stored['a/a.php']['last_anniversary']      = 0;
		$this->set_stored( $stored );
		$this->rate->hide_anniversary( 'a/a.php' );
		$this->assertSame( 3, (int) $this->stored()['a/a.php']['last_anniversary'], 'the counter jumps to the missed anniversary' );

		$stored['a/a.php']['last_anniversary'] = 3;
		$this->set_stored( $stored );
		$this->rate->hide_anniversary( 'a/a.php' );
		$this->assertSame( 4, (int) $this->stored()['a/a.php']['last_anniversary'], 'the counter advances one at a time, never skipping back' );
	}

	/**
	 * add_weeks() and add_months() postpone the prompt inside their
	 * windows.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_postpone_windows(): void {
		$this->register_plugin();
		$this->invoke( 'add_weeks', 'a/a.php' );
		$show_at = $this->stored()['a/a.php']['show_at'];
		$this->assertGreaterThan( time() + 4 * WEEK_IN_SECONDS - HOUR_IN_SECONDS, $show_at, 'at least 4 weeks' );
		$this->assertLessThan( time() + ( 6 * WEEK_IN_SECONDS + 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS ), $show_at, 'at most 6 weeks + 7 days' );

		$this->invoke( 'add_months', 'a/a.php' );
		$show_at = $this->stored()['a/a.php']['show_at'];
		$this->assertGreaterThan( time() + 15 * WEEK_IN_SECONDS - HOUR_IN_SECONDS, $show_at, 'at least 15 weeks' );
		$this->assertLessThan( time() + ( 30 * WEEK_IN_SECONDS + 14 * DAY_IN_SECONDS + HOUR_IN_SECONDS ), $show_at, 'at most 30 weeks + 14 days' );

		$this->invoke( 'add_weeks', 'unknown/unknown.php' );
		$this->invoke( 'add_months', 'unknown/unknown.php' );
		$this->assertSame( $show_at, $this->stored()['a/a.php']['show_at'], 'unknown plugins are ignored' );
	}

	/**
	 * enqueue() registers the admin assets under the class handle.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_enqueue(): void {
		$this->rate->enqueue();
		$this->assertContains( 'iworks_rate', $GLOBALS['__test_styles_enqueued'], 'the stylesheet' );
		$this->assertContains( 'iworks_rate', $GLOBALS['__test_scripts_enqueued'], 'the script' );
	}

	/**
	 * show() and show_anniversary(): the templates are loaded with the
	 * plugin data.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_show_renders_templates(): void {
		$this->register_plugin();
		$ref = new ReflectionProperty( iworks_rate::class, 'plugin_id' );
		$ref->setValue( $this->rate, 'a/a.php' );

		ob_start();
		$this->rate->show();
		ob_get_clean();
		$this->assertSame( 'thanks', basename( $GLOBALS['__test_templates'][0][0], '.php' ), 'the thanks template' );
		$args = $GLOBALS['__test_templates'][0][1];
		$this->assertSame( 'a/a.php', $args['plugin_id'], 'the plugin id in the args' );
		$this->assertSame( 'a', $args['slug'], 'the slug in the args' );
		$this->assertStringContainsString( 'iworks-rate-notice', implode( ' ', $args['classes'] ), 'the notice classes' );

		$GLOBALS['__test_templates'] = array();
		$stored = $this->stored();
		$stored['a/a.php']['last_anniversary'] = 0;
		$this->set_stored( $stored );
		ob_start();
		$this->rate->show_anniversary();
		ob_get_clean();
		$this->assertSame( 'first-year', basename( $GLOBALS['__test_templates'][0][0], '.php' ), 'the first-year template' );
		$this->assertStringContainsString( 'happy-anniversary', $GLOBALS['__test_templates'][0][0], 'the anniversary group' );

		$GLOBALS['__test_templates'] = array();
		$stored['a/a.php']['last_anniversary'] = 2;
		$this->set_stored( $stored );
		ob_start();
		$this->rate->show_anniversary();
		ob_get_clean();
		$this->assertSame( 'anniversary', basename( $GLOBALS['__test_templates'][0][0], '.php' ), 'the anniversary template' );
	}

	/**
	 * get_file(): the template path with and without a group.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_file(): void {
		$this->assertStringEndsWith( '/templates/thanks.php', $this->invoke( 'get_file', 'thanks' ), 'the plain template path' );
		$this->assertStringEndsWith( '/templates/happy-anniversary/first-year.php', $this->invoke( 'get_file', 'first-year', 'happy-anniversary' ), 'the grouped template path' );
	}

	/**
	 * get_plugin_data_by_plugin_id(): the error case and the full data
	 * set, including the has-logo class.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_plugin_data_by_plugin_id(): void {
		$plugin = $this->invoke( 'get_plugin_data_by_plugin_id', 'nope/nope.php' );
		$this->assertTrue( is_wp_error( $plugin ), 'an unknown plugin is an error' );
		$this->assertSame( 'no-plugin', $plugin->get_error_code(), 'the error code' );

		$this->register_plugin();
		$plugin = $this->invoke( 'get_plugin_data_by_plugin_id', 'a/a.php' );
		$this->assertSame( 'a/a.php', $plugin['plugin_id'], 'the plugin id' );
		$this->assertSame( 'a', $plugin['slug'], 'the slug' );
		$this->assertContains( 'iworks-rate', $plugin['classes'], 'the base class' );
		$this->assertNotContains( 'has-logo', $plugin['classes'], 'no logo: no class' );
		$this->assertStringContainsString( 'wordpress.org/plugins/a', $plugin['url'], 'the plugin url' );
		$this->assertStringContainsString( 'utm_medium=WP-Dashboard', $plugin['donate_url'], 'the donate url utm' );

		add_filter( 'iworks_rate_notice_logo_style', fn () => 'background-image:url(x.png)' );
		$plugin = $this->invoke( 'get_plugin_data_by_plugin_id', 'a/a.php' );
		$this->assertContains( 'has-logo', $plugin['classes'], 'the has-logo class with a logo' );
	}

	/**
	 * get_plugin_id_by_slug(): the found id and the error fallback.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_plugin_id_by_slug(): void {
		$this->register_plugin();
		$this->assertSame( 'a/a.php', $this->invoke( 'get_plugin_id_by_slug', 'a' ), 'the found plugin id' );
		$this->assertTrue( is_wp_error( $this->invoke( 'get_plugin_id_by_slug', 'nope' ) ), 'an unknown slug is an error' );
	}

	/**
	 * get_random_future_timestamp(): the days and weeks ranges stack.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_get_random_future_timestamp(): void {
		$time = $this->invoke( 'get_random_future_timestamp', 0, 0, 0, 0 );
		$this->assertEqualsWithDelta( time(), $time, 2, 'no ranges: now' );
		$time = $this->invoke( 'get_random_future_timestamp', 1, 2, 0, 0 );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS - 2, $time, 'the days range' );
		$this->assertLessThan( time() + 2 * DAY_IN_SECONDS + 2, $time, 'the days range' );
	}

	/**
	 * The OG advertising metabox data and content.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_advertising_og(): void {
		$data = $this->rate->filter_get_advertising_og( array() );
		$this->assertArrayHasKey( 'iworks-adverting-og', $data, 'the og metabox' );
		$this->assertSame( 'side', $data['iworks-adverting-og']['context'], 'the context' );

		$GLOBALS['__test_templates'] = array();
		ob_start();
		$this->rate->get_advertising_og_content();
		ob_get_clean();
		$this->assertSame( 'og', basename( $GLOBALS['__test_templates'][0][0], '.php' ), 'the og template' );
		$this->assertStringContainsString( 'plugins/og.php', $GLOBALS['__test_templates'][0][0], 'the og group path' );
		$args = $GLOBALS['__test_templates'][0][1];
		$this->assertStringContainsString( 'plugin=og', $args['install_plugin_url'], 'the install url targets the og plugin' );
		$this->assertStringContainsString( '_wpnonce=', $args['install_plugin_url'], 'the install url carries a nonce' );
	}

	/**
	 * The assistance and love widgets: unknown slugs keep the content,
	 * known slugs render the widget templates.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_widgets(): void {
		$this->assertSame( 'keep', $this->rate->filter_get_assistance_widget( 'keep', 'nope' ), 'an unknown slug: content unchanged' );
		$this->assertSame( 'keep', $this->rate->filter_get_love_widget( 'keep', 'nope' ), 'an unknown slug: content unchanged' );

		$this->register_plugin();
		$GLOBALS['__test_templates'] = array();
		$this->assertStringContainsString( 'iworks-rate-button', $this->rate->filter_get_assistance_widget( 'keep', 'a' ), 'the assistance widget renders' );
		$this->assertSame( 'support', basename( $GLOBALS['__test_templates'][0][0], '.php' ), 'the support template' );
		$this->assertContains( 'iworks_rate', $GLOBALS['__test_styles_enqueued'], 'the assets are enqueued' );

		$GLOBALS['__test_templates'] = array();
		$this->assertStringContainsString( 'ko-fi.com', $this->rate->filter_get_love_widget( 'keep', 'a' ), 'the love widget renders' );
		$this->assertSame( 'donate', basename( $GLOBALS['__test_templates'][0][0], '.php' ), 'the donate template' );
	}

	/**
	 * The widget error branches: a slug known only to the stored data
	 * (the site option) but not registered in the current request
	 * leaves the widget plugins map empty, so the is_wp_error() guard
	 * keeps the original content.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_widgets_keep_content_when_plugin_data_is_missing(): void {
		$this->set_stored(
			array(
				'x/x.php' => array(
					'slug' => 'x',
					'title' => 'Plugin X',
				),
			)
		);
		$this->assertSame( 'keep', $this->rate->filter_get_assistance_widget( 'keep', 'x' ), 'the assistance widget keeps the content' );
		$this->assertSame( 'keep', $this->rate->filter_get_love_widget( 'keep', 'x' ), 'the love widget keeps the content' );
		$this->assertCount( 0, $GLOBALS['__test_templates'], 'no template is rendered' );
	}

	/**
	 * The thanks template really executes and renders the notice
	 * markup from the plugin data args.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_thanks_template_renders(): void {
		$this->register_plugin();
		$ref = new ReflectionProperty( iworks_rate::class, 'plugin_id' );
		$ref->setValue( $this->rate, 'a/a.php' );
		add_filter( 'iworks_rate_notice_logo_style', static fn () => 'https://example.org/logo.png' );
		ob_start();
		$this->rate->show();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'notice-iworks-rate', $html, 'the notice wrapper' );
		$this->assertStringContainsString( 'iworks-rate-a', $html, 'the slug class' );
		$this->assertStringContainsString( 'Plugin A', $html, 'the plugin title' );
		$this->assertStringContainsString( 'admin-ajax.php', $html, 'the AJAX url' );
		$this->assertStringContainsString( 'iworks-rate-logo', $html, 'the logo span with the filtered logo' );
		$this->assertStringContainsString( 'has-logo', $html, 'the has-logo class' );
	}

	/**
	 * The anniversary templates really execute: the first-year variant
	 * without an anniversary timestamp and the anniversary variant
	 * with one.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_anniversary_templates_render(): void {
		$this->register_plugin();
		$ref = new ReflectionProperty( iworks_rate::class, 'plugin_id' );
		$ref->setValue( $this->rate, 'a/a.php' );

		$stored = $this->stored();
		$stored['a/a.php']['last_anniversary'] = 0;
		$this->set_stored( $stored );
		ob_start();
		$this->rate->show_anniversary();
		$first_year = ob_get_clean();
		$this->assertStringContainsString( 'Happy Anniversary', $first_year, 'the anniversary headline' );
		$this->assertStringContainsString( 'ko-fi.com', $first_year, 'the donate link' );

		$stored['a/a.php']['last_anniversary'] = 2;
		$this->set_stored( $stored );
		ob_start();
		$this->rate->show_anniversary();
		$anniversary = ob_get_clean();
		$this->assertStringContainsString( 'Happy Anniversary', $anniversary, 'the anniversary headline' );
		$this->assertStringContainsString( 'utm_campaign=happy-anniversary', $anniversary, 'the campaign parameter' );
	}

	/**
	 * The logo branch of the anniversary templates: a filtered logo
	 * renders the logo span and the has-logo class in both variants.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_anniversary_templates_render_logo(): void {
		$this->register_plugin();
		$ref = new ReflectionProperty( iworks_rate::class, 'plugin_id' );
		$ref->setValue( $this->rate, 'a/a.php' );
		add_filter( 'iworks_rate_notice_logo_style', static fn () => 'https://example.org/logo.png' );

		$stored = $this->stored();
		$stored['a/a.php']['last_anniversary'] = 0;
		$this->set_stored( $stored );
		ob_start();
		$this->rate->show_anniversary();
		$this->assertStringContainsString( 'iworks-rate-logo', ob_get_clean(), 'the first-year logo span' );

		$stored['a/a.php']['last_anniversary'] = 2;
		$this->set_stored( $stored );
		ob_start();
		$this->rate->show_anniversary();
		$this->assertStringContainsString( 'iworks-rate-logo', ob_get_clean(), 'the anniversary logo span' );
	}

	/**
	 * The OG advertising template really executes.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_og_template_renders(): void {
		ob_start();
		$this->invoke( 'get_advertising_og_content' );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'OG', $html, 'the plugin name' );
		$this->assertStringContainsString( 'wordpress.org/plugins/og/', $html, 'the plugin home link' );
	}
}
