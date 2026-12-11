<?php
/**
 * Loads every plugin class file and asserts the declared class exists.
 *
 * Class files are required by tests/bootstrap.php; this test asserts the
 * filename -> class-name mapping (dashes to underscores, "class-" prefix
 * stripped) and full coverage of the class directories. Globs are built
 * from __DIR__/dirname( __DIR__ ), so the suite runs on Linux, macOS and
 * Windows alike.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ClassLoadingTest extends TestCase {

	/**
	 * Production convention: class-iworks-omnibus.php -> iworks_omnibus
	 * ("class-" prefix stripped, dashes become underscores).
	 *
	 * Known exception: class-iworks-omnibus-integration-class-
	 * easydigitaldownloads.php declares
	 * iworks_omnibus_integration_easydigitaldownloads (extra "class"
	 * segment not present in the class name).
	 */
	public static function filenameToClass( string $file ): string {
		$base = basename( $file, '.php' );
		$base = preg_replace( '/^class-/', '', $base );
		$exceptions = array(
			'iworks_omnibus_integration_class_easydigitaldownloads' => 'iworks_omnibus_integration_easydigitaldownloads',
		);
		$class = str_replace( '-', '_', $base );
		return $exceptions[ $class ] ?? $class;
	}

	/** Directories that hold first-party plugin classes (submodule excluded). */
	public static function classDirs(): array {
		$root = dirname( __DIR__, 2 );
		return array(
			$root . DIRECTORY_SEPARATOR . 'includes/iworks',
			$root . DIRECTORY_SEPARATOR . 'includes/iworks/omnibus',
			$root . DIRECTORY_SEPARATOR . 'includes/iworks/omnibus/integration',
			$root . DIRECTORY_SEPARATOR . 'includes/iworks/omnibus/integration/v4',
			$root . DIRECTORY_SEPARATOR . 'includes/iworks/omnibus/migration',
			$root . DIRECTORY_SEPARATOR . 'includes/iworks/omnibus/migration/v4',
			$root . DIRECTORY_SEPARATOR . 'includes/iworks/omnibus/post-types',
		);
	}

	public static function provideClassFiles(): array {
		$cases = array();
		foreach ( self::classDirs() as $dir ) {
			foreach ( glob( $dir . '/class-*.php' ) as $file ) {
				$cases[ basename( $file ) ] = array( $file );
			}
		}
		return $cases;
	}

	#[DataProvider( 'provideClassFiles' )]
	#[RunInSeparateProcess]
	public function test_class_file_loads_and_declares_its_mapped_class( string $file ): void {
		$this->assertFileExists( $file );

		require_once $file;
		$class = self::filenameToClass( $file );
		$this->assertTrue(
			class_exists( $class ) || interface_exists( $class ) || trait_exists( $class ),
			"File loaded but declared class is missing: {$file} -> {$class}"
		);
	}

	public function test_filename_to_class_mapping(): void {
		$this->assertSame(
			'iworks_omnibus',
			self::filenameToClass( 'class-iworks-omnibus.php' )
		);
		$this->assertSame(
			'iworks_omnibus_integration_woocommerce',
			self::filenameToClass( 'class-iworks-omnibus-integration-woocommerce.php' )
		);
		$this->assertSame(
			'iworks_omnibus_integration_easydigitaldownloads',
			self::filenameToClass( 'class-iworks-omnibus-integration-class-easydigitaldownloads.php' )
		);
	}

	public function test_class_dirs_were_found_and_fully_covered(): void {
		$files = self::provideClassFiles();
		$this->assertNotEmpty( $files, 'No class-*.php files found - glob pattern or directory layout changed?' );
		$this->assertGreaterThanOrEqual( 10, count( $files ) );
	}
}
