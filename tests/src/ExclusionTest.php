<?php
/**
 * "Wrong price" exclusion tests.
 *
 * A log row can be marked as a wrong price (typo, broken import): the
 * row stays in the history with an audit trail (who, when, note), but
 * the lowest-price lookup and the golden-rule dedup skip it.
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ExclusionTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	protected function setUp(): void {
		$GLOBALS['__test_options']  = array();
		$GLOBALS['__test_filters']  = array();
		$GLOBALS['__test_is_admin'] = true;
		$GLOBALS['__test_caps']     = array();
		$GLOBALS['__test_nonces']   = array();
		$GLOBALS['iworks_omnibus']  = $this->main();
	}

	private function integration(): object {
		return new class() extends iworks_omnibus_integration {
			public function lowest_row( $post_id, $sale_price, $currency = null ) {
				$method = new ReflectionMethod( $this, 'get_lowest_price_row' );
				return $method->invoke( $this, $post_id, $sale_price, $currency );
			}
			public function last_saved( $post_id, $currency = null ) {
				return $this->get_last_saved_prices_by_id( $post_id, $currency );
			}
		};
	}

	private function main(): iworks_omnibus {
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/class-iworks-omnibus.php';
		return new class() extends iworks_omnibus {
			protected function get_post_int( $name ) {
				if ( ! isset( $_POST[ $name ] ) || is_array( $_POST[ $name ] ) ) {
					return null;
				}
				$value = $_POST[ $name ];
				return is_numeric( $value ) ? intval( $value ) : false;
			}
			protected function get_post_var( $name ) {
				return $_POST[ $name ] ?? null;
			}
		};
	}

	private function post( array $data ): void {
		foreach ( $data as $key => $value ) {
			$_POST[ $key ] = $value;
		}
	}

	/** Lowest-price lookup must skip excluded rows. */
	#[RunInSeparateProcess]
	public function test_lowest_price_query_skips_excluded_rows(): void {
		$GLOBALS['wpdb'] = new SpyWpdb();
		$this->integration()->lowest_row( 5284, '44' );
		$query = end( $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'excluded = 0', $query, 'the lowest-price lookup must skip excluded rows' );
	}

	/** Golden-rule dedup must compare against the last non-excluded row. */
	#[RunInSeparateProcess]
	public function test_last_saved_query_skips_excluded_rows(): void {
		$GLOBALS['wpdb'] = new SpyWpdb();
		$this->integration()->last_saved( 5284 );
		$query = end( $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'excluded = 0', $query, 'the dedup lookup must skip excluded rows' );
	}

	/** AJAX: capability check first. */
	#[RunInSeparateProcess]
	public function test_ajax_requires_manage_options(): void {
		try {
			$this->main()->action_wp_ajax_iworks_omnibus_exclude_log_row();
			$this->fail( 'expected wp_send_json_error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success );
			$this->assertSame( 403, $e->status_code );
		}
	}

	/** AJAX: nonce check. */
	#[RunInSeparateProcess]
	public function test_ajax_requires_nonce(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$this->post( array( 'omnibus_id' => 7, 'excluded' => 1 ) );
		try {
			$this->main()->action_wp_ajax_iworks_omnibus_exclude_log_row();
			$this->fail( 'expected wp_send_json_error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success );
		}
	}

	/** AJAX: wrong data rejected. */
	#[RunInSeparateProcess]
	public function test_ajax_rejects_wrong_data(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-exclude-log-row'] = 'good';
		$_REQUEST['nonce'] = 'good';
		$this->post( array( 'omnibus_id' => 0, 'excluded' => 1 ) );
		try {
			$this->main()->action_wp_ajax_iworks_omnibus_exclude_log_row();
			$this->fail( 'expected wp_send_json_error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success, 'omnibus_id = 0 must be rejected' );
		}
	}

	/** AJAX: nonexistent row rejected. */
	#[RunInSeparateProcess]
	public function test_ajax_rejects_missing_row(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-exclude-log-row'] = 'good';
		$_POST['nonce'] = 'good';
		$wpdb              = new SpyWpdb();
		$wpdb->next_var    = null;
		$GLOBALS['wpdb']   = $wpdb;
		$this->post( array( 'omnibus_id' => 999, 'excluded' => 1 ) );
		try {
			$this->main()->action_wp_ajax_iworks_omnibus_exclude_log_row();
			$this->fail( 'expected wp_send_json_error' );
		} catch ( SendJsonException $e ) {
			$this->assertFalse( $e->success, 'a nonexistent row must be rejected' );
		}
	}

	/** AJAX: happy path flags the row with the audit trail. */
	#[RunInSeparateProcess]
	public function test_ajax_excludes_row_with_audit_trail(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$GLOBALS['__test_nonces']['omnibus-exclude-log-row'] = 'good';
		$_POST['nonce'] = 'good';
		$wpdb              = new SpyWpdb();
		$wpdb->next_var    = 42;
		$GLOBALS['wpdb']   = $wpdb;
		$this->post( array( 'omnibus_id' => 42, 'excluded' => 1, 'note' => 'typo 45,99 -> 4,59' ) );
		try {
			$this->main()->action_wp_ajax_iworks_omnibus_exclude_log_row();
			$this->fail( 'expected wp_send_json_success' );
		} catch ( SendJsonException $e ) {
			$this->assertTrue( $e->success );
			$this->assertSame( 42, $e->payload['omnibus_id'] );
			$this->assertSame( 1, $e->payload['excluded'] );
		}
		$update = end( $wpdb->updates );
		$this->assertSame( 1, $update['data']['excluded'], 'row must be flagged excluded' );
		$this->assertSame( 1, $update['data']['excluded_by'], 'audit trail: which user' );
		$this->assertNotEmpty( $update['data']['excluded_at'], 'audit trail: when' );
		$this->assertSame( 'typo 45,99 -> 4,59', $update['data']['note'], 'audit trail: why' );
		$this->assertSame( array( 'omnibus_id' => 42 ), $update['where'] );
	}
}
