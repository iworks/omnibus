<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the iWorks License Gate admin handlers: handle_save_key()
 * and handle_update_to_pro().
 *
 * Every success path ends in exit() after the redirect, so the
 * handlers run through a small PHP subprocess
 * (tests/fixtures/license-gate-handler-runner.php) that captures the
 * recorded redirect via a shutdown function. The nonce stub in the
 * bootstrap always succeeds, so only the capability gate is exercised
 * as a failure.
 *
 * The subprocess coverage is collected with pcov and merged back into
 * the active report; only executed lines of plugin files are merged,
 * so the raw dump's "not executed" markers cannot paint the file as
 * uncovered.
 *
 * Coverage conventions not fillable in
 * includes/iworks/class-iworks-license-gate-client.php (99.6% in the
 * full suite): the file-level ABSPATH guard (line 25), the
 * require_once of wp-admin/includes/plugin.php inside
 * get_plugin_file() (line 1494, the function already exists in the
 * test bootstrap), and the empty-failures fallback inside the
 * upgrader-failure branch (line 1444, dead code: every ! $ok path
 * already appended at least one failure). A "true" upgrader result is
 * reported as "Unknown upgrader result." because the failure
 * collection treats every non-array result as a failure before the
 * success check; only an array result counts as success.
 *
 * @since 4.0.0
 */
class LicenseGateHandlersTest extends TestCase {

	/** Where the license data for the test slug is stored. */
	private const OPTION = 'iwl_omnibus';

	private const LICENSES_URL = 'http://example.org/wp-admin/options-general.php?page=iworks-licenses';

	protected function setUp(): void {
		if ( ! file_exists( dirname( __DIR__ ) . '/fixtures/license-gate-handler-runner.php' ) ) {
			$this->markTestSkipped( 'the handler runner fixture is missing' );
		}
	}

	private const COVERAGE_DIR = '/tmp/opencode/lgcov';

	/**
	 * Runs one handler scenario in a subprocess and returns the
	 * captured result: redirect and wp_die. The subprocess coverage
	 * (the handlers exit()) is merged back into the active report.
	 *
	 * @since 4.0.0
	 */
	private function run_scenario( array $scenario ): array {
		$coverage_env = '';
		$coverage     = \PHPUnit\Runner\CodeCoverage::instance();
		if ( $coverage->isActive() ) {
			if ( ! is_dir( self::COVERAGE_DIR ) ) {
				mkdir( self::COVERAGE_DIR, 0777, true );
			}
			$coverage_env = 'OMNIBUS_COVERAGE_DIR=' . escapeshellarg( self::COVERAGE_DIR ) . ' ';
		}
		$json = shell_exec(
			$coverage_env . escapeshellarg( PHP_BINARY ) . ' -d pcov.enabled=1 -d pcov.directory=' . escapeshellarg( dirname( __DIR__, 2 ) ) . ' '
			. escapeshellarg( dirname( __DIR__ ) . '/fixtures/license-gate-handler-runner.php' ) . ' '
			. escapeshellarg( json_encode( $scenario ) ) . ' 2>/dev/null'
		);
		$this->merge_subprocess_coverage();
		$pos = strrpos( (string) $json, '__RESULT__' );
		$this->assertNotFalse( $pos, 'the runner did not print a result: ' . substr( (string) $json, 0, 500 ) );
		$result = json_decode( substr( (string) $json, $pos + strlen( '__RESULT__' ) ), true );
		$this->assertIsArray( $result, 'the runner result is not valid JSON' );
		return $result;
	}

	/**
	 * Merges the raw pcov dumps from the subprocess runs into the
	 * active coverage report.
	 *
	 * @since 4.0.0
	 */
	private function merge_subprocess_coverage(): void {
		$coverage = \PHPUnit\Runner\CodeCoverage::instance();
		if ( ! $coverage->isActive() || ! is_dir( self::COVERAGE_DIR ) ) {
			return;
		}
		$plugin_dir = dirname( __DIR__, 2 ) . '/includes/';
		foreach ( glob( self::COVERAGE_DIR . '/pcov-*.json' ) ?: array() as $file ) {
			$raw = json_decode( (string) file_get_contents( $file ), true );
			unlink( $file );
			if ( empty( $raw ) ) {
				continue;
			}
			/**
			 * Keep only the lines the subprocess actually executed and
			 * only for plugin files: the raw dump marks every other
			 * line as -1 (not executed) and merging those entries
			 * would paint the whole file as uncovered.
			 *
			 * @since 4.0.0
			 */
			$filtered = array();
			foreach ( $raw as $path => $lines ) {
				if ( ! str_starts_with( (string) $path, $plugin_dir ) ) {
					continue;
				}
				$executed = array_filter( $lines, fn( $count ) => $count > 0 );
				if ( $executed ) {
					$filtered[ $path ] = $executed;
				}
			}
			if ( empty( $filtered ) ) {
				continue;
			}
			$coverage->codeCoverage()->append(
				\SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::fromXdebugWithoutPathCoverage( $filtered ),
				'license-gate-subprocess'
			);
		}
	}

	private function valid_license_option(): array {
		return array(
			'key'     => 'ABC-123',
			'license' => array(
				'result'     => array( 'valid' => 'yes' ),
				'checked_at' => time(),
			),
		);
	}

	/** handle_save_key(): the capability gate. */
	public function test_save_key_requires_capability(): void {
		$result = $this->run_scenario(
			array(
				'mode' => 'save',
				'caps' => false,
				'post' => array( 'slug' => 'omnibus', 'license_key' => 'K' ),
			)
		);
		$this->assertNotNull( $result['wp_die'], 'the handler died' );
		$this->assertStringContainsString( 'permission', $result['wp_die'], 'the permission message' );
	}

	/** handle_save_key(): an empty slug redirects without saving. */
	public function test_save_key_without_slug_redirects(): void {
		$result = $this->run_scenario(
			array(
				'mode' => 'save',
				'caps' => true,
				'post' => array( 'license_key' => 'K' ),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertSame( self::LICENSES_URL, $result['redirect'], 'the bare licenses URL' );
	}

	/** handle_save_key(): an unknown slug still redirects back. */
	public function test_save_key_with_unknown_slug_redirects(): void {
		$result = $this->run_scenario(
			array(
				'mode' => 'save',
				'caps' => true,
				'post' => array( 'slug' => 'nope', 'license_key' => '' ),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'deleted=nope', $result['redirect'], 'the removal notice for the unknown slug' );
		$this->assertStringContainsString( '#nope', $result['redirect'], 'the slug anchor' );
	}

	/** handle_save_key(): a known slug saves the key, checks it and reports saved. */
	public function test_save_key_saves_and_checks(): void {
		$result = $this->run_scenario(
			array(
				'mode'   => 'save',
				'caps'   => true,
				'post'   => array( 'slug' => 'omnibus', 'license_key' => 'abc-123' ),
				'remote' => array( 'code' => 200, 'body' => '{"valid":"yes","expiry_date":"2030-01-01"}' ),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'saved=1', $result['redirect'], 'the saved notice' );
		$this->assertStringContainsString( '#omnibus', $result['redirect'], 'the slug anchor' );

		// The stored key is normalized and the check result cached.
		$data = $result['options'][ self::OPTION ];
		$this->assertSame( 'ABC-123', $data['key'], 'the normalized key' );
		$this->assertSame( 'yes', $data['license']['result']['valid'], 'the fresh check result' );
	}

	/** handle_save_key(): an empty key removes the license without a check. */
	public function test_save_key_empty_removes_without_check(): void {
		$result = $this->run_scenario(
			array(
				'mode'   => 'save',
				'caps'   => true,
				'post'   => array( 'slug' => 'omnibus', 'license_key' => '' ),
				'remote' => array( 'code' => 200, 'body' => '{"valid":"yes"}' ),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'deleted=omnibus', $result['redirect'], 'the removal notice' );
		$this->assertSame( '', $result['options'][ self::OPTION ]['key'], 'the key was removed' );
		$this->assertArrayNotHasKey( 'result', $result['options'][ self::OPTION ]['license'] ?? array(), 'no check was performed' );
	}

	/** handle_save_key(): rows for other slugs are skipped in the loop. */
	public function test_save_key_skips_rows_for_other_slugs(): void {
		$result = $this->run_scenario(
			array(
				'mode'   => 'save',
				'caps'   => true,
				'post'   => array( 'slug' => 'omnibus', 'license_key' => 'abc-123' ),
				'remote' => array( 'code' => 200, 'body' => '{"valid":"yes"}' ),
				'rows'   => array(
					array( 'slug' => 'other-product', 'name' => 'Other Product' ),
				),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'saved=1', $result['redirect'], 'the saved notice' );
		$this->assertSame( 'ABC-123', $result['options'][ self::OPTION ]['key'], 'the key was saved by the instance' );
	}

	/**
	 * handle_save_key(): a row with its own save callback handles the
	 * key and the instance is not involved.
	 *
	 * @since 4.0.0
	 */
	public function test_save_key_row_save_callback(): void {
		$result = $this->run_scenario(
			array(
				'mode'     => 'save',
				'caps'     => true,
				'post'     => array( 'slug' => 'other-product', 'license_key' => 'k-99' ),
				'remote'   => array( 'code' => 200, 'body' => '{"valid":"yes"}' ),
				'row_save' => array(
					'slug'   => 'other-product',
					'target' => 'iwl_row_saved',
				),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'saved=1', $result['redirect'], 'the saved notice' );
		$this->assertSame( 'k-99', $result['options']['iwl_row_saved'], 'the row callback received the key' );
		$this->assertNull( $result['options'][ self::OPTION ], 'the instance was not touched' );
	}

	/** handle_update_to_pro(): the capability gate. */
	public function test_update_to_pro_requires_capability(): void {
		$result = $this->run_scenario(
			array(
				'mode' => 'update',
				'caps' => false,
				'get'  => array( 'slug' => 'omnibus' ),
			)
		);
		$this->assertNotNull( $result['wp_die'], 'the handler died' );
		$this->assertStringContainsString( 'not allowed', $result['wp_die'], 'the refusal message' );
	}

	/** handle_update_to_pro(): an unknown slug redirects with no-instance. */
	public function test_update_to_pro_without_instance(): void {
		$result = $this->run_scenario(
			array(
				'mode' => 'update',
				'caps' => true,
				'get'  => array( 'slug' => 'nope' ),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'iwlg-update=no-instance', $result['redirect'], 'the no-instance notice' );
	}

	/** handle_update_to_pro(): no plugin installed redirects with no-plugin. */
	public function test_update_to_pro_without_plugin(): void {
		$result = $this->run_scenario(
			array(
				'mode' => 'update',
				'caps' => true,
				'get'  => array( 'slug' => 'omnibus' ),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'iwlg-update=no-plugin', $result['redirect'], 'the no-plugin notice' );
	}

	/** The redirect with both encoding passes undone, for readable assertions. */
	private function redirect_text( array $result ): string {
		return urldecode( urldecode( (string) $result['redirect'] ) );
	}

	/** handle_update_to_pro(): an invalid license redirects with the registration hint. */
	public function test_update_to_pro_without_valid_license(): void {
		$result = $this->run_scenario(
			array(
				'mode'   => 'update',
				'caps'   => true,
				'get'    => array( 'slug' => 'omnibus' ),
				'plugins' => array( 'omnibus/omnibus.php' => array( 'Name' => 'Omnibus' ) ),
				'remote' => array( 'code' => 200, 'body' => '{"valid":"no"}' ),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'iwlg-update=', $result['redirect'], 'the failure notice' );
		$this->assertStringContainsString( 'not registered on this license', $this->redirect_text( $result ), 'the registration hint' );
	}

	/** handle_update_to_pro(): a valid license plus a broken filesystem. */
	public function test_update_to_pro_filesystem_failure_seeded(): void {
		$result = $this->run_scenario(
			array(
				'mode'    => 'update',
				'caps'    => true,
				'get'     => array( 'slug' => 'omnibus' ),
				'plugins' => array( 'omnibus/omnibus.php' => array( 'Name' => 'Omnibus' ) ),
				'fs_ok'   => false,
				'option'  => self::valid_license_option_placeholder(),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'iwlg-update=', $result['redirect'], 'the failure notice' );
		$this->assertStringContainsString( 'filesystem', $this->redirect_text( $result ), 'the filesystem message' );
	}

	private static function valid_license_option_placeholder(): array {
		return array(
			'key'     => 'ABC-123',
			'license' => array(
				'result'     => array( 'valid' => 'yes' ),
				'checked_at' => 0,
			),
		);
	}

	/** handle_update_to_pro(): a read-only plugin directory. */
	public function test_update_to_pro_readonly_directory(): void {
		$result = $this->run_scenario(
			array(
				'mode'        => 'update',
				'caps'        => true,
				'get'         => array( 'slug' => 'omnibus' ),
				'plugins'     => array( 'omnibus/omnibus.php' => array( 'Name' => 'Omnibus' ) ),
				'fs_writable' => false,
				'option'      => self::valid_license_option_placeholder(),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'not writable by the web server', $this->redirect_text( $result ), 'the permissions message' );
	}

	/** handle_update_to_pro(): an upgrader failure string redirects with the message. */
	public function test_update_to_pro_upgrader_string_failure(): void {
		$result = $this->run_scenario(
			array(
				'mode'            => 'update',
				'caps'            => true,
				'get'             => array( 'slug' => 'omnibus' ),
				'plugins'         => array( 'omnibus/omnibus.php' => array( 'Name' => 'Omnibus' ) ),
				'upgrader_result' => 'download_failed',
				'option'          => self::valid_license_option_placeholder(),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'download_failed', $result['redirect'], 'the upgrader failure' );
	}

	/** handle_update_to_pro(): an unknown upgrader result gets the fallback message. */
	public function test_update_to_pro_upgrader_unknown_failure(): void {
		$result = $this->run_scenario(
			array(
				'mode'            => 'update',
				'caps'            => true,
				'get'             => array( 'slug' => 'omnibus' ),
				'plugins'         => array( 'omnibus/omnibus.php' => array( 'Name' => 'Omnibus' ) ),
				'upgrader_result' => false,
				'option'          => self::valid_license_option_placeholder(),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'Unknown', $result['redirect'], 'the fallback message' );
	}

	/** handle_update_to_pro(): a WP_Error result and skin errors both land in the redirect. */
	public function test_update_to_pro_upgrader_error_and_skin_errors(): void {
		$result = $this->run_scenario(
			array(
				'mode'                 => 'update',
				'caps'                 => true,
				'get'                  => array( 'slug' => 'omnibus' ),
				'plugins'              => array( 'omnibus/omnibus.php' => array( 'Name' => 'Omnibus' ) ),
				'upgrader_result_error' => 'server said no',
				'skin_errors'          => array( 'unpack failed' ),
				'option'               => self::valid_license_option_placeholder(),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'unpack failed', $this->redirect_text( $result ), 'the skin error' );
		$this->assertStringContainsString( 'server said no', $this->redirect_text( $result ), 'the WP_Error message' );
	}

	/** handle_update_to_pro(): success redirects with iwlg-update=success. */
	public function test_update_to_pro_success(): void {
		$result = $this->run_scenario(
			array(
				'mode'            => 'update',
				'caps'            => true,
				'get'             => array( 'slug' => 'omnibus' ),
				'plugins'         => array( 'omnibus/omnibus.php' => array( 'Name' => 'Omnibus' ) ),
				// A true result is reported as "Unknown upgrader
				// result." because the failure collection treats every
				// non-array as a failure before the success check; only
				// an array result counts as success.
				'upgrader_result' => array( 'destination' => '/tmp/plugins' ),
				'option'          => self::valid_license_option_placeholder(),
			)
		);
		$this->assertNull( $result['wp_die'], 'no failure' );
		$this->assertStringContainsString( 'iwlg-update=success', $result['redirect'], 'the success notice' );
	}
}
