<?php
/*
Plugin Name: Omnibus
Text Domain: omnibus
Plugin URI: PLUGIN_URI
Description: PLUGIN_DESCRIPTION
Version: PLUGIN_VERSION
Author: Marcin Pietrzak
Author URI: http://iworks.pl/
License: GPLv3 or later
License URI: http://www.gnu.org/licenses/gpl-3.0.html

Copyright 2022-PLUGIN_TILL_YEAR Marcin Pietrzak (marcin@iworks.pl)

this program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License, version 2, as
published by the Free Software Foundation.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA

 */

defined( 'ABSPATH' ) || exit;

/**
 * require: iworks_omnibus class
 */
if ( ! class_exists( 'iworks_omnibus' ) ) {
	require_once dirname( __FILE__ ) . '/includes/iworks/class-iworks-omnibus.php';
}

/**
 * require: iWorks License Gate client (optional)
 */
if ( ! class_exists( 'iworks_license_gate_client' ) ) {
	$omnibus_license_gate_client = dirname( __FILE__ ) . '/includes/iworks/class-iworks-license-gate-client.php';
	if ( file_exists( $omnibus_license_gate_client ) ) {
		require_once $omnibus_license_gate_client;
	}
	unset( $omnibus_license_gate_client );
}

/**
 * Load Plugin Class
 */

if ( ! defined( 'IWORKS_OMNIBUS_VERSION' ) ) {
	define( 'IWORKS_OMNIBUS_VERSION', 'PLUGIN_VERSION' );
}
if ( ! defined( 'IWORKS_OMNIBUS_BUILDTIME' ) ) {
	define( 'IWORKS_OMNIBUS_BUILDTIME', 'PLUGIN_BUILDTIME' );
}
// IS_PRO_BUILD

$GLOBALS['iworks_omnibus'] = new iworks_omnibus();

/**
 * iWorks License Gate client (pro builds only, see build.ts)
 */
if ( class_exists( 'iworks_license_gate_client' ) ) {
	$omnibus_license_gate_client = iworks_license_gate_client::get_instance(
		array(
			'slug'       => 'omnibus',
			'version'    => IWORKS_OMNIBUS_VERSION,
			'update_url' => 'https://wordpress.test/',
		)
	);
	add_filter(
		'iworks/license-gate/licenses',
		function ( $rows ) use ( $omnibus_license_gate_client ) {
			$rows[] = array(
				'name'    => __( 'Omnibus', 'omnibus' ),
				'slug'    => 'omnibus',
				'version' => IWORKS_OMNIBUS_VERSION,
				'key'     => $omnibus_license_gate_client->get_license_key(),
				// Free flavor installs need no license key: no prompt.
				'license_prompt' => $GLOBALS['iworks_omnibus']->is_pro(),
				// The Pro flavor is already installed: no "Update to Pro".
				'is_pro' => $GLOBALS['iworks_omnibus']->is_pro(),
			);
			return $rows;
		}
	);
	/**
	 * The usage-stats consent lives in the WooCommerce Advanced
	 * settings; the ping stays off unless the admin allowed it there
	 * (or a code filter forces it).
	 *
	 * @since 4.0.0
	 */
	add_filter(
		'iworks/license-gate-client/usage_send',
		array( $GLOBALS['iworks_omnibus'], 'filter_usage_send' ),
		10,
		2
	);
	add_filter(
		'iworks/license-gate-client/usage_data',
		array( $GLOBALS['iworks_omnibus'], 'filter_usage_data' ),
		10,
		2
	);
}

/**
 * install & uninstall
 */
register_activation_hook( __FILE__, array( $GLOBALS['iworks_omnibus'], 'register_activation_hook' ) );

/**
 * iWorks Rate
 *
 * @since 1.0.2
 */
add_action(
	'init',
	function() {
		/**
		 * The Pro flavor has its own license-gated update flow and does
		 * not ask for ratings.
		 *
		 * @since 4.0.0
		 */
		if ( $GLOBALS['iworks_omnibus']->is_pro() ) {
			return;
		}
		$rate = dirname( __FILE__ ) . '/includes/iworks/rate/rate.php';
		if ( ! file_exists( $rate ) ) {
			return;
		}
		include_once $rate;
		do_action( 'iworks-register-plugin', plugin_basename( __FILE__ ), __( 'Omnibus', 'omnibus' ), 'omnibus' );
	}
);

/**
 * Omnibus Multi Currency
 *
 * Shipped only in the pro build, so the load is guarded with
 * file_exists() - the wporg/github builds do not include the module.
 *
 * @since 4.0.0
 */
add_action(
	'plugins_loaded',
	function() {
		$loader = dirname( __FILE__ ) . '/includes/iworks/omnibus/multi-currency/class-iworks-omnibus-multi-currency.php';
		if ( ! file_exists( $loader ) ) {
			return;
		}
		require_once $loader;
		new iworks_omnibus_multi_currency();
	}
);


