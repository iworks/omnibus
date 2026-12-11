<?php
/**
 * Security tests for the AJAX migration handlers.
 *
 * Follows the nonces-csrf-protection and capability-permission-checks
 * skills: every handler must (1) refuse users without manage_options
 * before anything else, (2) refuse requests whose nonce fails, and
 * (3) never execute the migration when either check fails.
 *
 * Limitation: filter_input( INPUT_POST ) cannot be fed from a CLI test, so
 * only the rejection paths are asserted. That is the security surface - a
 * request that fails either check must die with a JSON error and must not
 * have run the migration.
 */

use PHPUnit\Framework\TestCase;

final class AjaxSecurityTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__test_caps']      = array();
		$GLOBALS['__test_nonces']    = array();
		$GLOBALS['__test_options']   = array();
		$GLOBALS['__test_wp_query_runs'] = 0;
	}

	private function call( $handler ): SendJsonException {
		try {
			$handler();
		} catch ( SendJsonException $e ) {
			return $e;
		}
		$this->fail( 'handler finished without wp_send_json_* (it should always answer with JSON)' );
	}

	private function assertMigrationNotExecuted(): void {
		$this->assertSame(
			0,
			$GLOBALS['__test_wp_query_runs'],
			'the migration batch() must not run when a security check fails (batch() queries posts via WP_Query)'
		);
		$this->assertSame(
			false,
			get_option( 'iworks_omnibus_data_migration_v4' ),
			'migration status option must not be touched when a security check fails'
		);
	}

	public function test_v4_migration_refuses_user_without_capability(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/migration/class-iworks-omnibus-migration-v4.php';
		$handler = new iworks_omnibus_migration_v4();
		$e       = $this->call( array( $handler, 'action_wp_ajax_iworks_omnibus_migrate' ) );
		$this->assertFalse( $e->success );
		$this->assertSame( 403, $e->status_code, 'missing capability must be a 403 before the nonce is even looked at' );
		$this->assertMigrationNotExecuted();
	}

	public function test_v4_migration_refuses_invalid_nonce(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/migration/class-iworks-omnibus-migration-v4.php';
		$GLOBALS['__test_caps']['manage_options'] = true;
		$handler                                  = new iworks_omnibus_migration_v4();
		$e                                        = $this->call( array( $handler, 'action_wp_ajax_iworks_omnibus_migrate' ) );
		$this->assertFalse( $e->success );
		$this->assertSame( 200, $e->status_code, 'valid user with a failed nonce is a nonce error, not a 403' );
		$this->assertMigrationNotExecuted();
	}

	public function test_v3_migration_refuses_user_without_capability(): void {
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'] = false;
		$main = new iworks_omnibus();
		$e    = $this->call( array( $main, 'migration_v3_action_wp_ajax_iworks_omnibus_migrate_v3' ) );
		$this->assertFalse( $e->success );
		$this->assertSame( 403, $e->status_code );
	}

	public function test_v3_migration_refuses_invalid_nonce(): void {
		$GLOBALS['__test_caps']['manage_options']                     = true;
		$GLOBALS['__test_options']['iworks_omnibus_data_migration_v3'] = false;
		$main = new iworks_omnibus();
		$e    = $this->call( array( $main, 'migration_v3_action_wp_ajax_iworks_omnibus_migrate_v3' ) );
		$this->assertFalse( $e->success );
		$this->assertMigrationNotExecuted();
	}

	public function test_wp_desk_migration_refuses_user_without_capability(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/migration/v4/class-iworks-omnibus-migration-wp-desk.php';
		$handler = new iworks_omnibus_migration_wp_desk();
		$e       = $this->call( array( $handler, 'action_wp_ajax_iworks_omnibus_migrate' ) );
		$this->assertFalse( $e->success );
		$this->assertSame( 403, $e->status_code );
		$this->assertMigrationNotExecuted();
	}

	public function test_wp_desk_migration_refuses_invalid_nonce(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/migration/v4/class-iworks-omnibus-migration-wp-desk.php';
		$GLOBALS['__test_caps']['manage_options'] = true;
		$handler                                  = new iworks_omnibus_migration_wp_desk();
		$e                                        = $this->call( array( $handler, 'action_wp_ajax_iworks_omnibus_migrate' ) );
		$this->assertFalse( $e->success );
		$this->assertMigrationNotExecuted();
	}
}
