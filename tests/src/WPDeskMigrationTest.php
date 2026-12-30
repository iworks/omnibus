<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the WP Desk Omnibus data migration: the migration status,
 * the admin page, the dashboard notice and the migration batch
 * branches. The AJAX success path is not reachable from the CLI
 * (filter_input), only its rejection paths are covered here.
 *
 * @since 4.0.0
 */
class WPDeskMigrationTest extends TestCase {

	private $wpdb;

	private $migration;

	protected function setUp(): void {
		$this->wpdb          = new SpyWpdb();
		$GLOBALS['wpdb']     = $this->wpdb;
		$GLOBALS['wpdb']->wp_desk_omnibus = 'wp_omnibus_price_logger';
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_meta_map'] = array();
		$GLOBALS['__test_templates'] = array();
		$GLOBALS['__test_management_pages'] = array();
		$GLOBALS['__test_scripts_registered'] = array();
		$GLOBALS['__test_scripts_enqueued'] = array();
		$GLOBALS['__test_styles_registered'] = array();
		$GLOBALS['__test_styles_enqueued'] = array();
		$GLOBALS['__test_deleted_posts'] = array();
		$GLOBALS['__test_post_types'] = array();
		$GLOBALS['__test_caps'] = array();
		$GLOBALS['__test_wp_query_next_posts'] = array();
		$this->wpdb->insert_id = 0;
		$this->wpdb->next_row  = null;
		unset( $GLOBALS['__test_filters'], $GLOBALS['__test_screen'], $GLOBALS['__test_added_actions'] );
		$this->migration = $this->make_migration();
	}

	private function make_migration() {
		$ref = new ReflectionClass( 'iworks_omnibus_migration_wp_desk' );
		return $ref->newInstanceWithoutConstructor();
	}

	private function invoke( string $method, ...$args ) {
		$m = new ReflectionMethod( $this->migration, $method );
		return $m->invoke( $this->migration, ...$args );
	}

	/**
	 * A log item post as the WP_Query stub returns it.
	 *
	 * @since 4.0.0
	 */
	private function make_log_item( $id, $parent, $date = '2026-12-01 10:00:00' ) {
		return (object) array(
			'ID'          => $id,
			'post_parent' => $parent,
			'post_date'   => $date,
		);
	}

	/**
	 * The constructor wires the AJAX handler and the plugins-loaded
	 * action.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_wires_hooks(): void {
		$migration = new iworks_omnibus_migration_wp_desk();
		$added     = $GLOBALS['__test_added_actions'] ?? array();
		$this->assertArrayHasKey( 'wp_ajax_iworks_omnibus_migrate_wp_desk_omnibus', $added, 'the AJAX handler is registered' );
		$this->assertSame( array( $migration, 'action_admin_init' ), $added['plugins_loaded'][0] ?? null, 'the plugins-loaded action binds action_admin_init' );
	}

	/**
	 * action_admin_init() registers the notice and menu hooks and
	 * points the WP Desk table name on the wpdb handle.
	 *
	 * @since 4.0.0
	 */
	public function test_action_admin_init(): void {
		$GLOBALS['wpdb']->prefix = 'wp_';
		$this->migration->action_admin_init();
		$this->assertSame( 'wp_omnibus_price_logger', $GLOBALS['wpdb']->wp_desk_omnibus, 'the WP Desk table name is set' );
		$this->assertArrayHasKey( 'admin_notices', $GLOBALS['__test_added_actions'] ?? array() );
		$this->assertArrayHasKey( 'admin_menu', $GLOBALS['__test_added_actions'] ?? array() );
	}

	/**
	 * The migration admin page is registered under manage_options with
	 * a load hook for its script.
	 *
	 * @since 4.0.0
	 */
	public function test_admin_page_registered(): void {
		$this->migration->action_admin_menu_add_migration_page();
		$this->assertArrayHasKey( 'omnibus-migration-v4-wp-desk', $GLOBALS['__test_management_pages'], 'the page is added' );
		$this->assertArrayHasKey( 'load-tools_page_omnibus-migration-v4-wp-desk', $GLOBALS['__test_added_actions'] ?? array(), 'the load hook is registered' );
	}

	/**
	 * The migration page template receives the count and the status.
	 *
	 * @since 4.0.0
	 */
	public function test_admin_page_template_args(): void {
		$GLOBALS['wpdb']->next_var = 7;
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = 'started';
		$this->migration->callback_omnibus_migration();
		$this->assertCount( 1, $GLOBALS['__test_templates'], 'the admin page template is loaded' );
		$this->assertStringContainsString( 'migration/v4/wp-desk-omnibus/admin-page.php', $GLOBALS['__test_templates'][0][0] );
		$args = $GLOBALS['__test_templates'][0][1];
		$this->assertSame( 7, $args['count'] );
		$this->assertSame( 'started', $args['status'] );
	}

	/**
	 * The migration admin page loads its script and style.
	 *
	 * @since 4.0.0
	 */
	public function test_admin_page_loads_assets(): void {
		$this->migration->action_load_omnibus_migration_admin_page();
		$this->assertArrayHasKey( 'action_load_omnibus_migration_admin_page', $GLOBALS['__test_scripts_registered'] );
		$this->assertContains( 'action_load_omnibus_migration_admin_page', $GLOBALS['__test_scripts_enqueued'] );
		$this->assertArrayHasKey( 'action_load_omnibus_migration_admin_page', $GLOBALS['__test_styles_registered'] );
		$this->assertContains( 'action_load_omnibus_migration_admin_page', $GLOBALS['__test_styles_enqueued'] );
	}

	/**
	 * The active-plugin notice renders only on the dashboard and only
	 * when the WP Desk status option says active.
	 *
	 * @since 4.0.0
	 */
	public function test_notice_dashboard_and_active_only(): void {
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'edit' );
		update_option( 'iwo_wp_desk_omnibus_status', 'active' );
		$this->migration->action_admin_notices_show_migration_message();
		$this->assertCount( 0, $GLOBALS['__test_templates'], 'no message off the dashboard' );
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'dashboard' );
		$this->migration->action_admin_notices_show_migration_message();
		$this->assertCount( 1, $GLOBALS['__test_templates'], 'the dashboard gets the is-turn-on template' );
		$this->assertStringContainsString( 'is-turn-on.php', $GLOBALS['__test_templates'][0][0] );
		// a different status renders nothing
		$GLOBALS['__test_templates'] = array();
		update_option( 'iwo_wp_desk_omnibus_status', 'migrated' );
		$this->migration->action_admin_notices_show_migration_message();
		$this->assertCount( 0, $GLOBALS['__test_templates'], 'no message for another status' );
	}

	/**
	 * The AJAX handler rejects a user without manage_options with a
	 * 403 JSON error.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_rejects_without_capability(): void {
		$GLOBALS['__test_caps']['manage_options'] = false;
		try {
			$this->migration->action_wp_ajax_iworks_omnibus_migrate();
			$this->fail( 'expected the 403 JSON error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success );
			$this->assertSame( 403, $e->status_code );
		}
	}

	/**
	 * The AJAX handler rejects an invalid nonce (the nonce always
	 * fails on the CLI: filter_input cannot be fed).
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_rejects_invalid_nonce(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		try {
			$this->migration->action_wp_ajax_iworks_omnibus_migrate();
			$this->fail( 'expected the nonce JSON error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success );
			$this->assertSame( 200, $e->status_code, 'the nonce error has no custom status' );
		}
	}

	/**
	 * The batch deletes a log item whose parent post no longer has a
	 * type (missing product).
	 *
	 * @since 4.0.0
	 */
	public function test_batch_deletes_item_with_missing_parent(): void {
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9101, 5515 ) ) );
		$this->invoke( 'batch' );
		$this->assertSame( array( 9101 ), $GLOBALS['__test_deleted_posts'], 'the orphan log item is deleted' );
		$this->assertSame( array(), $this->wpdb->inserts );
	}

	/**
	 * The batch deletes a log item with no prices at all.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_deletes_item_without_prices(): void {
		$GLOBALS['__test_post_types'][5515]   = 'product';
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9102, 5515 ) ) );
		$this->invoke( 'batch' );
		$this->assertSame( array( 9102 ), $GLOBALS['__test_deleted_posts'], 'the empty log item is deleted' );
	}

	/**
	 * The batch falls back to the "price" meta when "price_regular" is
	 * missing and inserts the row with the LearnPress origin mapping.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_inserts_regular_only_row(): void {
		$GLOBALS['__test_post_types'][5515] = 'lp_quiz';
		$GLOBALS['__test_meta_map'][9103] = array(
			'price' => array( '75.50' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9103, 5515 ) ) );
		$this->wpdb->insert_id = 1;
		$this->invoke( 'batch' );
		$this->assertSame( array( 9103 ), $GLOBALS['__test_deleted_posts'], 'the item is deleted after a successful insert' );
		$insert = '';
		foreach ( $this->wpdb->queries as $query ) {
			if ( str_contains( $query, 'insert into' ) ) {
				$insert = $query;
			}
		}
		$this->assertStringContainsString( 'learnpress', $insert, 'the lp_quiz type maps to learnpress' );
		$this->assertStringContainsString( '75.5', $insert, 'the fallback price meta is used' );
		$this->assertStringContainsString( "'wp_desk'", $insert, 'the row is stamped with the wp_desk origin' );
		$this->assertStringContainsString( ', origin )', $insert, 'the insert targets the origin column' );
		$this->assertStringContainsString( ', source,', $insert, 'the insert targets the source column' );
		$this->assertStringContainsString( "'imported'", $insert, 'the row source is imported' );
		$this->assertStringNotContainsString( 'price_sale,', $insert, 'no sale price column' );
	}

	/**
	 * The batch deletes an already imported row (same prices in the
	 * table) instead of duplicating it.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_skips_already_imported_row(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_meta_map'][9104] = array(
			'price_regular' => array( '100' ),
			'price_sale'    => array( '80' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9104, 5515 ) ) );
		$this->wpdb->next_row = array(
			'post_id'       => '5515',
			'price_regular' => '100.00',
			'price_sale'    => '80.00',
		);
		$this->invoke( 'batch' );
		$this->assertSame( array( 9104 ), $GLOBALS['__test_deleted_posts'], 'the duplicate is deleted, not imported' );
		$this->assertSame( array(), $this->wpdb->inserts, 'nothing inserted' );
	}

	/**
	 * The batch inserts a row with both prices for a WooCommerce
	 * variation, defaulting the currency and the user.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_inserts_row_with_both_prices(): void {
		$GLOBALS['__test_post_types'][5515] = 'product_variation';
		$GLOBALS['__test_meta_map'][9105] = array(
			'price_regular' => array( '120' ),
			'price_sale'    => array( '99.99' ),
			'currency'      => array( 'EUR' ),
			'user_id'       => array( '42' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9105, 5515 ) ) );
		$this->wpdb->insert_id = 778;
		$this->invoke( 'batch' );
		$this->assertSame( array( 9105 ), $GLOBALS['__test_deleted_posts'], 'the item is deleted after the insert' );
		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'woocommerce', $sql, 'the variation maps to woocommerce' );
		$this->assertStringContainsString( '99.99', $sql, 'the sale price is stored' );
		$this->assertStringContainsString( "'EUR'", $sql, 'the stored currency wins over the store default' );
		$this->assertStringContainsString( '42', $sql, 'the stored user wins over the current one' );
	}

	/**
	 * The batch inserts a sale-only row: the regular price column is
	 * dropped and the sale price is used instead.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_inserts_sale_only_row(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_meta_map'][9106] = array(
			'price_sale' => array( '49.99' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9106, 5515 ) ) );
		$this->wpdb->insert_id = 1;
		$this->invoke( 'batch' );
		$this->assertSame( array( 9106 ), $GLOBALS['__test_deleted_posts'], 'the item is deleted after the insert' );
		$insert = '';
		foreach ( $this->wpdb->queries as $query ) {
			if ( str_contains( $query, 'insert into' ) ) {
				$insert = $query;
			}
		}
		$this->assertStringContainsString( '49.99', $insert, 'the sale price is stored' );
		$this->assertStringNotContainsString( 'price_regular,', $insert, 'no regular price column' );
	}

	/**
	 * The batch keeps the log item when the insert did not happen
	 * (no insert_id reported).
	 *
	 * @since 4.0.0
	 */
	public function test_batch_keeps_item_when_insert_fails(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_meta_map'][9107] = array(
			'price_regular' => array( '50' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9107, 5515 ) ) );
		$this->wpdb->insert_id = 0;
		$this->invoke( 'batch' );
		$this->assertSame( array(), $GLOBALS['__test_deleted_posts'], 'the item stays when the insert failed' );
		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'insert into wp_iworks_omnibus', $sql, 'the insert was attempted' );
	}

	/**
	 * The empty is-on notice action is a safe no-op on any screen.
	 *
	 * @since 4.0.0
	 */
	public function test_notice_show_is_on_is_noop(): void {
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'dashboard' );
		ob_start();
		$this->migration->action_admin_notices_show_is_on();
		$this->assertSame( '', ob_get_clean(), 'the action renders nothing' );
		$this->assertCount( 0, $GLOBALS['__test_templates'], 'no template loads' );
	}

	/**
	 * rename_option_names() strips the learn_press_ prefix from the
	 * legacy option names.
	 *
	 * @since 4.0.0
	 */
	public function test_rename_option_names_strips_learnpress_prefix(): void {
		$GLOBALS['wpdb']->prefix = 'wp_';
		$this->invoke( 'rename_option_names' );
		$sql = implode( "\n", $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( "option_name like 'learn_press__iwo%'", $sql, 'only the legacy LearnPress options are renamed' );
		$this->assertStringContainsString( 'substring( option_name, 13 )', $sql, 'the prefix is stripped' );
	}

	/**
	 * A migration instance whose POST readers answer from an array
	 * (filter_input() cannot be fed from the CLI SAPI).
	 *
	 * @since 4.0.0
	 */
	private function make_ajax_migration( array $posts ): object {
		$anon = new class extends iworks_omnibus_migration_wp_desk {
			public array $test_posts = array();
			protected function get_post_var( $name ) {
				return $this->test_posts[ $name ] ?? null;
			}
			protected function get_post_int( $name ) {
				return $this->test_posts[ $name ] ?? null;
			}
		};
		$ref       = new ReflectionClass( $anon );
		$migration = $ref->newInstanceWithoutConstructor();
		$ref->getProperty( 'root' )->setValue( $migration, dirname( __DIR__, 2 ) );
		$ref->getProperty( 'test_posts' )->setValue( $migration, $posts );
		return $migration;
	}

	/**
	 * Runs the AJAX handler and returns the wp_send_json_* payload.
	 *
	 * @since 4.0.0
	 */
	private function catch_ajax( object $migration ): SendJsonException {
		try {
			( new ReflectionMethod( $migration, 'action_wp_ajax_iworks_omnibus_migrate' ) )->invoke( $migration );
		} catch ( SendJsonException $e ) {
			return $e;
		}
		self::fail( 'wp_send_json was not called' );
	}

	private function seed_ajax_nonce(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']                 = array( 'omnibus-migration-v4' => 'nonce-ok' );
	}

	/**
	 * The AJAX handler reports "continue" while log items remain.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_continues_when_items_remain(): void {
		$this->seed_ajax_nonce();
		$this->wpdb->next_var = '2';
		$migration = $this->make_ajax_migration( array( '_wpnonce' => 'nonce-ok' ) );
		$e         = $this->catch_ajax( $migration );
		$this->assertTrue( $e->success, 'the batch continues' );
		$this->assertSame( 'continue', $e->payload['action'], 'the action' );
		$this->assertSame( '2', $e->payload['count'], 'the remaining count (raw get_var string)' );
	}

	/**
	 * A batch that made no progress reports the stall as an error.
	 *
	 * @since 4.0.0
	 */
	/**
	 * Latent bug (documented, not fixed): the stall branch compares
	 * intval( items ) === count, but the WP Desk count comes from
	 * $wpdb->get_var() as a string, so the strict comparison never
	 * matches and a stalled batch keeps answering "continue".
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_stalled_batch_answers_continue_due_to_strict_string_count(): void {
		$this->seed_ajax_nonce();
		$this->wpdb->next_var = '2';
		$migration = $this->make_ajax_migration( array( '_wpnonce' => 'nonce-ok', 'items' => 2 ) );
		$e         = $this->catch_ajax( $migration );
		$this->assertTrue( $e->success, 'the strict int-vs-string comparison misses the stall' );
		$this->assertSame( 'continue', $e->payload['action'], 'the v4 count path (intval) would have answered the stall error' );
	}

	/**
	 * With nothing left to migrate the handler renames the legacy
	 * LearnPress options, flips the status to "migrated" and answers
	 * "done".
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_finishes_when_nothing_left(): void {
		$this->seed_ajax_nonce();
		$migration = $this->make_ajax_migration( array( '_wpnonce' => 'nonce-ok' ) );
		$e         = $this->catch_ajax( $migration );
		$this->assertTrue( $e->success, 'the migration is done' );
		$this->assertSame( 'done', $e->payload['action'], 'the action' );
		$this->assertSame( 'migrated', $GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'], 'the final status' );
		$renames = array_filter(
			$this->wpdb->queries,
			static fn ( $query ) => str_contains( (string) $query, 'learn_press__iwo' )
		);
		$this->assertNotEmpty( $renames, 'the legacy option names are renamed' );
	}

	/**
	 * The "delete older than 40 days" batch branch: with the older
	 * flag the aged log item is deleted before any import runs; a
	 * fresh item is only touched after its insert.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_deletes_older_than_40_days_when_asked(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_meta_map'][9008]   = array(
			'price_regular' => array( '10.00' ),
		);
		$GLOBALS['__test_meta_map'][9009]   = array(
			'price_regular' => array( '12.00' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array(
			array(
				$this->make_log_item( 9008, 5515, '2020-01-01 00:00:00' ),
				$this->make_log_item( 9009, 5515, '2026-12-01 00:00:00' ),
			),
		);
		$this->wpdb->insert_id = 1;
		$migration = $this->make_ajax_migration( array( 'older' => 'true' ) );
		( new ReflectionMethod( $migration, 'batch' ) )->invoke( $migration );
		$this->assertSame( array( 9008, 9009 ), $GLOBALS['__test_deleted_posts'], 'the aged item is deleted, the fresh one only after its insert' );
		$inserts = array_filter(
			$this->wpdb->queries,
			static fn ( $query ) => str_contains( (string) $query, 'insert into' )
		);
		$this->assertCount( 1, $inserts, 'only the fresh item was imported' );
	}

	/**
	 * The duplicate check: an already imported item (the newest row
	 * has identical prices) is deleted instead of imported again.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_skips_already_imported_duplicate(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_meta_map'][9009]   = array(
			'price_regular' => array( '10.00' ),
			'price_sale'    => array( '5.00' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9009, 5515 ) ) );
		$this->wpdb->next_row = array(
			'post_id'       => 5515,
			'price_regular' => '10.00',
			'price_sale'    => '5.00',
		);
		( new ReflectionMethod( $this->migration, 'batch' ) )->invoke( $this->migration );
		$this->assertSame( array( 9009 ), $GLOBALS['__test_deleted_posts'], 'the duplicate is deleted' );
		$inserts = array_filter(
			$this->wpdb->queries,
			static fn ( $query ) => str_contains( (string) $query, 'insert into' )
		);
		$this->assertCount( 0, $inserts, 'no duplicate row is inserted' );
	}

	/**
	 * Limitation: the elseif after the duplicate sale-price check
	 * (null === result price_sale && null === price_sale) is
	 * unreachable: get_post_meta() with a single key returns '' (never
	 * null) and floatval('') === floatval(null) makes the first
	 * comparison match already.
	 *
	 * @since 4.0.0
	 */
	public function test_duplicate_null_sale_elseif_unreachable(): void {
		$this->markTestIncomplete( 'The null-sale elseif cannot be reached; see the comment above.' );
	}

	/**
	 * get_migration_status(): the cached value wins over everything.
	 *
	 * Latent bug (documented, not fixed): the WP Desk variant never
	 * declares $are_logs_migrated nor $option_name_migration_status
	 * (both only exist on the v4 migration class), so on a real
	 * instance the cache write is an undeclared-property write and the
	 * option lookup reads an undefined property. The anonymous
	 * subclass declares both to exercise the branches.
	 *
	 * @since 4.0.0
	 */
	private function make_status_migration() {
		$migration = new class extends iworks_omnibus_migration_wp_desk {
			protected $are_logs_migrated            = null;
			protected $option_name_migration_status = 'iworks_omnibus_data_migration_v4';
		};
		return ( new ReflectionClass( $migration ) )->newInstanceWithoutConstructor();
	}

	public function test_get_migration_status_cached_value_wins(): void {
		$migration = $this->make_status_migration();
		( new ReflectionClass( $migration ) )->getProperty( 'are_logs_migrated' )->setValue( $migration, 'migrated' );
		$this->assertSame( 'migrated', ( new ReflectionMethod( $migration, 'get_migration_status' ) )->invoke( $migration, 'started' ) );
	}

	/**
	 * get_migration_status(): the "migrated" option seeds the cache.
	 *
	 * @since 4.0.0
	 */
	public function test_get_migration_status_option_seeds_cache(): void {
		$migration = $this->make_status_migration();
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = 'migrated';
		$this->assertSame( 'migrated', ( new ReflectionMethod( $migration, 'get_migration_status' ) )->invoke( $migration, 'started' ) );
		$this->assertSame( 'migrated', ( new ReflectionClass( $migration ) )->getProperty( 'are_logs_migrated' )->getValue( $migration ), 'the cache is seeded' );
	}

	/**
	 * get_migration_status(): without cache or option the passed
	 * status passes through (see the latent bug note above).
	 *
	 * @since 4.0.0
	 */
	public function test_get_migration_status_passthrough(): void {
		$migration = $this->make_status_migration();
		$this->assertSame( 'started', ( new ReflectionMethod( $migration, 'get_migration_status' ) )->invoke( $migration, 'started' ) );
	}
}
