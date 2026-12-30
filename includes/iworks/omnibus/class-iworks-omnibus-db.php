<?php
/*
 * Database operations
 *
 * The price log table schema: a ladder of dbDelta steps, one per
 * schema version. The first step creates the table; every later step
 * declares only its own delta - the added or changed fields and keys -
 * and dbDelta applies the difference in place. Fresh installs run the
 * whole ladder in order and land on the same final schema as updated
 * sites.
 *
 * @since 4.0.0
 */
/*
Copyright 2024-PLUGIN_TILL_YEAR Marcin Pietrzak (marcin@iworks.pl)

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

if ( class_exists( 'iworks_omnibus_db' ) ) {
	return;
}

/**
 * The price log database: schema installation and versioning.
 *
 * @since 4.0.0
 */
class iworks_omnibus_db {

	/**
	 * Install the price log table: run every schema step newer than
	 * the stored DB version. Steps are incremental: each one feeds
	 * dbDelta only the fields and keys it introduces, and dbDelta
	 * alters the existing table instead of recreating it. The
	 * existing primary key is repeated so dbDelta never complains
	 * about a missing one; a matching definition is a no-op.
	 *
	 * @since 4.0.0
	 */
	public function install() {
		global $wpdb;
		$option_name_db_version = 'iworks_omnibus_db_version';
		/**
		 * get Version
		 */
		$version = intval( get_option( $option_name_db_version ) );
		if ( empty( $version ) ) {
			add_option( $option_name_db_version, 0, '', 'no' );
		}
		/**
		 * 20241011: initial table
		 */
		$install = 20241011;
		if ( $install > $version ) {
			$charset_collate = $wpdb->get_charset_collate();
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$table_name = $wpdb->iworks_omnibus;
			$sql        = "CREATE TABLE $table_name (
				omnibus_id bigint unsigned not null auto_increment,
				product_origin varchar(20) not null,
				product_type varchar(20) not null,
				post_id bigint unsigned not null,
				user_id bigint unsigned not null,
				currency varchar(5) not null,
				price_regular decimal(26, 8) unsigned default null,
				price_sale decimal(26, 8) unsigned default null,
				price_sale_from datetime not null,
				primary key  ( omnibus_id ),
				key post_id ( post_id ),
				key currency ( currency ),
				key price_sale_from ( price_sale_from )
			) $charset_collate;";
			dbDelta( $sql );
			update_option( $option_name_db_version, $install );
		}
		/**
		 * 20261226: source of the price change (edit, api, cron, system)
		 */
		$install = 20261226;
		if ( $install > $version ) {
			$charset_collate = $wpdb->get_charset_collate();
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$table_name = $wpdb->iworks_omnibus;
			$sql        = "CREATE TABLE $table_name (
				source varchar(20) not null default 'edit',
				primary key  ( omnibus_id ),
				key source ( source )
			) $charset_collate;";
			dbDelta( $sql );
			update_option( $option_name_db_version, $install );
		}
		/**
		 * 20261227: "wrong price" exclusion with an audit trail: who
		 * excluded the row, when and why. Excluded rows stay in the
		 * history but are skipped by the lowest-price lookup.
		 */
		$install = 20261227;
		if ( $install > $version ) {
			$charset_collate = $wpdb->get_charset_collate();
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$table_name = $wpdb->iworks_omnibus;
			$sql        = "CREATE TABLE $table_name (
				excluded tinyint not null default 0,
				excluded_by bigint unsigned not null default 0,
				excluded_at datetime default null,
				note varchar(255) not null default '',
				primary key  ( omnibus_id ),
				key excluded ( excluded )
			) $charset_collate;";
			dbDelta( $sql );
			update_option( $option_name_db_version, $install );
		}
		/**
		 * 20261230: origin of the log row: which integration wrote it
		 * (woocommerce, learnpress, wp_desk, ...). Null means the row
		 * predates the field or a migration could not attribute it;
		 * the UI shows "(unknown)".
		 */
		$install = 20261230;
		if ( $install > $version ) {
			$charset_collate = $wpdb->get_charset_collate();
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			$table_name = $wpdb->iworks_omnibus;
			$sql        = "CREATE TABLE $table_name (
				origin varchar(20) default null,
				primary key  ( omnibus_id ),
				key origin ( origin )
			) $charset_collate;";
			dbDelta( $sql );
			update_option( $option_name_db_version, $install );
		}
	}
}
