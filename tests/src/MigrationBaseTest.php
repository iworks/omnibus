<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the abstract migration base class: the paths and the
 * template path helper.
 *
 * @since 4.0.0
 */
/**
 * Concrete subclass for the abstract migration base.
 *
 * @since 4.0.0
 */
class Testable_Migration extends iworks_omnibus_migration {
	public function get_path( $file, $group = '' ) {
		return $this->get_file( $file, $group );
	}
	public function set_status( $name, $status ) {
		$this->migration_update_status( $name, $status );
	}
}

class MigrationBaseTest extends TestCase {

	/**
	 * A concrete subclass exposing the protected members. The
	 * constructor is protected, so the instance is built via
	 * reflection.
	 *
	 * @since 4.0.0
	 */
	private function make_migration() {
		$ref  = new ReflectionClass( 'Testable_Migration' );
		$obj  = $ref->newInstanceWithoutConstructor();
		$ctor = $ref->getConstructor();
		$ctor->invoke( $obj );
		return $obj;
	}

	/**
	 * The constructor points at the plugin root and main file.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_sets_paths(): void {
		$migration = $this->make_migration();
		$ref       = new ReflectionClass( 'iworks_omnibus_migration' );
		$root      = $ref->getProperty( 'root' );
		$file      = $ref->getProperty( 'plugin_file' );
		$this->assertSame( dirname( __DIR__, 2 ), $root->getValue( $migration ), 'the plugin root' );
		$this->assertSame( dirname( __DIR__, 2 ) . '/omnibus.php', $file->getValue( $migration ), 'the main plugin file' );
	}

	/**
	 * The template helper builds a sanitized path from root and group.
	 *
	 * @since 4.0.0
	 */
	public function test_get_file_builds_sanitized_paths(): void {
		$migration = $this->make_migration();
		$path      = $migration->get_path( 'message', 'migration-v4' );
		$this->assertStringEndsWith( 'assets/templates/migration-v4/message.php', $path );
		$path = $migration->get_path( 'admin-page' );
		$this->assertStringEndsWith( 'assets/templates/admin-page.php', $path, 'no group: no subdirectory' );
	}

	/**
	 * The migration status whitelist: known statuses are stored,
	 * anything else deletes the option.
	 *
	 * @since 4.0.0
	 */
	public function test_migration_update_status_whitelist(): void {
		$migration = $this->make_migration();
		$migration->set_status( 'iworks_omnibus_data_migration_v4', 'started' );
		$this->assertSame( 'started', get_option( 'iworks_omnibus_data_migration_v4' ), 'started is stored' );
		$migration->set_status( 'iworks_omnibus_data_migration_v4', 'migrated' );
		$this->assertSame( 'migrated', get_option( 'iworks_omnibus_data_migration_v4' ), 'migrated is stored' );
		$migration->set_status( 'iworks_omnibus_data_migration_v4', 'bogus' );
		$this->assertFalse( get_option( 'iworks_omnibus_data_migration_v4' ), 'an unknown status deletes the option' );
	}

	/**
	 * When update_option() fails (option existed with the same value),
	 * the status falls back to add_option().
	 *
	 * @since 4.0.0
	 */
	public function test_migration_update_status_falls_back_to_add_option(): void {
		$migration = $this->make_migration();
		$GLOBALS['__test_update_option_fails'] = true;
		$migration->set_status( 'iworks_omnibus_data_migration_v4', 'started' );
		$this->assertSame( 'started', get_option( 'iworks_omnibus_data_migration_v4' ), 'the status is stored via add_option' );
	}
}
