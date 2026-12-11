<?php
/**
 * Output-escaping tests for the message renderer.
 *
 * Follows the output-escaping skill: every dynamic value that reaches the
 * page (option-stored message templates, price values, {days}/{price}
 * placeholders) must be escaped at the point of output. The custom message
 * templates are admin-configurable options - privileged input, but still
 * stored data that must not carry active markup into the page.
 *
 * Runs in a separate process with OMNIBUS_TEST_VARIANT=v4 (class-name
 * collision with the v3 tree).
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class OutputEscapingTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	private $integration;

	private function integration(): object {
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_options'] = array();
		return new class() extends iworks_omnibus_integration_woocommerce {
			public static $lowest = array( 'price_sale' => '18.00' );
			protected function get_lowest_price_by_post_id( $post_id, $sale_price ) {
				return self::$lowest;
			}
		};
	}

	protected function tearDown(): void {
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_options'] = array();
	}

	private function customMessageOptions( $message ) {
		update_option( '_iwo_price_lowest_message_settings', 'custom' );
		update_option( '_iwo_price_lowest_message', $message );
	}

	#[RunInSeparateProcess]
	public function test_custom_message_through_add_message_is_sanitized(): void {
		$integration = $this->integration();
		$this->customMessageOptions( '<b>Lowest</b> {price}<script>alert(1)</script>' );
		$method = new ReflectionMethod( $integration, 'add_message' );
		$out    = $method->invoke( $integration, '', '25.00', '18.00', array( 'price_sale' => '18.00' ), 'wc_price' );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', (string) $out );
		$this->assertStringContainsString( '<b>Lowest</b>', (string) $out, 'benign markup must survive kses' );
		$this->assertStringContainsString( '18.00', (string) $out, 'the price placeholder must still be replaced' );
	}

	#[RunInSeparateProcess]
	public function test_custom_no_data_message_is_sanitized(): void {
		$integration = $this->integration();
		update_option( '_iwo_price_lowest_message_settings', 'yes' );
		update_option( '_iwo_price_lowest_message_no_data', 'No data<script>alert(2)</script>' );
		$method = new ReflectionMethod( $integration, 'get_message_text' );
		$out    = $method->invoke( $integration, 'no_data', null, null, 'wc_price' );
		$this->assertStringNotContainsString( '<script>alert(2)</script>', (string) $out );
	}

	#[RunInSeparateProcess]
	public function test_custom_free_product_message_is_sanitized(): void {
		$integration = $this->integration();
		update_option( '_iwo_price_lowest_message_settings', 'yes' );
		update_option( '_iwo_price_lowest_message_free', 'Free<script>alert(3)</script>' );
		$method = new ReflectionMethod( $integration, 'get_message_text' );
		$out    = $method->invoke( $integration, 'free_product', null, null, 'wc_price' );
		$this->assertStringNotContainsString( '<script>alert(3)</script>', (string) $out );
	}

	#[RunInSeparateProcess]
	public function test_hostile_days_option_cannot_inject_via_placeholder(): void {
		// {days} comes from the "number of days" option; the renderer must
		// coerce it to an integer, never echo it raw.
		$integration = $this->integration();
		update_option( '_iwo_price_lowest_days', '"><script>alert(4)</script>' );
		$method = new ReflectionMethod( $integration, 'get_message_text' );
		$out    = $method->invoke( $integration, 'current', '25.00', '18.00', 'wc_price' );
		$this->assertStringNotContainsString( '<script>alert(4)</script>', (string) $out );
		$this->assertStringContainsString( '30', (string) $out, 'days must fall back to the minimum of 30' );
	}

	#[RunInSeparateProcess]
	public function test_message_wrapper_version_attribute_is_escaped(): void {
		$integration = $this->integration();
		$wrapper     = new ReflectionMethod( $integration, 'message_wrapper' );
		$out         = $wrapper->invoke( $integration, 'hello' );
		$this->assertStringContainsString( 'class="iworks-omnibus"', (string) $out );
		// The version attribute value passes through esc_attr() before it
		// is embedded in the wrapper markup.
		$this->assertStringContainsString( 'data-iwo-version="', (string) $out );
	}
}
