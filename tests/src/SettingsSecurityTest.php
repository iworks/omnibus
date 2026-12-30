<?php
/**
 * Security tests for the WooCommerce configuration fields.
 *
 * Follows the settings-options-security skill: every registered setting
 * must be saveable only through a type WooCommerce's save_fields() knows
 * how to sanitize, choice fields must declare their options (WC rejects
 * submitted values not present in the options array), checkbox defaults
 * must be strict 'yes'/'no', option IDs must be prefixed and unique, and
 * the custom field renderer must escape its output.
 *
 * The settings class lives in the v4 tree and shares the
 * iworks_omnibus_integration base class name with v3, so the tests run
 * in separate processes with OMNIBUS_TEST_VARIANT=v4.
 */

use PHPUnit\Framework\TestCase;

final class SettingsSecurityTest extends TestCase {

	/**
	 * Types WooCommerce's WC_Admin_Settings::save_fields() sanitizes by
	 * design (wc_clean / wc_bool_to_string / options-validated).
	 */
	private const SAFE_SAVEABLE_TYPES = array( 'text', 'textarea', 'checkbox', 'radio', 'select', 'number', 'password' );

	/** Structural-only types that are never saved. */
	private const STRUCTURAL_TYPES = array( 'title', 'sectionend', 'omnibus_info' );

	private $settings;

	public static function setUpBeforeClass(): void {
		// The settings class name is shared with the v3 tree; this test
		// targets the v4 file (see the bootstrap variant switch).
		putenv( 'OMNIBUS_TEST_SETTINGS_VARIANT=v4' );
	}

	protected function setUp(): void {
		// Simulate the integration's wiring: the option-name prefix filter
		// returns the plugin meta name (see class ...integration-woocommerce.php).
		add_filter(
			'iworks_omnibus_get_name',
			function () {
				return '_iwo_price_lowest';
			}
		);
		$this->settings = new iworks_omnibus_integration_woocommerce_settings();
	}

	protected function tearDown(): void {
		$GLOBALS['__test_filters'] = array();
	}

	/** All field definitions from every settings section. */
	private function allFields(): array {
		$fields = array();
		foreach (
			array(
				'get_settings_for_default_section',
				'get_settings_for_where_section',
				'get_settings_for_messages_section',
				'get_settings_for_admin_section',
				'get_settings_for_advanced_section',
				'get_settings_for_debug_section',
			) as $method_name
		) {
			$method = new ReflectionMethod( $this->settings, $method_name );
			foreach ( (array) $method->invoke( $this->settings ) as $field ) {
				$fields[] = $field;
			}
		}
		return $fields;
	}

	public function test_every_field_declares_a_known_type(): void {
		$known = array_merge( self::SAFE_SAVEABLE_TYPES, self::STRUCTURAL_TYPES );
		foreach ( $this->allFields() as $field ) {
			$this->assertArrayHasKey( 'type', $field, 'field without type: ' . wp_json_encode( $field ) );
			$this->assertContains(
				$field['type'],
				$known,
				"field type '{$field['type']}' is not covered by WooCommerce sanitization or the plugin renderer"
			);
		}
	}

	public function test_every_saveable_field_has_prefixed_unique_id(): void {
		$ids = array();
		foreach ( $this->allFields() as $field ) {
			if ( ! in_array( $field['type'], self::SAFE_SAVEABLE_TYPES, true ) ) {
				continue;
			}
			if ( empty( $field['id'] ) ) {
				// WC_Admin_Settings::save_fields() keys on the id: a field
				// without one is display-only and never saved.
				$this->assertNotContains(
					$field['type'],
					array( 'checkbox', 'radio', 'select', 'number' ),
					'stateful field without id would silently lose its value: ' . wp_json_encode( $field )
				);
				continue;
			}
			$this->assertStringStartsWith(
				'_iwo_price_lowest',
				$field['id'],
				"option id is not plugin-prefixed: {$field['id']}"
			);
			$this->assertArrayNotHasKey( $field['id'], $ids, "duplicate option id: {$field['id']}" );
			$ids[ $field['id'] ] = true;
		}
		$this->assertNotEmpty( $ids, 'no saveable fields found - settings layout changed?' );
	}

	public function test_choice_fields_define_options_allowlist(): void {
		foreach ( $this->allFields() as $field ) {
			if ( ! in_array( $field['type'], array( 'radio', 'select' ), true ) ) {
				continue;
			}
			$this->assertNotEmpty(
				(array) ( $field['options'] ?? array() ),
				"{$field['type']} field without options allowlist (WC cannot validate submitted values): " . ( $field['id'] ?? '?' )
			);
		}
	}

	public function test_choice_field_defaults_are_in_their_own_allowlist(): void {
		foreach ( $this->allFields() as $field ) {
			if ( ! in_array( $field['type'], array( 'radio', 'select' ), true ) ) {
				continue;
			}
			if ( ! isset( $field['default'] ) ) {
				continue;
			}
			$this->assertArrayHasKey(
				$field['default'],
				(array) $field['options'],
				"default '{$field['default']}' is not in the options allowlist: " . ( $field['id'] ?? '?' )
			);
		}
	}

	public static function provideCheckboxFields(): array {
		// Instance-dependent fields are collected at runtime; this provider
		// returns the checkbox ids for the strict-default assertion below.
		return array();
	}

	public function test_checkbox_defaults_are_strict_yes_or_no(): void {
		$checked = 0;
		foreach ( $this->allFields() as $field ) {
			if ( 'checkbox' !== $field['type'] || ! isset( $field['default'] ) ) {
				continue;
			}
			$this->assertContains(
				$field['default'],
				array( 'yes', 'no' ),
				"checkbox default must be 'yes' or 'no': " . ( $field['id'] ?? '?' )
			);
			$checked++;
		}
		$this->assertGreaterThan( 0, $checked, 'no checkbox defaults found - settings layout changed?' );
	}

	public function test_custom_info_renderer_escapes_output(): void {
		$hostile = array(
			'class' => '"><script>alert(1)</script>',
			'info'  => array( 'Price <b>lowest</b> {price} <script>alert(2)</script> ' ),
		);
		ob_start();
		$this->settings->omnibus_info( $hostile );
		$html = ob_get_clean();

		// The class attribute must be escaped - no raw script tag.
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&quot;&gt;&lt;script&gt;', $html );

		// Body content passes through wp_kses_post: harmless markup kept,
		// scripts removed.
		$this->assertStringNotContainsString( '<script>alert(2)</script>', $html );
		$this->assertStringContainsString( '<b>lowest</b>', $html );
		$this->assertStringContainsString( '<code>{price}</code>', $html );
	}
}
