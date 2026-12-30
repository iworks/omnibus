<?php
/**
 * Security tests: hostile ("wrong") data inserted into the price log.
 *
 * Follows the WordPress security skills (input sanitization/validation,
 * SQL injection prevention): every write path for price log data must be
 * parameterized ($wpdb->insert with a format array, or $wpdb->prepare)
 * so attacker-controlled strings can never break out of the value
 * context, and non-numeric fields must be type-coerced.
 *
 * A spy $wpdb records every call and emulates core wpdb formatting
 * semantics, so the tests assert on the SQL that would actually run.
 *
 * The v4 storage class collides in name with the v3 one (the plugin
 * loads exactly one at runtime), so these tests run in separate
 * processes with OMNIBUS_TEST_VARIANT=v4 (see tests/bootstrap.php).
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class PriceLogSecurityTest extends TestCase {

	private ?FakeWpdb $original_wpdb = null;

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	protected function setUp(): void {
		$GLOBALS['__test_meta'] = array();
		$this->original_wpdb    = $GLOBALS['wpdb'];
		$GLOBALS['wpdb']        = new SpyWpdb();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	/** Anonymous subclass to expose the protected/private log writers. */
	private function makeIntegration() {
		return new class() extends iworks_omnibus_integration {
			public function add_log_public( $data ) {
				$this->add_log( $data );
			}
		};
	}

	private function addLogViaReflection( array $data ): void {
		$integration = $this->makeIntegration();
		$method      = new ReflectionMethod( $integration, 'add_log' );
		$method->invoke( $integration, $data );
	}

	/** SQLi payloads aimed at every column of the price log table. */
	public static function provideHostileLogData(): array {
		$payload = "x'; DROP TABLE wp_iworks_omnibus;--";
		return array(
			array(
				array(
					'post_id'         => '5; DROP TABLE wp_iworks_omnibus;--',
					'product_origin'  => $payload,
					'product_type'    => 'product' . $payload,
					'user_id'         => '7 OR 1=1',
					'currency'        => 'USD' . $payload,
					'price_regular'   => '1 OR 1=1',
					'price_sale'      => '0.5 UNION SELECT * FROM wp_users--',
					'price_sale_from' => "2026-01-01';--",
				),
			),
		);
	}

	#[RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\DataProvider( 'provideHostileLogData' )]
	public function test_add_log_never_puts_payload_in_numeric_context( array $data ): void {
		$this->addLogViaReflection( $data );

		$wpdb = $GLOBALS['wpdb'];
		assert( $wpdb instanceof SpyWpdb );

		// Exactly one insert, and it must have gone through wpdb::insert
		// with a format array (parameterized), never through raw query().
		$this->assertCount( 1, $wpdb->inserts, 'price log write must use wpdb::insert()' );
		$this->assertSame(
			array(
				'post_id'         => '%d',
				'product_origin'  => '%s',
				'product_type'    => '%s',
				'price_regular'   => '%f',
				'price_sale'      => '%f',
				'price_sale_from' => '%s',
				'currency'        => '%s',
				'user_id'         => '%d',
				'source'          => '%s',
				'origin'          => '%s',
			),
			$wpdb->inserts[0]['format'],
			'insert must pass a type format array keyed by column'
		);

		$sql = $wpdb->inserts[0]['sql'];

		// Integer contexts: payload must have been coerced to a bare int.
		$this->assertMatchesRegularExpression(
			'/post_id|(?<![\'\w])5(?![\'\w])/',
			$sql
		);
		// Every single quote in the SQL must be either a value delimiter
		// or escaped: 5 %s fields => exactly 10 unescaped quotes.
		$this->assertSame(
			10,
			preg_match_all( "/(?<!\\\\)'/", $sql ),
			'unescaped quote count changed - possible context breakout: ' . $sql
		);
		// With all quoted strings removed, no SQL keyword from the payload
		// may remain outside a quoted value context.
		$outside = preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/", '', $sql );
		foreach ( array( 'DROP', 'UNION', 'SELECT', 'OR 1=1' ) as $fragment ) {
			$this->assertStringNotContainsString( $fragment, $outside );
		}

		// No raw query() with payload content may have been issued.
		foreach ( $wpdb->queries as $query ) {
			$outside_query = preg_replace( "/'(?:[^'\\\\]|\\\\.)*'/", '', $query );
			$this->assertStringNotContainsString( 'DROP TABLE', $outside_query );
		}
	}

	#[RunInSeparateProcess]
	public function test_delete_future_logs_coerces_post_id_to_int(): void {
		$this->addLogViaReflection(
			array(
				'post_id'         => '9; DROP TABLE wp_iworks_omnibus;--',
				'product_origin'  => 'woocommerce',
				'product_type'    => 'product',
				'user_id'         => 1,
				'currency'        => 'USD',
				'price_regular'   => 10.0,
				'price_sale'      => 5.0,
				'price_sale_from' => '2036-01-01 00:00:00',
			)
		);

		$wpdb = $GLOBALS['wpdb'];
		assert( $wpdb instanceof SpyWpdb );

		// A non-empty price_sale_from must trigger delete_future_logs(),
		// which uses prepare() with %d for post_id.
		$this->assertNotEmpty( $wpdb->queries, 'delete must run through query()' );
		$delete = $wpdb->queries[0];
		$this->assertStringContainsString( 'delete from', $delete );
		$this->assertStringContainsString( 'post_id = 9', $delete, 'post_id must be int-coerced by %d' );
		$this->assertStringNotContainsString( 'DROP TABLE', $delete );
	}
}
