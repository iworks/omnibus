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
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'filter_update_plugins' ) );
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 10, 3 );
	}

	/**
	 * Inject a license-gated update into the update-plugins transient.
	 *
	 * @since 0.1.0
	 *
	 * @param object $transient Update plugins transient.
	 * @return object
	 */
	public function filter_update_plugins( $transient ) {
		if ( empty( $transient->checked ) || ! isset( $transient->response ) ) {
			return $transient;
		}
		$plugin_file = $this->get_plugin_file();
		if ( null === $plugin_file ) {
			return $transient;
		}
		$result = $this->check_version();
		if ( is_wp_error( $result ) ) {
			return $transient;
		}
		$latest = (string) ( $result['version'] ?? '' );
		if ( '' === $latest || ! version_compare( $latest, $this->version, '>' ) ) {
			return $transient;
		}
		$transient->response[ $plugin_file ] = (object) array(
			'slug'        => $this->slug,
			'plugin'      => $plugin_file,
			'new_version' => $latest,
			'url'         => $this->update_url,
			'package'     => $this->update_url . $this->api_path( '/download' ),
		);
		unset( $transient->no_update[ $plugin_file ] );
		return $transient;
	}

	/**
	 * Provide plugin information for the "View details" dialog.
	 *
	 * @since 0.1.0
	 *
	 * @param false|object|array $result The result of the plugins_api call.
	 * @param string             $action The requested action.
	 * @param object             $args   Arguments for the call.
	 * @return false|object|array Unchanged unless the slug matches.
	 */
	public function filter_plugins_api( $result, string $action, $args ) {
		if ( 'plugin_information' !== $action || ( $args->slug ?? '' ) !== $this->slug ) {
			return $result;
		}
		$info = $this->request(
			$this->api_path( '/info' ),
			array( 'slug' => $this->slug ),
			'GET'
		);
		if ( is_wp_error( $info ) ) {
			return $result;
		}
		return (object) array(
			'name'          => $info['name'] ?? $this->slug,
			'slug'          => $this->slug,
			'version'       => $info['version'] ?? '',
			'download_link' => $this->update_url . $this->api_path( '/download' ),
			'sections'      => $info['sections'] ?? array(),
		);
	}

	/**
	 * Find the plugin file of this product within the installed plugins.
	 *
	 * @since 0.1.0
	 * @return string|null Plugin file path relative to the plugins directory.
	 */
	private function get_plugin_file(): ?string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		foreach ( $plugins as $file => $data ) {
			$dir = strtok( $file, '/' );
			if ( $this->slug === $dir ) {
				return $file;
			}
		}
		// Development checkouts may live in a suffixed directory (e.g. "slug-dev");
		// fall back to the Text Domain header, which carries the product slug.
		foreach ( $plugins as $file => $data ) {
			if ( $this->slug === ( $data['TextDomain'] ?? '' ) ) {
				return $file;
			}
		}
		return null;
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
			? wp_remote_get( $url, array( 'timeout' => 10 ) )
			: wp_remote_post(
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
