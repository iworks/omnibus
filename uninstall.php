<?php
/**
 * Uninstall routine.
 *
 * Deletes Omnibus data (settings + price log table) only when the
 * "Delete Omnibus data during uninstall" option is enabled. The
 * deletion intentionally lives here and NOT in a deactivation hook:
 * deactivating the plugin must never wipe the price history.
 *
 * The deletion is replicated here with plain $wpdb instead of calling
 * the integration classes: during uninstall the plugin is not loaded
 * and its runtime dependencies (WooCommerce) cannot be assumed.
 *
 * @package Omnibus
 * @author Marcin Pietrzak <marcin@iworks.pl>
 * @copyright 2026 Marcin Pietrzak
 * @license GPL-3.0-or-later
 * @link https://iworks.pl/
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

/**
 * the "delete" option, named like iworks_omnibus_integration::get_name( 'delete' )
 */
$option = get_option( '_iwo_price_lowest_delete' );

/**
 * same acceptance set as the integration's is_on() helper
 */
$is_on = false;
if ( is_bool( $option ) ) {
	$is_on = $option;
} elseif ( is_numeric( $option ) ) {
	$is_on = 0 < (int) $option;
} elseif ( is_string( $option ) ) {
	$is_on = in_array( $option, array( 'yes', '1', 'on' ), true );
}

if ( ! $is_on ) {
	return;
}

/**
 * drop the price log table
 */
$table = $wpdb->prefix . 'iworks_omnibus';
$wpdb->query( "drop table if exists {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery
delete_option( 'iworks_omnibus_db_version' );

/**
 * delete settings (options stored with the "_iwo_" prefix)
 */
$sql   = sprintf( 'delete from %s where option_name like %%s', $wpdb->options );
$query = $wpdb->prepare( $sql, '_iwo_%' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
$wpdb->query( $query ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

/**
 * The initial-log seeding flag and cursor do not match the "_iwo_"
 * pattern above: delete them explicitly, so after a full wipe and
 * reinstall the initial entries are seeded again.
 */
delete_option( 'iworks_omnibus_initial_log_seeded' );
delete_option( 'iworks_omnibus_initial_log_cursor' );
