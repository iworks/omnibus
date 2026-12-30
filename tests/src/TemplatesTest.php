<?php

use PHPUnit\Framework\TestCase;

/**
 * Every literal get_file( $file, $group ) call in the plugin must
 * resolve to a template that exists in the package: a wrong group name
 * is a fatal ("Failed opening required ...") at runtime - see the
 * migration-v4 vs migration/v4 bug. The test scans the sources so a
 * future get_file() call with a missing template fails here, not on a
 * live site.
 *
 * @since 4.0.0
 */
class TemplatesTest extends TestCase {

	/**
	 * Extract the literal get_file() calls from the plugin sources and
	 * assert the resolved template files exist.
	 *
	 * The plugin's get_file() builds <root>/assets/templates/<group>/<file>.php
	 * (a call without a group lands directly in assets/templates/); the
	 * iWorks rate library has its own get_file() with a different root,
	 * so its directory is excluded.
	 *
	 * @since 4.0.0
	 */
	public function test_all_get_file_templates_exist(): void {
		$calls    = $this->collect_calls();
		$this->assertGreaterThan( 0, $calls, 'the scan must find the get_file() call sites' );
		$failures = array();
		foreach ( $calls as $call ) {
			$file = sprintf(
				'%s/assets/templates/%s%s.php',
				dirname( __DIR__, 2 ),
				'' === $call['group'] ? '' : $call['group'] . '/',
				$call['file']
			);
			if ( ! is_file( $file ) ) {
				$failures[] = sprintf( '%s:%d get_file( \'%s\', \'%s\' ) -> %s', $call['relative'], $call['line'], $call['file'], $call['group'], $file );
			}
		}
		$this->assertSame( array(), $failures, "templates referenced by get_file() must exist in the package:\n" . implode( "\n", $failures ) );
	}

	/**
	 * Scan the plugin sources for literal get_file() calls.
	 *
	 * @since 4.0.0
	 *
	 * @return array[] Each item: relative, line, file, group.
	 */
	private function collect_calls(): array {
		$calls = array();
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes' ) );
		foreach ( $it as $item ) {
			if ( $item->isDir() || 'php' !== $item->getExtension() ) {
				continue;
			}
			$path     = $item->getPathname();
			$relative = str_replace( dirname( __DIR__, 2 ) . '/', '', $path );
			// The rate library resolves templates against its own root.
			if ( str_contains( $relative, 'includes/iworks/rate/' ) ) {
				continue;
			}
			$source = file_get_contents( $path );
			if ( ! preg_match_all( "/->get_file\(\s*'([^']+)'\s*(?:,\s*'([^']+)')?\s*\)/", $source, $matches, PREG_SET_ORDER ) ) {
				continue;
			}
			foreach ( $matches as $index => $match ) {
				$pos  = (int) strpos( $source, $match[0] );
				$line = 1 + substr_count( substr( $source, 0, $pos ), "\n" );
				// Skip commented-out call sites (a line starting with
				// // or a doc-block *).
				$lines        = explode( "\n", $source );
				$current_line = ltrim( $lines[ $line - 1 ] ?? '' );
				if ( str_starts_with( $current_line, '*' ) || str_starts_with( $current_line, '//' ) ) {
					continue;
				}
				$calls[] = array(
					'relative' => $relative,
					'line'     => $line,
					'file'     => $match[1],
					'group'    => $match[2] ?? '',
				);
			}
		}
		return $calls;
	}
}
