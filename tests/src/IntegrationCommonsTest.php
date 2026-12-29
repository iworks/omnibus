<?php

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Tests for the v4 commons integration: the shutdown cleanup of older
 * records driven by the configuration filter.
 *
 * @since 4.0.0
 */
class IntegrationCommonsTest extends TestCase {

	private $wpdb;

	protected function setUp(): void {
		$this->wpdb          = new SpyWpdb();
		$GLOBALS['wpdb']     = $this->wpdb;
		unset( $GLOBALS['__test_filters'] );
		$GLOBALS['__test_doing_actions'] = array();
		$GLOBALS['__test_wp_query_next_posts'] = array();
	}

	/**
	 * An instance without the constructor side effects; the shutdown
	 * hook is invoked directly.
	 *
	 * @since 4.0.0
	 */
	private function make_commons() {
		$ref = new ReflectionClass( 'iworks_omnibus_integration_commons' );
		return $ref->newInstanceWithoutConstructor();
	}

	/**
	 * No configuration: nothing is deleted.
	 *
	 * @since 4.0.0
	 */
	public function test_no_configuration_deletes_nothing(): void {
		$this->make_commons()->action_shutdown_maybe_delete_older_records();
		$deletes = array_filter(
			$this->wpdb->queries,
			fn( $sql ) => false !== strpos( $sql, 'delete from' )
		);
		$this->assertSame( array(), $deletes, 'no delete without configuration' );
	}

	/**
	 * The configuration drives one delete per origin, clamped to at
	 * least one year.
	 *
	 * @since 4.0.0
	 */
	public function test_configuration_drives_deletes(): void {
		add_filter(
			'iworks/omnibus/action/delete_older_records/configuration',
			fn() => array(
				array(
					'product_origin' => 'woocommerce',
					'delete_years'   => 2,
				),
				array(
					'product_origin' => 'learnpress',
					'delete_years'   => 0,
				),
			)
		);
		$this->make_commons()->action_shutdown_maybe_delete_older_records();
		$sql = implode( "\n", $this->wpdb->queries );
		$this->assertStringContainsString( "product_origin = 'woocommerce' and price_sale_from < ( current_date - interval 2 year )", $sql, 'the configured origin deletes its records' );
		$this->assertStringContainsString( "product_origin = 'learnpress' and price_sale_from < ( current_date - interval 1 year )", $sql, 'the years are clamped to at least one' );
	}

	/**
	 * The AJAX guard: nothing is deleted during an AJAX request.
	 * Runs in a separate process because DOING_AJAX, once defined,
	 * cannot be undefined.
	 *
	 * @since 4.0.0
	 */
	#[RunInSeparateProcess]
	public function test_no_deletes_during_ajax(): void {
		$GLOBALS['__test_doing_actions'] = array();
		add_filter(
			'iworks/omnibus/action/delete_older_records/configuration',
			fn() => array(
				array(
					'product_origin' => 'woocommerce',
					'delete_years'   => 2,
				),
			)
		);
		define( 'DOING_AJAX', true );
		$this->make_commons()->action_shutdown_maybe_delete_older_records();
		$deletes = array_filter(
			$this->wpdb->queries,
			fn( $sql ) => false !== strpos( $sql, 'delete from' )
		);
		$this->assertSame( array(), $deletes, 'no delete during AJAX' );
	}

	/**
	 * The before/after actions fire around the deletes.
	 *
	 * @since 4.0.0
	 */
	public function test_before_and_after_actions_fire(): void {
		add_filter(
			'iworks/omnibus/action/delete_older_records/configuration',
			fn() => array(
				array(
					'product_origin' => 'woocommerce',
					'delete_years'   => 1,
				),
			)
		);
		$this->make_commons()->action_shutdown_maybe_delete_older_records();
		$this->assertArrayHasKey( 'iworks/omnibus/action/before/delete_older_records', $GLOBALS['__test_doing_actions'] );
		$this->assertArrayHasKey( 'iworks/omnibus/action/before/delete_older_records/woocommerce', $GLOBALS['__test_doing_actions'] );
		$this->assertArrayHasKey( 'iworks/omnibus/action/after/delete_older_records/woocommerce', $GLOBALS['__test_doing_actions'] );
		$this->assertArrayHasKey( 'iworks/omnibus/action/after/delete_older_records', $GLOBALS['__test_doing_actions'] );
	}
}
