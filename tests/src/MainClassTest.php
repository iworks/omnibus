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
		$meta   = $plugin->plugin_row_meta( array(), '', array( 'slug' => 'omnibus' ), '' );
		$this->assertArrayHasKey( 'rating', $meta, 'the rating line is added' );
		$this->assertSame( array(), $plugin->plugin_row_meta( array(), '', array( 'slug' => 'other' ), '' ), 'other plugins are untouched' );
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
		// with a listener the row is consumed and deleted
		$GLOBALS['__test_has_action'] = true;
		add_filter( 'iworks/omnibus/v3/add/log', fn () => null );
		$this->invoke( $plugin, 'migration_v3_migrate_batch' );
		$this->assertSame( array( 7 ), $GLOBALS['__test_deleted_meta_ids'] ?? array(), 'the meta row is deleted after the listener consumed it' );
		unset( $GLOBALS['__test_has_action'] );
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
}
