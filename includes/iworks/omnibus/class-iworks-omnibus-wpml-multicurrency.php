<?php
/**
 * Omnibus: WPML Multilingual & Multicurrency detection.
 *
 * @package Omnibus
 * @since 4.0.0
 */

/**
 * Detects the WPML Multilingual & Multicurrency plugin and informs the
 * user about multi-currency support.
 *
 * The free (wp.org and dev free) flavor does not handle multiple
 * currencies: only the Pro version does. This class only detects the
 * WPML multi-currency setup and:
 *
 * - shows a polite admin notice on the dashboard and on
 *   WooCommerce/WPML related screens when more than one currency is
 *   configured, pointing to the Pro version;
 * - on the frontend, keeps the regular Omnibus message when the client
 *   browses in the default currency, and replaces it with an
 *   informational note for any other currency — even when log rows for
 *   that currency exist (e.g. recorded while the Pro flavor was
 *   active) — because the free version must not display
 *   multi-currency data.
 *
 * Price logging itself is not changed: the free version keeps writing
 * rows in the site's default currency only.
 *
 * @since 4.0.0
 */
class iworks_omnibus_wpml_multicurrency {

	/**
	 * Cached WPML settings.
	 *
	 * @var array|null
	 * @since 4.0.0
	 */
	private $settings = null;

	public function __construct() {
		add_action( 'admin_notices', array( $this, 'action_admin_notices' ) );
		add_action( 'woocommerce_product_options_pricing', array( $this, 'action_woocommerce_product_options_pricing' ), 5 );
		add_filter( 'iworks_omnibus_message_html', array( $this, 'filter_message_html' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Is the WPML multi-currency plugin active?
	 *
	 * Detects "WPML Multilingual & Multicurrency for WooCommerce" with
	 * the multi-currency mode switched on.
	 *
	 * @return bool
	 * @since 4.0.0
	 */
	public function is_active(): bool {
		if ( ! defined( 'WCML_VERSION' ) || ! class_exists( 'WCML_Multi_Currency' ) ) {
			return false;
		}
		$settings = $this->get_settings();
		return ! empty( $settings['enable_multi_currency'] );
	}

	/**
	 * How many currencies are configured in WPML multi-currency?
	 *
	 * @return int
	 * @since 4.0.0
	 */
	public function get_currencies_count(): int {
		$settings = $this->get_settings();
		return count( (array) ( $settings['currency_options'] ?? array() ) );
	}

	/**
	 * The store's default (base) currency.
	 *
	 * In WPML multi-currency the base currency is the WooCommerce one.
	 *
	 * @return string Currency code, or an empty string when unset.
	 * @since 4.0.0
	 */
	public function get_default_currency(): string {
		$currency = get_option( 'woocommerce_currency' );
		return is_string( $currency ) && '' !== $currency ? $currency : '';
	}

	/**
	 * The currency the client currently sees.
	 *
	 * @return string Currency code, or the default currency when it
	 *                cannot be determined.
	 * @since 4.0.0
	 */
	public function get_client_currency(): string {
		$default = $this->get_default_currency();
		if ( ! $this->is_active() ) {
			return $default;
		}
		global $woocommerce_wpml;
		if (
			isset( $woocommerce_wpml )
			&& method_exists( $woocommerce_wpml, 'get_multi_currency' )
		) {
			$multi_currency = $woocommerce_wpml->get_multi_currency();
			if (
				is_object( $multi_currency )
				&& method_exists( $multi_currency, 'get_client_currency' )
			) {
				$currency = $multi_currency->get_client_currency();
				if ( is_string( $currency ) && '' !== $currency ) {
					return $currency;
				}
			}
		}
		return $default;
	}

	/**
	 * Admin notice: multi-currency is configured, Pro handles it.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_notices() {
		if ( ! $this->should_show_notice() ) {
			return;
		}
		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			$this->get_notice_message_html()
		);
	}

	/**
	 * Inline notice on the product edit screen, rendered just before
	 * the WPML "Custom prices" block (WCML hooks the same action with
	 * the default priority).
	 *
	 * @since 4.0.0
	 */
	public function action_woocommerce_product_options_pricing() {
		$screen = get_current_screen();
		if (
			! is_object( $screen )
			|| ! isset( $screen->base, $screen->post_type )
			|| 'post' !== $screen->base
			|| 'product' !== $screen->post_type
		) {
			return;
		}
		if ( ! $this->is_active() || 1 >= $this->get_currencies_count() ) {
			return;
		}
		printf(
			'<div class="notice notice-info inline"><p>%s</p></div>',
			$this->get_notice_message_html()
		);
	}

	/**
	 * Is a license key saved and confirmed valid by the license server?
	 *
	 * @return bool
	 * @since 4.0.0
	 */
	private function has_valid_license_key(): bool {
		if ( ! class_exists( 'iworks_license_gate_client' ) ) {
			return false;
		}
		$client = iworks_license_gate_client::get_instance(
			array(
				'slug' => 'omnibus',
			)
		);
		if ( '' === $client->get_license_key() ) {
			return false;
		}
		$status = $client->get_license_status();
		$result = is_array( $status ) ? ( $status['result'] ?? array() ) : array();
		return 'yes' === ( $result['valid'] ?? '' );
	}

	/**
	 * The notice message with the Pro link.
	 *
	 * @return string
	 * @since 4.0.0
	 */
	private function get_notice_message_html(): string {
		/**
		 * A license key is filled and valid: the install will become Pro
		 * as soon as it updates. Ask for the update only.
		 */
		if ( $this->has_valid_license_key() ) {
			return sprintf(
				'%s <a href="%s" style="color:#d63638;font-weight:600;">%s</a>',
				esc_html__( 'Update your Omnibus to the Pro version.', 'omnibus' ),
				esc_url( admin_url( 'options-general.php?page=iworks-licenses' ) ),
				esc_html__( 'Update to Pro →', 'omnibus' )
			);
		}
		$message = sprintf(
			esc_html(
				/* translators: 1: number of configured currencies, 2: default currency code. */
				__(
					'We noticed you use WPML Multilingual & Multicurrency with %1$d currencies (default: %2$s). This version of the Omnibus plugin records the price history in the default currency only. If you would like to keep the price history for every currency, the Pro version will happily do that for you.',
					'omnibus'
				)
			),
			$this->get_currencies_count(),
			esc_html( $this->get_default_currency() )
		);
		$link = sprintf(
			' <a href="%1$s" target="_blank" rel="noopener">%2$s</a>',
			esc_url( 'https://premium.iworks.pl/product/omnibus-pro/' ),
			esc_html__( 'Omnibus Pro →', 'omnibus' )
		);
		/**
		 * Already have a license? Point to the local license screen:
		 * entering the key and updating switches the install to Pro.
		 */
		$update_link = sprintf(
			' %s <a href="%s">%s</a>',
			esc_html__( 'or', 'omnibus' ),
			esc_url( admin_url( 'options-general.php?page=iworks-licenses' ) ),
			esc_html__( 'enter your license key and update to Pro →', 'omnibus' )
		);
		return $message . $link . $update_link;
	}

	/**
	 * Should the admin notice be shown on this screen?
	 *
	 * Dashboard and WooCommerce/WPML related screens only.
	 *
	 * @return bool
	 * @since 4.0.0
	 */
	private function should_show_notice(): bool {
		/**
		 * One-month grace period after activation, same as the
		 * "update to Pro" notice: a fresh install should not be
		 * nagged right away.
		 *
		 * @since 4.0.0
		 */
		if ( isset( $GLOBALS['iworks_omnibus'] ) && ! $GLOBALS['iworks_omnibus']->is_one_month_after_activation() ) {
			return false;
		}
		if ( ! $this->is_active() || 1 >= $this->get_currencies_count() ) {
			return false;
		}
		$screen = get_current_screen();
		if ( ! is_object( $screen ) || ! isset( $screen->base ) ) {
			return false;
		}
		if ( 'dashboard' === $screen->base ) {
			return true;
		}
		/**
		 * Never on a single product edit screen - the editor is busy
		 * enough already.
		 */
		if ( 'post' === $screen->base ) {
			return false;
		}
		if ( isset( $screen->post_type ) && in_array( $screen->post_type, array( 'product', 'shop_order' ), true ) ) {
			return true;
		}
		$screen_id = isset( $screen->id ) ? (string) $screen->id : '';
		foreach ( array( 'woocommerce', 'wcml', 'sitepress', 'wpml', 'shop_order', 'wc-' ) as $needle ) {
			if ( false !== strpos( $screen_id, $needle ) ) {
				return true;
			}
		}
		$page = (string) filter_input( INPUT_GET, 'page' );
		if ( '' !== $page && 1 === preg_match( '/wpml|sitepress|wcml|woocommerce|wc-/i', $page ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Frontend: only show the Omnibus message in the default currency.
	 *
	 * The regular message is kept when the client browses in the
	 * default currency. For any other currency the message is replaced
	 * with an informational note — even when log rows for that currency
	 * exist, because the free version must not display multi-currency
	 * data.
	 *
	 * @param string   $message_html The rendered Omnibus message.
	 * @param int|null $post_id      Product (or variation) post ID.
	 * @return string
	 * @since 4.0.0
	 */
	public function filter_message_html( $message_html, $post_id = null ) {
		if ( ! $this->is_active() || 1 >= $this->get_currencies_count() ) {
			return $message_html;
		}
		$client  = $this->get_client_currency();
		$default = $this->get_default_currency();
		if ( '' === $client || $client === $default ) {
			return $message_html;
		}
		return sprintf(
			'<span class="iworks-omnibus" data-iwo-version="%1$s">%2$s</span>',
			esc_attr( $this->get_version() ),
			esc_html__(
				'The lowest price information is available in the store default currency. Data for this currency is currently not available.',
				'omnibus'
			)
		);
	}

	/**
	 * The plugin version, read from the main plugin file header data.
	 *
	 * @return string
	 * @since 4.0.0
	 */
	private function get_version(): string {
		$version = get_file_data(
			$this->get_plugin_file(),
			array( 'Version' => 'Version' ),
			'plugin'
		);
		return isset( $version['Version'] ) ? (string) $version['Version'] : '';
	}

	/**
	 * Path to the main plugin file.
	 *
	 * @return string
	 * @since 4.0.0
	 */
	private function get_plugin_file(): string {
		return dirname( __DIR__, 2 ) . '/omnibus.php';
	}

	/**
	 * Cached WPML settings.
	 *
	 * @return array
	 * @since 4.0.0
	 */
	private function get_settings(): array {
		if ( null === $this->settings ) {
			global $woocommerce_wpml;
			$this->settings = ( isset( $woocommerce_wpml ) && method_exists( $woocommerce_wpml, 'get_settings' ) )
				? (array) $woocommerce_wpml->get_settings()
				: array();
		}
		return $this->settings;
	}
}
