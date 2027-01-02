<?php
/**
 * PHPUnit bootstrap.
 *
 * Defines ABSPATH and minimal WordPress function stubs so the plugin's
 * class files can be loaded and pure-logic methods unit tested without a
 * full WordPress installation.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

define( 'DAY_IN_SECONDS', 86400 );

define( 'MINUTE_IN_SECONDS', 60 );

define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );

define( 'YEAR_IN_SECONDS', 365 * DAY_IN_SECONDS );

define( 'HOUR_IN_SECONDS', 3600 );

define( 'MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS );

// wpdb fetch-mode constants.
define( 'OBJECT', 'OBJECT' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );

/**
 * The plugin version constant, as omnibus.php would define it; some
 * classes print it (Debug Bar panel plugin info).
 *
 * @since 4.0.0
 */
if ( ! defined( 'IWORKS_OMNIBUS_VERSION' ) ) {
	define( 'IWORKS_OMNIBUS_VERSION', 'PLUGIN_VERSION' );
}

require_once __DIR__ . '/../vendor/autoload.php';

/**
 * Minimal WordPress API stubs.
 *
 * Only what the plugin needs at load time and in the tested methods.
 */

function __( $text, $domain = 'default' ) {
	return $text;
}

function _x( $text, $context, $domain = 'default' ) {
	return $text;
}

function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}

function esc_html__( $text, $domain = 'default' ) {
	return $text;
}

function esc_attr__( $text, $domain = 'default' ) {
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
}

function esc_url( $url ) {
	return $url;
}

function esc_html_e( $text, $domain = 'default' ) {
	echo esc_html( $text );
}

function esc_attr_e( $text, $domain = 'default' ) {
	echo esc_attr( $text );
}

function add_action( ...$args ) {
	if ( isset( $args[0], $args[1] ) && 'init' === $args[0] && is_array( $args[1] ) && isset( $args[1][1] ) ) {
		$GLOBALS['__test_actions'][] = array( $args[0], array( $args[1][1] ) );
	}
	$GLOBALS['__test_added_actions'][ $args[0] ?? '' ][] = $args[1] ?? null;
	return true;
}

function do_action( $tag, ...$args ) {
	$GLOBALS['__test_doing_actions'][ $tag ] = true;
	return true;
}

function add_shortcode( $tag, $callback ) {
	return true;
}

/**
 * Minimal working filter registry so tests can exercise code paths that
 * depend on filters actually applying (e.g. option name prefixes).
 */
$GLOBALS['__test_filters'] = array();

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['__test_filters'][ $tag ][] = compact( 'callback', 'priority', 'accepted_args' );
	return true;
}

function remove_action( $hook_name, $callback, $priority = 10, $accepted_args = 1 ) {
	return true;
}

function apply_filters( $tag, $value, ...$args ) {
	foreach ( $GLOBALS['__test_filters'][ $tag ] ?? array() as $hook ) {
		$value = call_user_func_array( $hook['callback'], array_merge( array( $value ), $args ) );
	}
	return $value;
}

	/**
	 * Faithful-enough subset of core sanitize_title(): lowercase, spaces and
	 * underscores are preserved, everything tests rely on is deterministic.
	 */
function sanitize_title( $title ) {
	$title = strtolower( (string) $title );
	$title = preg_replace( '/\s+/', '-', trim( $title ) );
	return $title;
}

/**
 * Keys are lowercased and non-alphanumerics become dashes/underscores;
 * the license gate client uses it for option-name parts.
 *
 * @since 4.0.0
 */
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}

/**
 * URL/path helper used by the license gate client constructor.
 *
 * @since 4.0.0
 */
if ( ! function_exists( 'untrailingslashit' ) ) {
	function untrailingslashit( $value ) {
		return rtrim( (string) $value, '/' );
	}
}

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return (string) $url;
	}
}

/**
 * The iWorks Licenses screen stub: the page registration is recorded
 * so tests can assert the admin menu wiring.
 *
 * @since 4.0.0
 */
if ( ! function_exists( 'add_options_page' ) ) {
	function add_options_page( $page_title, $menu_title, $capability, $menu_slug, $callback ) {
		$GLOBALS['__test_options_pages'][] = array(
			'page_title' => $page_title,
			'menu_title' => $menu_title,
			'capability' => $capability,
			'menu_slug'  => $menu_slug,
			'callback'   => $callback,
		);
	}
}

if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
		$field = '<input type="hidden" name="' . $name . '" value="testnonce-' . $action . '" />';
		if ( $echo ) {
			echo $field;
		}
		return $field;
	}
}

if ( ! function_exists( 'submit_button' ) ) {
	function submit_button( $text = null, $type = 'primary', $name = 'submit', $wrap = true, $other = '' ) {
		echo '<button type="submit">' . esc_html( (string) $text ) . '</button>';
	}
}

if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return 'https://example.org' . $path;
	}
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, $component );
	}
}

/**
 * HTTP API stubs: every request is recorded in __test_remote_requests
 * and the canned __test_remote_response (code + body) is returned.
 *
 * @since 4.0.0
 */
$GLOBALS['__test_remote_requests'] = array();
$GLOBALS['__test_remote_response'] = array(
	'code' => 200,
	'body' => '{}',
);

/**
 * Transient storage for tests that exercise caching.
 *
 * @since 4.0.0
 */
$GLOBALS['__test_transients'] = array();

function get_transient( $key ) {
	return $GLOBALS['__test_transients'][ $key ] ?? false;
}

/**
 * GMT-to-local formatter stub: deterministic, format-independent.
 *
 * @since 4.0.0
 */
function get_date_from_gmt( $string, $format = 'Y-m-d H:i:s' ) {
	return '2027-01-02 03:04:05';
}

function set_transient( $key, $value, $expiration = 0 ) {
	$GLOBALS['__test_transients'][ $key ] = $value;
	return true;
}

function delete_transient( $key ) {
	unset( $GLOBALS['__test_transients'][ $key ] );
	return true;
}

/**
 * Random UUID, matching the shape core generates.
 *
 * @since 4.0.0
 */
function wp_generate_uuid4(): string {
	return sprintf(
		'%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
		mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ),
		mt_rand( 0, 0x0fff ) | 0x4000,
		mt_rand( 0, 0x3fff ) | 0x8000,
		mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff ), mt_rand( 0, 0xffff )
	);
}

/**
 * Usage-ping environment flags.
 *
 * @since 4.0.0
 */
function is_multisite(): bool {
	return (bool) ( $GLOBALS['__test_is_multisite'] ?? false );
}

function get_post_types( $args = array(), $output = 'names', $operator = 'and' ) {
	return $GLOBALS['__test_post_types'] ?? array();
}

function post_type_exists( $post_type ): bool {
	return isset( ( $GLOBALS['__test_post_types'] ?? array() )[ $post_type ] );
}

function __test_remote( $method, $url, $args ) {
	$GLOBALS['__test_remote_requests'][] = array(
		'method' => $method,
		'url'    => $url,
		'args'   => $args,
	);
	if ( isset( $GLOBALS['__test_remote_fail'] ) ) {
		return $GLOBALS['__test_remote_fail'];
	}
	return array(
		'response' => array( 'code' => $GLOBALS['__test_remote_response']['code'] ),
		'body'     => $GLOBALS['__test_remote_response']['body'],
	);
}

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		return __test_remote( 'GET', $url, $args );
	}
}

if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( $url, $args = array() ) {
		return wp_remote_get( $url, $args );
	}
}

if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		return __test_remote( 'POST', $url, $args );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return $response['response']['code'] ?? 0;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return $response['body'] ?? '';
	}
}

if ( ! function_exists( 'wp_get_environment_type' ) ) {
	function wp_get_environment_type() {
		return $GLOBALS['__test_environment'] ?? 'production';
	}
}

/**
 * The installed-plugins list for get_plugins(); the client only
 * requires the core file when the function is missing, so defining it
 * here keeps the test self-contained.
 *
 * @since 4.0.0
 */
if ( ! function_exists( 'get_plugins' ) ) {
	function get_plugins() {
		return $GLOBALS['__test_plugins_list'] ?? array();
	}
}

/**
 * Must-use plugins share the same configurable store shape.
 *
 * @since 4.0.0
 */
if ( ! function_exists( 'get_mu_plugins' ) ) {
	function get_mu_plugins() {
		return $GLOBALS['__test_mu_plugins_list'] ?? array();
	}
}

/**
 * Filesystem + upgrader stubs for the "Update to Pro" path: tests
 * configure the upgrader result and skin errors via globals.
 *
 * @since 4.0.0
 */
if ( ! function_exists( 'WP_Filesystem' ) ) {
	function WP_Filesystem( $args = array(), $context = false, $allow_relaxed_file_ownership = false ) {
		$GLOBALS['wp_filesystem'] = new class() {
			public function is_writable( $path ) {
				return $GLOBALS['__test_wp_filesystem_writable'] ?? true;
			}
		};
		return ( $GLOBALS['__test_wp_filesystem_ok'] ?? true );
	}
}

if ( ! class_exists( 'WP_Ajax_Upgrader_Skin' ) ) {
	class WP_Ajax_Upgrader_Skin {
		public $errors;
		public function __construct() {
			$this->errors = $GLOBALS['__test_skin_errors'] ?? new WP_Error();
		}
		public function get_errors() {
			return $this->errors;
		}
	}
}

if ( ! class_exists( 'Plugin_Upgrader' ) ) {
	class Plugin_Upgrader {
		public $skin;
		public function __construct( $skin = null ) {
			$this->skin = $skin;
		}
		public function run( $args ) {
			return $GLOBALS['__test_upgrader_result'] ?? true;
		}
	}
}

/**
 * Configurable options store: tests pre-seed options, get_option() reads
 * from the store and falls back to the caller's default. update_option()
 * records writes so tests can assert side effects.
 */
$GLOBALS['__test_options'] = array();

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['__test_options'] ) ? $GLOBALS['__test_options'][ $name ] : $default;
}

/**
 * Plucks a field from a list of arrays/objects (core helper).
 *
 * @since 4.0.0
 */
function wp_list_pluck( $list, $field ) {
	$values = array();
	foreach ( $list as $item ) {
		$values[] = is_object( $item ) ? $item->$field : $item[ $field ];
	}
	return $values;
}

function update_option( $name, $value ) {
	$GLOBALS['__test_options'][ $name ] = $value;
	return empty( $GLOBALS['__test_update_option_fails'] );
}

function delete_option( $name ) {
	$GLOBALS['__test_deleted_options'][] = $name;
	unset( $GLOBALS['__test_options'][ $name ] );
	return true;
}

function add_option( $name, $value ) {
	if ( ! array_key_exists( $name, $GLOBALS['__test_options'] ) ) {
		$GLOBALS['__test_options'][ $name ] = $value;
	}
	return true;
}

/**
 * Capability and nonce controls for AJAX handler tests.
 */
$GLOBALS['__test_caps']  = array();
$GLOBALS['__test_nonces'] = array();

function current_user_can( $capability ) {
	return ! empty( $GLOBALS['__test_caps'][ $capability ] );
}

function wp_verify_nonce( $nonce, $action = -1 ) {
	return isset( $GLOBALS['__test_nonces'][ $action ] ) && $GLOBALS['__test_nonces'][ $action ] === $nonce ? 1 : false;
}

function wp_create_nonce( $action = -1 ) {
	$GLOBALS['__test_nonces'][ $action ] = 'nonce-' . $action;
	return $GLOBALS['__test_nonces'][ $action ];
}

class WP_Admin_Bar {

	/** @var array[] Recorded nodes. */
	public $nodes = array();

	public function add_node( $args ) {
		$this->nodes[ $args['id'] ] = $args;
	}

	public function get_node( $id ) {
		return $this->nodes[ $id ] ?? null;
	}
}

function check_ajax_referer( $action = -1, $query_arg = false, $die = true ) {
	$valid = (bool) wp_verify_nonce( $_REQUEST[ $query_arg ?: '_wpnonce' ] ?? '', $action );
	if ( ! $valid && $die ) {
		throw new RuntimeException( 'wp_die: -1' );
	}
	return $valid;
}

/**
 * wp_send_json_* die in core; here they throw so the handler call can be
 * caught and the payload + status asserted.
 */
class SendJsonException extends Exception {
	public $payload;
	public $status_code;
	public $success;
	public function __construct( $payload, $success, $status_code = 200 ) {
		$this->payload     = $payload;
		$this->success     = $success;
		$this->status_code = $status_code;
		parent::__construct( 'wp_send_json' );
	}
}

function wp_send_json_success( $payload = null, $status_code = 200 ) {
	throw new SendJsonException( $payload, true, $status_code );
}

function wp_send_json_error( $payload = null, $status_code = 200 ) {
	throw new SendJsonException( $payload, false, $status_code );
}

function wp_date( $format, $timestamp = null ) {
	return date( $format, $timestamp ?? time() );
}

/**
 * Minimal $wpdb stand-in: table names and prefix only.
 */
class FakeWpdb {
	public $prefix        = 'wp_';
	public $postmeta      = 'wp_postmeta';
	public $options       = 'wp_options';
	public $posts         = 'wp_posts';
	public $iworks_omnibus = 'wp_iworks_omnibus';

	public function prepare( $query, ...$args ) {
		return $query;
	}
}

$GLOBALS['wpdb'] = new FakeWpdb();

require_once __DIR__ . '/src/SpyWpdb.php';

/**
 * External parent stubs: classes the plugin extends when the host plugin
 * is active. Declared before loading plugin class files.
 */
if ( ! class_exists( 'Debug_Bar_Panel' ) ) {
	class Debug_Bar_Panel {
		public function __construct( $title = '' ) {
			$GLOBALS['__test_debug_bar_titles'][] = $title;
		}
		/**
		 * Record the panel title so tests can assert init().
		 *
		 * @since 4.0.0
		 */
		public function title( $title = '' ) {
			$GLOBALS['__test_debug_bar_titles'][] = $title;
			return $title;
		}
		/**
		 * Record the visibility so tests can assert prerender().
		 *
		 * @since 4.0.0
		 */
		public function set_visible( $visible ) {
			$GLOBALS['__test_debug_bar_visible'] = (bool) $visible;
		}
	}
}
if ( ! class_exists( 'WP_Screen' ) ) {
	/**
	 * Admin screen marker for is_a() checks in the integrations.
	 *
	 * @since 4.0.0
	 */
	class WP_Screen {
		public $id    = '';
		public $post_type = '';
		public function __construct( $id = '', $post_type = '' ) {
			$this->id        = $id;
			$this->post_type = $post_type;
		}
	}
}

if ( ! class_exists( 'WC_Settings_Page' ) ) {
	class WC_Settings_Page {
		protected $id = '';
		protected $label = '';
		public function __construct() {}
		public function get_id() {
			return $this->id;
		}
	}
}
if ( ! class_exists( 'LP_Abstract_Settings_Page' ) ) {
	class LP_Abstract_Settings_Page {
		protected $id = '';
		public function __construct() {}
	}
}

/**
 * Load only the classes needed by the logic tests. The plugin loads a
 * single v3-or-v4 variant at runtime and some files use plain require()
 * for their parents, so the full-file loading test runs each file in a
 * separate process (see ClassLoadingTest). The logic tests choose the
 * variant with OMNIBUS_TEST_VARIANT (default: v3).
 */
if ( 'v4' === getenv( 'OMNIBUS_TEST_VARIANT' ) ) {
	require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration.php';
	require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-woocommerce.php';
	require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-learnpress.php';
	require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-learnpress-settings.php';
} else {
	require_once dirname( __DIR__ ) . '/includes/iworks/class-iworks-omnibus.php';
	require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/class-iworks-omnibus-integration.php';
}
// The settings class name is shared between the v3 and v4 trees, so
// the variant is chosen with OMNIBUS_TEST_SETTINGS_VARIANT (default:
// v4, which is what SettingsSecurityTest expects). The v3 tree loads
// its own copy only in the v3-settings variant.
if ( 'v3' === getenv( 'OMNIBUS_TEST_SETTINGS_VARIANT' ) ) {
	require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/class-iworks-omnibus-integration-woocommerce-settings.php';
} else {
	require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-woocommerce-settings.php';
}

// Free-flavor WPML multicurrency detection (no dependencies beyond the
// stubs above).
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/class-iworks-omnibus-wpml-multicurrency.php';

// The post-type base class: the update-or-delete meta helper is tested
// directly.
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/post-types/class-iworks-omnibus-post-type.php';

// The v3 price log post type: log reads and the insert decision are
// tested directly.
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/post-types/class-iworks-omnibus-post-type-price-log.php';

// The price log modal: the free-flavor row limit is tested directly.
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-price-log-modal.php';

// The price log renderer: the table layout, lowest-price marking and
// the exclusion dialog are tested directly.
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-price-log-renderer.php';

// The v4 commons integration: the shutdown cleanup is tested directly.
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-commons.php';

// The v4 logger bridge: the log-array filter is tested directly.
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/class-iworks-omnibus-logger-v4.php';

// The abstract migration base: paths and the status helper are tested
// directly.
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/class-iworks-omnibus-migration.php';

// The v4 data migration: status, admin page and the batch are tested
// directly (the AJAX success path is not reachable from the CLI).
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/migration/class-iworks-omnibus-migration-v4.php';

// The WP Desk Omnibus data migration: status, admin page and the batch
// are tested directly (the AJAX success path is not reachable from the
// CLI).
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/migration/v4/class-iworks-omnibus-migration-wp-desk.php';

// PHPUnit extension: "S <test> (reason)" for skipped tests.
require_once __DIR__ . '/src/SkippedMarkerExtension.php';

/**
 * Meta recording stubs: add/update/get post meta are recorded in a global
 * array so tests can assert what would be stored.
 */
$GLOBALS['__test_meta'] = array();

/**
 * Pre-seeded post meta map: [ post_id ][ key ] => list of values, used by
 * get_post_meta( $post_id, $key ) (no $single) in the lowest-price
 * selection logic.
 */
$GLOBALS['__test_meta_map'] = array();

function get_post_meta( $post_id, $key = '', $single = false ) {
	if ( '' === $key ) {
		// all meta of the post, as WP core returns it
		return $GLOBALS['__test_meta_map'][ (int) $post_id ] ?? array();
	}
	if ( ! empty( $GLOBALS['__test_meta_map'] ) && array_key_exists( (string) $key, $GLOBALS['__test_meta_map'][ (int) $post_id ] ?? array() ) ) {
		$values = $GLOBALS['__test_meta_map'][ (int) $post_id ][ $key ];
		if ( $single ) {
			return $values[0] ?? '';
		}
		return $values;
	}
	if ( $single ) {
		return '';
	}
	return array();
}

function add_post_meta( $post_id, $key, $value, $unique = false ) {
	$GLOBALS['__test_meta'][] = array( $post_id, $key, $value, 'add_post_meta' );
	return true;
}

function update_post_meta( $post_id, $key, $value, $prev = '' ) {
	$GLOBALS['__test_meta'][] = array( $post_id, $key, $value, 'update_post_meta' );
	return empty( $GLOBALS['__test_update_post_meta_fails'] );
}

function delete_post_meta( $post_id, $key ) {
	$GLOBALS['__test_meta'][] = array( $post_id, $key, 'deleted', 'delete_post_meta' );
	return true;
}

function get_current_user_id() {
	return 1;
}

function sanitize_text_field( $value ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', (string) $value ) );
}

function sanitize_file_name( $name ) {
	return preg_replace( '/[^A-Za-z0-9_\-.]/', '', (string) $name );
}

function get_userdata( $user_id ) {
	if ( empty( $user_id ) ) {
		return false;
	}
	$user         = new stdClass();
	$user->ID     = (int) $user_id;
	$user->user_login = 'admin';
	return $user;
}

function current_time( $type, $gmt = false ) {
	$timestamp = $gmt ? time() : time();
	return 'mysql' === $type ? date( 'Y-m-d H:i:s', $timestamp ) : $timestamp;
}

function get_post_status( $post_id = 0 ) {
	return $GLOBALS['__test_post_status'] ?? 'publish';
}

/**
 * Currently-executing action registry for doing_action()/doing_filter().
 */
$GLOBALS['__test_doing_actions'] = array();

function doing_action( $hook_name ) {
	return ! empty( $GLOBALS['__test_doing_actions'][ $hook_name ] );
}

function doing_filter( $hook_name ) {
	return doing_action( $hook_name );
}

/**
 * LearnPress stand-ins: the integration guards course lookups with
 * is_a( $course, 'LP_Course' ), so the fake must extend it.
 */
$GLOBALS['__test_lp_course'] = array();

class LP_Course {}

class FakeLPCourse extends LP_Course {
	public $id;
	public $sale_price    = '';
	public $regular_price = '';
	public function __construct( $id, $sale_price = '', $regular_price = '' ) {
		$this->id            = $id;
		$this->sale_price    = $sale_price;
		$this->regular_price = $regular_price;
	}
	public function get_id() {
		return $this->id;
	}
	/**
	 * The applied price, like LP_Course::get_price().
	 *
	 * @since 4.0.0
	 */
	public function get_price() {
		return '' !== $this->sale_price ? $this->sale_price : $this->regular_price;
	}
	public function get_sale_price() {
		return $this->sale_price;
	}
	public function get_regular_price() {
		return $this->regular_price;
	}
	public function has_sale_price() {
		return '' !== $this->sale_price && 0.0 !== floatval( $this->sale_price );
	}
}

function learn_press_get_course( $post_id ) {
	return $GLOBALS['__test_lp_course'][ (int) $post_id ] ?? false;
}

/**
 * LearnPress price formatter used as a callback by the integrations.
 *
 * @since 4.0.0
 */
function learn_press_format_price( $price ) {
	return 'LP ' . $price;
}

/**
 * register_post_type() recorder: registrations are stored so tests can
 * assert the registration arguments.
 */
$GLOBALS['__test_post_types_registered'] = array();

function register_post_type( $post_type, $args = array() ) {
	$GLOBALS['__test_post_types_registered'][ $post_type ] = $args;
	return (object) array( 'post_type' => $post_type );
}

class LP_Meta_Box_Text_Field {
	public $args;
	public function __construct( ...$args ) {
		$this->args = $args;
	}
}

function wp_unslash( $value ) {
	return $value;
}

function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}

function get_bloginfo( $show = '' ) {
	return $GLOBALS['__test_bloginfo'][ $show ] ?? '6.9';
}

function human_time_diff( $from, $to = 0 ) {
	$diff = abs( ( $to ?: time() ) - $from );
	if ( $diff < HOUR_IN_SECONDS ) {
		return floor( $diff / MINUTE_IN_SECONDS ) . ' mins';
	}
	if ( $diff < DAY_IN_SECONDS ) {
		return floor( $diff / HOUR_IN_SECONDS ) . ' hours';
	}
	return floor( $diff / DAY_IN_SECONDS ) . ' days';
}

function wpautop( $text ) {	return $text;
}

function wptexturize( $text ) {
	return $text;
}

function wp_kses_post( $text ) {
	// Emulate core: strip <script> tags entirely, keep other markup.
	return preg_replace( '#<script[^>]*>.*?</script>#si', '', (string) $text );
}

function admin_url( $path = '' ) {
	return 'http://example.org/wp-admin/' . $path;
}

function add_query_arg( ...$args ) {
	if ( count( $args ) >= 3 ) {
		// add_query_arg( $key, $value, $url )
		$query = $args[0] . '=' . rawurlencode( (string) $args[1] );
		$base  = (string) $args[2];
		return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . $query;
	}
	$url  = $args[1] ?? '';
	$args = $args[0];
	if ( is_array( $args ) ) {
		$query = http_build_query( $args );
	} else {
		// add_query_arg( $key, $value ) form: the second arg is the value
		$query = $args . '=' . rawurlencode( (string) $url );
		$url   = '';
	}
	$base = '' === $url ? ( $_SERVER['REQUEST_URI'] ?? '' ) : $url;
	return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . $query;
}

function remove_query_arg( $key, $url = false ) {
	$url = false === $url ? ( $_SERVER['REQUEST_URI'] ?? '' ) : $url;
	return is_array( $key ) ? str_replace( array_map( fn( $k ) => $k . '=', $key ), '', $url ) : str_replace( $key . '=', '', $url );
}

/**
 * WooCommerce stubs.
 */
function wc_price( $price, $args = array() ) {
	return '<span class="woocommerce-Price-amount">' . number_format( (float) $price, 2 ) . '</span>';
}

function wp_parse_args( $args, $defaults = array() ) {	if ( is_object( $args ) ) {
		$args = get_object_vars( $args );
	} elseif ( is_string( $args ) ) {
		parse_str( $args, $parsed );
		$args = $parsed;
	} elseif ( ! is_array( $args ) ) {
		$args = array();
	}
	return array_merge( $defaults, $args );
}

class WP_Error {
	public $code;
	public $message;
	private $messages = array();
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
		if ( '' !== (string) $message ) {
			$this->messages[] = $message;
		}
	}
	public function get_error_code() {
		return $this->code;
	}
	/**
	 * Append a message, like WP_Error::add().
	 *
	 * @since 4.0.0
	 */
	public function add( $code = '', $message = '' ) {
		$this->messages[] = $message;
		return $this;
	}
	public function get_error_message() {
		return $this->message;
	}
	public function get_error_messages() {
		return $this->messages;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

/**
 * Shortcode helpers.
 */
function shortcode_atts( $defaults, $atts, $shortcode = '' ) {
	$atts = (array) $atts;
	$out  = array();
	foreach ( $defaults as $name => $default ) {
		$out[ $name ] = array_key_exists( $name, $atts ) ? $atts[ $name ] : $default;
	}
	return $out;
}

function wp_strip_all_tags( $text ) {
	return trim( preg_replace( '#<[^>]*>#', '', (string) $text ) );
}

/**
 * Front-end request stubs used by the shortcode/renderer tests.
 */
$GLOBALS['__test_post_id']    = 0;
$GLOBALS['__test_is_admin']   = false;
$GLOBALS['__test_products']   = array();
$GLOBALS['__test_post_types'] = array();

function get_the_ID() {
	return $GLOBALS['__test_post_id'];
}

function is_admin() {
	return $GLOBALS['__test_is_admin'];
}

function wp_doing_cron() {
	return ! empty( $GLOBALS['__test_is_cron'] );
}

function wp_doing_ajax() {
	return ! empty( $GLOBALS['__test_is_ajax'] );
}

function get_post_type( $post = null ) {
	$post_id = is_object( $post ) ? ( $post->ID ?? 0 ) : ( $post ?: $GLOBALS['__test_post_id'] );
	return $GLOBALS['__test_post_types'][ $post_id ] ?? false;
}

function date_i18n( $format, $timestamp = null ) {
	return date( $format, $timestamp ?? time() );
}

/**
 * Minimal WooCommerce product stand-in: prices and sale state as plain
 * properties; wc_get_product() serves products from the test registry and
 * returns null for unknown ids (like core for missing posts).
 */
class WC_Product {
}

class FakeProduct extends WC_Product {
	public $id;
	public $regular_price = '';
	public $sale_price    = '';
	public $on_sale       = false;
	/** Product type, defaults to simple. */
	public $type = 'simple';
	/** Pending WC_Product-style changes; consumed by get_changes(). */
	public $changes = array();
	public function __construct( $id, $regular = '', $sale = '', $on_sale = false, $changes = array() ) {
		$this->id            = $id;
		$this->regular_price = $regular;
		$this->sale_price    = $sale;
		$this->on_sale       = $on_sale;
		$this->changes       = $changes;
	}
	public function get_id() {
		return $this->id;
	}
	public function get_changes() {
		return $this->changes;
	}
	public function get_type() {
		return $this->type;
	}
	public function get_date_on_sale_from() {
		return null;
	}
	public function get_regular_price() {
		return $this->regular_price;
	}
	/** WC_Product::is_type(). */
	public function is_type( $type ) {
		return $this->type === $type;
	}
	public function get_sale_price() {
		return $this->sale_price;
	}
	/**
	 * The applied price, like WC_Product::get_price( 'edit' ).
	 *
	 * @since 4.0.0
	 */
	public function get_price() {
		return $this->on_sale ? $this->sale_price : $this->regular_price;
	}
	public function is_on_sale() {
		return $this->on_sale;
	}
}

function wc_get_product( $post_id = false ) {
	if ( is_object( $post_id ) ) {
		$post_id = $post_id->ID ?? 0;
	}
	return $GLOBALS['__test_products'][ (int) $post_id ] ?? null;
}

/**
 * Prices including tax are not simulated; the product price passes
 * through (the v3 integration stores it as informational data).
 *
 * @since 4.0.0
 */
function wc_get_price_including_tax( $product, $args = array() ) {
	return $product->get_price();
}

/**
 * Modified date stub: configurable per test.
 *
 * @since 4.0.0
 */
function get_the_modified_date( $format = 'U', $post = null ) {
	return $GLOBALS['__test_modified_date'] ?? time();
}

/**
 * Debug dump used by the v3 price-history meta box.
 *
 * @since 4.0.0
 */
function d( ...$args ) {
	$GLOBALS['__test_debug_dumps'][] = $args;
}

/**
 * Meta box registry for the integrations.
 *
 * @since 4.0.0
 */
function add_meta_box( $id, $title, $callback, $screen = null, $context = 'advanced', $priority = 'default', $args = null ) {
	$GLOBALS['__test_meta_boxes'][ $id ] = compact( 'title', 'callback', 'screen', 'context', 'priority' );
}

/**
 * Variable product marker for get_products_ids().
 *
 * @since 4.0.0
 */
class WC_Product_Variable extends WC_Product {
}

/**
 * Minimal WP_Post stub: only the identity the price log deletion
 * callback needs.
 *
 * @since 4.0.0
 */
class WP_Post {
	public $ID;
	public $post_modified_gmt = '';
	public function __construct( $id ) {
		$this->ID = (int) $id;
	}
}

/**
 * Cron stubs: record scheduling calls instead of touching cron state.
 *
 * @since 4.0.0
 */
$GLOBALS['__test_cron_events'] = array();

function wp_next_scheduled( $hook ) {
	return $GLOBALS['__test_cron_events'][ $hook ] ?? false;
}

function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	$GLOBALS['__test_cron_events'][ $hook ] = $timestamp;
	return true;
}

function wp_unschedule_event( $timestamp, $hook, $args = array() ) {
	unset( $GLOBALS['__test_cron_events'][ $hook ] );
	return true;
}

function wp_clear_scheduled_hook( $hook, $args = array() ) {
	unset( $GLOBALS['__test_cron_events'][ $hook ] );
	return true;
}

/**
 * WP_Query stub: records constructions, returns queued posts when set
 * (Price_LogTest) or no posts otherwise.
 */
$GLOBALS['__test_wp_query_runs'] = 0;

class WP_Query {
	public $posts = array();
	public function __construct( $args = array() ) {
		$GLOBALS['__test_wp_query_runs']++;
		$GLOBALS['__test_wp_query_last_args'] = $args;
		if ( ! empty( $GLOBALS['__test_wp_query_next_posts'] ) ) {
			$this->posts = array_shift( $GLOBALS['__test_wp_query_next_posts'] );
		}
	}
}

/**
 * Migration-facing stubs used by AJAX rejection-path tests.
 */
function get_woocommerce_currency() {
	return 'USD';
}

/**
 * has_action() honors a test-level override so the migration batch can
 * be exercised with and without a registered add-log listener.
 *
 * @since 4.0.0
 */
function has_action( $tag, $callback = null ) {
	return array_key_exists( '__test_has_action', $GLOBALS )
		? $GLOBALS['__test_has_action']
		: ( isset( $GLOBALS['__test_filters'][ $tag ] ) && array() !== $GLOBALS['__test_filters'][ $tag ] );
}

function wp_count_posts( $post_type = 'post' ) {
	if ( array_key_exists( $post_type, $GLOBALS['__test_wp_counts'] ?? array() ) ) {
		if ( null === $GLOBALS['__test_wp_counts'][ $post_type ] ) {
			return null;
		}
		$counts = new stdClass();
		foreach ( $GLOBALS['__test_wp_counts'][ $post_type ] as $status => $count ) {
			$counts->$status = $count;
		}
		return $counts;
	}
	$counts = new stdClass();
	foreach ( array( 'publish', 'draft', 'trash', 'private' ) as $status ) {
		$counts->$status = 0;
	}
	return $counts;
}

function get_current_screen() {
	if ( array_key_exists( '__test_screen', $GLOBALS ) ) {
		return $GLOBALS['__test_screen'];
	}
	return (object) array( 'base' => 'front', 'id' => 'front' );
}

function get_file_data( $file, $default_headers, $context = '' ) {
	return $GLOBALS['__test_file_data'] ?? array();
}

/**
 * Post insertion stub: records postarr, returns a generated ID.
 *
 * @since 4.0.0
 */
$GLOBALS['__test_next_post_id'] = 100000;

function wp_insert_post( $postarr, $wp_error = false ) {
	$GLOBALS['__test_posts'][] = $postarr;
	return $GLOBALS['__test_next_post_id']++;
}

function get_the_title( $post_id ) {
	return $GLOBALS['__test_titles'][ (int) $post_id ] ?? 'Test product';
}

function wp_get_post_parent_id( $post_id ) {
	return $GLOBALS['__test_post_parents'][ (int) $post_id ] ?? 0;
}

/**
 * Misc stubs for the main plugin class tests.
 *
 * @since 4.0.0
 */
function load_plugin_textdomain( $domain, $deprecated = false, $plugin_rel_path = false ) {
	$GLOBALS['__test_textdomain_loaded'][] = array( $domain, $plugin_rel_path );
	return true;
}

function plugin_dir_url( $file ) {
	return 'http://example.org/wp-content/plugins/test/';
}

function plugins_url( $path = '', $plugin = '' ) {
	return 'http://example.org/wp-content/plugins/test/' . ltrim( $path, '/' );
}

function load_template( $_template_file, $require_once = true, $args = array() ) {
	$GLOBALS['__test_templates'][] = array( $_template_file, $args );
	// Core-faithful: execute the template with $args in scope, like
	// the real load_template() does, so template files get covered.
	if ( is_file( $_template_file ) ) {
		include $_template_file;
	}
}

function add_management_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '' ) {
	$GLOBALS['__test_management_pages'][ $menu_slug ] = $callback;
	return 'tools_page_' . $menu_slug;
}

function wp_register_script( $handle, $src, $deps = array(), $ver = false, $in_footer = false ) {
	$GLOBALS['__test_scripts_registered'][ $handle ] = $src;
	return true;
}

function wp_enqueue_script( $handle ) {
	$GLOBALS['__test_scripts_enqueued'][] = $handle;
	return true;
}

function wp_register_style( $handle, $src, $deps = array(), $ver = false ) {
	$GLOBALS['__test_styles_registered'][ $handle ] = $src;
	return true;
}

function wp_enqueue_style( $handle ) {
	$GLOBALS['__test_styles_enqueued'][] = $handle;
	return true;
}

/**
 * Site options share the option store; updates are recorded.
 *
 * @since 4.0.0
 */
function get_site_option( $name, $default = false ) {
	return get_option( $name, $default );
}

function is_plugin_active_for_network( $plugin_file ): bool {
	return isset( ( $GLOBALS['__test_options']['active_sitewide_plugins'] ?? array() )[ $plugin_file ] );
}

function update_site_option( $name, $value ) {
	$GLOBALS['__test_updated_site_options'][ $name ] = $value;
	return update_option( $name, $value );
}

/**
 * Mobile detection is configurable per test.
 *
 * @since 4.0.0
 */
function wp_is_mobile() {
	return ! empty( $GLOBALS['__test_is_mobile'] );
}

function wp_rand( $min = 0, $max = 0 ) {
	return mt_rand( (int) $min, (int) $max );
}

function self_admin_url( $path = '' ) {
	return admin_url( $path );
}

function wp_delete_post( $post_id, $force_delete = false ) {
	$GLOBALS['__test_deleted_posts'][] = (int) $post_id;
	return $post_id;
}

function is_singular( $post_type = '' ) {
	if ( empty( $GLOBALS['__test_cond']['is_single'] ) ) {
		return false;
	}
	if ( isset( $GLOBALS['__test_cond']['is_singular_type'] ) ) {
		return '' === $post_type || $GLOBALS['__test_cond']['is_singular_type'] === $post_type;
	}
	return '' === $post_type || 'product' === $post_type;
}

function absint( $value ) {
	return abs( intval( $value ) );
}

function get_woocommerce_currency_symbol( $currency = '' ) {
	return '$';
}

function woocommerce_wp_text_input( $args ) {
	$GLOBALS['__test_wc_fields'][] = $args;
}

function woocommerce_wp_checkbox( $args ) {
	$GLOBALS['__test_wc_fields'][] = $args;
}

function get_post( $post = null ) {
	$post_id = is_object( $post ) ? $post->ID : (int) $post;
	return $GLOBALS['__test_posts'][ $post_id ] ?? null;
}

function get_user_meta( $user_id, $key = '', $single = false ) {
	return $GLOBALS['__test_user_meta'][ $user_id ][ $key ] ?? '';
}

function update_user_meta( $user_id, $meta_key, $meta_value, $prev = '' ) {
	$GLOBALS['__test_user_meta'][ $user_id ][ $meta_key ] = $meta_value;
	return true;
}

function wp_nonce_url( $url, $action = -1, $name = '_wpnonce' ) {	return add_query_arg( array( $name => 'testnonce' ), $url );
}

function wp_get_referer() {
	return $GLOBALS['__test_referer'] ?? false;
}

function wp_safe_redirect( $url, $status = 302 ) {
	$GLOBALS['__test_redirect'] = $url;
	return true;
}

function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
	return true;
}

function wp_die( $message = '', $title = '', $args = array() ) {
	throw new RuntimeException( 'wp_die: ' . $message );
}

function maybe_unserialize( $value ) {
	return is_string( $value ) ? @unserialize( $value, array( 'allowed_classes' => false ) ) : $value;
}

function delete_metadata_by_mid( $meta_type, $meta_id ) {
	$GLOBALS['__test_deleted_meta_ids'][] = $meta_id;
	return true;
}

function plugin_basename( $file ) {
	// Core strips everything up to the plugins directory; fall back to
	// the client's fixed <plugin-root>/includes/ layout, which works
	// in any checkout location (local or CI).
	$marker = '/wp-content/plugins/';
	if ( false !== strpos( $file, $marker ) ) {
		return substr( $file, strrpos( $file, $marker ) + strlen( $marker ) );
	}
	$marker = '/includes/';
	if ( false !== strpos( $file, $marker ) ) {
		$before  = substr( $file, 0, strpos( $file, $marker ) );
		$dir     = basename( $before );
		$tail    = substr( $file, strpos( $file, $marker ) + strlen( $marker ) );
		return $dir . '/includes/' . $tail;
	}
	return basename( dirname( $file ) ) . '/' . basename( $file );
}

/**
 * Conditional tags: front-end loop context stubs (off by default,
 * configurable per-test via __test_cond).
 */
$GLOBALS['__test_cond'] = array();

function is_single() {
	return ! empty( $GLOBALS['__test_cond']['is_single'] );
}
function is_main_query() {
	return ! empty( $GLOBALS['__test_cond']['is_main_query'] );
}
function is_product() {
	return ! empty( $GLOBALS['__test_cond']['is_product'] );
}
function is_shop() {
	return ! empty( $GLOBALS['__test_cond']['is_shop'] );
}
function is_tax() {
	return ! empty( $GLOBALS['__test_cond']['is_tax'] );
}
function in_the_loop() {
	return ! empty( $GLOBALS['__test_cond']['in_the_loop'] );
}
function learn_press_is_course() {
	return ! empty( $GLOBALS['__test_cond']['learn_press_is_course'] );
}

function learn_press_get_currency() {
	return $GLOBALS['__test_lp_currency'] ?? 'PLN';
}

/**
 * metadata_exists() honors the same meta map as get_post_meta().
 *
 * @since 4.0.0
 */
function wc_clean( $value ) {
	return $value;
}

function metadata_exists( $type, $post_id, $key ) {
	return array_key_exists( (string) $key, $GLOBALS['__test_meta_map'][ (int) $post_id ] ?? array() );
}
