<?php
/**
 * Client library for the iWorks License Gate server.
 *
 * A drop-in, single-class client for the iWorks License Gate server.
 * Embed it in any iWorks product to let the user save a license key,
 * check for available updates and receive license-gated updates from
 * the license server.
 *
 * Usage:
 *
 *     iworks_license_gate_client::get_instance( array(
 *         'slug'       => 'omnibus',
 *         'version'    => '1.2.3',
 *         'update_url' => 'https://premium.iworks.pl',
 *     ) );
 *
 * @package iworks_license_gate_client
 * @version 0.1.0
 */

/**
 * Bail if called directly.
 */if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The iWorks License Gate client.
 */
class iworks_license_gate_client {

	/**
	 * The single instance per product slug.
	 *
	 * @var array<string, iworks_license_gate_client>
	 */
	private static $instances = array();

	/**
	 * Product slug on the license server.
	 *
	 * @var string
	 */
	private $slug;

	/**
	 * Installed product version.
	 *
	 * @var string
	 */
	private $version;

	/**
	 * License server base URL.
	 *
	 * @var string
	 */
	private $update_url;

	/**
	 * API version segment used in server URLs.
	 *
	 * @var string
	 */
	private $api_version = 'v1';

	/**
	 * Option name used to store the license key.
	 *
	 * @var string
	 */
	private $option_name;

	/**
	 * Get (or create) the client instance for a product.
	 *
	 * @since 0.1.0
	 *
	 * @param array $args {
	 *     Client configuration.
	 *
	 *     @type string $slug       Required. Product slug on the license server.
	 *     @type string $version    Required. Installed version.
	 *     @type string $update_url Required. License server base URL.
	 * }
	 * @return self
	 */
	public static function get_instance( array $args ): self {
		$slug = isset( $args['slug'] ) ? sanitize_key( $args['slug'] ) : '';
		if ( '' === $slug || ! isset( self::$instances[ $slug ] ) ) {
			self::$instances[ $slug ] = new self( $args );
		}
		return self::$instances[ $slug ];
	}

	/**
	 * Constructor. Use get_instance() instead.
	 *
	 * @param array $args Client configuration (see get_instance()).
	 */
	private function __construct( array $args ) {
		$this->slug        = sanitize_key( $args['slug'] ?? '' );
		$this->version     = sanitize_text_field( (string) ( $args['version'] ?? '' ) );
		$this->update_url  = untrailingslashit( esc_url_raw( (string) ( $args['update_url'] ?? '' ) ) );
		$this->option_name = 'iworks_license_gate_client_key_' . $this->slug;
		if ( '' === $this->slug || '' === $this->update_url ) {
			return;
		}
		add_action( 'init', array( $this, 'action_init' ) );
	}

	/**
	 * Init hooks.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function action_init(): void {
		/**
		 * The host plugin loads the text domain ("iworks-license-gate-client")
		 * — the client itself registers no translations.
		 *
		 * TODO: hook update checks into
		 * `pre_set_site_transient_update_plugins` and `plugins_api`
		 * once the update delivery flow is finalized.
		 */
	}

	/**
	 * Get the saved license key.
	 *
	 * @since 0.1.0
	 * @return string
	 */
	public function get_license_key(): string {
		return (string) get_option( $this->option_name );
	}

	/**
	 * Save the license key.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key License key.
	 * @return void
	 */
	public function save_license_key( string $key ): void {
		update_option( $this->option_name, sanitize_text_field( strtoupper( trim( $key ) ) ) );
	}

	/**
	 * Activate the saved license key for the current site.
	 *
	 * @since 0.1.0
	 * @return array|WP_Error Decoded server response or error.
	 */
	public function activate() {
		$key = $this->get_license_key();
		if ( '' === $key ) {
			return new WP_Error( 'iworks-license-gate-client/no-key', __( 'No license key saved.', 'omnibus' ) );
		}
		return $this->request(
			$this->api_path( '/activate' ),
			array(
				'key'      => $key,
				'site_url' => home_url(),
			)
		);
	}

	/**
	 * Deactivate the site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $token Token returned by activation.
	 * @return array|WP_Error Decoded server response or error.
	 */
	public function deactivate( string $token ) {
		return $this->request(
			$this->api_path( '/deactivate' ),
			array( 'token' => $token )
		);
	}

	/**
	 * Check the latest available version of the product.
	 *
	 * @since 0.1.0
	 * @return array|WP_Error Array with version, last_update, changelog or error.
	 */
	public function check_version() {
		return $this->request(
			$this->api_path( '/version' ),
			array( 'slug' => $this->slug ),
			'GET'
		);
	}

	/**
	 * Whether an update is available.
	 *
	 * @since 0.1.0
	 * @return bool|WP_Error True when a newer version exists, false otherwise.
	 */
	public function has_update() {
		$result = $this->check_version();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$latest = (string) ( $result['version'] ?? '' );
		return '' !== $latest && version_compare( $latest, $this->version, '>' );
	}

	/**
	 * Build a full API path for the configured API version.
	 *
	 * @since 0.1.0
	 *
	 * @param string $route Route path, e.g. "/activate".
	 * @return string Path starting with /wp-json.
	 */
	private function api_path( string $route ): string {
		return '/wp-json/iworks-license-gate/' . rawurlencode( $this->api_version ) . $route;
	}

	/**
	 * Perform a request against the license server.
	 *
	 * @since 0.1.0
	 *
	 * @param string $path  API path starting with /wp-json.
	 * @param array  $body  Request body.
	 * @param string $method HTTP method.
	 * @return array|WP_Error Decoded JSON response or error.
	 */
	private function request( string $path, array $body = array(), string $method = 'POST' ) {
		$url = $this->update_url . $path;
		if ( 'GET' === $method && ! empty( $body ) ) {
			$url  = add_query_arg( array_map( 'rawurlencode', $body ), $url );
			$body = array();
		}
		$response = ( 'GET' === $method )
			? wp_safe_remote_get( $url, array( 'timeout' => 10 ) )
			: wp_safe_remote_post(
				$url,
				array(
					'timeout' => 10,
					'body'    => $body,
				)
			);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = intval( wp_remote_retrieve_response_code( $response ) );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $body ) ? (string) ( $body['message'] ?? '' ) : '';
			return new WP_Error(
				'iworks-license-gate-client/http-' . $code,
				'' !== $message ? $message : sprintf( /* translators: %d: HTTP status code */ __( 'Unexpected server response: %d.', 'omnibus' ), $code )
			);
		}
		return is_array( $body ) ? $body : array();
	}
}
