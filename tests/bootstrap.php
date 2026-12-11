<?php
/**
 * PHPUnit bootstrap.
 *
 * Defines ABSPATH and minimal WordPress function stubs so the plugin's
 * class files can be loaded and pure-logic methods unit tested without a
 * full WordPress installation.
 */

define( 'ABSPATH', dirname( __DIR__ ) . '/' );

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

function add_action( ...$args ) {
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

function get_option( $name, $default = false ) {
	return $default;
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
		public function __construct( $title = '' ) {}
	}
}
if ( ! class_exists( 'WC_Settings_Page' ) ) {
	class WC_Settings_Page {
		protected $id = '';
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
} else {
	require_once dirname( __DIR__ ) . '/includes/iworks/class-iworks-omnibus.php';
	require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/class-iworks-omnibus-integration.php';
}
// The settings class extends WC_Settings_Page (stubbed) and shares no
// class name with the v3 tree, so it loads regardless of variant.
require_once dirname( __DIR__ ) . '/includes/iworks/omnibus/integration/v4/class-iworks-omnibus-integration-woocommerce-settings.php';

/**
 * Meta recording stubs: add/update/get post meta are recorded in a global
 * array so tests can assert what would be stored.
 */
$GLOBALS['__test_meta'] = array();

function get_post_meta( $post_id, $key = '', $single = false ) {
	return array();
}

function add_post_meta( $post_id, $key, $value, $unique = false ) {
	$GLOBALS['__test_meta'][] = array( $post_id, $key, $value );
	return true;
}

function update_post_meta( $post_id, $key, $value, $prev = '' ) {
	$GLOBALS['__test_meta'][] = array( $post_id, $key, $value );
	return true;
}

function delete_post_meta( $post_id, $key ) {
	return true;
}

function get_current_user_id() {
	return 1;
}

function get_post_status( $post_id = 0 ) {
	return 'publish';
}

function wp_unslash( $value ) {
	return $value;
}

function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}

function wpautop( $text ) {
	return $text;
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

function add_query_arg( $args, $url = '' ) {
	if ( is_array( $args ) ) {
		$query = http_build_query( $args );
	} else {
		$query = (string) $args;
	}
	$base = '' === $url ? ( $_SERVER['REQUEST_URI'] ?? '' ) : $url;
	return $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . $query;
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
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
