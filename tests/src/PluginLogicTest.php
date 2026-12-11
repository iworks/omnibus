<?php
/**
 * Unit tests for pure-logic methods of the plugin classes, run without a
 * WordPress installation (see tests/bootstrap.php for the stubs).
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PluginLogicTest extends TestCase {

	private iworks_omnibus $plugin;

	protected function setUp(): void {
		$this->plugin = new iworks_omnibus();
	}

	public static function providePlaceholderCounts(): array {
		return array(
			'empty array'    => array( array(), '' ),
			'one element'    => array( array( 'a' ), '%s' ),
			'three elements' => array( array( 'a', 'b', 'c' ), '%s, %s, %s' ),
		);
	}

	#[DataProvider( 'providePlaceholderCounts' )]
	public function test_build_place_holder_matches_array_size( array $input, string $expected ): void {
		$method = new ReflectionMethod( $this->plugin, 'build_place_holder' );
		$this->assertSame( $expected, $method->invoke( $this->plugin, $input ) );
	}

	public function test_v3_meta_keys_are_stable(): void {
		$method = new ReflectionMethod( $this->plugin, 'migration_v3_meta_keys_array' );
		$keys   = $method->invoke( $this->plugin );
		$this->assertContains( '_iwo_price_lowest', $keys );
		$this->assertContains( '_iwo_price_log', $keys );
		foreach ( $keys as $key ) {
			$this->assertStringStartsWith( '_iwo_', $key );
		}
	}
}

final class IntegrationLogicTest extends TestCase {

	/**
	 * The base integration class is abstract; use an anonymous subclass
	 * to reach its protected helpers.
	 */
	private function makeIntegration(): iworks_omnibus_integration {
		return new class() extends iworks_omnibus_integration {
			public function is_on_public( $value ) {
				return $this->is_on( $value );
			}
			public function get_name_public( $name = '' ) {
				return $this->get_name( $name );
			}
		};
	}

	public static function provideIsOnValues(): array {
		return array(
			'yes string' => array( 'yes', true ),
			'1 string'   => array( '1', true ),
			'no string'  => array( 'no', false ),
			'zero'       => array( 0, false ),
			'one'        => array( 1, true ),
			'true bool'  => array( true, true ),
			'false bool' => array( false, false ),
			'empty'      => array( '', false ),
			'null'       => array( null, false ),
		);
	}

	#[DataProvider( 'provideIsOnValues' )]
	public function test_is_on( $value, bool $expected ): void {
		$this->assertSame( $expected, $this->makeIntegration()->is_on_public( $value ) );
	}

	public function test_get_name_returns_meta_name_when_empty(): void {
		$this->assertSame( '_iwo_price_lowest', $this->makeIntegration()->get_name_public() );
	}

	public function test_get_name_appends_and_sanitizes_suffix(): void {
		$this->assertSame(
			'_iwo_price_lowest_days',
			$this->makeIntegration()->get_name_public( 'days' )
		);
	}
}
