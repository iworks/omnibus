<?php
/**
 * Subprocess driver for the license-gate admin handlers.
 *
 * The admin_post handlers end in exit() after their redirects, which
 * would kill the PHPUnit process, so the exit paths run here: a
 * scenario JSON arrives in $argv[1], the handler is invoked, and a
 * shutdown function prints the captured redirect and any wp_die
 * failure as a __RESULT__ JSON line.
 *
 * Test-only; not part of the plugin.
 *
 * @since 4.0.0
 */

$scenario = json_decode( $argv[1] ?? '{}', true );

// Coverage collection must start before anything (the bootstrap and
// the plugin file) is loaded, or those lines are never recorded.
$coverage_dir = getenv( 'OMNIBUS_COVERAGE_DIR' );
if ( $coverage_dir && function_exists( 'pcov\\start' ) ) {
	pcov\start();
}

require dirname( __DIR__, 2 ) . '/tests/bootstrap.php';
require_once ABSPATH . 'includes/iworks/class-iworks-license-gate-client.php';

$_POST = $scenario['post'] ?? array();
$_GET  = $scenario['get'] ?? array();

$GLOBALS['__test_caps']['manage_options'] = ! empty( $scenario['caps'] );
$GLOBALS['__test_remote_response']        = $scenario['remote'] ?? array( 'code' => 200, 'body' => '{}' );
$GLOBALS['__test_plugins_list']           = $scenario['plugins'] ?? array();
$GLOBALS['__test_wp_filesystem_ok']        = $scenario['fs_ok'] ?? true;
$GLOBALS['__test_wp_filesystem_writable']  = $scenario['fs_writable'] ?? true;
$GLOBALS['__test_upgrader_result']         = $scenario['upgrader_result'] ?? true;
if ( isset( $scenario['skin_errors'] ) ) {
	$skin_errors = new WP_Error();
	foreach ( $scenario['skin_errors'] as $message ) {
		$skin_errors->add( 'skin', $message );
	}
	$GLOBALS['__test_skin_errors'] = $skin_errors;
}
if ( isset( $scenario['option'] ) ) {
	$GLOBALS['__test_options'][ 'iwl_' . ( $scenario['slug'] ?? 'omnibus' ) ] = $scenario['option'];
}
// Rows for the "iWorks Licenses" list, as other plugins would
// provide them via the filter. A "row_save" key defines a row with
// its own save callback that records the key in an option (closures
// cannot travel through the scenario JSON).
if ( isset( $scenario['rows'] ) ) {
	$GLOBALS['__test_filters']['iworks/license-gate/licenses'][] = array(
		'callback' => static fn( $value ) => array_merge( $value, $scenario['rows'] ),
	);
}
if ( isset( $scenario['row_save'] ) ) {
	$GLOBALS['__test_filters']['iworks/license-gate/licenses'][] = array(
		'callback' => static function ( $value ) use ( $scenario ) {
			$value[] = array(
				'slug' => $scenario['row_save']['slug'],
				'name' => 'Row Product',
				'save' => static function ( $key ) use ( $scenario ) {
					$GLOBALS['__test_options'][ $scenario['row_save']['target'] ] = $key;
				},
			);
			return $value;
		},
	);
}
if ( isset( $scenario['upgrader_result_error'] ) ) {
	$GLOBALS['__test_upgrader_result'] = new WP_Error( 'up', $scenario['upgrader_result_error'] );
}

if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', sys_get_temp_dir() . '/omnibus-test-plugin-dir' );
}

// The handler requires the wp-admin includes; write test-only stubs on
// demand (the directory is gitignored, see DbTest).
foreach ( array( 'file.php', 'misc.php', 'class-wp-upgrader.php', 'plugin.php' ) as $stub ) {
	$file = ABSPATH . 'wp-admin/includes/' . $stub;
	if ( ! is_file( $file ) ) {
		mkdir( dirname( $file ), 0777, true );
		file_put_contents( $file, "<?php defined( 'ABSPATH' ) || exit;\n" );
	}
}

$slug    = $scenario['slug'] ?? 'omnibus';
$version = $scenario['version'] ?? '1.2.3';
$url     = $scenario['update_url'] ?? 'https://license.example.org';
$client  = iworks_license_gate_client::get_instance(
	array(
		'slug'       => $slug,
		'version'    => $version,
		'update_url' => $url,
	)
);

// When the parent test collects coverage, dump this process's raw
// pcov data so it can be merged back in. Collection was already
// started at the top of the script.
if ( $coverage_dir && function_exists( 'pcov\\start' ) ) {
	register_shutdown_function(
		static function () use ( $coverage_dir ) {
			pcov\stop();
			$files = pcov\waiting();
			$data  = $files ? pcov\collect( pcov\inclusive, $files ) : array();
			file_put_contents(
				$coverage_dir . '/pcov-' . uniqid( '', true ) . '.json',
				json_encode( $data )
			);
		}
	);
}

register_shutdown_function(
	static function () use ( $slug, $scenario ) {
		$option = 'iwl_' . $slug;
		$extra  = array();
		if ( isset( $scenario['row_save']['target'] ) ) {
			$target                        = $scenario['row_save']['target'];
			$extra[ $target ]              = $GLOBALS['__test_options'][ $target ] ?? null;
		}
		echo '__RESULT__' . json_encode(
			array(
				'redirect' => $GLOBALS['__test_redirect'] ?? null,
				'wp_die'   => $GLOBALS['__test_wp_die'] ?? null,
				'options'  => array_merge(
					array(
						$option => $GLOBALS['__test_options'][ $option ] ?? null,
					),
					$extra
				),
			)
		);
	}
);

try {
	if ( 'update' === ( $scenario['mode'] ?? 'save' ) ) {
		$client->handle_update_to_pro();
	} else {
		$client->handle_save_key();
	}
} catch ( RuntimeException $e ) {
	// The wp_die stub.
	$GLOBALS['__test_wp_die'] = $e->getMessage();
}
