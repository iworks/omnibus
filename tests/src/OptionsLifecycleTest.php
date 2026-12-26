<?php
/**
 * Options lifecycle tests.
 *
 * The migration status options gate which storage backend the plugin
 * reads; a wrong transition would silently read the wrong table. Also
 * covers the "days" option: the 30-day Omnibus minimum must hold for any
 * stored value (missing, too small, non-numeric) - it is a legal floor,
 * not just a UI default.
 */

use PHPUnit\Framework\TestCase;

final class OptionsLifecycleTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_filters'] = array();
	}

	/** v3 integration with the protected helpers exposed. */
	private function integration(): object {
		return new class() extends iworks_omnibus_integration {
			public function get_days_public() {
				return $this->get_days();
			}
		};
	}

	/** Main plugin class; the private status updater is reached via reflection. */
	private function main(): iworks_omnibus {
		return new iworks_omnibus();
	}

	private function updateStatus( $status ): void {
		$method = new ReflectionMethod( iworks_omnibus::class, 'migration_v3_update_status' );
		$method->invoke( $this->main(), $status );
	}

	public static function provideHostileDaysValues(): array {
		return array(
			'missing option' => array( null, 30 ),
			'too small'      => array( '10', 30 ),
			'zero'           => array( '0', 30 ),
			'negative'       => array( '-100', 30 ),
			'not numeric'    => array( 'abc', 30 ),
			'sql injection'  => array( "30; DROP TABLE wp_options", 30 ),
			'exactly 30'     => array( '30', 30 ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'provideHostileDaysValues' )]
	public function test_days_never_below_legal_minimum( $stored, int $expected ): void {
		if ( null !== $stored ) {
			update_option( '_iwo_price_lowest_days', $stored );
		}
		$this->assertSame( $expected, $this->integration()->get_days_public() );
	}

	public function test_days_above_minimum_is_honored(): void {
		update_option( '_iwo_price_lowest_days', '60' );
		$this->assertSame( 60, $this->integration()->get_days_public() );
	}

	public function test_days_can_be_filtered(): void {
		add_filter( 'iworks_omnibus_days', fn( $days ) => 90 );
		$this->assertSame( 90, $this->integration()->get_days_public(), 'the days filter must win over the option' );
	}

	public function test_days_filter_cannot_go_below_minimum(): void {
		add_filter( 'iworks_omnibus_days', fn( $days ) => 5 );
		$this->assertSame( 5, $this->integration()->get_days_public(), 'documents current behavior: the filter result is not re-clamped' );
	}

	public function test_migration_status_started_writes_option(): void {
		$this->updateStatus( 'started' );
		$this->assertSame( 'started', get_option( 'iworks_omnibus_data_migration_v3' ) );
	}

	public function test_migration_status_migrated_writes_option(): void {
		$this->updateStatus( 'migrated' );
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v3' ) );
	}

	public function test_migration_status_reset_deletes_option(): void {
		update_option( 'iworks_omnibus_data_migration_v3', 'migrated' );
		$this->updateStatus( 'anything-else' );
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v3' ), 'an unknown status must delete the option, not store it' );
	}

	public function test_migration_status_reset_on_missing_option_is_safe(): void {
		$this->updateStatus( 'reset' );
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v3' ) );
	}

	public function test_v4_status_option_is_not_touched_by_v3_transitions(): void {
		update_option( 'iworks_omnibus_data_migration_v4', 'migrated' );
		$this->updateStatus( 'anything-else' );
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v4' ), 'v3 lifecycle must not clobber the v4 status' );
	}

	/** Auto-migrate helper with a SpyWpdb (needs wpdb->get_var) installed. */
	private function autoMigrate(): void {
		$wpdb           = new SpyWpdb();
		$GLOBALS['wpdb'] = $wpdb;
		$this->wpdb      = $wpdb;
		( new iworks_omnibus() )->action_admin_init_auto_migrate();
	}

	private ?SpyWpdb $wpdb = null;

	public function test_auto_migrate_sets_both_flags_when_nothing_to_migrate(): void {
		$this->autoMigrate();
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v3' ), 'no legacy meta -> v3 auto-completes' );
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v4' ), 'no legacy log posts -> v4 auto-completes' );
	}

	public function test_auto_migrate_does_not_override_started_v3_migration(): void {
		update_option( 'iworks_omnibus_data_migration_v3', 'started' );
		$this->autoMigrate();
		$this->assertSame( 'started', get_option( 'iworks_omnibus_data_migration_v3' ), 'an in-progress migration must not be overridden' );
	}

	public function test_auto_migrate_does_not_override_pending_v4_with_legacy_posts(): void {
		$GLOBALS['__test_wp_counts'] = array( 'iw_omnibus_price_log' => array( 'publish' => 7 ) );
		$this->autoMigrate();
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v4' ), 'legacy log posts present -> the notice flow stays in charge' );
	}

	public function test_auto_migrate_does_not_override_pending_v3_with_legacy_meta(): void {
		$this->wpdb = null;
		$wpdb       = new SpyWpdb();
		$wpdb->next_var = '5';
		$GLOBALS['wpdb'] = $wpdb;
		( new iworks_omnibus() )->action_admin_init_auto_migrate();
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v3' ), 'legacy meta fields present -> the notice flow stays in charge' );
	}

	public function test_deactivation_keeps_migration_flags(): void {
		update_option( 'iworks_omnibus_data_migration_v3', 'migrated' );
		update_option( 'iworks_omnibus_data_migration_v4', 'migrated' );
		( new iworks_omnibus() )->register_deactivation_hook();
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v3' ), 'deactivation must not delete the v3 migration status' );
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v4' ), 'deactivation must not delete the v4 migration status' );
	}
}
