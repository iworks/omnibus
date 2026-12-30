<?php

use PHPUnit\Framework\TestCase;

/**
 * Every asset file the plugin references from PHP - scripts, styles
 * and images - must exist in the package: a wrong path is a silent
 * 404 in the admin (a broken migration screen, no styles), not an
 * error anyone notices at build time. The test scans the sources so
 * a renamed or deleted asset fails here first.
 *
 * @since 4.0.0
 */
class AssetsTest extends TestCase {

	/**
	 * Literal asset paths in the plugin sources must resolve to files
	 * in the package.
	 *
	 * @since 4.0.0
	 */
	public function test_all_referenced_assets_exist(): void {
		$failures = array();
		foreach ( $this->asset_references() as $ref ) {
			if ( ! is_file( $ref['absolute'] ) ) {
				$failures[] = sprintf( '%s:%d -> %s', $ref['relative'], $ref['line'], $ref['path'] );
			}
		}
		$this->assertSame( array(), $failures, "referenced assets must exist in the package:\n" . implode( "\n", $failures ) );
	}

	/**
	 * The minified admin scripts and styles are built from unminified
	 * sources kept next to them: the source file must ship too.
	 *
	 * @since 4.0.0
	 */
	public function test_minified_assets_have_unminified_sources(): void {
		$failures = array();
		foreach ( $this->asset_references() as $ref ) {
			if ( ! preg_match( '/\.min\.(js|css)$/', $ref['path'] ) ) {
				continue;
			}
			$source = str_replace( '.min.', '.', $ref['absolute'] );
			if ( ! is_file( $source ) ) {
				$failures[] = sprintf( '%s -> missing source %s', $ref['path'], basename( $source ) );
			}
		}
		$this->assertSame( array(), $failures, "minified assets must have their unminified sources:\n" . implode( "\n", $failures ) );
	}

	/**
	 * The iWorks rate library resolves its assets relative to its own
	 * directory (plugin_dir_url( __FILE__ ) . 'admin.css'), not the
	 * plugin assets root: those references must resolve too.
	 *
	 * @since 4.0.0
	 */
	public function test_rate_library_local_assets_exist(): void {
		$failures = array();
		$found    = 0;
		$it       = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes' ) );
		foreach ( $it as $item ) {
			if ( $item->isDir() || 'php' !== $item->getExtension() ) {
				continue;
			}
			$path     = $item->getPathname();
			$relative = str_replace( dirname( __DIR__, 2 ) . '/', '', $path );
			$source   = file_get_contents( $path );
			if ( ! preg_match_all( "/plugin_dir_url\\(\\s*__FILE__\\s*\\)\\s*\\.\\s*'([^']+)'/", $source, $matches, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $matches as $index => $match ) {
				$pos  = (int) strpos( $source, $match[0] );
				$line = 1 + substr_count( substr( $source, 0, $pos ), "\n" );
				$found++;
				$file = dirname( $path ) . '/' . $match[1];
				if ( ! is_file( $file ) ) {
					$failures[] = sprintf( '%s:%d -> %s', $relative, $line, $match[1] );
				}
			}
		}
		$this->assertGreaterThan( 0, $found, 'the scan must find the rate library asset references' );
		$this->assertSame( array(), $failures, "rate library assets must exist:\n" . implode( "\n", $failures ) );
	}

	/**
	 * Collect the literal asset references from the plugin sources:
	 * anything under assets/ with a script, style or image extension.
	 *
	 * @since 4.0.0
	 *
	 * @return array[] Each item: relative, line, path, absolute.
	 */
	private function asset_references(): array {
		$refs = array();
		$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes' ) );
		foreach ( $it as $item ) {
			if ( $item->isDir() || 'php' !== $item->getExtension() ) {
				continue;
			}
			$path     = $item->getPathname();
			$relative = str_replace( dirname( __DIR__, 2 ) . '/', '', $path );
			$source   = file_get_contents( $path );
			if ( ! preg_match_all( "#assets/[\w\-./]+\.(?:js|css|svg|png|jpe?g|gif|woff2?)#", $source, $matches, PREG_SET_ORDER ) ) {
				continue;
			}
			$seen = array();
			foreach ( $matches as $index => $match ) {
				$pos  = (int) strpos( $source, $match[0] );
				$line = 1 + substr_count( substr( $source, 0, $pos ), "\n" );
				$seen[ $match[0] ] ??= true;
				$refs[] = array(
					'relative' => $relative,
					'line'     => $line,
					'path'     => $match[0],
					'absolute' => dirname( __DIR__, 2 ) . '/' . $match[0],
				);
			}
		}
		return $refs;
	}
}
