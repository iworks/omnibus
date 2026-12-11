<?php
/**
 * Security tests for the omnibus_price_message shortcode.
 *
 * Follows the shortcode-block-security skill: attribute values are
 * untrusted input. A hostile `id` must never crash the renderer, leak
 * another product's price data, or inject markup; the message output must
 * be escaped; and unpublished products must not have their prices shown.
 *
 * The woocommerce integration class shares its name between the v3 and v4
 * trees, so the tests run in separate processes with OMNIBUS_TEST_VARIANT=v4
 * (the storage path the site actually uses).
 */

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ShortcodeSecurityTest extends TestCase {

	public static function setUpBeforeClass(): void {
		putenv( 'OMNIBUS_TEST_VARIANT=v4' );
	}

	public static function tearDownAfterClass(): void {
		// setUpBeforeClass runs in the parent process; restore the default
		// so later main-process/separate-process suites get the v3 variant.
		putenv( 'OMNIBUS_TEST_VARIANT=v3' );
	}

	private $integration;

	/** Integration with a controllable lowest-price source. */
	private function integration( $lowest = array( 'price_sale' => '18.00' ) ): object {
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_options'] = array();
		update_option( '_iwo_price_lowest_default', 'yes' );
		update_option( '_iwo_price_lowest_on_sale', 'no' );
		return new class( $lowest ) extends iworks_omnibus_integration_woocommerce {
			public static $lowest;
			public function __construct( $lowest ) {
				self::$lowest = $lowest;
				parent::__construct();
			}
			protected function get_lowest_price_by_post_id( $post_id, $sale_price ) {
				return self::$lowest;
			}
		};
	}

	private function registerProduct( $id, $regular = '25.00', $sale = '18.00', $on_sale = true ) {
		$GLOBALS['__test_products'][ $id ] = new FakeProduct( $id, $regular, $sale, $on_sale );
	}

	protected function tearDown(): void {
		$GLOBALS['__test_filters']  = array();
		$GLOBALS['__test_options']  = array();
		$GLOBALS['__test_products'] = array();
	}

	#[RunInSeparateProcess]
	public function test_hostile_id_values_never_leak_or_inject(): void {
		$integration = $this->integration();
		foreach ( array( '1 OR 1=1', '<script>alert(1)</script>', '-1', '0', 'abc', '999999' ) as $hostile ) {
			$out = $integration->shortcode( array( 'id' => $hostile ) );
			$this->assertStringNotContainsString( '<script', (string) $out, "unescaped output for id: {$hostile}" );
			$this->assertStringNotContainsString( 'woocommerce-Price-amount', (string) $out, "price rendered for hostile id: {$hostile}" );
		}
	}

	#[RunInSeparateProcess]
	public function test_array_id_does_not_fatal_or_render(): void {
		$integration = $this->integration();
		$out         = $integration->shortcode( array( 'id' => array( 'evil' => 'x' ) ) );
		$this->assertStringNotContainsString( 'woocommerce-Price-amount', (string) $out );
	}

	#[RunInSeparateProcess]
	public function test_unknown_product_renders_nothing_sensitive(): void {
		$integration = $this->integration();
		$out         = $integration->shortcode( array( 'id' => 424242 ) );
		$this->assertSame( '', (string) $out );
	}

	#[RunInSeparateProcess]
	public function test_message_output_is_escaped_when_price_data_is_hostile(): void {
		// The lowest price value comes from the database; a hostile string
		// must not survive as raw markup in the rendered message.
		$integration = $this->integration( array( 'price_sale' => '"><script>alert(1)</script>' ) );
		$this->registerProduct( 7 );
		$out = $integration->shortcode( array( 'id' => 7 ) );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', (string) $out );
	}

	#[RunInSeparateProcess]
	public function test_custom_message_option_is_kses_sanitized(): void {
		// The message template is an admin-configurable option; even so it
		// must never carry an active <script> into the page.
		$integration = $this->integration();
		update_option( '_iwo_price_lowest_message_settings', 'custom' );
		update_option( '_iwo_price_lowest_message', '<b>Lowest</b> price: {price}<script>alert(2)</script>' );
		$this->registerProduct( 7 );
		$out = $integration->shortcode( array( 'id' => 7 ) );
		$this->assertStringNotContainsString( '<script>alert(2)</script>', (string) $out );
		$this->assertStringContainsString( '<b>Lowest</b>', (string) $out, 'benign markup from the option must be preserved' );
		$this->assertStringContainsString( '18.00', (string) $out );
	}

	#[RunInSeparateProcess]
	public function test_product_not_on_sale_shows_nothing_in_on_sale_mode(): void {
		$integration = $this->integration();
		update_option( '_iwo_price_lowest_on_sale', 'yes' );
		$this->registerProduct( 9, '25.00', '18.00', false );
		$this->assertSame( '', (string) $integration->shortcode( array( 'id' => 9 ) ) );
	}

	#[RunInSeparateProcess]
	public function test_strip_tags_attribute_strips_markup(): void {
		$integration = $this->integration();
		$this->registerProduct( 7 );
		$out = $integration->shortcode(
			array(
				'id'         => 7,
				'strip_tags' => 'yes',
			)
		);
		$this->assertSame( wp_strip_all_tags( $out ), $out, 'strip_tags=yes must produce tag-free output' );
	}
}
