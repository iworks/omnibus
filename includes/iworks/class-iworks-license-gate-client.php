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
	 * Whether the shared admin UI (settings page) was registered.
	 *
	 * @var bool
	 */
	private static $menu_registered = false;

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
		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'action_admin_menu' ) );
			add_action( 'admin_notices', array( $this, 'action_admin_notices' ) );
			add_action( 'admin_post_iworks_license_gate_save_key', array( $this, 'handle_save_key' ) );
		}
	}

	/**
	 * Register the "iWorks Licenses" settings screen.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function action_admin_menu(): void {
		if ( self::$menu_registered ) {
			return;
		}
		self::$menu_registered = true;
		add_options_page(
			__( 'iWorks Licenses', 'iworks-license-gate-client' ),
			__( 'iWorks Licenses', 'iworks-license-gate-client' ),
			'manage_options',
			'iworks-licenses',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Collect license rows from all iWorks pro plugins.
	 *
	 * The page and notice content is provided by the host plugins
	 * through the "iworks/license-gate/licenses" filter. Each row:
	 *
	 *     array(
	 *         'name'         => (string) Plugin name,
	 *         'slug'         => (string) Product slug,
	 *         'version'      => (string) Installed version,
	 *         'key'          => (string) Saved license key ('' = missing),
	 *         'valid'        => (bool|null) null = not validated yet,
	 *         'settings_url' => (string) Optional custom key-entry URL,
	 *     )
	 *
	 * @since 0.1.0
	 * @return array<int, array>
	 */
	private function get_rows(): array {
		$rows = apply_filters( 'iworks/license-gate/licenses', array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Render the "iWorks Licenses" settings screen.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rows  = $this->get_rows();
		$edit  = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$saved = isset( $_GET['saved'] ) ? sanitize_key( wp_unslash( $_GET['saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'iWorks Licenses', 'iworks-license-gate-client' ); ?></h1>
			<?php if ( '1' === $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License key saved.', 'iworks-license-gate-client' ); ?></p></div>
			<?php endif; ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Plugin', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Version', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'License key', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Action', 'iworks-license-gate-client' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No iWorks pro plugins registered.', 'iworks-license-gate-client' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$slug = isset( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
					$name = isset( $row['name'] ) && '' !== $row['name'] ? $row['name'] : $slug;
					$key  = isset( $row['key'] ) ? (string) $row['key'] : '';
					?>
					<tr id="<?php echo esc_attr( $slug ); ?>">
						<td><strong><?php echo esc_html( $name ); ?></strong></td>
						<td><?php echo esc_html( $row['version'] ?? '' ); ?></td>
						<td>
							<?php if ( '' === $key ) : ?>
								<span style="color:#b32d2e;"><?php esc_html_e( 'No license key yet — enter it to unlock updates and support.', 'iworks-license-gate-client' ); ?></span>
							<?php elseif ( false === ( $row['valid'] ?? null ) ) : ?>
								<span style="color:#b32d2e;"><?php esc_html_e( 'This license key doesn’t seem to be valid. Please double-check it.', 'iworks-license-gate-client' ); ?></span>
							<?php else : ?>
								<code><?php echo esc_html( $this->mask_key( $key ) ); ?></code>
							<?php endif; ?>
						</td>
						<td><a href="<?php echo esc_url( $this->get_edit_url( $row ) ); ?>"><?php esc_html_e( 'Enter key', 'iworks-license-gate-client' ); ?></a></td>
					</tr>
					<?php if ( $slug === $edit ) : ?>
						<tr>
							<td colspan="4">
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'iworks-license-gate-save-key' ); ?>
									<input type="hidden" name="action" value="iworks_license_gate_save_key" />
									<input type="hidden" name="slug" value="<?php echo esc_attr( $slug ); ?>" />
									<label for="iworks-license-key-<?php echo esc_attr( $slug ); ?>"><?php esc_html_e( 'License key', 'iworks-license-gate-client' ); ?></label>
									<input type="text" id="iworks-license-key-<?php echo esc_attr( $slug ); ?>" name="license_key" value="" class="regular-text" />
									<?php submit_button( __( 'Save license key', 'iworks-license-gate-client' ), 'primary', 'submit', false ); ?>
								</form>
							</td>
						</tr>
					<?php endif; ?>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Handle the license key save from the settings screen.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function handle_save_key(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to save license keys.', 'iworks-license-gate-client' ) );
		}
		check_admin_referer( 'iworks-license-gate-save-key' );
		$slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
		$key  = isset( $_POST['license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['license_key'] ) ) : '';
		$url  = admin_url( 'options-general.php?page=iworks-licenses' );
		if ( '' === $slug ) {
			wp_safe_redirect( $url );
			exit;
		}
		$handled = false;
		foreach ( $this->get_rows() as $row ) {
			if ( ( $row['slug'] ?? '' ) !== $slug ) {
				continue;
			}
			if ( isset( $row['save'] ) && is_callable( $row['save'] ) ) {
				call_user_func( $row['save'], $key );
				$handled = true;
				break;
			}
		}
		if ( ! $handled && isset( self::$instances[ $slug ] ) ) {
			self::$instances[ $slug ]->save_license_key( $key );
		}
		wp_safe_redirect(
			add_query_arg(
				array(
					'edit'  => $slug,
					'saved' => 1,
				),
				$url
			) . '#' . rawurlencode( $slug )
		);
		exit;
	}

	/**
	 * Show a non-dismissible warning on every admin screen for each
	 * iWorks pro plugin without a valid license.
	 *
	 * @since 0.1.0
	 * @return void
	 */
	public function action_admin_notices(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'settings_page_iworks-licenses' === $screen->id ) {
			return;
		}
		foreach ( $this->get_rows() as $row ) {
			$slug = isset( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
			$key  = isset( $row['key'] ) ? (string) $row['key'] : '';
			$name = isset( $row['name'] ) && '' !== $row['name'] ? $row['name'] : $slug;
			/**
			 * Each instance reports only its own product, so a notice
			 * appears exactly once per plugin, even when several iWorks
			 * plugins use the client on the same site.
			 */
			if ( $slug !== $this->slug ) {
				continue;
			}
			$missing = '' === $key;
			if ( true === ( $row['valid'] ?? null ) ) {
				continue;
			}
			$message = sprintf(
				/* translators: %s: plugin name */
				__( 'Almost there! To receive updates and support for <strong>%s</strong>, please enter your license key.', 'iworks-license-gate-client' ),
				esc_html( $name )
			);
			?>
			<div class="notice notice-warning">
				<p>
					<?php echo wp_kses_post( $message ); ?>
					<a href="<?php echo esc_url( $this->get_edit_url( $row ) ); ?>"><?php esc_html_e( 'Enter your license key — it only takes a moment.', 'iworks-license-gate-client' ); ?></a>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * The URL of the screen where the license key can be entered.
	 *
	 * @since 0.1.0
	 *
	 * @param array $row License row.
	 * @return string
	 */
	private function get_edit_url( array $row ): string {
		if ( ! empty( $row['settings_url'] ) ) {
			return (string) $row['settings_url'];
		}
		$slug = isset( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
		return admin_url( 'options-general.php?page=iworks-licenses&edit=' . rawurlencode( $slug ) ) . '#' . rawurlencode( $slug );
	}

	/**
	 * Mask a license key, keeping only the first and last 4 characters.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key License key.
	 * @return string
	 */
	private function mask_key( string $key ): string {
		$length = strlen( $key );
		if ( $length <= 8 ) {
			return str_repeat( '•', $length );
		}
		return substr( $key, 0, 4 ) . '…' . substr( $key, -4 );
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
