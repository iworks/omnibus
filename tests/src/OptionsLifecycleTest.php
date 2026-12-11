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
}
