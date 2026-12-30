<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The Debug Bar panel's per-origin stats: rows counted per origin,
 * labeled through the shared origin-label helper, with the
 * "(unknown)" bucket for unattributed rows.
 *
 * @since 4.0.0
 */
class DebugBarOriginStatsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb']         = new SpyWpdb();
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_filters'] = array();
	}

	#[RunInSeparateProcess]
	public function test_origin_stats_lists_labels_and_counts(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-debug-bar-panel.php';
		$GLOBALS['wpdb']->next_results = array(
			array( 'origin' => 'woocommerce', 'rows_count' => 12 ),
			array( 'origin' => 'wp_desk', 'rows_count' => 5 ),
			array( 'origin' => null, 'rows_count' => 3 ),
		);
		$panel = new iworks_omnibus_integration_debug_bar_panel();
		$m     = new ReflectionMethod( $panel, 'show_origin_stats' );
		ob_start();
		$m->invoke( $panel );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'Price log rows by origin', $out, 'the stats block has its heading' );
		$this->assertStringContainsString( 'WooCommerce: 12', $out, 'the WooCommerce bucket is counted' );
		$this->assertStringContainsString( 'WP Desk: 5', $out, 'the WP Desk bucket is counted' );
		$this->assertStringContainsString( '(unknown): 3', $out, 'unattributed rows form the (unknown) bucket' );
		$this->assertStringContainsString( 'group by origin', $GLOBALS['wpdb']->queries[0], 'the stats query groups by origin' );
	}

	#[RunInSeparateProcess]
	public function test_origin_stats_silent_without_data(): void {
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-debug-bar-panel.php';
		$panel = new iworks_omnibus_integration_debug_bar_panel();
		$m     = new ReflectionMethod( $panel, 'show_origin_stats' );
		ob_start();
		$m->invoke( $panel );
		$this->assertSame( '', ob_get_clean(), 'no rows: no stats block' );
	}
}
