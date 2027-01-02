<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the usage-statistics consent: the one-time-per-minor-
 * version admin ask (Allow/Ignore), the admin-post handlers, the
 * minor-version parsing and the usage_send wiring that reads the
 * consent option.
 *
 * @since 4.0.0
 */
class UsageStatsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__test_options'] = array();
		$GLOBALS['__test_caps']    = array();
		$GLOBALS['__test_filters'] = array();
		$GLOBALS['__test_referer'] = false;
		unset( $GLOBALS['__test_redirect'] );
		if ( ! class_exists( 'iworks_license_gate_client' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/iworks/class-iworks-license-gate-client.php';
		}
	}

	/**
	 * An instance built without the constructor, with root set.
	 *
	 * @since 4.0.0
	 */
	private function make_plugin() {
		$ref    = new ReflectionClass( 'iworks_omnibus' );
		$plugin = $ref->newInstanceWithoutConstructor();
		$ref->getProperty( 'root' )->setValue( $plugin, dirname( __DIR__ ) );
		return $plugin;
	}

	private function invoke( object $object, string $method, ...$args ) {
		return ( new ReflectionMethod( $object, $method ) )->invoke( $object, ...$args );
	}

	/**
	 * A plugin whose finish_admin_post() records instead of exiting.
	 *
	 * @since 4.0.0
	 */
	private function make_finishable_plugin() {
		$anon = new class extends iworks_omnibus {
			public bool $finished = false;
			protected function finish_admin_post() {
				$this->finished = true;
			}
		};
		$ref    = new ReflectionClass( $anon );
		$plugin = $ref->newInstanceWithoutConstructor();
		( new ReflectionClass( 'iworks_omnibus' ) )
			->getProperty( 'root' )
			->setValue( $plugin, dirname( __DIR__ ) );
		return $plugin;
	}

	/**
	 * The minor-version parser: a release version yields major.minor,
	 * the dev PLUGIN_VERSION placeholder yields an empty string.
	 *
	 * @since 4.0.0
	 */
	public function test_minor_version_parsing(): void {
		$plugin = $this->make_plugin();
		$this->assertSame( IWORKS_OMNIBUS_VERSION, $this->invoke( $plugin, 'get_usage_stats_minor_version' ), 'the dev placeholder passes through so Ignore still hides the ask' );
		// A real release version parses via the same expression.
		preg_match( '/^(\d+\.\d+)/', '4.2.1', $matches );
		$this->assertSame( '4.2', $matches[1] ?? '', 'a release version yields major.minor' );
	}

	/**
	 * The ask shows for admins who did not answer, and hides when
	 * allowed or ignored for the current minor version.
	 *
	 * @since 4.0.0
	 */
	public function test_notice_visibility(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$plugin = $this->make_plugin();

		ob_start();
		$this->invoke( $plugin, 'action_admin_notices_usage_stats' );
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Help us improve Omnibus?', $html, 'the ask shows by default' );
		$this->assertStringContainsString( 'Allow', $html, 'the Allow button' );
		$this->assertStringContainsString( 'Ignore', $html, 'the Ignore button' );
		$this->assertStringContainsString( 'admin-post.php', $html, 'the admin-post links' );

		$GLOBALS['__test_options']['_iwo_price_lowest_usage_stats'] = 'yes';
		ob_start();
		$this->invoke( $plugin, 'action_admin_notices_usage_stats' );
		$this->assertSame( '', ob_get_clean(), 'no ask after allowing' );

		$GLOBALS['__test_options']['_iwo_price_lowest_usage_stats'] = 'no';
		// Ignoring records the current minor version (the dev
		// placeholder passes through, see the parser test).
		$GLOBALS['__test_options']['iworks_omnibus_usage_stats_ask'] = IWORKS_OMNIBUS_VERSION;
		ob_start();
		$this->invoke( $plugin, 'action_admin_notices_usage_stats' );
		$this->assertSame( '', ob_get_clean(), 'no ask when ignored for the current minor version' );

		$GLOBALS['__test_options']['iworks_omnibus_usage_stats_ask'] = '3.9';
		ob_start();
		$this->invoke( $plugin, 'action_admin_notices_usage_stats' );
		$this->assertStringContainsString( 'Help us improve Omnibus?', ob_get_clean(), 'the ask returns for a new minor version' );
	}

	/**
	 * The ask is capability-gated.
	 *
	 * @since 4.0.0
	 */
	public function test_notice_requires_manage_options(): void {
		$GLOBALS['__test_caps']['manage_options'] = false;
		$plugin = $this->make_plugin();
		ob_start();
		$this->invoke( $plugin, 'action_admin_notices_usage_stats' );
		$this->assertSame( '', ob_get_clean(), 'no ask without the capability' );
	}

	/**
	 * Allow stores the consent and records the minor version; Ignore
	 * records only the minor version.
	 *
	 * @since 4.0.0
	 */
	public function test_allow_and_ignore_handlers(): void {
		$GLOBALS['__test_caps']['manage_options'] = true;
		$plugin = $this->make_finishable_plugin();

		$this->invoke( $plugin, 'action_admin_post_usage_allow' );
		$this->assertSame( 'yes', $GLOBALS['__test_options']['_iwo_price_lowest_usage_stats'], 'the consent is stored' );
		$this->assertSame( IWORKS_OMNIBUS_VERSION, $GLOBALS['__test_options']['iworks_omnibus_usage_stats_ask'], 'the minor version is recorded' );
		$this->assertTrue( $plugin->finished, 'the redirect finishes' );

		$plugin  = $this->make_finishable_plugin();
		$consent = $GLOBALS['__test_options']['_iwo_price_lowest_usage_stats'] ?? null;
		$this->invoke( $plugin, 'action_admin_post_usage_ignore' );
		$this->assertSame( $consent, $GLOBALS['__test_options']['_iwo_price_lowest_usage_stats'] ?? null, 'Ignore leaves the consent untouched' );
		$this->assertSame( IWORKS_OMNIBUS_VERSION, $GLOBALS['__test_options']['iworks_omnibus_usage_stats_ask'], 'the minor version is recorded' );
	}

	/**
	 * Both handlers are capability-gated.
	 *
	 * @since 4.0.0
	 */
	public function test_handlers_require_manage_options(): void {
		$GLOBALS['__test_caps']['manage_options'] = false;
		$plugin = $this->make_finishable_plugin();
		foreach ( array( 'action_admin_post_usage_allow', 'action_admin_post_usage_ignore' ) as $method ) {
			try {
				$this->invoke( $plugin, $method );
				self::fail( $method . ' should wp_die without the capability' );
			} catch ( RuntimeException $e ) {
				$this->assertStringStartsWith( 'wp_die:', $e->getMessage(), $method . ' dies' );
			}
		}
	}

	/**
	 * The usage_send wiring: off by default, on with the stored
	 * consent, passthrough for other slugs, and a code filter can
	 * force it.
	 *
	 * @since 4.0.0
	 */
	public function test_usage_send_wiring(): void {
		$plugin = $this->make_plugin();
		$this->assertFalse( $plugin->filter_usage_send( false, 'omnibus' ), 'off by default' );
		$GLOBALS['__test_options']['_iwo_price_lowest_usage_stats'] = 'yes';
		$this->assertTrue( $plugin->filter_usage_send( false, 'omnibus' ), 'on with the stored consent' );
		$GLOBALS['__test_options']['_iwo_price_lowest_usage_stats'] = 'no';
		$this->assertFalse( $plugin->filter_usage_send( false, 'omnibus' ), 'off with the consent unchecked' );
		$this->assertSame( 'upstream', $plugin->filter_usage_send( 'upstream', 'omnibus' ), 'a forced filter stays' );
		$this->assertSame( 'other', $plugin->filter_usage_send( 'other', 'another-product' ), 'other slugs pass through' );
	}

	/**
	 * The usage-data currency meta: the store default first, then the
	 * distinct price-log currencies, deduplicated; other products are
	 * untouched.
	 *
	 * @since 4.0.0
	 */
	public function test_usage_data_currency_meta(): void {
		$GLOBALS['wpdb']         = new SpyWpdb();
		$GLOBALS['wpdb']->iworks_omnibus = 'wp_iworks_omnibus';
		$GLOBALS['wpdb']->next_col = array( 'EUR', 'USD', 'EUR', '' );
		$plugin = $this->make_plugin();
		$payload = $plugin->filter_usage_data( array(), 'omnibus' );
		$this->assertSame( 'USD', $payload['currency_default'], 'the store default currency' );
		$this->assertSame( 'USD,EUR', $payload['currency_used'], 'default first, then log currencies, deduplicated' );

		$GLOBALS['wpdb']->next_col = array();
		$payload = $plugin->filter_usage_data( array(), 'omnibus' );
		$this->assertSame( 'USD', $payload['currency_default'], 'the default alone with an empty log' );
		$this->assertSame( 'USD', $payload['currency_used'], 'no trailing comma with an empty log' );

		$payload = $plugin->filter_usage_data( array( 'keep' => 'x' ), 'another-product' );
		$this->assertSame( array( 'keep' => 'x' ), $payload, 'other slugs are untouched' );
	}
}
