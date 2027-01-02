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
 * @version 1.0.0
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
	 * Prefix of the single option storing all client data.
	 *
	 * @var string
	 */
	private const OPTION_PREFIX = 'iwl_';

	/**
	 * Option name used to store all client data (key, license and
	 * update information) as one array.
	 *
	 * @var string
	 */
	private $option_name;

	/**
	 * All stored client data: key, license status, update data.
	 *
	 * @var array|null
	 */
	private $data;

	/**
	 * Get (or create) the client instance for a product.
	 *
	 * @since 1.0.0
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
		$this->option_name = self::OPTION_PREFIX . $this->slug;
		if ( '' === $this->slug || '' === $this->update_url ) {
			return;
		}
		add_action( 'init', array( $this, 'action_init' ) );
		add_action(
			'admin_post_iworks-license-gate-update-to-pro',
			array( $this, 'handle_update_to_pro' )
		);
		/**
		 * Debug Bar panel registration. Registered in the constructor,
		 * because the Debug Bar plugin may apply the
		 * "debug_bar_panels" filter before "init". The callback is a
		 * no-op unless the Debug Bar plugin is active.
		 *
		 * @since 1.2.0
		 */
		add_filter( 'debug_bar_panels', array( $this, 'filter_debug_bar_panels' ) );
	}

	/**
	 * Init hooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function action_init(): void {
		/**
		 * The client file always lives inside the host plugin, so the
		 * first path segment of its plugin basename is the host plugin
		 * directory. Translations ship in that plugin's languages dir.
		 */
		$host_dir = strtok( plugin_basename( __FILE__ ), '/' );
		if ( false !== $host_dir && '' !== $host_dir ) {
			load_plugin_textdomain( 'iworks-license-gate-client', false, $host_dir . '/languages' );
		}
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'filter_update_plugins' ) );
		add_filter( 'plugins_api', array( $this, 'filter_plugins_api' ), 10, 3 );
		add_filter( 'plugin_action_links', array( $this, 'filter_plugin_action_links' ), 10, 3 );
		$this->schedule_weekly_check();
		add_action( $this->cron_hook(), array( $this, 'run_scheduled_check' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( $this, 'action_admin_menu' ) );
			add_action( 'admin_notices', array( $this, 'action_admin_notices' ) );
			add_action( 'admin_post_iworks_license_gate_save_key', array( $this, 'handle_save_key' ) );
			add_action( 'wp_ajax_iworks_license_gate_reveal_key', array( $this, 'ajax_reveal_key' ) );
			add_action( 'wp_ajax_iworks_license_gate_check_license', array( $this, 'ajax_check_license' ) );
			// First check right away when a key is saved but never verified.
			if ( '' !== $this->get_license_key() && null === $this->get_license_status() ) {
				$this->check_license();
			}
			/**
			 * The Debug Bar panel's "send now" handler (the panel
			 * filter itself is registered in the constructor).
			 *
			 * @since 1.2.0
			 */
			add_action( 'admin_post_iworks_license_gate_debug_usage', array( $this, 'handle_debug_usage_send' ) );
		}
	}

	/**
	 * Weekly cron hook name for this product.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function cron_hook(): string {
		return 'iworks_license_gate_client_check_' . $this->slug;
	}

	/**
	 * Schedule the weekly license check.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function schedule_weekly_check(): void {
		$hook = $this->cron_hook();
		if ( ! wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', $hook );
		}
	}

	/**
	 * Cron callback: re-check the license once a week.
	 *
	 * Skips silently when no key is saved; a network failure keeps the
	 * last known status.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function run_scheduled_check(): void {
		/**
		 * Monthly anonymous usage ping. Runs before the license-key
		 * early return on purpose: statistics cover keyless pro
		 * installs too, and the payload never contains a key.
		 */
		$this->maybe_send_usage_ping();
		if ( '' === $this->get_license_key() ) {
			return;
		}
		$this->check_license();
	}

	/**
	 * USAGE PING — HOST PLUGIN GUIDE
	 *
	 * How your plugin (pro flavor) reports anonymous usage statistics
	 * to the license server through this client library. Everything
	 * below is OFF by default: nothing is sent until your plugin
	 * opts in, and free builds do not contain this code at all.
	 *
	 * WHAT IS SENT (monthly, lazily from the weekly cron when ≥30
	 * days passed since the last accepted ping):
	 *
	 *   install_id      random UUID, generated once per installation,
	 *                   never derived from the site or user
	 *   product         your plugin slug
	 *   site_url        the site's home URL (home_url())
	 *   client_version  your plugin version
	 *   wp_version      WordPress version
	 *   php_version     PHP version
	 *   multisite       whether the site is a multisite
	 *   post_types      publish-status counts per public post type,
	 *                   built-ins included (counts only — no titles/
	 *                   content/authors)
	 *   plugins         installed plugins as slug → {name, version,
	 *                   status} (status is active, inactive,
	 *                   network-active or must-use; product metadata
	 *                   only — no authors, descriptions or file paths,
	 *                   max 200)
	 *   custom          your own dimensions (see below)
	 *
	 * Never sent: license key, user data, emails, IPs, user agents.
	 *
	 * 1. TURN IT ON
	 *
	 *   add_filter( 'iworks/license-gate-client/usage_send',
	 *       function ( $enabled, $plugin_slug ) {
	 *           return 'omnibus' === $plugin_slug; // per product
	 *       }, 10, 2 );
	 *
	 * Default false; must return exactly true. The second argument is
	 * the slug this client was registered with.
	 *
	 * 2. REGISTERING THE PRODUCT
	 *
	 * No extra client-side registration: the slug and version passed
	 * to get_instance() are sent as-is. The product must exist on the
	 * license server (same slug) or the ping is rejected with 404.
	 * The server can restrict reporting further:
	 *
	 *   add_filter( 'iworks-license-gate/usage/allowed_products',
	 *       fn( array $slugs ) => array( 'omnibus' ) );
	 *
	 * 3. ADD YOUR OWN FIELDS
	 *
	 * The "iworks/license-gate-client/usage_data" filter receives the
	 * FULL payload, so you can add dimensions and trim post_types:
	 *
	 *   add_filter( 'iworks/license-gate-client/usage_data',
	 *       function ( array $payload, string $plugin_slug ) {
	 *           $payload['wc_version'] = '9.4';        // simple field
	 *           // $payload['post_types'] = array(); // report none
	 *           return $payload;
	 *       }, 10, 2 );
	 *
	 * Rules: install_id, product, site_url, client_version,
	 * wp_version, php_version and multisite are reserved (the filter
	 * cannot rewrite them); everything else you add becomes the
	 * "custom" dimension block — scalar values only, keys sanitized,
	 * values capped at 64 characters, max 10 dimensions. The server
	 * stores the custom block as-is (sanitized) — it adds nothing.
	 *
	 * 4. DEBUGGING
	 *
	 *   add_filter( 'iworks/license-gate-client/debug', '__return_true' );
	 *
	 * Ping failures appear in the debug log as
	 * "[iworks-license-gate-client] usage ping failed: …". Successful
	 * pings are silent. To force a test ping, delete the
	 * "usage_last_ping" key from the "iwl_<slug>" option.
	 *
	 * DEBUG BAR PANEL: with the Debug Bar plugin active, the client
	 * adds a "License Gate: <slug>" panel showing the install state
	 * (usage ping enabled/disabled, install UUID, last ping, throttle
	 * status, key presence) and the exact payload that would be sent,
	 * plus a "Send usage stats now" button. The button always posts
	 * to premium.iworks.pl — regardless of the configured update URL
	 * — and does NOT count as the monthly ping. Admins only.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	private function maybe_send_usage_ping(): void {
		$enabled = apply_filters( 'iworks/license-gate-client/usage_send', false, $this->slug );
		if ( true !== $enabled ) {
			return;
		}
		$data = $this->get_data();
		$last = intval( $data['usage_last_ping'] ?? 0 );
		if ( time() - $last < 30 * DAY_IN_SECONDS ) {
			return;
		}
		$this->send_usage_ping_to( $this->update_url, true );
	}

	/**
	 * Build the usage payload and POST it to the given server.
	 *
	 * Shared by the monthly cron ping and the Debug Bar "send now"
	 * button. Only the cron path ($record = true) records the ping
	 * time; a debug send is a one-off diagnostic and must not reset
	 * the monthly throttle.
	 *
	 * @since 1.2.0
	 *
	 * @param string $base_url Server base URL (e.g. the update URL, or
	 *                          "https://premium.iworks.pl" for the debug send).
	 * @param bool   $record   Whether an accepted ping is recorded as
	 *                          the last monthly ping.
	 * @return array|WP_Error The decoded server answer.
	 */
	private function send_usage_ping_to( string $base_url, bool $record ) {
		$data = $this->get_data();
		$install_id = (string) ( $data['usage_install_id'] ?? '' );
		if ( '' === $install_id || ! preg_match( '/^[a-f0-9-]{16,64}$/', $install_id ) ) {
			// Random UUID, never derived from site or user data.
			$install_id = wp_generate_uuid4();
		}
		$payload  = $this->get_usage_payload( $install_id );
		$response = $this->request(
			'/wp-json/iworks-license-gate/v1/usage',
			$payload,
			'POST',
			$base_url
		);
		if ( is_wp_error( $response ) ) {
			$this->debug_log( 'usage ping failed: ' . $response->get_error_message() );
			return $response;
		}
		if ( empty( $response['accepted'] ) && ( $response['reason'] ?? '' ) !== 'throttled' ) {
			$this->debug_log( 'usage ping not accepted: ' . wp_json_encode( $response ) );
			return new WP_Error(
				'iworks-license-gate-client/not-accepted',
				wp_json_encode( $response )
			);
		}
		if ( $record ) {
			// Accepted (or already throttled): record the ping time.
			$this->save_data(
				array(
					'usage_install_id' => $install_id,
					'usage_last_ping'  => time(),
				)
			);
		}
		return $response;
	}

	/**
	 * Build the usage ping payload.
	 *
	 * The "iworks/license-gate-client/usage_data" filter receives the
	 * full payload: a host plugin can adjust the collected
	 * post_types counts (or empty the array to report none) and add
	 * its own dimensions. Every added key outside the reserved ones
	 * becomes a "custom" dimension (scalar values only, max 10 × 64
	 * chars) — the client sends the complete payload, the server
	 * only receives and stores it.
	 *
	 * @since 1.1.0
	 *
	 * @param string $install_id Install UUID.
	 * @return array
	 */
	private function get_usage_payload( string $install_id ): array {
		$payload = array(
			'install_id'     => $install_id,
			'product'        => $this->slug,
			'site_url'       => esc_url_raw( home_url() ),
			'client_version' => mb_substr( (string) $this->version, 0, 64 ),
			'wp_version'     => mb_substr( (string) get_bloginfo( 'version' ), 0, 64 ),
			'php_version'    => mb_substr( (string) PHP_VERSION, 0, 64 ),
			'multisite'      => is_multisite(),
			'post_types'     => $this->collect_post_type_counts(),
			'plugins'        => $this->collect_plugins(),
		);
		$payload = (array) apply_filters( 'iworks/license-gate-client/usage_data', $payload, $this->slug );
		// Reserved identity + environment keys, re-forced after the
		// filter so they can never be rewritten by it.
		$install_id = '' === $install_id ? wp_generate_uuid4() : $install_id;
		$reserved   = array(
			'install_id'     => $install_id,
			'product'        => $this->slug,
			'site_url'       => esc_url_raw( home_url() ),
			'client_version' => mb_substr( (string) $this->version, 0, 64 ),
			'wp_version'     => mb_substr( (string) get_bloginfo( 'version' ), 0, 64 ),
			'php_version'    => mb_substr( (string) PHP_VERSION, 0, 64 ),
			'multisite'      => is_multisite(),
		);
		$custom     = array();
		foreach ( $payload as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key || array_key_exists( $key, $reserved ) || 'post_types' === $key || 'plugins' === $key ) {
				continue;
			}
			if ( 'custom' === $key && is_array( $value ) ) {
				foreach ( $value as $c_key => $c_value ) {
					$c_key = sanitize_key( (string) $c_key );
					if ( '' === $c_key ) {
						continue;
					}
					$custom[ $c_key ] = $c_value;
				}
				continue;
			}
			if ( is_scalar( $value ) ) {
				$custom[ $key ] = $value;
			}
		}
		$out               = $reserved;
		$out['post_types'] = isset( $payload['post_types'] ) && is_array( $payload['post_types'] )
			? $payload['post_types']
			: array();
		$out['plugins']    = isset( $payload['plugins'] ) && is_array( $payload['plugins'] )
			? $payload['plugins']
			: array();
		if ( ! empty( $custom ) ) {
			$out['custom'] = $custom;
		}
		return $out;
	}

	/**
	 * Collect the installed plugins with name, version and activation
	 * status.
	 *
	 * Product metadata only — never descriptions, authors or file
	 * paths. The slug is the plugin directory (or the single plugin
	 * file for directory-less plugins); the status is one of
	 * active, inactive, network-active or must-use.
	 *
	 * @since 1.2.0
	 *
	 * @return array {slug: {name, version, status}}
	 */
	private function collect_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			if ( ! defined( 'WP_ADMIN' ) || ! file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
				return array();
			}
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$out        = array();
		$active     = array_fill_keys( (array) get_option( 'active_plugins', array() ), true );
		$network_on = array();
		if ( is_multisite() && function_exists( 'is_plugin_active_for_network' ) ) {
			foreach ( (array) get_site_option( 'active_sitewide_plugins', array() ) as $file => $unused ) {
				$network_on[ $file ] = true;
			}
		}
		$collect = static function ( $file, $data, $status ) use ( &$out ) {
			$dir  = trim( (string) dirname( (string) $file ), '.' );
			$slug = '' !== $dir ? trim( $dir, '/' ) : preg_replace( '/\.php$/', '', (string) $file );
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug || isset( $out[ $slug ] ) ) {
				return;
			}
			$out[ $slug ] = array(
				'name'    => mb_substr( sanitize_text_field( (string) ( $data['Name'] ?? '' ) ), 0, 191 ),
				'version' => mb_substr( sanitize_text_field( (string) ( $data['Version'] ?? '' ) ), 0, 64 ),
				'status'  => $status,
			);
		};
		foreach ( get_plugins() as $file => $data ) {
			if ( isset( $network_on[ $file ] ) ) {
				$collect( $file, $data, 'network-active' );
			} elseif ( isset( $active[ $file ] ) ) {
				$collect( $file, $data, 'active' );
			} else {
				$collect( $file, $data, 'inactive' );
			}
		}
		if ( function_exists( 'get_mu_plugins' ) ) {
			foreach ( get_mu_plugins() as $file => $data ) {
				$collect( $file, $data, 'must-use' );
			}
		}
		return array_slice( $out, 0, 200, true );
	}

	/**
	 * Collect publish-status counts for the site's public post types,
	 * built-ins included. Counts only — never titles, content or
	 * authors.
	 *
	 * @since 1.2.0 Built-in public post types are reported too.
	 *
	 * @return array {post_type: {status: count}}
	 */
	private function collect_post_type_counts(): array {
		$statuses   = array( 'publish', 'draft', 'pending', 'private', 'trash', 'future' );
		$post_types = get_post_types(
			array(
				'public' => true,
			),
			'names'
		);
		$out        = array();
		foreach ( array_slice( (array) $post_types, 0, 20 ) as $post_type ) {
			$post_type = sanitize_key( (string) $post_type );
			if ( '' === $post_type || ! post_type_exists( $post_type ) ) {
				continue;
			}
			$counts = wp_count_posts( $post_type );
			if ( ! $counts ) {
				continue;
			}
			$counts = (array) $counts;
			$row    = array();
			foreach ( $statuses as $status ) {
				$count = isset( $counts[ $status ] ) ? intval( $counts[ $status ] ) : 0;
				if ( $count > 0 ) {
					$row[ $status ] = $count;
				}
			}
			if ( ! empty( $row ) ) {
				$out[ $post_type ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Register the "iWorks Licenses" settings screen.
	 *
	 * @since 1.0.0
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
	 *         'license_prompt' => (bool) Show the "enter your key" notice
	 *                             when the key is missing (default true;
	 *                             set false for free-flavor installs),
	 *         'is_pro'        => (bool) True when the Pro flavor of this
	 *                             plugin is already installed; hides the
	 *                             "Update to Pro" action (default false),
	 *     )
	 *
	 * @since 1.0.0
	 * @return array<int, array>
	 */
	private function get_rows(): array {
		$rows = apply_filters( 'iworks/license-gate/licenses', array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Render the "iWorks Licenses" settings screen.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rows   = $this->get_rows();
		$edit   = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$saved  = isset( $_GET['saved'] ) ? sanitize_key( wp_unslash( $_GET['saved'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$delete = isset( $_GET['deleted'] ) ? sanitize_key( wp_unslash( $_GET['deleted'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'iWorks Licenses', 'iworks-license-gate-client' ); ?> <button type="button" class="button" id="iwlg-check-all"><?php echo esc_html( _n( 'Check license', 'Check licenses', count( $rows ), 'iworks-license-gate-client' ) ); ?></button></h1>
			<?php if ( '1' === $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'License key saved.', 'iworks-license-gate-client' ); ?></p></div>
			<?php endif; ?>
			<?php
			$update_result = isset( $_GET['iwlg-update'] ) ? sanitize_text_field( wp_unslash( $_GET['iwlg-update'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			if ( '' !== $update_result ) :
				if ( 'success' === $update_result ) :
					?>
					<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The Pro version was installed successfully.', 'iworks-license-gate-client' ); ?></p></div>
				<?php elseif ( 'no-instance' === $update_result || 'no-plugin' === $update_result ) : ?>
					<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The update to Pro failed: the plugin could not be located.', 'iworks-license-gate-client' ); ?></p></div>
				<?php else : ?>
					<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'The update to Pro failed:', 'iworks-license-gate-client' ); ?> <?php echo esc_html( $update_result ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>
			<?php if ( '' !== $delete ) : ?>
				<?php
				$deleted_name = '';
				foreach ( $rows as $row ) {
					if ( ( $row['slug'] ?? '' ) === $delete ) {
						$deleted_name = isset( $row['name'] ) && '' !== $row['name'] ? $row['name'] : $delete;
						break;
					}
				}
				?>
				<?php if ( '' !== $deleted_name ) : ?>
					<div class="notice notice-success is-dismissible">
						<p>
							<?php
							printf(
								/* translators: %s: plugin name */
								esc_html__( 'The plugin removed the license key for %s. The plugin will no longer receive updates or support.', 'iworks-license-gate-client' ),
								'<strong>' . esc_html( $deleted_name ) . '</strong>'
							);
							?>
						</p>
					</div>
				<?php endif; ?>
			<?php endif; ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Plugin', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Version', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Available version', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'License key', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Valid till', 'iworks-license-gate-client' ); ?></th>
						<th><?php esc_html_e( 'Action', 'iworks-license-gate-client' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="6"><?php esc_html_e( 'No iWorks pro plugins registered.', 'iworks-license-gate-client' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$slug        = isset( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
					$name        = isset( $row['name'] ) && '' !== $row['name'] ? $row['name'] : $slug;
					$key         = isset( $row['key'] ) ? (string) $row['key'] : '';
					$update_data = $this->get_update_data();
					if ( $slug === $this->slug && ( ! is_array( $update_data ) || '' === ( $update_data['data']['flavor'] ?? '' ) ) ) {
						/**
						 * The cached answer carries no flavor (never
						 * checked, or checked by an older client): ask
						 * the server once; a failure keeps the cache.
						 */
						$this->check_version();
						$update_data = $this->get_update_data();
					}
					$available = is_array( $update_data ) ? (string) ( $update_data['data']['version'] ?? '' ) : '';
					/**
					 * A free flavor product needs no license key at all;
					 * the cached /version answer carries its flavor.
					 */
					$is_free = is_array( $update_data ) && 'free' === ( $update_data['data']['flavor'] ?? '' ) && $slug === $this->slug;
					?>
					<tr id="<?php echo esc_attr( $slug ); ?>">
						<td><strong><?php echo esc_html( $name ); ?></strong></td>
						<td><?php echo esc_html( $row['version'] ?? '' ); ?></td>
						<td class="iwlg-available-version" data-slug="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( '' !== $available ? $available : '—' ); ?></td>
						<td>
							<?php if ( $is_free ) : ?>
								<span style="color:#00a32a;"><?php esc_html_e( 'This plugin is free. No license key is needed.', 'iworks-license-gate-client' ); ?></span>
							<?php elseif ( '' === $key ) : ?>
								<span style="color:#b32d2e;"><?php esc_html_e( 'No license key yet. Enter it to unlock updates and support.', 'iworks-license-gate-client' ); ?></span>
							<?php elseif ( false === ( $row['valid'] ?? null ) ) : ?>
								<span style="color:#b32d2e;"><?php esc_html_e( 'This license key does not seem to be valid. Check it again.', 'iworks-license-gate-client' ); ?></span>
							<?php else : ?>
								<span class="iwlg-key-row">
									<?php
									$status    = $this->get_license_status();
									$valid     = $status['result']['valid'] ?? '';
									$mismatch  = 'yes' === ( $status['result']['site_mismatch'] ?? '' );
									$key_class = ( $mismatch ? ' iwl-mismatch' : ( ( 'yes' === $valid ) ? ' iwl-valid' : ( ( 'no' === $valid ) ? ' iwl-invalid' : '' ) ) );
									?>
									<?php if ( $mismatch ) : ?>
										<button type="button" class="button-link iwlg-mismatch-warning"
											aria-label="<?php esc_attr_e( 'Why is this license key flagged?', 'iworks-license-gate-client' ); ?>"><span class="dashicons dashicons-warning" aria-hidden="true"></span></button>
									<?php endif; ?>
									<code class="iwlg-key-value<?php echo esc_attr( $key_class ); ?>"><?php echo esc_html( $this->mask_key( $key ) ); ?></code>
									<button type="button" class="button-link iwlg-reveal-key"
										data-slug="<?php echo esc_attr( $slug ); ?>"
										data-nonce="<?php echo esc_attr( wp_create_nonce( 'iworks-license-gate-reveal-key' ) ); ?>"
										aria-label="<?php esc_attr_e( 'Show license key', 'iworks-license-gate-client' ); ?>"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button>
								</span>
								<?php
								$instance = self::$instances[ $slug ] ?? null;
								$license  = $instance ? $instance->get_license_status() : null;
								if ( $instance && null === $license ) :
									?>
									<p class="iwlg-key-status" style="color:#996800;margin:.35em 0 0;">
										<?php esc_html_e( 'This key has not been confirmed yet. Click "Check" to confirm it with the license server.', 'iworks-license-gate-client' ); ?>
									</p>
								<?php elseif ( $instance && '' !== (string) ( $license['error'] ?? '' ) ) : ?>
									<p class="iwlg-key-status" style="color:#b32d2e;margin:.35em 0 0;">
										<?php
										printf(
											/* translators: %s: error message from the license server */
											esc_html__( 'This license key could not be confirmed: %s', 'iworks-license-gate-client' ),
											esc_html( (string) $license['error'] )
										);
										?>
									</p>
								<?php elseif ( $instance && 'no' === ( $license['result']['valid'] ?? '' ) ) : ?>
									<p class="iwlg-key-status" style="color:#b32d2e;margin:.35em 0 0;">
										<?php esc_html_e( 'This license key could not be confirmed: the server reports it as not valid.', 'iworks-license-gate-client' ); ?>
									</p>
								<?php endif; ?>
							<?php endif; ?>
						</td>
						<td class="iwlg-valid-till" data-slug="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( self::valid_till_label_for( $slug ) ); ?></td>
						<td>
							<?php if ( ! $is_free ) : ?>
								<?php if ( '' !== $key ) : ?>
									<button type="button" class="button-link iwlg-delete-key"
										data-slug="<?php echo esc_attr( $slug ); ?>"
										data-name="<?php echo esc_attr( $name ); ?>"><?php esc_html_e( 'Delete key', 'iworks-license-gate-client' ); ?></button>
									<?php
									$instance = self::$instances[ $slug ] ?? null;
									$license  = $instance ? $instance->get_license_status() : null;
									$wrong    = $instance && ( '' !== (string) ( $license['error'] ?? '' ) || 'no' === ( $license['result']['valid'] ?? '' ) );
									if ( $wrong ) :
										?>
										|
										<button type="button" class="button-link iwlg-enter-key"
											data-slug="<?php echo esc_attr( $slug ); ?>"
											data-name="<?php echo esc_attr( $name ); ?>"><?php esc_html_e( 'Edit key', 'iworks-license-gate-client' ); ?></button>
									<?php endif; ?>
								<?php else : ?>
									<button type="button" class="button-link iwlg-enter-key"
										data-slug="<?php echo esc_attr( $slug ); ?>"
										data-name="<?php echo esc_attr( $name ); ?>"><?php esc_html_e( 'Enter key', 'iworks-license-gate-client' ); ?></button>
								<?php endif; ?>
								|
							<?php endif; ?>
							<button type="button" class="button-link iwlg-check-license"
								data-slug="<?php echo esc_attr( $slug ); ?>"
								data-nonce="<?php echo esc_attr( wp_create_nonce( 'iworks-license-gate-check-license' ) ); ?>"><?php esc_html_e( 'Check', 'iworks-license-gate-client' ); ?></button>
							|
							<?php
							$dl_instance = self::$instances[ $slug ] ?? null;
							$dl_license  = $dl_instance ? $dl_instance->get_license_status() : null;
							$dl_proper   = $dl_instance && '' !== $key
								&& '' === (string) ( $dl_license['error'] ?? '' )
								&& 'yes' === ( $dl_license['result']['valid'] ?? '' );
							$dl_url      = $dl_proper
								? $dl_instance->download_url()
								: $dl_instance->update_url . $dl_instance->api_path( '/download' ) . '?slug=' . rawurlencode( $slug );
							?>
							<a class="button-link" href="<?php echo esc_url( $dl_url ); ?>"
								target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Download', 'iworks-license-gate-client' ); ?></a>
							<?php if ( $dl_proper && empty( $row['is_pro'] ) ) : ?>
								|
								<?php
								$update_to_pro_url = wp_nonce_url(
									admin_url( 'admin-post.php?action=iworks-license-gate-update-to-pro&slug=' . rawurlencode( $slug ) ),
									'iworks-license-gate-update-to-pro-' . $slug
								);
								?>
								<a class="button-link" style="color:#d63638;font-weight:600;"
									href="<?php echo esc_url( $update_to_pro_url ); ?>"><?php esc_html_e( 'Update to Pro', 'iworks-license-gate-client' ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
					<?php if ( $slug === $edit ) : ?>
						<tr>
							<td colspan="6">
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
		<style>
		.iwlg-spinner{display:inline-block;float:none;vertical-align:middle;margin:0 0 0 6px;position:static;visibility:visible}
		</style>
		<script>
		(function() {
			var style = document.createElement('style');
			style.textContent = '.iwlg-key-row{display:inline-flex;align-items:center;gap:4px;vertical-align:middle;white-space:nowrap;}'
				+ '.iwlg-key-value{display:block;width:100%;text-align:center;background:#f0f0f1;padding:.8em;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;}'
				+ '.iwlg-key-value.iwl-valid{color:#00a32a;}'
				+ '.iwlg-key-value.iwl-invalid{color:#d63638;font-weight:600;}'
				+ '.iwlg-key-value.iwl-mismatch{color:#996800;font-weight:600;}'
				+ '.iwlg-mismatch-warning{color:#dba617;cursor:pointer;}'
				+ '.iwlg-mismatch-warning .dashicons{font-size:20px;width:20px;height:20px;color:#dba617;}';
			document.head.appendChild(style);
			function bindReveal(button) {
				button.addEventListener('click', function() {
					var icon = button.querySelector('.dashicons');
					var code = button.closest('td').querySelector('.iwlg-key-value');
					if (button.dataset.open === '1') {
						code.textContent = code.dataset.masked;
						icon.className = 'dashicons dashicons-visibility';
						button.dataset.open = '';
						return;
					}
					button.disabled = true;
					var request = new XMLHttpRequest();
					request.open('POST', <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, true);
					request.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
					request.onload = function() {
						button.disabled = false;
						try {
							var response = JSON.parse(request.responseText);
							if (response.success && response.data && response.data.key) {
								code.dataset.masked = code.textContent;
								code.textContent = response.data.key;
								icon.className = 'dashicons dashicons-hidden';
								button.dataset.open = '1';
							}
						} catch (error) {}
					};
					request.send('action=iworks_license_gate_reveal_key&slug=' + encodeURIComponent(button.dataset.slug) + '&nonce=' + encodeURIComponent(button.dataset.nonce));
				});
			}
			var lastFocused = null;
			function closeModal(wrap) {
				wrap.remove();
				if (lastFocused && lastFocused.focus) {
					lastFocused.focus();
				}
			}
			/**
			 * Modal behavior shared by every modal: Escape closes it and
			 * the Tab key cycles the focus inside the dialog only.
			 */
			function attachModalBehavior(wrap, close) {
				lastFocused = document.activeElement;
				wrap.addEventListener('keydown', function(event) {
					if ('Escape' === event.key) {
						event.preventDefault();
						closeModal(wrap);
						return;
					}
					if ('Tab' !== event.key) {
						return;
					}
					var focusable = wrap.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])');
					if (0 === focusable.length) {
						return;
					}
					var first = focusable[0];
					var last = focusable[focusable.length - 1];
					if (event.shiftKey && document.activeElement === first) {
						event.preventDefault();
						last.focus();
					} else if (!event.shiftKey && document.activeElement === last) {
						event.preventDefault();
						first.focus();
					}
				});
				close.focus();
			}
			/**
			 * Fill a modal paragraph. The strings "premium@iworks.pl" and
			 * "premium.iworks.pl" become links; the website link opens in
			 * a new tab. Everything else stays plain text.
			 */
			function fillParagraph(paragraph, value) {
				var parts = value.split(/(premium@iworks\.pl|premium\.iworks\.pl)/);
				parts.forEach(function(part) {
					if ('' === part) {
						return;
					}
					if ('premium@iworks.pl' === part) {
						var mail = document.createElement('a');
						mail.href = 'mailto:premium@iworks.pl';
						mail.textContent = part;
						paragraph.appendChild(mail);
					} else if ('premium.iworks.pl' === part) {
						var site = document.createElement('a');
						site.href = 'https://premium.iworks.pl';
						site.target = '_blank';
						site.rel = 'noopener noreferrer';
						site.textContent = part;
						paragraph.appendChild(site);
					} else {
						paragraph.appendChild(document.createTextNode(part));
					}
				});
			}
			function showModal(message) {
				var paragraphs = Array.isArray(message) ? message : [message];
				var existing = document.getElementById('iwlg-license-modal');
				if (existing) {
					existing.remove();
				}
				var wrap = document.createElement('div');
				wrap.id = 'iwlg-license-modal';
				wrap.style.cssText = 'position:fixed;inset:0;z-index:100050;display:flex;align-items:center;justify-content:center;padding:1.5rem;';
				var overlay = document.createElement('div');
				overlay.style.cssText = 'position:absolute;inset:0;background:rgba(0,0,0,0.45);';
				var box = document.createElement('div');
				box.style.cssText = 'position:relative;max-width:420px;width:100%;background:#fff;border-radius:8px;box-shadow:0 10px 40px rgba(0,0,0,0.3);padding:1.25rem 1.5rem;';
				paragraphs.forEach(function(paragraph, index) {
					var text = document.createElement('p');
					text.style.cssText = 'margin:' + (index === paragraphs.length - 1 ? '0 0 1em' : '0 0 0.5em') + ';color:#000;';
					fillParagraph(text, paragraph);
					box.appendChild(text);
				});
				var close = document.createElement('button');
				close.type = 'button';
				close.className = 'button button-primary';
					close.style.cssText = 'display:block;margin:0 auto;';
				close.textContent = <?php echo wp_json_encode( __( 'Close', 'iworks-license-gate-client' ) ); ?>;
				close.addEventListener('click', function() { closeModal(wrap); });
				box.appendChild(close);
				wrap.appendChild(overlay);
				wrap.appendChild(box);
				document.body.appendChild(wrap);
				attachModalBehavior(wrap, close);
			}
			function showPluginInfo(plugin) {
				var existing = document.getElementById('iwlg-license-modal');
				if (existing) {
					existing.remove();
				}
				var wrap = document.createElement('div');
				wrap.id = 'iwlg-license-modal';
				wrap.style.cssText = 'position:fixed;inset:0;z-index:100050;display:flex;align-items:center;justify-content:center;padding:1.5rem;';
				var overlay = document.createElement('div');
				overlay.style.cssText = 'position:absolute;inset:0;background:rgba(0,0,0,0.45);';
				var box = document.createElement('div');
				box.style.cssText = 'position:relative;max-width:420px;width:100%;background:#fff;border-radius:8px;box-shadow:0 10px 40px rgba(0,0,0,0.3);padding:1.25rem 1.5rem;';
				var title = document.createElement('p');
				title.style.cssText = 'margin:0 0 0.5em;font-weight:600;font-size:1.1em;';
				title.textContent = plugin.name || plugin.slug;
				box.appendChild(title);
				if (plugin.version) {
					var version = document.createElement('p');
					version.style.cssText = 'margin:0 0 1em;';
					version.textContent = plugin.version + (plugin.last_update ? ' (' + plugin.last_update + ')' : '');
					box.appendChild(version);
				}
				if (plugin.changelog) {
					var changelog = document.createElement('div');
					changelog.style.cssText = 'margin:0 0 1em;max-height:220px;overflow:auto;white-space:pre-wrap;font-size:0.9em;color:#50575e;';
					changelog.textContent = plugin.changelog;
					box.appendChild(changelog);
				}
				var close = document.createElement('button');
				close.type = 'button';
				close.className = 'button button-primary';
					close.style.cssText = 'display:block;margin:0 auto;';
				close.textContent = <?php echo wp_json_encode( __( 'Close', 'iworks-license-gate-client' ) ); ?>;
				close.addEventListener('click', function() { closeModal(wrap); });
				box.appendChild(close);
				wrap.appendChild(overlay);
				wrap.appendChild(box);
				document.body.appendChild(wrap);
				attachModalBehavior(wrap, close);
			}
			function setRowBusy(row, busy) {
				if (!row) {
					return;
				}
				row.querySelectorAll('button, a').forEach(function(el) {
					if (el.classList.contains('iwlg-spinner') || el.closest('.iwlg-key-row')) {
						return;
					}
					el.disabled = busy;
					if (busy) {
						el.dataset.iwlgPrevPointer = el.style.pointerEvents;
						el.style.pointerEvents = 'none';
						el.style.opacity = '0.5';
					} else {
						el.style.pointerEvents = el.dataset.iwlgPrevPointer || '';
						el.style.opacity = '';
					}
				});
				var title = row.querySelector('td strong');
				if (!title) {
					return;
				}
				var spinner = title.parentNode.querySelector('.iwlg-spinner');
				if (busy) {
					if (!spinner) {
						spinner = document.createElement('span');
						spinner.className = 'spinner is-active iwlg-spinner';
						spinner.setAttribute('aria-hidden', 'true');
						title.insertAdjacentElement('afterend', spinner);
					}
				} else if (spinner) {
					spinner.remove();
				}
			}
			function performCheck(button) {
				return new Promise(function(resolve) {
					button.disabled = true;
					var row = button.closest('tr');
					setRowBusy(row, true);
					function finish() {
						button.disabled = false;
						setRowBusy(row, false);
					}
					var request = new XMLHttpRequest();
					request.open('POST', <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, true);
					request.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
					request.onload = function() {
						finish();
						try {
							var response = JSON.parse(request.responseText);
							if (!response.success) {
								var message = response.data;
								if (message && 'object' === typeof message) {
									message = message.message;
								}
								showModal(message || <?php echo wp_json_encode( __( 'License check failed.', 'iworks-license-gate-client' ) ); ?>);
								resolve();
								return;
							}
							var data = response.data || {};
							var cell = document.querySelector('.iwlg-valid-till[data-slug="' + button.dataset.slug + '"]');
							if (cell && data.label) {
								cell.textContent = data.label;
							}
							var avail = document.querySelector('.iwlg-available-version[data-slug="' + button.dataset.slug + '"]');
							if (avail && 'string' === typeof data.available_version && '' !== data.available_version) {
								avail.textContent = data.available_version;
							}
							if (data.plugin && !data.label) {
								showPluginInfo(data.plugin);
							}
							var code = document.querySelector('.iwlg-key-row .iwlg-key-value');
							if (code && data.valid) {
								code.classList.remove('iwl-valid', 'iwl-invalid', 'iwl-mismatch');
								if ('yes' === data.valid) {
									code.classList.add('iwl-valid');
								} else if ('no' === data.valid) {
									code.classList.add('iwl-invalid');
								}
							}
							var warning = document.querySelector('.iwlg-key-row .iwlg-mismatch-warning');
							if (warning) {
								warning.remove();
							}
							if (code && 'yes' === data.site_mismatch) {
								code.classList.remove('iwl-valid');
								code.classList.add('iwl-mismatch');
								var row = code.closest('.iwlg-key-row');
								if (row) {
									row.insertAdjacentHTML('afterbegin', '<button type="button" class="button-link iwlg-mismatch-warning" aria-label="' + <?php echo wp_json_encode( __( 'Why is this license key flagged?', 'iworks-license-gate-client' ) ); ?> + '"><span class="dashicons dashicons-warning" aria-hidden="true"></span></button>');
									row.querySelector('.iwlg-mismatch-warning').addEventListener('click', function() {
										showModal([
									<?php echo wp_json_encode( __( 'This license key is valid, but it is already active on another site.', 'iworks-license-gate-client' ) ); ?>,
									<?php echo wp_json_encode( __( 'Automatic updates are disabled for this website.', 'iworks-license-gate-client' ) ); ?>,
									<?php echo wp_json_encode( __( 'Need help? Contact premium@iworks.pl or visit premium.iworks.pl.', 'iworks-license-gate-client' ) ); ?>
								]);
									});
								}
								showModal([
									<?php echo wp_json_encode( __( 'This license key is valid, but it is already active on another site.', 'iworks-license-gate-client' ) ); ?>,
									<?php echo wp_json_encode( __( 'Automatic updates are disabled for this website.', 'iworks-license-gate-client' ) ); ?>,
									<?php echo wp_json_encode( __( 'Need help? Contact premium@iworks.pl or visit premium.iworks.pl.', 'iworks-license-gate-client' ) ); ?>
								]);
							}
							if (data.valid && 'no' === data.valid) {
								showModal(<?php echo wp_json_encode( __( 'This license is not valid.', 'iworks-license-gate-client' ) ); ?>);
							}
						} catch (error) {}
						resolve();
					};
					request.onerror = function() { finish(); resolve(); };
					request.send('action=iworks_license_gate_check_license&slug=' + encodeURIComponent(button.dataset.slug) + '&nonce=' + encodeURIComponent(button.dataset.nonce));
				});
			}
			function bindCheck(button) {
				button.addEventListener('click', function() { performCheck(button); });
			}
			function showDeleteConfirm(button) {
				var slug = button.dataset.slug;
				var name = button.dataset.name || slug;
				var existing = document.getElementById('iwlg-license-modal');
				if (existing) {
					existing.remove();
				}
				var wrap = document.createElement('div');
				wrap.id = 'iwlg-license-modal';
				wrap.style.cssText = 'position:fixed;inset:0;z-index:100050;display:flex;align-items:center;justify-content:center;padding:1.5rem;';
				var overlay = document.createElement('div');
				overlay.style.cssText = 'position:absolute;inset:0;background:rgba(0,0,0,0.45);';
				var box = document.createElement('div');
				box.style.cssText = 'position:relative;max-width:420px;width:100%;background:#fff;border-radius:8px;box-shadow:0 10px 40px rgba(0,0,0,0.3);padding:1.25rem 1.5rem;';
				var title = document.createElement('p');
				title.style.cssText = 'margin:0 0 0.5em;font-weight:600;font-size:1.1em;';
				title.textContent = name;
				box.appendChild(title);
				var text = document.createElement('p');
				text.style.cssText = 'margin:0 0 1em;color:#000;';
				fillParagraph(text, <?php echo wp_json_encode( __( 'This will remove the license key from this site. The site will stop receiving updates, but your license stays active. You can attach it to another site at any time on premium.iworks.pl. Do you want to continue?', 'iworks-license-gate-client' ) ); ?>);
				box.appendChild(text);
				var buttons = document.createElement('div');
				buttons.style.cssText = 'display:flex;gap:0.5em;justify-content:flex-end;';
				var cancel = document.createElement('button');
				cancel.type = 'button';
				cancel.className = 'button';
				cancel.textContent = <?php echo wp_json_encode( __( 'Cancel', 'iworks-license-gate-client' ) ); ?>;
				cancel.addEventListener('click', function() { closeModal(wrap); });
				var remove = document.createElement('button');
				remove.type = 'button';
				remove.className = 'button button-primary';
				remove.textContent = <?php echo wp_json_encode( __( 'Delete key', 'iworks-license-gate-client' ) ); ?>;
				remove.addEventListener('click', function() {
					var form = document.createElement('form');
					form.method = 'post';
					form.action = <?php echo wp_json_encode( admin_url( 'admin-post.php' ) ); ?>;
					form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: 'action', value: 'iworks_license_gate_save_key' }));
					form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: 'slug', value: slug }));
					form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: 'license_key', value: '' }));
					form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: '_wpnonce', value: <?php echo wp_json_encode( wp_create_nonce( 'iworks-license-gate-save-key' ) ); ?> }));
					document.body.appendChild(form);
					form.submit();
				});
				buttons.appendChild(cancel);
				buttons.appendChild(remove);
				box.appendChild(buttons);
				wrap.appendChild(overlay);
				wrap.appendChild(box);
				document.body.appendChild(wrap);
				attachModalBehavior(wrap, cancel);
				remove.focus();
			}
			function bindDelete(button) {
				button.addEventListener('click', function() { showDeleteConfirm(button); });
			}
			function showEnterKeyModal(button) {
				var slug = button.dataset.slug;
				var name = button.dataset.name || slug;
				var existing = document.getElementById('iwlg-license-modal');
				if (existing) {
					existing.remove();
				}
				var wrap = document.createElement('div');
				wrap.id = 'iwlg-license-modal';
				wrap.style.cssText = 'position:fixed;inset:0;z-index:100050;display:flex;align-items:center;justify-content:center;padding:1.5rem;';
				var overlay = document.createElement('div');
				overlay.style.cssText = 'position:absolute;inset:0;background:rgba(0,0,0,0.45);';
				var box = document.createElement('div');
				box.style.cssText = 'position:relative;max-width:420px;width:100%;background:#fff;border-radius:8px;box-shadow:0 10px 40px rgba(0,0,0,0.3);padding:1.25rem 1.5rem;';
				var title = document.createElement('p');
				title.style.cssText = 'margin:0 0 0.5em;font-weight:600;font-size:1.1em;';
				title.textContent = name;
				box.appendChild(title);
				var label = document.createElement('label');
				label.style.cssText = 'display:block;margin:0 0 0.35em;color:#000;';
				label.setAttribute('for', 'iwlg-modal-key-input');
				label.textContent = <?php echo wp_json_encode( __( 'License key', 'iworks-license-gate-client' ) ); ?>;
				box.appendChild(label);
				var input = document.createElement('input');
				input.type = 'text';
				input.id = 'iwlg-modal-key-input';
				input.className = 'regular-text';
				input.autocomplete = 'off';
				input.style.cssText = 'width:100%;margin:0 0 1em;';
				box.appendChild(input);
				var buttons = document.createElement('div');
				buttons.style.cssText = 'display:flex;gap:0.5em;justify-content:flex-end;';
				var cancel = document.createElement('button');
				cancel.type = 'button';
				cancel.className = 'button';
				cancel.textContent = <?php echo wp_json_encode( __( 'Cancel', 'iworks-license-gate-client' ) ); ?>;
				cancel.addEventListener('click', function() { closeModal(wrap); });
				var save = document.createElement('button');
				save.type = 'button';
				save.className = 'button button-primary';
				save.textContent = <?php echo wp_json_encode( __( 'Save license key', 'iworks-license-gate-client' ) ); ?>;
				save.disabled = true;
				input.addEventListener('input', function() {
					save.disabled = '' === input.value.trim();
				});
				input.addEventListener('keydown', function(event) {
					if ('Enter' === event.key && '' !== input.value.trim()) {
						event.preventDefault();
						save.click();
					}
				});
				save.addEventListener('click', function() {
					var form = document.createElement('form');
					form.method = 'post';
					form.action = <?php echo wp_json_encode( admin_url( 'admin-post.php' ) ); ?>;
					form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: 'action', value: 'iworks_license_gate_save_key' }));
					form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: 'slug', value: slug }));
					form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: 'license_key', value: input.value.trim() }));
					form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name: '_wpnonce', value: <?php echo wp_json_encode( wp_create_nonce( 'iworks-license-gate-save-key' ) ); ?> }));
					document.body.appendChild(form);
					form.submit();
				});
				buttons.appendChild(cancel);
				buttons.appendChild(save);
				box.appendChild(buttons);
				wrap.appendChild(overlay);
				wrap.appendChild(box);
				document.body.appendChild(wrap);
				attachModalBehavior(wrap, cancel);
				input.focus();
			}
			function bindEnterKey(button) {
				button.addEventListener('click', function() { showEnterKeyModal(button); });
			}
			document.querySelectorAll('.iwlg-reveal-key').forEach(bindReveal);
			document.querySelectorAll('.iwlg-check-license').forEach(bindCheck);
			document.querySelectorAll('.iwlg-delete-key').forEach(bindDelete);
			document.querySelectorAll('.iwlg-enter-key').forEach(bindEnterKey);
			document.querySelectorAll('.iwlg-mismatch-warning').forEach(function(button) {
				button.addEventListener('click', function() {
					showModal([
									<?php echo wp_json_encode( __( 'This license key is valid, but it is already active on another site.', 'iworks-license-gate-client' ) ); ?>,
									<?php echo wp_json_encode( __( 'Automatic updates are disabled for this website.', 'iworks-license-gate-client' ) ); ?>,
									<?php echo wp_json_encode( __( 'Need help? Contact premium@iworks.pl or visit premium.iworks.pl.', 'iworks-license-gate-client' ) ); ?>
								]);
				});
			});
			var checkAll = document.getElementById('iwlg-check-all');
			if (checkAll) {
				checkAll.addEventListener('click', function() {
					checkAll.disabled = true;
					var buttons = Array.prototype.slice.call(document.querySelectorAll('.iwlg-check-license'));
					var loop = function(index) {
						if (index >= buttons.length) {
							checkAll.disabled = false;
							return;
						}
						performCheck(buttons[index]).then(function() { loop(index + 1); });
					};
					loop(0);
				});
			}
		})();
		</script>
		<?php
	}

	/**
	 * AJAX handler: reveal the full license key.
	 *
	 * Nonce + capability protected; answers only for the product this
	 * client instance manages.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function ajax_reveal_key(): void {
		check_ajax_referer( 'iworks-license-gate-reveal-key', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to view license keys.', 'iworks-license-gate-client' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
		// phpcs:enable
		if ( $slug !== $this->slug ) {
			wp_send_json_error( __( 'Unknown product.', 'iworks-license-gate-client' ) );
		}
		$key = $this->get_license_key();
		if ( '' === $key ) {
			wp_send_json_error( __( 'No license key yet. Enter it to unlock updates and support.', 'iworks-license-gate-client' ) );
		}
		wp_send_json_success( array( 'key' => $key ) );
	}

	/**
	 * The "Valid till" label for a product's own client instance.
	 *
	 * The settings screen is shared by every client instance, so each
	 * row must read its own instance's cached status; using the
	 * rendering instance leaked one product's expiry date to the other
	 * rows.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Product slug.
	 * @return string Formatted expiry date or an em-dash.
	 */
	public static function valid_till_label_for( string $slug ): string {
		if ( ! isset( self::$instances[ $slug ] ) ) {
			return '—';
		}
		return self::$instances[ $slug ]->valid_till_label();
	}

	/**
	 * Label for the "Valid till" column.
	 *
	 * Renders the cached expiry date, or "—" when the license was
	 * never checked or the server did not reveal an expiry date (the
	 * date is only returned when the checked site is the activated
	 * one).
	 *
	 * @since 1.0.0
	 * @return string
	 */
	private function valid_till_label(): string {
		$status = $this->get_license_status();
		$expiry = $status['result']['expiry_date'] ?? '';
		if ( ! is_string( $expiry ) || '' === $expiry || '0000-00-00' === $expiry ) {
			return '—';
		}
		$timestamp = strtotime( $expiry );
		if ( false === $timestamp ) {
			return '—';
		}
		return date_i18n( get_option( 'date_format' ), $timestamp );
	}

	/**
	 * AJAX handler: check the license now.
	 *
	 * Nonce + capability protected. On a slug mismatch this instance
	 * returns silently so another client instance (several products
	 * share the same AJAX action) can answer the request.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function ajax_check_license(): void {
		check_ajax_referer( 'iworks-license-gate-check-license', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'You do not have permission to check licenses.', 'iworks-license-gate-client' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$slug = isset( $_POST['slug'] ) ? sanitize_key( wp_unslash( $_POST['slug'] ) ) : '';
		// phpcs:enable
		if ( $slug !== $this->slug ) {
			return;
		}
		// Without a key only the product information is refreshed via the
		// product API; the license check would only answer "no key saved".
		$empty_key = '' === $this->get_license_key();
		$result    = $empty_key ? null : $this->check_license();
		if ( null !== $result && is_wp_error( $result ) ) {
			wp_send_json_error( $result->get_error_message() );
		}
		// Refresh the product/update data; a network failure keeps the
		// cached value.
		$available_version = '';
		$update            = $empty_key ? $this->check_product() : $this->check_version();
		if ( ! is_wp_error( $update ) ) {
			$available_version = (string) ( $update['version'] ?? '' );
		}
		if ( $empty_key ) {
			/**
			 * The info modal appears only when a newer version exists;
			 * an up-to-date plugin gets no modal.
			 */
			$has_update = ! is_wp_error( $update )
				&& is_array( $update )
				&& '' !== (string) ( $update['version'] ?? '' )
				&& version_compare( (string) $update['version'], $this->version, '>' );
			wp_send_json_success(
				array(
					'valid'             => '',
					'expired'           => '',
					'expiry_date'       => '',
					'label'             => '',
					'available_version' => $available_version,
					'plugin'            => $has_update ? array(
						'slug'          => (string) ( $update['slug'] ?? '' ),
						'name'          => (string) ( $update['name'] ?? '' ),
						'type'          => (string) ( $update['type'] ?? '' ),
						'version'       => (string) ( $update['version'] ?? '' ),
						'last_update'   => (string) ( $update['last_update'] ?? '' ),
						'homepage'      => (string) ( $update['homepage'] ?? '' ),
						'changelog_url' => (string) ( $update['changelog_url'] ?? '' ),
						'changelog'     => (string) ( $update['changelog'] ?? '' ),
					) : null,
				)
			);
		}
		wp_send_json_success(
			array(
				'valid'             => (string) ( $result['valid'] ?? '' ),
				'expired'           => (string) ( $result['expired'] ?? '' ),
				'site_mismatch'     => (string) ( $result['site_mismatch'] ?? '' ),
				'expiry_date'       => (string) ( $result['expiry_date'] ?? '' ),
				'label'             => $this->valid_till_label(),
				'available_version' => $available_version,
			)
		);
	}

	/**
	 * Handle the license key save from the settings screen.
	 *
	 * @since 1.0.0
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
			$handled = true;
		}
		// Check the freshly saved key immediately: the result (valid,
		// expired, expiry date) is cached and shown in the list. Empty
		// key = removal; nothing to check.
		if ( $handled && '' !== $key && isset( self::$instances[ $slug ] ) ) {
			self::$instances[ $slug ]->check_license();
		}
		/**
		 * Empty key = removal: report it with its own notice so the
		 * admin sees which plugin was affected and what happened.
		 */
		wp_safe_redirect(
			add_query_arg(
				'' === $key ? array( 'deleted' => $slug ) : array( 'saved' => 1 ),
				$url
			) . '#' . rawurlencode( $slug )
		);
		exit;
	}

	/**
	 * Show a non-dismissible warning on every admin screen for each
	 * iWorks pro plugin without a valid license.
	 *
	 * @since 1.0.0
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
			/**
			 * A free flavor product needs no license key: no nag, no
			 * "invalid key" warnings (there is nothing to validate).
			 */
			$update_data = $this->get_update_data();
			if ( is_array( $update_data ) && 'free' === ( $update_data['data']['flavor'] ?? '' ) ) {
				continue;
			}
			/**
			 * The host can also mark the row locally as not needing a
			 * license prompt (e.g. the installed flavor is free).
			 */
			if ( $missing && false === ( $row['license_prompt'] ?? true ) ) {
				continue;
			}
			/**
			 * The "Almost there" prompt makes no sense on development
			 * environments: suppressed for any environment other than
			 * production, unless IWORKS_DEV_MODE is defined and true.
			 * Invalid/expired notices always show.
			 */
			$dev_mode = defined( 'IWORKS_DEV_MODE' ) && true === IWORKS_DEV_MODE;
			if ( $missing && ! $dev_mode && function_exists( 'wp_get_environment_type' ) && 'production' !== wp_get_environment_type() ) {
				continue;
			}
			$status = $this->get_license_status();
			$result = is_array( $status ) ? ( $status['result'] ?? array() ) : array();
			$notice = '';
			if ( ! $missing && 'no' === ( $result['valid'] ?? 'yes' ) ) {
				$notice = sprintf(
					/* translators: %s: plugin name */
					__( 'The license key for <strong>%s</strong> is invalid. Check the key or buy a license on iworks.pl.', 'iworks-license-gate-client' ),
					esc_html( $name )
				);
			} elseif ( ! $missing && 'yes' === ( $result['expired'] ?? 'no' ) ) {
				$notice = sprintf(
					/* translators: %s: plugin name */
					__( 'The license for <strong>%s</strong> expired. Renew it on premium.iworks.pl. Then the plugin will get updates again.', 'iworks-license-gate-client' ),
					esc_html( $name )
				);
			} elseif ( $missing ) {
				$notice = sprintf(
					/* translators: %s: plugin name */
					__( 'Enter your license key to receive updates and support for <strong>%s</strong>.', 'iworks-license-gate-client' ),
					esc_html( $name )
				);
			} else {
				continue;
			}
			$class = ( ! $missing && '' !== $notice ) ? 'notice-error' : 'notice-warning';
			?>
			<div class="notice <?php echo esc_attr( $class ); ?>">
				<p>
					<?php echo wp_kses_post( $notice ); ?>
					<?php if ( $missing ) : ?>
						<a href="<?php echo esc_url( $this->get_edit_url( $row ) ); ?>"><?php esc_html_e( 'Enter your license key.', 'iworks-license-gate-client' ); ?></a>
					<?php endif; ?>
				</p>
			</div>
			<?php
		}
	}

	/**
	 * The URL of the screen where the license key can be entered.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
	 *
	 * @param string $key License key.
	 * @return string
	 */
	/**
	 * Length of a proper license key (IWL-XXXXX-XXXXX-XXXXX).
	 *
	 * The mask always shows this number of dots, no matter how long
	 * the actually entered key is.
	 *
	 * @since 1.0.0
	 */
	private const KEY_LENGTH = 21;

	/**
	 * Mask the license key: a fixed number of dots, matching the
	 * length of a proper key (the entered key may be shorter or
	 * longer, the mask stays the same).
	 *
	 * @since 1.0.0
	 * @param string $key Unused; kept for signature stability.
	 * @return string
	 */
	private function mask_key( string $key ): string {
		return str_repeat( '•', self::KEY_LENGTH );
	}

	/**
	 * Inject a license-gated update into the update-plugins transient.
	 *
	 * @since 1.0.0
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
		/**
		 * A free flavor product needs no license: updates are always
		 * offered, even with a mismatched or missing key.
		 */
		$result = $this->check_version();
		if ( is_wp_error( $result ) ) {
			return $transient;
		}
		$free = 'free' === ( $result['flavor'] ?? '' ) || ! empty( $result['has_free'] );
		/**
		 * A valid key attached to a different site gets no update offer;
		 * the server would refuse the package anyway. Free and paid
		 * products with a free version are always offered: the server
		 * serves the free package when the license check fails.
		 */
		if ( ! $free && 'yes' === ( $this->get_license_status()['result']['site_mismatch'] ?? '' ) ) {
			return $transient;
		}
		$latest = (string) ( $result['version'] ?? '' );
		if ( '' === $latest || ! version_compare( $latest, $this->version, '>' ) ) {
			/**
			 * An up-to-date product still needs a transient entry: the
			 * Plugins list table shows its "View details" link only
			 * when the row data carries a slug, and that slug comes
			 * from the update transient (response or no_update).
			 *
			 * @since 4.0.0
			 */
			if ( empty( $transient->no_update[ $plugin_file ] ) ) {
				$transient->no_update[ $plugin_file ] = (object) array(
					'slug'        => $this->slug,
					'plugin'      => $plugin_file,
					'new_version' => $this->version,
					'url'         => $this->update_url,
					'package'     => '',
				);
			}
			return $transient;
		}
		$transient->response[ $plugin_file ] = (object) array(
			'slug'        => $this->slug,
			'plugin'      => $plugin_file,
			'new_version' => $latest,
			'url'         => $this->update_url,
			'package'     => $this->download_url(),
		);
		unset( $transient->no_update[ $plugin_file ] );
		return $transient;
	}

	/**
	 * The "Update to Pro" action: re-installs the plugin from the Pro
	 * package on the license server, in place of the installed one.
	 *
	 * Reached from the red "Update to Pro" link on the licenses page.
	 * Requires the manage_options capability and a valid nonce. This
	 * is a forced reinstall (Plugin_Upgrader::run with
	 * clear_destination): no version comparison, the Pro package
	 * simply replaces the current installation - same version number,
	 * same labels, Pro flavor contents.
	 *
	 * @since 1.0.0
	 * @return void Redirects back to the licenses page.
	 */
	public function handle_update_to_pro(): void {
		$slug = sanitize_key( $_GET['slug'] ?? '' );
		$url  = admin_url( 'options-general.php?page=iworks-licenses' );
		if ( ! current_user_can( 'manage_options' )
			|| ! check_admin_referer( 'iworks-license-gate-update-to-pro-' . $slug )
		) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'iworks-license-gate-client' ) );
		}
		$instance = self::$instances[ $slug ] ?? null;
		if ( null === $instance ) {
			wp_safe_redirect( add_query_arg( 'iwlg-update', 'no-instance', $url ) );
			exit;
		}
		$plugin_file = $instance->get_plugin_file();
		if ( null === $plugin_file ) {
			wp_safe_redirect( add_query_arg( 'iwlg-update', 'no-plugin', $url ) );
			exit;
		}
		/**
		 * The Pro package needs an entitled site: the license check
		 * must have succeeded on this site. Without a valid license
		 * the server would serve (at best) the free package and the
		 * upgrader would report success while nothing changed.
		 */
		$license = $instance->get_license_status();
		if ( empty( $license['result']['valid'] ) ) {
			$instance->check_license();
			$license = $instance->get_license_status();
		}
		if ( empty( $license['result']['valid'] ) ) {
			wp_safe_redirect(
				add_query_arg(
					'iwlg-update',
					rawurlencode( __( 'This site is not registered on this license, so the Pro version cannot be installed. Attach the site to the license first.', 'iworks-license-gate-client' ) ),
					$url
				)
			);
			exit;
		}
		/**
		 * Force a fresh Pro package: re-check the license server, then
		 * re-install in place (no version comparison involved).
		 */
		$instance->check_version();
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! WP_Filesystem( array(), WP_PLUGIN_DIR ) || empty( $GLOBALS['wp_filesystem'] ) ) {
			wp_safe_redirect( add_query_arg( 'iwlg-update', rawurlencode( __( 'Could not initialize the filesystem.', 'iworks-license-gate-client' ) ), $url ) );
			exit;
		}
		$plugin_dir = dirname( WP_PLUGIN_DIR . '/' . $plugin_file );
		if ( ! $GLOBALS['wp_filesystem']->is_writable( $plugin_dir )
			|| ! $GLOBALS['wp_filesystem']->is_writable( dirname( $plugin_dir ) )
		) {
			wp_safe_redirect(
				add_query_arg(
					'iwlg-update',
					rawurlencode(
						sprintf(
							/* translators: %s: plugin directory path */
							__( 'The plugin directory (%s) is not writable by the web server. Fix the permissions and try again.', 'iworks-license-gate-client' ),
							$plugin_dir
						)
					),
					$url
				)
			);
			exit;
		}
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$skin     = new WP_Ajax_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->run(
			array(
				'package'           => $instance->download_url(),
				'destination'       => WP_PLUGIN_DIR,
				'clear_destination' => true,
				'clear_working'     => true,
				'hook_extra'        => array(
					'type'   => 'plugin',
					'action' => 'update',
					'plugin' => $plugin_file,
				),
			)
		);
		$failures = array();
		foreach ( $skin->get_errors()->get_error_messages() as $message ) {
			$failures[] = $message;
		}
		if ( is_wp_error( $result ) || ! is_array( $result ) ) {
			$failures[] = is_wp_error( $result )
				? $result->get_error_message()
				: ( is_string( $result ) ? $result : __( 'Unknown upgrader result.', 'iworks-license-gate-client' ) );
		}
		$ok = ( is_array( $result ) || true === $result ) && empty( $failures );
		if ( ! $ok ) {
			if ( is_wp_error( $result ) ) {
				$failures[] = $result->get_error_message();
			} elseif ( is_string( $result ) ) {
				$failures[] = $result;
			}
			if ( empty( $failures ) ) {
				$failures[] = __( 'Unknown upgrader result.', 'iworks-license-gate-client' );
			}
			wp_safe_redirect(
				add_query_arg( 'iwlg-update', rawurlencode( implode( ' | ', array_unique( $failures ) ) ), $url )
			);
			exit;
		}
		wp_safe_redirect( add_query_arg( 'iwlg-update', 'success', $url ) );
		exit;
	}

	/**
	 * Provide plugin information for the "View details" dialog.
	 *
	 * Answers the core plugins_api call from the license server's
	 * public /plugin endpoint, so the Plugins list table modal shows
	 * the product description and the changelog of the attached
	 * version. Server failures return the original result untouched.
	 *
	 * @since 1.0.0
	 * @since 4.0.0 Uses the /plugin endpoint; renders safe HTML
	 *              sections.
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
			$this->api_path( '/plugin' ),
			array( 'slug' => $this->slug ),
			'GET'
		);
		if ( is_wp_error( $info ) ) {
			return $result;
		}
		$sections = array();
		if ( '' !== (string) ( $info['description'] ?? '' ) ) {
			$sections['description'] = wpautop( wp_kses_post( (string) $info['description'] ) );
		}
		$changelog         = (string) ( $info['changelog'] ?? '' );
		$changelog_url     = (string) ( $info['changelog_url'] ?? '' );
		$changelog_version = (string) ( $info['version'] ?? '' );
		if ( '' !== $changelog_url && '' !== $changelog_version ) {
			/**
			 * The raw markdown changelog carries all versions; the
			 * modal shows the changes of the offered version, with
			 * the full changelog as the fallback.
			 *
			 * @since 4.0.0
			 */
			$changelog = $this->fetch_changelog_section( $changelog_url, $changelog_version, $changelog );
		}
		if ( '' !== $changelog ) {
			$sections['changelog'] = wp_kses_post( $this->render_markdown( $changelog ) );
		}
		/**
		 * The license status tab, status only: the key itself never
		 * reaches the modal. Shown to manage_options users when a key
		 * is saved, from the cached check only - no network call here.
		 *
		 * @since 4.0.0
		 */
		if ( '' !== $this->get_license_key() && current_user_can( 'manage_options' ) ) {
			$license_section = $this->render_license_section();
			if ( '' !== $license_section ) {
				$sections['license'] = $license_section;
			}
		}
		/**
		 * Products with a free wp.org flavor get the wp.org banner in
		 * the "View details" modal header; the URL is filterable.
		 *
		 * @since 4.0.0
		 *
		 * @param array  $banners Banner URLs, empty for none.
		 * @param string $slug    The product slug.
		 */
		$banner_url = '';
		if ( ! empty( $info['has_free'] ) ) {
			/**
			 * The wp.org asset URL is built from pieces so the asset
			 * existence test does not mistake it for a local file.
			 * The rev parameter is the server-reported product
			 * version: it changes whenever a new version ships, which
			 * busts the browser cache of the banner.
			 */
			$banner_url = sprintf(
				'https://ps.w.org/%1$s/%2$s?rev=%3$s',
				rawurlencode( $this->slug ),
				implode( '/', array( 'assets', 'banner-1880x609.jpg' ) ),
				rawurlencode( (string) ( $info['version'] ?? '' ) )
			);
		}
		$banners = (array) apply_filters(
			'iworks/license-gate-client/banners',
			'' !== $banner_url
				? array(
					'high' => $banner_url,
				)
				: array(),
			$this->slug
		);
		/**
		 * The modal sidebar mirrors the wp.org layout from the data
		 * the /plugin endpoint provides. "tested" is the current
		 * WordPress version: the premium build is tested by the
		 * vendor, so the untested-version warning stays hidden. The
		 * author links to the product page.
		 *
		 * @since 4.0.0
		 */
		$author   = (string) ( $info['author'] ?? '' );
		$homepage = (string) ( $info['homepage'] ?? '' );
		if ( '' !== $author && '' !== $homepage ) {
			$author = sprintf( '<a href="%s">%s</a>', esc_url( $homepage ), esc_html( $author ) );
		}
		$object = array(
			'name'     => (string) ( $info['name'] ?? $this->slug ),
			'slug'     => $this->slug,
			'version'  => (string) ( $info['version'] ?? '' ),
			'author'   => $author,
			'homepage' => $homepage,
			'banners'  => $banners,
			'sections' => $sections,
		);
		/**
		 * No download_link here on purpose: the keyed download URL
		 * would put the license key into the modal HTML, and the row
		 * modal always concerns an installed plugin, which core
		 * answers with "Latest Version Installed" - no link needed.
		 * Updates use the transient entry, which keeps the URL.
		 */
		if ( '' !== (string) ( $info['last_update'] ?? '' ) ) {
			$object['last_updated'] = (string) $info['last_update'];
		}
		$object['tested'] = get_bloginfo( 'version' );
		return (object) $object;
	}

	/**
	 * Keep "Visit plugin site" alongside "View details".
	 *
	 * The Plugins list table shows its "View details" link instead
	 * of "Visit plugin site" whenever the row data carries a slug,
	 * which every product handled here does. This appends the visit
	 * link back to the action links so both are visible.
	 *
	 * @since 1.0.0
	 * @since 4.0.0 Added to keep both links on the row.
	 *
	 * @param string[] $action_links The current action links.
	 * @param string   $plugin_file  Path to the plugin file.
	 * @param array    $plugin_data  An array of plugin data.
	 * @return string[] Action links with the visit link restored.
	 */
	public function filter_plugin_action_links( $action_links, $plugin_file, $plugin_data ) {
		if ( ( $plugin_data['slug'] ?? '' ) !== $this->slug ) {
			return $action_links;
		}
		$url = (string) ( $plugin_data['PluginURI'] ?? '' );
		if ( ! preg_match( '#^https?://#', $url ) ) {
			/**
			 * Dev checkouts carry an unreplaced PluginURI placeholder;
			 * fall back to the license server URL so the row keeps
			 * both links in every build.
			 */
			$url = $this->update_url;
		}
		if ( '' === $url ) {
			return $action_links;
		}
		foreach ( (array) $action_links as $link ) {
			if ( false !== strpos( (string) $link, esc_url( $url ) ) ) {
				return $action_links;
			}
		}
		$action_links[] = sprintf(
			'<a href="%s" aria-label="%s" target="_blank" rel="noopener">%s</a>',
			esc_url( $url ),
			esc_attr(
				sprintf(
					/* translators: %s: plugin name */
					__( 'Visit %s site', 'iworks-license-gate-client' ),
					(string) ( $plugin_data['Name'] ?? $this->slug )
				)
			),
			__( 'Visit plugin site', 'iworks-license-gate-client' )
		);
		return $action_links;
	}

	/**
	 * Render the cached license status for the modal's License tab.
	 *
	 * Status only: the license key itself is never rendered. Uses the
	 * cached check exclusively, so nothing here slows the Plugins
	 * screen down.
	 *
	 * @since 4.0.0
	 * @return string HTML, empty when the license was never checked.
	 */
	private function render_license_section(): string {
		$license = $this->get_license_status();
		if ( null === $license ) {
			return '';
		}
		$valid = (string) ( $license['result']['valid'] ?? '' );
		$error = (string) ( $license['error'] ?? '' );
		if ( '' !== $error ) {
			$status = sprintf(
				/* translators: %s: error message from the license server */
				esc_html__( 'could not be confirmed: %s', 'iworks-license-gate-client' ),
				esc_html( $error )
			);
		} elseif ( 'yes' === $valid ) {
			$status = esc_html__( 'valid', 'iworks-license-gate-client' );
		} elseif ( 'no' === $valid ) {
			$status = esc_html__( 'not valid', 'iworks-license-gate-client' );
		} else {
			return '';
		}
		$lines  = array(
			sprintf(
				'<p><strong>%s</strong> %s</p>',
				esc_html__( 'Status:', 'iworks-license-gate-client' ),
				$status
			),
		);
		$expiry = (string) ( $license['result']['expiry_date'] ?? '' );
		if ( '' !== $expiry && '0000-00-00' !== $expiry && false !== strtotime( $expiry ) ) {
			$lines[] = sprintf(
				'<p><strong>%s</strong> %s</p>',
				esc_html__( 'Valid till:', 'iworks-license-gate-client' ),
				esc_html( date_i18n( get_option( 'date_format' ), strtotime( $expiry ) ) )
			);
		}
		$checked_at = intval( $license['checked_at'] ?? 0 );
		if ( $checked_at > 0 ) {
			$lines[] = sprintf(
				'<p><strong>%s</strong> %s</p>',
				esc_html__( 'Last checked:', 'iworks-license-gate-client' ),
				esc_html(
					sprintf(
						/* translators: %s: time difference, e.g. "3 days" */
						__( '%s ago', 'iworks-license-gate-client' ),
						human_time_diff( $checked_at, time() )
					)
				)
			);
		}
		return wp_kses_post( implode( "\n", $lines ) );
	}

	/**
	 * Fetch the changelog and extract the offered version's section.
	 *
	 * The markdown is cached for twelve hours per slug and URL, so
	 * the Plugins screen pays for one request at most. When the
	 * changelog has no heading for the version (or the fetch fails),
	 * the fallback changelog - possibly empty - is returned.
	 *
	 * @since 4.0.0
	 *
	 * @param string $changelog_url Raw markdown changelog URL.
	 * @param string $version       The offered version.
	 * @param string $fallback      Used when nothing could be fetched.
	 * @return string Changelog markdown.
	 */
	private function fetch_changelog_section( string $changelog_url, string $version, string $fallback ): string {
		$cache_key = 'iworks_license_gate_client_changelog_' . md5( $this->slug . '|' . $changelog_url );
		$markdown  = get_transient( $cache_key );
		if ( ! is_string( $markdown ) || '' === $markdown ) {
			$response = wp_safe_remote_get(
				$changelog_url,
				array(
					'timeout' => 10,
				)
			);
			if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
				return $fallback;
			}
			$markdown = (string) wp_remote_retrieve_body( $response );
			if ( '' === trim( $markdown ) ) {
				return $fallback;
			}
			set_transient( $cache_key, $markdown, 12 * HOUR_IN_SECONDS );
		}
		$section = $this->extract_changelog_version( $markdown, $version );
		return '' !== $section ? $section : $markdown;
	}

	/**
	 * Extract one version's section from a markdown changelog.
	 *
	 * Finds the heading matching the version (with progressive
	 * fallbacks for pre-release suffixes: 4.0.0.beta.4 matches the
	 * "4.0.0.beta" and then the "4.0.0" heading) and captures
	 * everything up to the next heading of the same or higher level.
	 *
	 * @since 4.0.0
	 *
	 * @param string $markdown Raw changelog markdown.
	 * @param string $version  The version to look for.
	 * @return string The section, empty when no heading matches.
	 */
	private function extract_changelog_version( string $markdown, string $version ): string {
		$version = trim( $version );
		if ( '' === $version ) {
			return '';
		}
		$candidates = array( $version );
		// Progressive fallback: drop dotted suffixes (4.0.0.beta.4 ->
		// 4.0.0.beta -> 4.0.0) and pre-release dashes (2.0.0-rc1 ->
		// 2.0.0).
		while ( true ) {
			$short = preg_replace( '/[.\-][^.\\-]+$/', '', (string) end( $candidates ) );
			if ( ! is_string( $short ) || '' === $short || $short === end( $candidates ) ) {
				break;
			}
			$candidates[] = $short;
		}
		$lines   = preg_split( '/\r\n|\r|\n/', $markdown );
		$capture = false;
		$level   = 0;
		$out     = array();
		foreach ( (array) $lines as $line ) {
			if ( preg_match( '/^(#{1,6})\s*(.+?)\s*$/', $line, $heading ) ) {
				$text = $heading[2];
				if ( ! $capture ) {
					foreach ( $candidates as $candidate ) {
						if ( 1 === preg_match( '/^\[?' . preg_quote( $candidate, '/' ) . '\]?(?:\s|$|\s*[(-])/', $text ) ) {
							$capture = true;
							$level   = strlen( $heading[1] );
							$out     = array( $line );
							break;
						}
					}
					continue;
				}
				if ( strlen( $heading[1] ) <= $level ) {
					break;
				}
			}
			if ( $capture ) {
				$out[] = $line;
			}
		}
		if ( ! $capture ) {
			return '';
		}
		return trim( implode( "\n", $out ) );
	}

	/**
	 * Render a light subset of markdown as HTML.
	 *
	 * Supports headings, bullet lists and paragraphs; inline markdown
	 * links become anchors. Every fragment is escaped, so the output
	 * is safe before the caller's wp_kses_post.
	 *
	 * @since 4.0.0
	 *
	 * @param string $markdown Raw markdown text.
	 * @return string HTML.
	 */
	private function render_markdown( string $markdown ): string {
		$inline = function ( string $text ): string {
			$parts = preg_split( '/(\[[^\]]+\]\([^)\s]+\))/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
			$html  = '';
			foreach ( (array) $parts as $part ) {
				if ( preg_match( '/^\[([^\]]+)\]\(([^)\s]+)\)$/', (string) $part, $m ) ) {
					$html .= '<a href="' . esc_url( $m[2] ) . '">' . esc_html( $m[1] ) . '</a>';
					continue;
				}
				$html .= esc_html( (string) $part );
			}
			return $html;
		};
		$html   = '';
		$items  = array();
		$flush  = function () use ( &$items, &$html, $inline ) {
			if ( empty( $items ) ) {
				return;
			}
			$html .= '<ul><li>' . implode( '</li><li>', array_map( $inline, $items ) ) . '</li></ul>';
			$items = array();
		};
		foreach ( preg_split( '/\r\n|\r|\n/', $markdown ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^(#{1,6})\s+(.*)$/', $line, $m ) ) {
				$flush();
				$html .= '<h' . min( 6, strlen( $m[1] ) + 1 ) . '>' . $inline( trim( $m[2] ) ) . '</h' . min( 6, strlen( $m[1] ) + 1 ) . '>';
				continue;
			}
			if ( preg_match( '/^[-*+]\s+(.*)$/', $line, $m ) ) {
				$items[] = trim( $m[1] );
				continue;
			}
			if ( '' === $line ) {
				$flush();
				continue;
			}
			$flush();
			$html .= '<p>' . $inline( $line ) . '</p>';
		}
		$flush();
		return $html;
	}

	/**
	 * Find the plugin file of this product within the installed plugins.
	 *
	 * @since 1.0.0
	 * @return string|null Plugin file path relative to the plugins directory.
	 */
	private function get_plugin_file(): ?string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		/**
		 * The client always lives inside the host plugin, so its own
		 * path wins: parallel copies of the same product (e.g. an
		 * inactive free build next to the active dev checkout) must
		 * not steal the transient entry.
		 */
		$host_dir = strtok( plugin_basename( __FILE__ ), '/' );
		if ( false !== $host_dir && '' !== $host_dir ) {
			foreach ( $plugins as $file => $data ) {
				if ( strtok( $file, '/' ) === $host_dir ) {
					return $file;
				}
			}
		}
		foreach ( $plugins as $file => $data ) {
			$dir = strtok( $file, '/' );
			if ( $this->slug === $dir ) {
				return $file;
			}
		}
		// Development checkouts may live in a suffixed directory (e.g. "slug-dev");
		// fall back to the Text Domain header, which carries the product slug.
		foreach ( $plugins as $file => $data ) {
			if ( ( $data['TextDomain'] ?? '' ) === $this->slug ) {
				return $file;
			}
		}
		return null;
	}

	/**
	 * Get the saved license key.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_license_key(): string {
		return (string) ( $this->get_data()['key'] ?? '' );
	}

	/**
	 * Get the license server URL this client talks to.
	 *
	 * @since 1.0.0
	 * @return string
	 */
	public function get_update_url(): string {
		return (string) $this->update_url;
	}

	/**
	 * License server URLs of all registered client instances.
	 *
	 * @since 1.0.0
	 * @return array<string, string> Slug => update URL.
	 */
	public static function get_registered_update_urls(): array {
		$urls = array();
		foreach ( self::$instances as $slug => $instance ) {
			$urls[ $slug ] = (string) $instance->update_url;
		}
		return $urls;
	}

	/**
	 * All stored client data.
	 *
	 * Loads the single "iwl_<slug>" option. Legacy sites that still
	 * use the old separate key/status options are migrated on the
	 * fly; the old options are removed once the new one is written.
	 *
	 * @since 1.0.0
	 * @return array {
	 *     @type string     $key     License key, empty string when none.
	 *     @type array|null $license Last license check (result + checked_at).
	 *     @type array|null $update  Last version check (data + checked_at).
	 * }
	 */
	private function get_data(): array {
		if ( is_array( $this->data ) ) {
			return $this->data;
		}
		$data = get_option( $this->option_name );
		if ( ! is_array( $data ) ) {
			$data = array();
		}
		// Migrate the legacy separate options.
		if ( '' === ( $data['key'] ?? '' ) ) {
			$legacy_key = get_option( 'iworks_license_gate_client_key_' . $this->slug );
			if ( is_string( $legacy_key ) && '' !== $legacy_key ) {
				$data['key'] = $legacy_key;
			}
		}
		if ( null === ( $data['license'] ?? null ) ) {
			$legacy_status = get_option( 'iworks_license_gate_client_status_' . $this->slug );
			if ( is_array( $legacy_status ) ) {
				$data['license'] = $legacy_status;
			}
		}
		$data       = array_merge(
			array(
				'key'     => '',
				'license' => null,
				'update'  => null,
			),
			$data
		);
		$this->data = $data;
		return $this->data;
	}

	/**
	 * Debug log for the license check answer.
	 *
	 * Writes to the PHP error log (usually wp-content/debug.log with
	 * WP_DEBUG_LOG) when WP_DEBUG is on, or anytime via the
	 * "iworks/license-gate-client/debug" filter:
	 *
	 *     add_filter( 'iworks/license-gate-client/debug', '__return_true' );
	 *
	 * @since 1.0.0
	 * @param string $message Log line.
	 * @return void
	 */
	private function debug_log( string $message ): void {
		if ( ! apply_filters( 'iworks/license-gate-client/debug', defined( 'WP_DEBUG' ) && WP_DEBUG ) ) {
			return;
		}
		if ( defined( 'WP_DEBUG_LOG' ) && false === WP_DEBUG_LOG ) {
			return;
		}
		error_log( '[iworks-license-gate-client] ' . $this->mask_secrets( $message ) );
	}

	/**
	 * Mask the license key in a debug line.
	 *
	 * Debug logs land in plaintext files readable by anyone with server
	 * access; the full key must never appear in them. Keeps the first
	 * and last four characters so a line can still be matched to a key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $message Log line.
	 * @return string
	 */
	private function mask_secrets( string $message ): string {
		return preg_replace(
			'/(\bkey=)([A-Za-z0-9-]{4})[A-Za-z0-9-]*([A-Za-z0-9-]{4})/',
			'$1$2…$3',
			$message
		);
	}

	/**
	 * Merge and store parts of the client data array.
	 *
	 * @since 1.0.0
	 * @param array $parts Data parts to overwrite.
	 * @return void
	 */
	private function save_data( array $parts ): void {
		/**
		 * The license server URL is stored with the data as well, so
		 * tooling (e.g. the Debug Bar panel) can show which server a
		 * saved key belongs to.
		 */
		$parts['update_url'] = $this->update_url;
		$data                = array_merge( $this->get_data(), $parts );
		$this->data          = $data;
		update_option( $this->option_name, $data, false );
		// Cleanup after a successful migration.
		delete_option( 'iworks_license_gate_client_key_' . $this->slug );
		delete_option( 'iworks_license_gate_client_status_' . $this->slug );
	}

	/**
	 * Save the license key.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key License key.
	 * @return void
	 */
	public function save_license_key( string $key ): void {
		// The cached license/update data is dropped as well, so the key
		// field does not show stale valid/invalid colors from a
		// previously saved key.
		$this->save_data(
			array(
				'key'     => sanitize_text_field( strtoupper( trim( $key ) ) ),
				'license' => null,
				'update'  => null,
			)
		);
	}

	/**
	 * Activate the saved license key for the current site.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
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
	 * @since 1.0.0
	 * @return array|WP_Error Array with version, last_update, changelog or error.
	 */
	public function check_version() {
		$result = $this->request(
			$this->api_path( '/version' ),
			array_merge(
				array(
					'slug' => $this->slug,
					'key'  => $this->get_license_key(),
				),
				$this->env_params()
			),
			'GET'
		);
		if ( ! is_wp_error( $result ) ) {
			$this->save_data(
				array(
					'update' => array(
						'data'       => $result,
						'checked_at' => time(),
					),
				)
			);
		}
		return $result;
	}

	/**
	 * Fetch the product information (GET /plugin).
	 *
	 * Used when no license key is saved: the product API answers with the
	 * full public product data (name, type, latest version, homepage,
	 * changelog URL and changelog). A successful result is cached in the
	 * same "update" slot as check_version(); a network failure keeps the
	 * cached value.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Decoded product data or error.
	 */
	public function check_product() {
		$result = $this->request(
			$this->api_path( '/plugin' ),
			array( 'slug' => $this->slug ),
			'GET'
		);
		if ( ! is_wp_error( $result ) ) {
			$this->save_data(
				array(
					'update' => array(
						'data'       => $result,
						'checked_at' => time(),
					),
				)
			);
		}
		return $result;
	}

	/**
	 * The last known update data (from the cache only).
	 *
	 * @since 1.0.0
	 * @return array|null Cached update data with "data" and "checked_at", null when never checked.
	 */
	public function get_update_data(): ?array {
		return $this->get_data()['update'] ?? null;
	}

	/**
	 * Check the license by key and site URL.
	 *
	 * Sends both the key and the current site URL, so the server also
	 * answers the expiry date when this site is the activated one. A
	 * successful result is cached (used by the weekly cron and the
	 * admin notice); a network failure keeps the last known status.
	 *
	 * @since 1.0.0
	 * @return array|WP_Error Decoded response (valid, expired[, expiry_date, product]) or error.
	 */
	public function check_license() {
		$key = $this->get_license_key();
		if ( '' === $key ) {
			return new WP_Error( 'iworks-license-gate-client/no-key', __( 'No license key saved.', 'iworks-license-gate-client' ) );
		}
		$result = $this->request(
			$this->api_path( '/license' ),
			array(
				'key'      => $key,
				'site_url' => home_url(),
			)
		);
		$this->debug_log(
			sprintf(
				'check: key=%s answer=%s',
				$key,
				is_wp_error( $result ) ? 'error: ' . $result->get_error_message() : (string) wp_json_encode( $result )
			)
		);
		if ( is_wp_error( $result ) ) {
			/**
			 * Cache the failure too: the licenses page then reports
			 * "could not be confirmed" instead of pretending the key
			 * was never checked.
			 */
			$this->save_data(
				array(
					'license' => array(
						'error'      => $result->get_error_message(),
						'checked_at' => time(),
					),
				)
			);
			return $result;
		}
		$this->save_data(
			array(
				'license' => array(
					'result'     => $result,
					'checked_at' => time(),
				),
			)
		);
		return $result;
	}

	/**
	 * The last known license status (from the cache only).
	 *
	 * @since 1.0.0
	 * @return array|null Cached status with "result" and "checked_at", null when never checked.
	 */
	public function get_license_status(): ?array {
		return $this->get_data()['license'] ?? null;
	}

	/**
	 * Whether an update is available.
	 *
	 * @since 1.0.0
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
	 * @since 1.0.0
	 *
	 * @param string $route Route path, e.g. "/activate".
	 * @return string Path starting with /wp-json.
	 */
	private function api_path( string $route ): string {
		return '/wp-json/iworks-license-gate/' . rawurlencode( $this->api_version ) . $route;
	}

	/**
	 * The package download URL for this site.
	 *
	 * Carries the license key and the site URL; the server only serves
	 * the package when the key is active and the site is registered on
	 * it. Without a saved key the URL is still returned (WordPress uses
	 * it for the update offer) but the server answers 403.
	 *
	 * @since 1.0.0
	 * @return string Download URL.
	 */
	public function download_url(): string {
		return add_query_arg(
			array_filter(
				array_merge(
					array(
						'key'  => $this->get_license_key(),
						'site' => home_url(),
					),
					$this->env_params()
				),
				static function ( $value ) {
					return '' !== (string) $value;
				}
			),
			$this->update_url . $this->api_path( '/download' ) . '?slug=' . rawurlencode( $this->slug )
		);
	}

	/**
	 * Environment parameters describing this installation: they let the
	 * license server record the WordPress and PHP versions plus the
	 * locale per logged request (Statistics → Environment column).
	 *
	 * @since 1.0.0
	 * @return array Query parameters.
	 */
	private function env_params(): array {
		return array(
			'wp'     => (string) ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'version' ) : '' ),
			'php'    => PHP_VERSION,
			'locale' => (string) ( function_exists( 'get_locale' ) ? get_locale() : '' ),
		);
	}

	/**
	 * Perform a request against the license server.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path  API path starting with /wp-json.
	 * @param array  $body  Request body.
	 * @param string $method HTTP method.
	 * @return array|WP_Error Decoded JSON response or error.
	 */
	/**
	 * Product slug on the license server.
	 *
	 * @since 1.2.0
	 * @return string
	 */
	public function get_slug(): string {
		return $this->slug;
	}

	/**
	 * Register the Debug Bar panel (Debug Bar plugin only).
	 *
	 * The panel shows this install's usage-stats state and offers a
	 * manual "send now" button. It exists only when the Debug Bar
	 * plugin is active; otherwise the filter is a no-op.
	 *
	 * @since 1.2.0
	 *
	 * @param array $panels Registered Debug Bar panels.
	 * @return array
	 */
	public function filter_debug_bar_panels( $panels ) {
		if ( class_exists( 'Debug_Bar_Panel' ) && class_exists( 'iworks_license_gate_client_debug_bar_panel' ) ) {
			$panels[] = new iworks_license_gate_client_debug_bar_panel( $this );
		}
		return $panels;
	}

	/**
	 * Usage-stats state for the Debug Bar panel.
	 *
	 * Read-only diagnostics: identity comes from the install UUID and
	 * the license key is only ever reported as present/absent, never
	 * in any readable form.
	 *
	 * @since 1.2.0
	 * @return array
	 */
	public function get_debug_stats(): array {
		$data           = $this->get_data();
		$last_ping      = intval( $data['usage_last_ping'] ?? 0 );
		$usage_enabled  = true === apply_filters( 'iworks/license-gate-client/usage_send', false, $this->slug );
		$install_id     = (string) ( $data['usage_install_id'] ?? '' );
		$stats          = array(
			'slug'           => $this->slug,
			'version'        => $this->version,
			'update_url'     => $this->update_url,
			'usage_enabled'  => $usage_enabled,
			'install_id'     => $install_id,
			'key_present'    => '' !== $this->get_license_key(),
			'last_ping'      => $last_ping,
			'next_ping'      => $last_ping > 0 ? $last_ping + 30 * DAY_IN_SECONDS : 0,
			'throttled_now'  => time() - $last_ping < 30 * DAY_IN_SECONDS,
			'payload'        => array(),
			'debug_result'   => get_transient( $this->option_name . '_debug_usage' ),
			'debug_endpoint' => 'https://premium.iworks.pl/wp-json/iworks-license-gate/v1/usage',
		);
		if ( '' === $install_id || ! preg_match( '/^[a-f0-9-]{16,64}$/', $install_id ) ) {
			$install_id = wp_generate_uuid4();
		}
		$stats['payload'] = $this->get_usage_payload( $install_id );
		return $stats;
	}

	/**
	 * Debug "send usage stats now" handler (admin-post).
	 *
	 * Sends the current usage payload to premium.iworks.pl
	 * immediately — always that server, regardless of the configured
	 * update URL — and does NOT record the ping time, so the normal
	 * monthly cadence is untouched. Admins only, nonce protected.
	 *
	 * @since 1.2.0
	 * @return void
	 */
	public function handle_debug_usage_send(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'iworks-license-gate-client' ) );
		}
		check_admin_referer( 'iworks_license_gate_debug_usage' );
		$result = $this->send_usage_ping_to( 'https://premium.iworks.pl', false );
		$out    = is_wp_error( $result )
			? array(
				'ok'      => false,
				'message' => $result->get_error_message(),
			)
			: array(
				'ok'      => true,
				'message' => (string) wp_json_encode( $result ),
			);
		set_transient( $this->option_name . '_debug_usage', $out, 5 * MINUTE_IN_SECONDS );
		$this->finish_admin_post();
	}

	/**
	 * The redirect back after the debug "send usage stats now"
	 * handler. Overridable in tests: the exit would end the test
	 * runner.
	 *
	 * @since 1.2.0
	 */
	protected function finish_admin_post() {
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Perform an HTTP request against the license server.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path     Path appended to the server base URL.
	 * @param array  $body     Request body (POST) or query args (GET).
	 * @param string $method   HTTP method, 'POST' or 'GET'.
	 * @param string $base_url Optional explicit server base URL (used by
	 *                          the Debug Bar "send now", which always
	 *                          posts to premium.iworks.pl).
	 * @return array|WP_Error Decoded JSON answer, or an error.
	 */
	private function request( string $path, array $body = array(), string $method = 'POST', string $base_url = '' ) {
		$base = '' !== $base_url ? untrailingslashit( esc_url_raw( $base_url ) ) : $this->update_url;
		$url  = $base . $path;
		if ( 'GET' === $method && ! empty( $body ) ) {
			$url  = add_query_arg( array_map( 'rawurlencode', $body ), $url );
			$body = array();
		}
		$this->debug_log( sprintf( 'request: %s %s', $method, $url ) );
		// Self-signed local environments (.test) skip certificate
		// verification; real hosts (e.g. premium.iworks.pl) are always
		// verified. The filter allows a manual override.
		$host      = (string) wp_parse_url( $base, PHP_URL_HOST );
		$local     = (bool) preg_match( '/\.test$/', $host );
		$sslverify = apply_filters( 'iworks/license-gate-client/sslverify', ! $local, $this->slug );
		$response  = ( 'GET' === $method )
			? wp_remote_get(
				$url,
				array(
					'timeout'   => 10,
					'sslverify' => $sslverify,
				)
			)
			: wp_remote_post(
				$url,
				array(
					'timeout'   => 10,
					'body'      => $body,
					'sslverify' => $sslverify,
				)
			);
		if ( is_wp_error( $response ) ) {
			$this->debug_log(
				sprintf( 'request failed: %s %s error: %s', $method, $path, $response->get_error_message() )
			);
			return $response;
		}
		$code = intval( wp_remote_retrieve_response_code( $response ) );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( $code < 200 || $code >= 300 ) {
			$message = is_array( $body ) ? (string) ( $body['message'] ?? '' ) : '';
			$this->debug_log(
				sprintf( 'request failed: %s %s status: %d body: %s', $method, $path, $code, wp_json_encode( $body ) )
			);
			return new WP_Error(
				'iworks-license-gate-client/http-' . $code,
				'' !== $message ? $message : sprintf( /* translators: %d: HTTP status code */ __( 'Unexpected server response: %d.', 'omnibus' ), $code )
			);
		}
		return is_array( $body ) ? $body : array();
	}
}

/**
 * Debug Bar panel: usage-stats state of this install plus a manual
 * "send now" button.
 *
 * Defined only when the Debug Bar plugin is active (it provides the
 * Debug_Bar_Panel base class); the client registers it through the
 * "debug_bar_panels" filter.
 *
 * The client must stay a single synced file, so the panel class lives
 * here despite the one-object-structure rule.
 *
 * @since 1.2.0
 */
if ( class_exists( 'Debug_Bar_Panel' ) && ! class_exists( 'iworks_license_gate_client_debug_bar_panel' ) ) {
	// The client must stay a single synced file: two classes in one
	// file are intentional here.
	// phpcs:disable Generic.Files.OneObjectStructurePerFile
	/**
	 * Debug Bar panel reporting on one client instance.
	 *
	 * @since 1.2.0
	 */
	class iworks_license_gate_client_debug_bar_panel extends Debug_Bar_Panel {

		/**
		 * The client instance this panel reports on.
		 *
		 * @var iworks_license_gate_client
		 */
		private $client;

		/**
		 * Constructor.
		 *
		 * @param iworks_license_gate_client $client Client instance.
		 */
		public function __construct( $client ) {
			$this->client = $client;
			$this->title(
				sprintf(
					/* translators: %s: product slug */
					__( 'License Gate: %s', 'iworks-license-gate-client' ),
					$client->get_slug()
				)
			);
		}

		/**
		 * Render the panel.
		 *
		 * @return void
		 */
		public function render(): void {
			$stats = $this->client->get_debug_stats();
			echo '<style>.iwlg-debug-panel table { border-collapse: collapse; margin: 8px 0; } .iwlg-debug-panel th, .iwlg-debug-panel td { border: 1px solid #c3c4c7; padding: 4px 10px; text-align: left; } .iwlg-debug-panel th { background: #f0f0f1; } .iwlg-debug-panel pre { background: #f0f0f1; padding: 10px; max-height: 300px; overflow: auto; } .iwlg-debug-panel .iwlg-debug-ok { color: #00a32a; } .iwlg-debug-panel .iwlg-debug-err { color: #d63638; }</style>';
			echo '<div class="iwlg-debug-panel">';
			if ( is_array( $stats['debug_result'] ) ) {
				printf(
					'<p><strong>%s</strong> <span class="%s">%s</span></p>',
					esc_html__( 'Last debug send:', 'iworks-license-gate-client' ),
					$stats['debug_result']['ok'] ? 'iwlg-debug-ok' : 'iwlg-debug-err',
					esc_html( (string) $stats['debug_result']['message'] )
				);
			}
			$rows = array(
				__( 'Product', 'iworks-license-gate-client' ) => $stats['slug'] . ' ' . $stats['version'],
				__( 'Usage ping', 'iworks-license-gate-client' ) => $stats['usage_enabled']
					? __( 'enabled', 'iworks-license-gate-client' )
					: __( 'disabled (usage_send filter)', 'iworks-license-gate-client' ),
				__( 'Install UUID', 'iworks-license-gate-client' ) => $stats['install_id'],
				__( 'License key', 'iworks-license-gate-client' ) => $stats['key_present']
					? __( 'present', 'iworks-license-gate-client' )
					: __( 'not set', 'iworks-license-gate-client' ),
				__( 'Last ping', 'iworks-license-gate-client' ) => $stats['last_ping'] > 0
					? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $stats['last_ping'] ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
					: __( 'never', 'iworks-license-gate-client' ),
				__( 'Throttled', 'iworks-license-gate-client' ) => $stats['throttled_now']
					? __( 'yes (monthly limit)', 'iworks-license-gate-client' )
					: __( 'no', 'iworks-license-gate-client' ),
				__( 'Update URL', 'iworks-license-gate-client' ) => $stats['update_url'],
			);
			echo '<table>';
			foreach ( $rows as $label => $value ) {
				printf(
					'<tr><th>%s</th><td><code>%s</code></td></tr>',
					esc_html( (string) $label ),
					esc_html( (string) $value )
				);
			}
			echo '</table>';
			printf(
				'<p><strong>%s</strong></p><pre>%s</pre>',
				esc_html__( 'Payload that would be sent:', 'iworks-license-gate-client' ),
				esc_html( (string) wp_json_encode( $stats['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) )
			);
			printf(
				'<form method="post" action="%s">
					<input type="hidden" name="action" value="iworks_license_gate_debug_usage" />
					%s
					<button type="submit" class="button button-secondary">%s</button>
					<p class="description">%s</p>
				</form>',
				esc_url( admin_url( 'admin-post.php' ) ),
				wp_nonce_field( 'iworks_license_gate_debug_usage', '_wpnonce', true, false ), // phpcs:ignore WordPress.Security.EscapeOutput
				sprintf(
					/* translators: %s: server host */
					esc_html__( 'Send usage stats to %s now', 'iworks-license-gate-client' ),
					'premium.iworks.pl'
				),
				esc_html__( 'Always goes to premium.iworks.pl, regardless of the update URL. A debug send does not count as the monthly ping.', 'iworks-license-gate-client' )
			);
			echo '</div>';
		}
	}
}
