<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the iworks_omnibus AJAX handlers: the v3 migration
 * (continue/done) and the exclude-log-row handler (pro gate, request
 * validation, not-found, database error and success). The POST
 * readers are overridden, because filter_input() cannot read
 * superglobals from the CLI SAPI.
 *
 * @since 4.0.0
 */
class MainClassAjaxTest extends TestCase {

	private $wpdb;

	protected function setUp(): void {
		$this->wpdb                       = new SpyWpdb();
		$GLOBALS['wpdb']                  = $this->wpdb;
		$GLOBALS['wpdb']->iworks_omnibus  = 'wp_iworks_omnibus';
		$GLOBALS['wpdb']->postmeta        = 'wp_postmeta';
		$GLOBALS['__test_options']        = array();
		$GLOBALS['__test_meta']           = array();
		$GLOBALS['__test_caps']           = array();
		$GLOBALS['__test_deleted_options'] = array();
		$this->wpdb->insert_id            = 0;
		$this->wpdb->next_row             = null;
		$this->wpdb->next_var             = null;
		$this->wpdb->next_results         = array();
		unset( $this->wpdb->update_result );
		unset( $GLOBALS['__test_filters'], $GLOBALS['__test_screen'], $GLOBALS['__test_nonces'] );
	}

	/**
	 * A plugin instance whose POST readers answer from an array.
	 *
	 * @since 4.0.0
	 */
	private function make_ajax_plugin( array $posts ): object {
		$anon = new class extends iworks_omnibus {
			public array $test_posts = array();
			protected function get_post_var( $name ) {
				return $this->test_posts[ $name ] ?? null;
			}
			protected function get_post_int( $name ) {
				return $this->test_posts[ $name ] ?? null;
			}
		};
		$ref    = new ReflectionClass( $anon );
		$plugin = $ref->newInstanceWithoutConstructor();
		( new ReflectionClass( 'iworks_omnibus' ) )
			->getProperty( 'root' )
			->setValue( $plugin, dirname( __DIR__ ) );
		$ref->getProperty( 'test_posts' )->setValue( $plugin, $posts );
		return $plugin;
	}

	/**
	 * Runs an AJAX method and returns the wp_send_json_* payload.
	 *
	 * @since 4.0.0
	 */
	private function catch_ajax( object $plugin, string $method ): SendJsonException {
		try {
			( new ReflectionMethod( $plugin, $method ) )->invoke( $plugin );
		} catch ( SendJsonException $e ) {
			return $e;
		}
		self::fail( 'wp_send_json was not called' );
	}

	private function seed_nonce( string $action ): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']                 = array( $action => 'nonce-ok' );
	}

	/**
	 * The v3 migration AJAX: while meta fields remain the handler
	 * answers "continue" with the remaining count and flips the
	 * status to "started".
	 *
	 * @since 4.0.0
	 */
	public function test_v3_migration_continues_when_meta_fields_remain(): void {
		$this->seed_nonce( 'omnibus-migration-v3' );
		$this->wpdb->next_results = array();
		$this->wpdb->next_var     = '5';
		$plugin = $this->make_ajax_plugin( array( '_wpnonce' => 'nonce-ok' ) );
		$e      = $this->catch_ajax( $plugin, 'migration_v3_action_wp_ajax_iworks_omnibus_migrate_v3' );
		$this->assertTrue( $e->success, 'the batch continues' );
		$this->assertSame( 'continue', $e->payload['action'], 'the action' );
		$this->assertSame( 5, $e->payload['count'], 'the remaining count' );
		$this->assertSame( 'started', $GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'], 'the status is "started"' );
	}

	/**
	 * With no meta fields left the v3 migration answers "done" and
	 * stores the final status.
	 *
	 * @since 4.0.0
	 */
	public function test_v3_migration_finishes_when_nothing_left(): void {
		$this->seed_nonce( 'omnibus-migration-v3' );
		$plugin = $this->make_ajax_plugin( array( '_wpnonce' => 'nonce-ok' ) );
		$e      = $this->catch_ajax( $plugin, 'migration_v3_action_wp_ajax_iworks_omnibus_migrate_v3' );
		$this->assertTrue( $e->success, 'the migration is done' );
		$this->assertSame( 'done', $e->payload['action'], 'the action' );
		$this->assertStringContainsString( 'successfully completed', (string) $e->payload['message'], 'the final message' );
		$this->assertSame( 'migrated', $GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'], 'the final status' );
	}

	/**
	 * The exclude-log-row handler: the free version answers the polite
	 * "Pro only" error without even looking at the nonce.
	 *
	 * @since 4.0.0
	 */
	public function test_exclude_log_row_rejects_free_version(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		add_filter( 'iworks/omnibus/is_pro', fn () => false, 999 );
		$plugin = $this->make_ajax_plugin( array() );
		$GLOBALS['iworks_omnibus'] = $plugin;
		$e      = $this->catch_ajax( $plugin, 'action_wp_ajax_iworks_omnibus_exclude_log_row' );
		$this->assertFalse( $e->success, 'the free version refuses' );
		$this->assertTrue( $e->payload['pro'] ?? false, 'the payload marks the feature as Pro' );
		$this->assertStringContainsString( 'Pro version', (string) $e->payload['message'], 'the message' );
	}

	/**
	 * The exclude-log-row handler: a missing row id or an "excluded"
	 * value outside 0/1 is rejected as wrong request data.
	 *
	 * @since 4.0.0
	 */
	public function test_exclude_log_row_rejects_wrong_request_data(): void {
		$this->seed_nonce( 'omnibus-exclude-log-row' );
		$GLOBALS['iworks_omnibus'] = $this->make_ajax_plugin( array() );
		$plugin = $this->make_ajax_plugin( array( 'nonce' => 'nonce-ok' ) );
		$GLOBALS['iworks_omnibus'] = $plugin;
		$e = $this->catch_ajax( $plugin, 'action_wp_ajax_iworks_omnibus_exclude_log_row' );
		$this->assertFalse( $e->success, 'a missing row id is rejected' );
		$this->assertSame( 'Wrong request data.', $e->payload['message'], 'the validation message' );
		$plugin = $this->make_ajax_plugin( array( 'nonce' => 'nonce-ok', 'omnibus_id' => 7, 'excluded' => 2 ) );
		$GLOBALS['iworks_omnibus'] = $plugin;
		$e = $this->catch_ajax( $plugin, 'action_wp_ajax_iworks_omnibus_exclude_log_row' );
		$this->assertFalse( $e->success, 'an out-of-range "excluded" value is rejected' );
	}

	/**
	 * The exclude-log-row handler: a failed wpdb->update() surfaces as
	 * a database error.
	 *
	 * @since 4.0.0
	 */
	public function test_exclude_log_row_reports_database_error(): void {
		$this->seed_nonce( 'omnibus-exclude-log-row' );
		$this->wpdb->next_var      = '7';
		$this->wpdb->update_result = false;
		$plugin = $this->make_ajax_plugin(
			array( 'nonce' => 'nonce-ok', 'omnibus_id' => 7, 'excluded' => 1, 'note' => 'wrong price' )
		);
		$GLOBALS['iworks_omnibus'] = $plugin;
		$e      = $this->catch_ajax( $plugin, 'action_wp_ajax_iworks_omnibus_exclude_log_row' );
		$this->assertFalse( $e->success, 'a failed update is an error' );
		$this->assertSame( 'Database error.', $e->payload['message'], 'the database error message' );
	}

	/**
	 * The exclude-log-row handler: the happy path stores the exclusion
	 * (who, when, why) and echoes it back.
	 *
	 * @since 4.0.0
	 */
	public function test_exclude_log_row_success(): void {
		$this->seed_nonce( 'omnibus-exclude-log-row' );
		$this->wpdb->next_var = '7';
		$plugin = $this->make_ajax_plugin(
			array( 'nonce' => 'nonce-ok', 'omnibus_id' => 7, 'excluded' => 1, 'note' => 'wrong price' )
		);
		$GLOBALS['iworks_omnibus'] = $plugin;
		$e      = $this->catch_ajax( $plugin, 'action_wp_ajax_iworks_omnibus_exclude_log_row' );
		$this->assertTrue( $e->success, 'the exclusion is stored' );
		$this->assertSame( 7, $e->payload['omnibus_id'], 'the row id' );
		$this->assertSame( 1, $e->payload['excluded'], 'the excluded flag' );
		$this->assertSame( 'wrong price', $e->payload['note'], 'the note' );
		$update = end( $this->wpdb->updates );
		$this->assertSame( 1, $update['data']['excluded'], 'the stored excluded flag' );
		$this->assertSame( 'wrong price', $update['data']['note'], 'the stored note' );
		$this->assertSame( 7, $update['where']['omnibus_id'], 'the where clause targets the row' );
	}

	/**
	 * The exclude-log-row handler: undoing an exclusion (excluded = 0)
	 * goes through the same happy path.
	 *
	 * @since 4.0.0
	 */
	public function test_exclude_log_row_undo(): void {
		$this->seed_nonce( 'omnibus-exclude-log-row' );
		$this->wpdb->next_var = '7';
		$plugin = $this->make_ajax_plugin(
			array( 'nonce' => 'nonce-ok', 'omnibus_id' => 7, 'excluded' => 0 )
		);
		$GLOBALS['iworks_omnibus'] = $plugin;
		$e      = $this->catch_ajax( $plugin, 'action_wp_ajax_iworks_omnibus_exclude_log_row' );
		$this->assertTrue( $e->success, 'the undo is stored' );
		$this->assertSame( 0, $e->payload['excluded'], 'the cleared flag' );
		$this->assertSame( '', $e->payload['note'], 'an empty note' );
	}

	/**
	 * The main class get_post_nonce() unslashes and sanitizes the raw
	 * POST value before wp_verify_nonce() sees it (see the migration
	 * test for the wp_unslash() stub limitation).
	 *
	 * @since 4.0.0
	 */
	public function test_main_get_post_nonce_sanitizes_raw_value(): void {
		$plugin  = $this->make_ajax_plugin( array( '_wpnonce' => "  \tnonce-ok\r\n  " ) );
		$method  = new ReflectionMethod( 'iworks_omnibus', 'get_post_nonce' );
		$custom  = $this->make_ajax_plugin( array( 'nonce' => "  \tnonce-ok\r\n  " ) );
		$this->assertSame( 'nonce-ok', $method->invoke( $plugin ), 'the default _wpnonce key is sanitized' );
		$this->assertSame( 'nonce-ok', $method->invoke( $custom, 'nonce' ), 'a custom key is sanitized' );
	}

	/**
	 * The main class get_post_int() reads filter_input(), which always
	 * answers null from the CLI SAPI (the tests override these readers
	 * everywhere else).
	 *
	 * @since 4.0.0
	 */
	public function test_main_get_post_int_returns_null_on_cli(): void {
		$ref    = new ReflectionClass( 'iworks_omnibus' );
		$plugin = $ref->newInstanceWithoutConstructor();
		$this->assertNull( ( new ReflectionMethod( 'iworks_omnibus', 'get_post_int' ) )->invoke( $plugin, 'items' ) );
	}
}
