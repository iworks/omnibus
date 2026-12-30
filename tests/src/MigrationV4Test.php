<?php

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Tests for the v4 data migration: the status caching, the admin page,
 * the auto-complete notice, the migration batch branches and the AJAX
 * handler. The handler's POST readers are overridable, so the success
 * paths are covered; the trailing "Unknown Error Occurred" line is
 * dead code (both the if and the else branch answer).
 *
 * @since 4.0.0
 */
class MigrationV4Test extends TestCase {

	private $wpdb;

	private $migration;

	protected function setUp(): void {
		$this->wpdb           = new SpyWpdb();
		$GLOBALS['wpdb']      = $this->wpdb;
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
		$GLOBALS['__test_wp_counts'] = array();
		$this->wpdb->insert_id = 0;
		$this->wpdb->next_row  = null;
		unset( $GLOBALS['__test_filters'], $GLOBALS['__test_screen'] );
		$this->migration = $this->make_migration();
	}

	private function make_migration() {
		$ref = new ReflectionClass( 'iworks_omnibus_migration_v4' );
		$migration = $ref->newInstanceWithoutConstructor();
		$root      = $ref->getProperty( 'root' );
		$root->setValue( $migration, dirname( __DIR__, 2 ) );
		return $migration;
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
	 * The constructor wires the plugin action, the AJAX handler and
	 * the status filter.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_wires_hooks(): void {
		$migration = new iworks_omnibus_migration_v4();
		$added     = $GLOBALS['__test_added_actions'] ?? array();
		$this->assertArrayHasKey( 'wp_ajax_iworks_omnibus_migrate_v4', $added, 'the AJAX handler is registered' );
		$this->assertArrayHasKey( 'iworks/omnibus/action/migration/v4/plugins_loaded', $added, 'the plugins-loaded action is registered' );
		$this->assertArrayHasKey( 'iworks/omnibus/v4/get/migration/status', $GLOBALS['__test_filters'] ?? array(), 'the status filter is registered' );
	}

	/**
	 * The status filter prefers the in-memory cache, then the option,
	 * then passes the incoming status through.
	 *
	 * @since 4.0.0
	 */
	public function test_get_migration_status_cache_option_passthrough(): void {
		$this->assertSame( 'pending', $this->migration->get_migration_status( 'pending' ), 'no option: passthrough' );
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = 'migrated';
		$this->assertSame( 'migrated', $this->migration->get_migration_status( 'pending' ), 'the option wins' );
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = 'started';
		$this->assertSame( 'migrated', $this->migration->get_migration_status( 'pending' ), 'the cached migrated status wins' );
	}

	/**
	 * action_plugins_loaded() registers the notice and the menu hooks.
	 *
	 * @since 4.0.0
	 */
	public function test_action_plugins_loaded_registers_hooks(): void {
		$this->migration->action_plugins_loaded();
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
		$this->assertArrayHasKey( 'omnibus-migration-v4', $GLOBALS['__test_management_pages'], 'the page is added' );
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
	 * The migration page template receives the count and the status,
	 * and the template file actually exists in the package: the group
	 * is "migration/v4" (the on-disk directory), not "migration-v4".
	 *
	 * @since 4.0.0
	 */
	public function test_admin_page_template_args(): void {
		$GLOBALS['__test_wp_counts']['iw_omnibus_price_log'] = array( 'publish' => 4, 'trash' => 1 );
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'] = 'started';
		ob_start();
		$this->migration->callback_omnibus_migration();
		ob_get_clean();
		$this->assertCount( 1, $GLOBALS['__test_templates'], 'the admin page template is loaded' );
		$this->assertFileExists( $GLOBALS['__test_templates'][0][0], 'the admin-page template exists (no fatal "Failed opening required")' );
		$args = $GLOBALS['__test_templates'][0][1];
		$this->assertSame( 5, $args['count'], 'all post statuses count' );
		$this->assertSame( 'started', $args['status'] );
	}

	/**
	 * The dashboard message template resolves to an existing file too.
	 *
	 * @since 4.0.0
	 */
	public function test_notice_template_exists(): void {
		$GLOBALS['__test_wp_counts']['iw_omnibus_price_log'] = array( 'publish' => 4 );
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'dashboard' );
		ob_start();
		$this->migration->action_admin_notices_show_migration_message();
		ob_get_clean();
		$this->assertCount( 1, $GLOBALS['__test_templates'], 'the message template is loaded' );
		$this->assertFileExists( $GLOBALS['__test_templates'][0][0], 'the message template exists' );
	}

	/**
	 * With nothing left to migrate the notice auto-completes the
	 * migration and loads no template.
	 *
	 * @since 4.0.0
	 */
	public function test_notice_auto_completes_at_zero(): void {
		$GLOBALS['__test_wp_counts']['iw_omnibus_price_log'] = array( 'publish' => 0 );
		$this->migration->action_admin_notices_show_migration_message();
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v4' ), 'auto-migrated' );
		$this->assertCount( 0, $GLOBALS['__test_templates'], 'no message' );
	}

	/**
	 * With fields left, only the dashboard sees the message.
	 *
	 * @since 4.0.0
	 */
	public function test_notice_dashboard_only(): void {
		$GLOBALS['__test_wp_counts']['iw_omnibus_price_log'] = array( 'publish' => 3 );
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'edit' );
		$this->migration->action_admin_notices_show_migration_message();
		$this->assertCount( 0, $GLOBALS['__test_templates'], 'no message off the dashboard' );
		$GLOBALS['__test_screen'] = (object) array( 'base' => 'dashboard' );
		ob_start();
		$this->migration->action_admin_notices_show_migration_message();
		ob_get_clean();
		$this->assertCount( 1, $GLOBALS['__test_templates'], 'the dashboard gets the message' );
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
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9001, 5515 ) ) );
		$this->invoke( 'batch' );
		$this->assertSame( array( 9001 ), $GLOBALS['__test_deleted_posts'], 'the orphan log item is deleted' );
		$this->assertSame( array(), $this->wpdb->inserts );
	}

	/**
	 * The batch deletes a log item with no prices at all.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_deletes_item_without_prices(): void {
		$GLOBALS['__test_post_types'][5515]   = 'product';
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9002, 5515 ) ) );
		$this->invoke( 'batch' );
		$this->assertSame( array( 9002 ), $GLOBALS['__test_deleted_posts'], 'the empty log item is deleted' );
	}

	/**
	 * The batch falls back to the "price" meta when "price_regular" is
	 * missing, and inserts the row without the sale price, keeping the
	 * LearnPress origin mapping.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_inserts_regular_only_row(): void {
		$GLOBALS['__test_post_types'][5515] = 'lp_course';
		$GLOBALS['__test_meta_map'][9003] = array(
			'price' => array( '75.50' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9003, 5515 ) ) );
		$this->wpdb->insert_id = 1;
		$this->invoke( 'batch' );
		$this->assertSame( array( 9003 ), $GLOBALS['__test_deleted_posts'], 'the item is deleted after a successful insert' );
		$insert = '';
		foreach ( $this->wpdb->queries as $query ) {
			if ( str_contains( $query, 'insert into' ) ) {
				$insert = $query;
			}
		}
		$this->assertStringContainsString( 'learnpress', $insert, 'the lp_course type maps to learnpress' );
		$this->assertStringContainsString( '75.5', $insert, 'the fallback price meta is used' );
		$this->assertStringNotContainsString( 'price_sale,', $insert, 'no sale price column (price_sale_from is fine)' );
	}

	/**
	 * The batch deletes an already imported row (same prices in the
	 * table) instead of duplicating it.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_skips_already_imported_row(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_meta_map'][9004] = array(
			'price_regular' => array( '100' ),
			'price_sale'    => array( '80' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9004, 5515 ) ) );
		$this->wpdb->next_row = array(
			'post_id'       => '5515',
			'price_regular' => '100.00',
			'price_sale'    => '80.00',
		);
		$this->invoke( 'batch' );
		$this->assertSame( array( 9004 ), $GLOBALS['__test_deleted_posts'], 'the duplicate is deleted, not imported' );
		$this->assertSame( array(), $this->wpdb->inserts, 'nothing inserted' );
	}

	/**
	 * The batch inserts a row with both prices for a WooCommerce
	 * product, defaulting the currency and the user.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_inserts_row_with_both_prices(): void {
		$GLOBALS['__test_post_types'][5515] = 'product_variation';
		$GLOBALS['__test_meta_map'][9005] = array(
			'price_regular' => array( '120' ),
			'price_sale'    => array( '99.99' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9005, 5515 ) ) );
		$this->wpdb->insert_id = 777;
		$this->invoke( 'batch' );
		$this->assertSame( array( 9005 ), $GLOBALS['__test_deleted_posts'], 'the item is deleted after the insert' );
		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'woocommerce', $sql, 'the variation maps to woocommerce' );
		$this->assertStringContainsString( '99.99', $sql, 'the sale price is stored' );
		$this->assertStringContainsString( "'USD'", $sql, 'the store currency is the default' );
		$this->assertStringContainsString( ', 1,', $sql, 'the current user is the default' );
	}

	/**
	 * The batch keeps the log item when the insert did not happen
	 * (no insert_id reported).
	 *
	 * @since 4.0.0
	 */
	public function test_batch_keeps_item_when_insert_fails(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_meta_map'][9006] = array(
			'price_regular' => array( '50' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9006, 5515 ) ) );
		$this->wpdb->insert_id = 0;
		$this->invoke( 'batch' );
		$this->assertSame( array(), $GLOBALS['__test_deleted_posts'], 'the item stays when the insert failed' );
		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( 'insert into wp_iworks_omnibus', $sql, 'the insert was attempted' );
	}

	/**
	 * The batch inserts a sale-only row: the regular price column is
	 * dropped and the sale price is used instead.
	 *
	 * @since 4.0.0
	 */
	public function test_batch_inserts_sale_only_row(): void {
		$GLOBALS['__test_post_types'][5515] = 'product';
		$GLOBALS['__test_meta_map'][9007] = array(
			'price_sale' => array( '49.99' ),
		);
		$GLOBALS['__test_wp_query_next_posts'] = array( array( $this->make_log_item( 9007, 5515 ) ) );
		$this->wpdb->insert_id = 1;
		$this->invoke( 'batch' );
		$this->assertSame( array( 9007 ), $GLOBALS['__test_deleted_posts'], 'the item is deleted after the insert' );
		$insert = '';
		foreach ( $this->wpdb->queries as $query ) {
			if ( str_contains( $query, 'insert into' ) ) {
				$insert = $query;
			}
		}
		$this->assertStringContainsString( '49.99', $insert, 'the sale price is stored' );
		$this->assertStringNotContainsString( 'price_regular,', $insert, 'no regular price column' );
		$this->assertStringContainsString( ', source )', $insert, 'the insert targets the source column' );
		$this->assertStringContainsString( "'imported'", $insert, 'the row source is imported' );
	}

	/**
	 * A migration instance whose POST readers answer from an array
	 * (filter_input() cannot be fed from the CLI SAPI).
	 *
	 * @since 4.0.0
	 */
	private function make_ajax_migration( array $posts ): object {
		$anon = new class extends iworks_omnibus_migration_v4 {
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
		$GLOBALS['__test_wp_counts']['iw_omnibus_price_log'] = array( 'publish' => 3 );
		$migration = $this->make_ajax_migration( array( '_wpnonce' => 'nonce-ok' ) );
		$e         = $this->catch_ajax( $migration );
		$this->assertTrue( $e->success, 'the batch continues' );
		$this->assertSame( 'continue', $e->payload['action'], 'the action' );
		$this->assertSame( 3, $e->payload['count'], 'the remaining count' );
		$this->assertSame( 'started', $GLOBALS['__test_options']['iworks_omnibus_data_migration_v4'], 'the status is "started"' );
	}

	/**
	 * A batch that made no progress (the posted item count matches the
	 * remaining count) reports the stall as an error.
	 *
	 * @since 4.0.0
	 */
	public function test_AJAX_reports_stalled_batch(): void {
		$this->seed_ajax_nonce();
		$GLOBALS['__test_wp_counts']['iw_omnibus_price_log'] = array( 'publish' => 3 );
		$migration = $this->make_ajax_migration( array( '_wpnonce' => 'nonce-ok', 'items' => 3 ) );
		$e         = $this->catch_ajax( $migration );
		$this->assertFalse( $e->success, 'a stalled batch is an error' );
		$this->assertStringContainsString( 'Something went wrong', (string) $e->payload['message'], 'the stall message' );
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
	 * fresh item and an unset flag are untouched by this branch.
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
	 * The duplicate check: an already imported item (the newest v4 row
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
	 * The base get_post_int() reads filter_input(), which always
	 * answers null from the CLI SAPI (the tests override these
	 * readers everywhere else).
	 *
	 * @since 4.0.0
	 */
	public function test_base_get_post_int_returns_null_on_cli(): void {
		$this->assertNull( $this->invoke( 'get_post_int', 'items' ) );
	}

	/**
	 * get_post_nonce() unslashes and sanitizes the raw POST value
	 * before it reaches wp_verify_nonce(): surrounding whitespace and
	 * control characters are stripped by sanitize_text_field().
	 * Limitation: the wp_unslash() stub is an identity function, so
	 * the slash-stripping half is delegated to core and not exercised
	 * here.
	 *
	 * @since 4.0.0
	 */
	public function test_get_post_nonce_sanitizes_raw_value(): void {
		$migration = $this->make_ajax_migration( array( '_wpnonce' => "  \tnonce-ok\r\n  " ) );
		$this->assertSame(
			'nonce-ok',
			( new ReflectionMethod( $migration, 'get_post_nonce' ) )->invoke( $migration ),
			'the raw value is trimmed and whitespace-collapsed'
		);
	}

	/**
	 * get_post_nonce() answers an empty string when the POST value is
	 * missing, so wp_verify_nonce() sees a clean empty value instead
	 * of null.
	 *
	 * @since 4.0.0
	 */
	public function test_get_post_nonce_missing_value_becomes_empty_string(): void {
		$migration = $this->make_ajax_migration( array() );
		$this->assertSame(
			'',
			( new ReflectionMethod( $migration, 'get_post_nonce' ) )->invoke( $migration ),
			'a missing value sanitizes to an empty string'
		);
	}
}
