<?php
/*

Copyright 2023-PLUGIN_TILL_YEAR Marcin Pietrzak (marcin@iworks.pl)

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

if ( class_exists( 'iworks_omnibus_integration_debug_bar' ) ) {
	return;
}

require_once __DIR__ . '/class-iworks-omnibus-integration.php';

class iworks_omnibus_integration_debug_bar extends iworks_omnibus_integration {

	public function __construct() {
		add_filter( 'debug_bar_panels', array( $this, 'filter_debug_bar_panels' ) );
	}

	public function filter_debug_bar_panels( $panels ) {
		/**
		 * The panel is available in the whole wp-admin: on the product
		 * edit screen it shows the price log of the product being
		 * edited, on other screens the plugin info. On the front end
		 * it works the same way: on a single product page it shows
		 * that product's data (via get_the_ID()), elsewhere the
		 * plugin info. Debug Bar itself decides whether the admin bar
		 * is shown to the user.
		 *
		 * @since 4.0.0
		 */
		include_once __DIR__ . '/class-iworks-omnibus-integration-debug-bar-panel.php';
		$panels[] = new iworks_omnibus_integration_debug_bar_panel();
		return $panels;
	}
}
