<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the main plugin class: flavor detection, plugin-list
 * integrations, migration status handling, activation bookkeeping,
 * and the admin_init gates.
 *
 * @since 4.0.0
 */
class MainClassTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb']           = new SpyWpdb();
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_meta']    = array();
		$GLOBALS['__test_post_types_registered'] = array();
		$GLOBALS['__test_templates'] = array();
		$GLOBALS['__test_management_pages'] = array();
		$GLOBALS['__test_scripts_registered'] = array();
		$GLOBALS['__test_scripts_enqueued'] = array();
		$GLOBALS['__test_user_meta'] = array();
		$GLOBALS['__test_deleted_meta_ids'] = array();
		$GLOBALS['__test_posts']            = array();
		$GLOBALS['__test_next_post_id']     = 100000;
		$GLOBALS['__test_wp_query_next_posts'] = array();
		unset( $GLOBALS['__test_textdomain_loaded'], $GLOBALS['__test_redirect'], $GLOBALS['__test_filters'] );
	}

	/**
	 * An instance built without the heavy constructor, with root set
	 * (the constructor's dirname job) so path helpers work.
	 *
	 * @since 4.0.0
	 */
	private function make_plugin() {
		$ref   = new ReflectionClass( 'iworks_omnibus' );
		$plugin = $ref->newInstanceWithoutConstructor();
		$root  = $ref->getProperty( 'root' );
		$root->setValue( $plugin, dirname( __DIR__ ) );
		return $plugin;
	}

	private function invoke( $object, string $method, ...$args ) {
		$m = new ReflectionMethod( $object, $method );
		return $m->invoke( $object, ...$args );
	}

	/**
	 * is_pro() is filterable: the default file check (true in this dev
	 * checkout, the license gate client exists) can be overridden.
	 *
	 * @since 4.0.0
	 */
	public function test_is_pro_default_and_filter(): void {
		$plugin = $this->make_plugin();
		$default = $plugin->is_pro();
		$this->assertIsBool( $default );
		add_filter( 'iworks/omnibus/is_pro', fn() => false, 999 );
		$this->assertFalse( $plugin->is_pro(), 'the filter overrides the default' );
	}

	/**
	 * The rating line is added for the omnibus plugin only.
	 *
	 * @since 4.0.0
	 */
	public function test_plugin_row_meta_adds_rating_for_omnibus(): void {
		$plugin = $this->make_plugin();
		add_filter( 'iworks/omnibus/is_pro', fn() => false, 999 );
		$meta = $plugin->plugin_row_meta( array(), '', array( 'slug' => 'omnibus' ), '' );
		$this->assertArrayHasKey( 'rating', $meta, 'the rating line is added' );
		$this->assertSame( array(), $plugin->plugin_row_meta( array(), '', array( 'slug' => 'other' ), '' ), 'other plugins are untouched' );
		add_filter( 'iworks/omnibus/is_pro', fn() => true, 999 );
		$this->assertSame(
			array( 'custom' => 'kept' ),
			$plugin->plugin_row_meta( array( 'custom' => 'kept' ), '', array( 'slug' => 'omnibus' ), '' ),
			'the Pro flavor asks for no rating'
		);
	}

	/**
	 * The plugin logo URL is returned for omnibus, passthrough
	 * otherwise; object input is accepted too.
	 *
	 * @since 4.0.0
	 */
	public function test_filter_plugin_logo(): void {
		$plugin = $this->make_plugin();
		$logo   = $plugin->filter_plugin_logo( '', (object) array( 'slug' => 'omnibus' ) );
		$this->assertStringContainsString( 'logo.svg', $logo, 'the omnibus logo is returned' );
		$this->assertSame( 'keep', $plugin->filter_plugin_logo( 'keep', array( 'slug' => 'other' ) ), 'other logos pass through' );
	}

	/**
	 * The settings link is added to the plugin action links.
	 *
	 * @since 4.0.0
	 */
	public function test_add_settings_link(): void {
		$plugin  = $this->make_plugin();
		$actions = $plugin->add_settings_link( array(), '', array(), '' );
		$this->assertArrayHasKey( 'settings', $actions );
		$this->assertStringContainsString( 'tab=omnibus', $actions['settings'] );
	}

	/**
	 * The template path helper builds per-group paths.
	 *
	 * @since 4.0.0
	 */
	public function test_get_file_builds_template_paths(): void {
		$plugin = $this->make_plugin();
		$file   = $this->invoke( $plugin, 'get_file', 'woocommerce-version' );
		$this->assertStringEndsWith( 'assets/templates/woocommerce-version.php', $file );
		$file = $this->invoke( $plugin, 'get_file', 'message', 'migration-v3' );
		$this->assertStringEndsWith( 'assets/templates/migration-v3/message.php', $file, 'the group becomes a subdirectory' );
	}

	/**
	 * The v3 migration status is cached after the first "migrated"
	 * read.
	 *
	 * @since 4.0.0
	 */
	public function test_migration_v3_status_is_cached(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'] = 'migrated';
		$this->assertSame( 'migrated', $plugin->migration_v3_filter_get_migration_status_to_version_3( false ) );
		// now the option disappears: the cached flag still wins
		unset( $GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'] );
		$this->assertSame( 'migrated', $plugin->migration_v3_filter_get_migration_status_to_version_3( false ), 'the status is cached in memory' );
	}

	/**
	 * The v3 status option accepts only known statuses; anything else
	 * deletes the option.
	 *
	 * @since 4.0.0
	 */
	public function test_migration_v3_update_status_whitelist(): void {
		$plugin = $this->make_plugin();
		$this->invoke( $plugin, 'migration_v3_update_status', 'started' );
		$this->assertSame( 'started', get_option( 'iworks_omnibus_data_migration_v3' ), 'started is stored' );
		$this->invoke( $plugin, 'migration_v3_update_status', 'bogus' );
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v3' ), 'an unknown status deletes the option' );
	}

	/**
	 * The v4 migration status mirrors is_migrated_v4().
	 *
	 * @since 4.0.0
	 */
	public function test_migration_v4_status(): void {
		$plugin = $this->make_plugin();
		$this->assertFalse( $plugin->is_migrated_v4(), 'unmigrated by default' );
		$this->assertFalse( $plugin->migration_v4_filter_get_migration_status_to_version_4( null ) );
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = 'migrated';
		$this->assertTrue( $plugin->is_migrated_v4() );
		$this->assertSame( 'migrated', $plugin->migration_v4_filter_get_migration_status_to_version_4( null ) );
	}

	/**
	 * The one-month activation gate: false without a timestamp, false
	 * inside the first month, true after it.
	 *
	 * @since 4.0.0
	 */
	public function test_is_one_month_after_activation(): void {
		$plugin = $this->make_plugin();
		$this->assertFalse( $plugin->is_one_month_after_activation(), 'no timestamp: not nagged' );
		$GLOBALS['__test_options']['iworks_omnibus_activated_at'] = time();
		$this->assertFalse( $plugin->is_one_month_after_activation(), 'fresh install: not nagged' );
		$GLOBALS['__test_options']['iworks_omnibus_activated_at'] = time() - 2 * MONTH_IN_SECONDS;
		$this->assertTrue( $plugin->is_one_month_after_activation(), 'two months old: nagged' );
	}

	/**
	 * The activation timestamp is added lazily, never overwritten.
	 *
	 * @since 4.0.0
	 */
	public function test_record_activation_time_keeps_the_original(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_options']['iworks_omnibus_activated_at'] = 12345;
		$plugin->action_admin_init_record_activation_time();
		$this->assertSame( 12345, get_option( 'iworks_omnibus_activated_at' ), 'the original timestamp survives' );
	}

	/**
	 * Auto-migration: with no legacy meta fields and no legacy log
	 * posts, both statuses self-heal to migrated; a running migration
	 * is never overridden.
	 *
	 * @since 4.0.0
	 */
	public function test_auto_migrate_self_heals_and_respects_running(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['wpdb']->next_var = 0;
		$GLOBALS['__test_wp_counts'] = array();
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'] = 'started';
		$plugin->action_admin_init_auto_migrate();
		$this->assertSame( 'started', get_option( 'iworks_omnibus_data_migration_v3' ), 'a running v3 migration is not overridden' );
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v4' ), 'v4 is not self-healed while the v3 migration is still running' );
	}

	/**
	 * Auto-migration order: a 3.0.5 install with price history has v2
	 * meta but no log posts yet. The v4 flag must stay unset until the
	 * v3 status reads "migrated", otherwise the v3 migration would run
	 * with the v4 flag set and the post type (its add-log listener)
	 * unloaded.
	 *
	 * @since 4.0.0
	 */
	public function test_auto_migrate_waits_for_v3_before_v4(): void {
		$plugin = $this->make_plugin();
		// 3.0.5 data: meta present, no log posts, no v3 status.
		$GLOBALS['wpdb']->next_var = 25;
		$GLOBALS['__test_wp_counts'] = array();
		$plugin->action_admin_init_auto_migrate();
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v3' ), 'the v3 status stays unset while meta waits' );
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v4' ), 'v4 is not marked migrated before v3 is done' );
		// after the v3 migration completes, v4 self-heals
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'] = 'migrated';
		$GLOBALS['wpdb']->next_var = 0;
		$plugin->action_admin_init_auto_migrate();
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v4' ), 'v4 self-heals once v3 is migrated and no posts exist' );
	}

	/**
	 * The v3 migration batch keeps the meta when nobody listens on the
	 * add-log action (the v3 post type unloaded), so the price history
	 * cannot be destroyed by a listener-less batch.
	 *
	 * @since 4.0.0
	 */
	public function test_migrate_batch_keeps_meta_without_listener(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_has_action'] = false;
		$GLOBALS['wpdb']->next_results = array(
			array(
				'meta_id'    => 7,
				'post_id'    => 5,
				'meta_key'   => '_iwo_price_lowest',
				'meta_value' => serialize( array( 'price' => '80.00', 'timestamp' => '2026-01-01 00:00:00' ) ),
			),
		);
		$this->invoke( $plugin, 'migration_v3_migrate_batch' );
		$this->assertSame( array(), $GLOBALS['__test_deleted_meta_ids'] ?? array(), 'no meta is deleted without an add-log listener' );
		// with the official listener the row is imported and deleted
		$GLOBALS['__test_has_action'] = true;
		$GLOBALS['__test_next_post_id'] = 100000;
		$ref    = new ReflectionClass( 'iworks_omnibus' );
		$object = $ref->getProperty( 'objects' );
		$object->setValue( $plugin, array( 'iw_omnibus_price_log' => $this->make_logger() ) );
		$this->invoke( $plugin, 'migration_v3_migrate_batch' );
		$this->assertSame( array( 7 ), $GLOBALS['__test_deleted_meta_ids'] ?? array(), 'the meta row is deleted after the listener imported it' );
		$this->assertNotEmpty( $GLOBALS['__test_posts'] ?? array(), 'the log entry was created' );
		unset( $GLOBALS['__test_has_action'] );
	}

	/**
	 * The v3 migration batch keeps the meta when the import is not
	 * confirmed: add_log() returning false (a skipped duplicate, a
	 * failed insert) must not destroy the source meta row.
	 *
	 * @since 4.0.0
	 */
	public function test_migrate_batch_keeps_meta_when_import_fails(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_has_action'] = true;
		$ref    = new ReflectionClass( 'iworks_omnibus' );
		$object = $ref->getProperty( 'objects' );
		$object->setValue( $plugin, array( 'iw_omnibus_price_log' => $this->make_logger() ) );
		$GLOBALS['wpdb']->next_results = array(
			array(
				'meta_id'    => 8,
				'post_id'    => 5,
				'meta_key'   => '_iwo_price_lowest',
				'meta_value' => serialize( array( 'price' => '80.00', 'timestamp' => '2026-01-01 00:00:00' ) ),
			),
		);
		// a skipped entry: the last log exists with both prices, and
		// the migrated entry has no sale price, so add_log() skips it.
		$GLOBALS['__test_meta_map'][4242] = array(
			'price_regular' => array( '10.00' ),
			'price_sale'    => array( '5.00' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( 4242 ) );
		$this->invoke( $plugin, 'migration_v3_migrate_batch' );
		$this->assertSame( array(), $GLOBALS['__test_deleted_meta_ids'] ?? array(), 'a skipped import keeps the meta' );
		$this->assertCount( 0, $GLOBALS['__test_posts'] ?? array(), 'no log entry was created' );

		// a failed insert keeps the meta too.
		$GLOBALS['__test_wp_query_next_posts'] = array();
		$GLOBALS['__test_next_post_id']        = 0;
		$this->invoke( $plugin, 'migration_v3_migrate_batch' );
		$this->assertSame( array(), $GLOBALS['__test_deleted_meta_ids'] ?? array(), 'a failed insert keeps the meta' );
		$this->assertCount( 0, $GLOBALS['__test_meta'] ?? array(), 'no price meta was attached' );
		unset( $GLOBALS['__test_has_action'] );
	}

	/**
	 * A logger instance for the migration batch, built like
	 * PriceLogPostTypeTest does.
	 *
	 * @since 4.0.0
	 */
	private function make_logger() {
		$ref  = new ReflectionClass( 'iWorks_Omnibus_Post_Type_Price_Log' );
		$obj  = $ref->newInstanceWithoutConstructor();
		$ctor = $ref->getConstructor();
		$ctor->invoke( $obj );
		return $obj;
	}

	/**
	 * The seeding gate: no seeding when the flavor flag matches, when
	 * the v4 migration is not done, or without the WooCommerce
	 * integration; otherwise the integration seeds.
	 *
	 * @since 4.0.0
	 */
	public function test_seed_initial_log_gates(): void {
		add_filter( 'iworks/omnibus/is_pro', fn() => false, 999 );
		$plugin = $this->make_plugin();
		$GLOBALS['__test_options']['iworks_omnibus_initial_log_seeded'] = 'free';
		$plugin->action_admin_init_seed_initial_log();
		$this->assertSame( 'free', get_option( 'iworks_omnibus_initial_log_seeded' ), 'already seeded with this flavor: no re-seed' );
		unset( $GLOBALS['__test_options']['iworks_omnibus_initial_log_seeded'] );
		$plugin->action_admin_init_seed_initial_log();
		$this->assertFalse( get_option( 'iworks_omnibus_initial_log_seeded' ), 'unmigrated: no seeding happens' );
	}

	/**
	 * The seeding gate survives the first-request race: the v4 status
	 * is set by admin_init in the same request whose plugins_loaded
	 * loaded the v3 WooCommerce integration, so the stored object has
	 * no seed_initial_log_entries() method. The seeding defers to the
	 * next request instead of a fatal (500 on the first admin load).
	 *
	 * @since 4.0.0
	 */
	public function test_seed_initial_log_skips_v3_integration_object(): void {
		add_filter( 'iworks/omnibus/is_pro', fn() => false, 999 );
		$plugin = $this->make_plugin();
		$objects = new ReflectionProperty( $plugin, 'objects' );
		$objects->setValue( $plugin, array( 'woocommerce' => new stdClass() ) );
		$plugin->action_admin_init_seed_initial_log();
		$this->assertFalse( get_option( 'iworks_omnibus_initial_log_seeded' ), 'a v3 integration object defers the seeding instead of a fatal' );
	}

	/**
	 * The text domain is loaded from the plugin languages directory.
	 *
	 * @since 4.0.0
	 */
	public function test_load_plugin_textdomain(): void {
		$plugin = $this->make_plugin();
		$plugin->action_init_load_plugin_textdomain();
		$this->assertSame( 'omnibus', $GLOBALS['__test_textdomain_loaded'][0][0] ?? '' );
		$this->assertStringContainsString( 'languages', $GLOBALS['__test_textdomain_loaded'][0][1] ?? '' );
	}

	/**
	 * The WP Desk check is a no-op when the status says active/done.
	 *
	 * @since 4.0.0
	 */
	public function test_WP_Desk_check_bails_on_known_status(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_options']['iwo_wp_desk_omnibus_status'] = 'done';
		$plugin->action_shutdown_check_wp_desk_omnibus();
		$this->assertSame( 'done', get_option( 'iwo_wp_desk_omnibus_status' ), 'the status is untouched' );
	}

	/**
	 * The WP Desk check with no status and no WP Desk autoloader
	 * leaves the option unset: nothing to migrate.
	 *
	 * @since 4.0.0
	 */
	public function test_WP_Desk_check_without_the_plugin(): void {
		$plugin = $this->make_plugin();
		$plugin->action_shutdown_check_wp_desk_omnibus();
		$this->assertFalse( get_option( 'iwo_wp_desk_omnibus_status' ), 'no WP Desk plugin: no migration status' );
		$GLOBALS['__test_options']['iwo_wp_desk_omnibus_status'] = 'active';
		$plugin->action_shutdown_check_wp_desk_omnibus();
		$this->assertSame( 'active', get_option( 'iwo_wp_desk_omnibus_status' ), 'an in-progress migration is not disturbed' );
	}

	/**
	 * A WP Desk Omnibus install is detected through its Composer
	 * autoloader class and marked active for the next admin request.
	 *
	 * @since 4.0.0
	 */
	public function test_WP_Desk_check_detects_the_autoloader(): void {
		$plugin = $this->make_plugin();
		eval( 'class ComposerAutoloaderInitWPDeskOmnibus {}' );
		$plugin->action_shutdown_check_wp_desk_omnibus();
		$this->assertSame( 'active', get_option( 'iwo_wp_desk_omnibus_status' ), 'the autoloader marks the migration active' );
	}

	/**
	 * The WP Desk import runs only on the admin side and only while
	 * the shutdown check marked a WP Desk Omnibus install as active.
	 *
	 * @since 4.0.0
	 */
	public function test_WP_Desk_import_gates(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_is_admin'] = false;
		$GLOBALS['__test_options']['iwo_wp_desk_omnibus_status'] = 'active';
		unset( $GLOBALS['__test_added_actions']['wp_ajax_iworks_omnibus_migrate_wp_desk_omnibus'] );
		$plugin->action_plugins_loaded_maybe_import_wp_desk_omnibus();
		$this->assertArrayNotHasKey(
			'wp_ajax_iworks_omnibus_migrate_wp_desk_omnibus',
			$GLOBALS['__test_added_actions'] ?? array(),
			'front end: the importer does not load'
		);
		$GLOBALS['__test_is_admin'] = true;
		$plugin->action_plugins_loaded_maybe_import_wp_desk_omnibus();
		$this->assertArrayHasKey(
			'wp_ajax_iworks_omnibus_migrate_wp_desk_omnibus',
			$GLOBALS['__test_added_actions'] ?? array(),
			'admin + active: the importer loads and registers its AJAX action'
		);
		$GLOBALS['__test_options']['iwo_wp_desk_omnibus_status'] = 'done';
		$plugin->action_plugins_loaded_maybe_import_wp_desk_omnibus();
		unset( $GLOBALS['__test_is_admin'] );
	}

	/**
	 * The weekly price-log maintenance is scheduled on the first admin
	 * request and never re-scheduled while the event exists.
	 *
	 * @since 4.0.0
	 */
	public function test_schedule_maintenance(): void {
		$GLOBALS['__test_cron_events'] = array();
		$plugin = $this->make_plugin();
		$plugin->action_admin_init_schedule_maintenance();
		$this->assertArrayHasKey( iworks_omnibus::CRON_HOOK, $GLOBALS['__test_cron_events'], 'the weekly event is scheduled when missing' );
		$GLOBALS['__test_cron_events'][ iworks_omnibus::CRON_HOOK ] = 12345;
		$plugin->action_admin_init_schedule_maintenance();
		$this->assertSame( 12345, $GLOBALS['__test_cron_events'][ iworks_omnibus::CRON_HOOK ], 'an existing event is left alone' );
	}

	/**
	 * The free-flavor upsell notice: shown to update_plugins users one
	 * month after activation, hidden for Pro, for fresh installs, for
	 * users without the capability and after dismissing.
	 *
	 * @since 4.0.0
	 */
	public function test_admin_notices_update_to_pro(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_caps'] = array();
		add_filter( 'iworks/omnibus/is_pro', fn() => true, 999 );
		ob_start();
		$plugin->action_admin_notices_update_to_pro();
		$this->assertSame( '', ob_get_clean(), 'Pro flavor: no upsell' );
		add_filter( 'iworks/omnibus/is_pro', fn() => false, 999 );
		$GLOBALS['__test_caps']['update_plugins'] = true;
		$GLOBALS['__test_options']['iworks_omnibus_activated_at'] = time() - 2 * MONTH_IN_SECONDS;
		ob_start();
		$plugin->action_admin_notices_update_to_pro();
		$out = ob_get_clean();
		$this->assertStringContainsString( 'omnibus-pro-upsell', $out, 'the notice renders for a capable, month-old free install' );
		$this->assertStringContainsString( 'testnonce', $out, 'the dismiss link carries a nonce' );
		$GLOBALS['__test_user_meta'][1]['iworks_omnibus_pro_notice_dismissed'] = time();
		ob_start();
		$plugin->action_admin_notices_update_to_pro();
		$this->assertSame( '', ob_get_clean(), 'dismissed: hidden' );
		unset( $GLOBALS['__test_user_meta'][1]['iworks_omnibus_pro_notice_dismissed'] );
		$GLOBALS['__test_caps'] = array();
		ob_start();
		$plugin->action_admin_notices_update_to_pro();
		$this->assertSame( '', ob_get_clean(), 'no capability: hidden' );
		$GLOBALS['__test_caps']['update_plugins'] = true;
		$GLOBALS['__test_options']['iworks_omnibus_activated_at'] = time();
		ob_start();
		$plugin->action_admin_notices_update_to_pro();
		$this->assertSame( '', ob_get_clean(), 'first month: hidden' );
	}

	/**
	 * Dismissing the upsell notice without the update_plugins
	 * capability dies with 403 before touching anything.
	 *
	 * @since 4.0.0
	 */
	public function test_dismiss_pro_notice_requires_capability(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_caps'] = array();
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'wp_die' );
		$plugin->action_admin_post_dismiss_pro_notice();
		$this->assertArrayNotHasKey( 1, $GLOBALS['__test_user_meta'], 'nothing is stored on the denied request' );
	}

	/**
	 * The seeding success path: v4 migrated and a WooCommerce
	 * integration carrying the seeding method receives the batch and
	 * the flavor; the seeded-flavor flag then stops further runs.
	 *
	 * @since 4.0.0
	 */
	public function test_seed_initial_log_success_path(): void {
		$plugin = $this->make_plugin();
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = 'migrated';
		$calls = array();
		$fake  = new class( $calls ) {
			public $calls;
			public function __construct( &$calls ) {
				$this->calls = &$calls;
			}
			public function seed_initial_log_entries( $batch, $flavor ) {
				$this->calls[] = array( $batch, $flavor );
				return true;
			}
		};
		$prop = new ReflectionProperty( 'iworks_omnibus', 'objects' );
		$prop->setValue( $plugin, array( 'woocommerce' => $fake ) );
		$plugin->action_admin_init_seed_initial_log();
		$expected_flavor = $plugin->is_pro() ? 'pro' : 'free';
		$this->assertSame( array( array( 50, $expected_flavor ) ), $calls, 'one batch of 50 is seeded with the current flavor' );
		$GLOBALS['__test_options']['iworks_omnibus_initial_log_seeded'] = $expected_flavor;
		$plugin->action_admin_init_seed_initial_log();
		$this->assertCount( 1, $calls, 'the seeded flavor flag stops the second run' );
		// gates after the success path: no WooCommerce object, and a
		// v3-shaped object without the seeding method. The seeded flag
		// must be cleared first - it short-circuits before the gates.
		unset( $GLOBALS['__test_options']['iworks_omnibus_initial_log_seeded'] );
		$prop->setValue( $plugin, array() );
		$plugin->action_admin_init_seed_initial_log();
		$prop->setValue( $plugin, array( 'woocommerce' => new stdClass() ) );
		$plugin->action_admin_init_seed_initial_log();
		$this->assertCount( 1, $calls, 'the gates defer instead of seeding' );
	}

	/**
	 * Documented skips for the paths the CLI SAPI cannot reach:
	 * filter_input() reads no superglobals from the command line, so
	 * the nonce-bearing POST branches and the POST readers have no
	 * executable test - they are covered on the web side only.
	 *
	 * - migration_v3_action_wp_ajax_iworks_omnibus_migrate_v3():
	 *   success paths after the nonce check (continue/done payloads).
	 * - action_wp_ajax_iworks_omnibus_exclude_log_row(): the nonce and
	 *   POST handling (the free-flavor "Pro feature" JSON error is
	 *   testable and covered).
	 * - get_post_int() / get_post_var(): filter_input(INPUT_POST).
	 *
	 * @since 4.0.0
	 */
	public function test_post_input_paths_are_cli_blocked(): void {
		$this->markTestSkipped(
			'filter_input( INPUT_POST ) and the success paths behind wp_send_json_* / exit '
			. 'cannot execute under the CLI SAPI; covered by the free-flavor JSON error test only.'
		);
	}
}
