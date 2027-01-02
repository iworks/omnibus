<?php
/*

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

if ( class_exists( 'iworks_omnibus' ) ) {
	return;
}

class iworks_omnibus {

	private $objects = array();
	private $root;

	/**
	 * Are logs migrated to version 3?
	 *
	 * @since 3.0.0
	 */
	protected $are_logs_migrated_to_version_3 = false;

	/**
	 * option name form migration to v3 status
	 *
	 * @since 3.0.0
	 */
	private string $option_name_migration_3_status = 'iworks_omnibus_data_migration_v3';

	/**
	 * Are logs migrated to version 3?
	 *
	 * @since 3.0.0
	 */
	private string $option_name_migration_wp_desc_omnibus = 'iwo_wp_desk_omnibus_status';

	/**
	 * Option name of the flag: initial price log entries were seeded.
	 *
	 * @since 4.0.0
	 */
	private string $option_name_initial_log_seeded = 'iworks_omnibus_initial_log_seeded';

	/**
	 * Option name of the first activation timestamp.
	 *
	 * @since 4.0.0
	 */
	private string $option_name_activated_at = 'iworks_omnibus_activated_at';

	/**
	 * Option name of the minor version the usage-stats ask was
	 * ignored at ("Allow"/"Ignore" notice).
	 *
	 * @since 4.0.0
	 */
	private string $option_name_usage_stats_ask = 'iworks_omnibus_usage_stats_ask';

	/**
	 * Cron hook name: weekly price log maintenance.
	 *
	 * @since 4.0.0
	 */
	const CRON_HOOK = 'iworks_omnibus_delete_old_prices';

	public function __construct() {
		/**
		 * add database table name
		 */
		global $wpdb;
		$wpdb->iworks_omnibus = $wpdb->prefix . 'iworks_omnibus';
		/**
		 * set plugin root
		 *
		 * @since 2.3.4
		 */
		$this->root = dirname( __DIR__, 2 );
		/**
		 * plugins screen
		 */
		add_action( 'plugins_loaded', array( $this, 'action_plugins_loaded' ) );
		add_filter( 'plugin_row_meta', array( $this, 'plugin_row_meta' ), 10, 4 );
		/**
		 * iWorks Rate Class
		 *
		 * Allow to change iWorks Rate logo for admin notice.
		 *
		 * @since 1.0.2
		 *
		 * @param string $logo Logo, can be empty.
		 * @param object $plugin Plugin basic data.
		 */
		add_filter( 'iworks_rate_notice_logo_style', array( $this, 'filter_plugin_logo' ), 10, 2 );
		/**
		 * check migration to v3
		 *
		 * @since 3.0.0
		 */
		add_filter( 'iworks/omnibus/v3/get/migration/status', array( $this, 'migration_v3_filter_get_migration_status_to_version_3' ) );
		add_action( 'wp_ajax_iworks_omnibus_migrate_v3', array( $this, 'migration_v3_action_wp_ajax_iworks_omnibus_migrate_v3' ) );
		add_action( 'wp_ajax_iworks_omnibus_exclude_log_row', array( $this, 'action_wp_ajax_iworks_omnibus_exclude_log_row' ) );
		/**
		 * check migration to v4
		 *
		 * @since 4.0.0
		 */
		if ( $this->is_migrated_v4() ) {
			include_once __DIR__ . '/omnibus/class-iworks-omnibus-logger-v4.php';
			new iworks_omnibus_logger_v4();
			include_once __DIR__ . '/omnibus/integration/v4/class-iworks-omnibus-integration-commons.php';
			new iworks_omnibus_integration_commons();
		} else {
			include_once __DIR__ . '/omnibus/migration/class-iworks-omnibus-migration-v4.php';
			new iworks_omnibus_migration_v4();
		}
		add_filter( 'iworks/omnibus/v4/get/migration/status', array( $this, 'migration_v4_filter_get_migration_status_to_version_4' ) );
		/**
		 * WPML Multilingual & Multicurrency detection
		 *
		 * Only the Pro version handles multiple currencies; the free
		 * flavor detects the WPML multi-currency setup and informs the
		 * user.
		 *
		 * @since 4.0.0
		 */
		if ( ! $this->is_pro() ) {
			include_once __DIR__ . '/omnibus/class-iworks-omnibus-wpml-multicurrency.php';
			new iworks_omnibus_wpml_multicurrency();
		}
		/**
		 * DB install
		 *
		 * @since 4.0.0
		 */
		add_action( 'admin_init', array( $this, 'db_install' ) );
		add_action( 'admin_init', array( $this, 'action_admin_init_auto_migrate' ) );
		add_action( 'admin_init', array( $this, 'action_admin_init_seed_initial_log' ), 20 );
		add_action( 'admin_init', array( $this, 'action_admin_init_record_activation_time' ), 5 );
		add_action( 'admin_notices', array( $this, 'action_admin_notices_update_to_pro' ) );
		add_action( 'admin_post_iworks_omnibus_dismiss_pro_notice', array( $this, 'action_admin_post_dismiss_pro_notice' ) );
		/**
		 * The one-time-per-minor-version usage-stats ask.
		 *
		 * @since 4.0.0
		 */
		add_action( 'admin_notices', array( $this, 'action_admin_notices_usage_stats' ) );
		add_action( 'admin_post_iworks_omnibus_usage_allow', array( $this, 'action_admin_post_usage_allow' ) );
		add_action( 'admin_post_iworks_omnibus_usage_ignore', array( $this, 'action_admin_post_usage_ignore' ) );
		/**
		 * delete price log entries when a post is permanently deleted
		 *
		 * @since 4.0.0
		 */
		add_action( 'deleted_post', array( $this, 'action_deleted_post_delete_price_log' ), 10, 2 );
		/**
		 * weekly price log maintenance: retention cleanup and orphaned
		 * entries without products
		 *
		 * @since 4.0.0
		 */
		add_action( self::CRON_HOOK, array( $this, 'action_cron_delete_old_prices' ) );
		add_action( 'admin_init', array( $this, 'action_admin_init_schedule_maintenance' ), 30 );
		/**
		 * i18n
		 *
		 * @since 4.0.0
		 */
		add_action( 'init', array( $this, 'action_init_load_plugin_textdomain' ), PHP_INT_MAX );
		/**
		 * Check WP Desk
		 */
		if ( 'done' !== get_option( $this->option_name_migration_wp_desc_omnibus ) ) {
			add_action( 'plugins_loaded', array( $this, 'action_plugins_loaded_maybe_import_wp_desk_omnibus' ) );
			add_action( 'shutdown', array( $this, 'action_shutdown_check_wp_desk_omnibus' ) );
		}
	}

	public function get_object() {
	    return $this->objects;
	}

	/**
	 * Whether the Pro flavor is installed.
	 *
	 * In releases the Pro marker is the IWORKS_OMNIBUS_IS_PRO constant,
	 * defined by the build (only the pro flavor sets it to true), because
	 * the license gate client file ships in every flavor. In the
	 * development checkout the constant is not defined, so the presence
	 * of the license gate client file is the marker of the Pro flavor.
	 *
	 * @since 4.0.0
	 * @return bool
	 */
	public function is_pro() {
		if ( defined( 'IWORKS_OMNIBUS_IS_PRO' ) ) {
			$is_pro = (bool) IWORKS_OMNIBUS_IS_PRO;
		} else {
			$is_pro = file_exists(
				__DIR__ . '/class-iworks-license-gate-client.php'
			);
		}
		/**
		 * Whether the Pro flavor is installed.
		 *
		 * @since 4.0.0
		 *
		 * @param bool $is_pro True when the Pro flavor is installed.
		 */
		return (bool) apply_filters( 'iworks/omnibus/is_pro', $is_pro );
	}

	public function action_plugins_loaded() {
		$dir          = __DIR__ . '/omnibus';
		$v4_directory = $this->is_migrated_v4() ? '/v4' : '';
		/**
		 * WooCommerce
		 *
		 * @since 1.0.0
		 */
		if (
			defined( 'WC_PLUGIN_FILE' )
			&& defined( 'WC_VERSION' )
		) {
			/**
			 * Check minimal WooCommerce version to run.
			 *
			 * @since 2.3.4
			 *
			 */
			if ( version_compare( WC_VERSION, '5.5', '<' ) ) {
				add_action( 'admin_notices', array( $this, 'action_admin_notices_show_woocommerce_version' ) );
			} else {
				if ( 'migrated' !== apply_filters(
					'iworks_omnibus_integration_woocommerce/omnibus/get/migration/status/3',
					get_option( $this->option_name_migration_3_status, false )
				) ) {
					add_action( 'admin_notices', array( $this, 'action_admin_notices_show_migration_message_v3' ) );
					add_action( 'admin_menu', array( $this, 'action_admin_menu_add_migration_v3_page' ) );
				} elseif ( ! $this->is_migrated_v4() ) {
					do_action( 'iworks/omnibus/action/migration/v4/plugins_loaded' );
				}
				/**
				 * Add Settings link on the Plugins list
				 *
				 * @since 1.0.2
				 */
				add_filter( 'plugin_action_links_' . basename( $this->root ) . '/omnibus.php', array( $this, 'add_settings_link' ), 90, 4 );
				include_once $dir . '/integration' . $v4_directory . '/class-iworks-omnibus-integration-woocommerce.php';
				$this->objects['woocommerce'] = new iworks_omnibus_integration_woocommerce();
				/**
				 * Admin-bar price log modal (v4 log tables only)
				 *
				 * @since 4.0.0
				 */
				if ( $this->is_migrated_v4() ) {
					include_once $dir . '/integration' . $v4_directory . '/class-iworks-omnibus-price-log-modal.php';
					$this->objects['price-log-modal'] = new iworks_omnibus_price_log_modal();
				}
			}
		}
		/**
		 * LearnPress
		 *
		 * @since 1.0.1
		 */
		if ( defined( 'LP_PLUGIN_FILE' ) ) {
			include_once $dir . '/integration' . $v4_directory . '/class-iworks-omnibus-integration-learnpress.php';
			$this->objects['learnpress'] = new iworks_omnibus_integration_learnpress();
		}
		/**
		 * Easy Digital Downloads
		 *
		 * @since 1.1.1
		 */
		if ( class_exists( 'Easy_Digital_Downloads' ) ) {
			include_once $dir . '/integration/class-iworks-omnibus-integration-class-easydigitaldownloads.php';
			$this->objects['easydigitaldownloads'] = new iworks_omnibus_integration_easydigitaldownloads();
		}
		/**
		 * Debug Bar
		 *
		 * @since 2.4.0
		 */
		if ( isset( $GLOBALS['debug_bar'] ) ) {
			include_once $dir . '/integration' . $v4_directory . '/class-iworks-omnibus-integration-debug-bar.php';
			$this->objects['debug-bar'] = new iworks_omnibus_integration_debug_bar();
		}
		/**
		 * Price log as post type not a meta fields
		 *
		 * @since 3.0.0
		 */
		if ( ! $this->is_migrated_v4() ) {
			include_once $dir . '/post-types/class-iworks-omnibus-post-type-price-log.php';
			$this->objects['iw_omnibus_price_log'] = new iWorks_Omnibus_Post_Type_Price_Log();
		}
		/**
		 * Omnibus loaded action
		 *
		 * @since 2.1.4
		 */
		do_action( 'omnibus/loaded' );
	}

	/**
	 * Ask for rating.
	 *
	 * @since 1.0.2
	 */
	public function plugin_row_meta( $plugin_meta, $plugin_file, $plugin_data, $status ) {
		/**
		 * The rating ask targets the free wp.org flavor only: the Pro
		 * flavor is not distributed on wp.org, so a wp.org review link
		 * makes no sense there.
		 *
		 * @since 4.0.0
		 */
		if ( $this->is_pro() ) {
			return $plugin_meta;
		}
		if ( isset( $plugin_data['slug'] ) && 'omnibus' == $plugin_data['slug'] ) {
			$plugin_meta['rating'] = sprintf(
				/* translators: %1$s: A tag begin, %2$s: the A tag close */
				__( 'If you like <strong>Omnibus</strong> please leave us a %1$s&#9733;&#9733;&#9733;&#9733;&#9733;%2$s rating. A huge thanks in advance!', 'omnibus' ),
				'<a href="https://wordpress.org/support/plugin/omnibus/reviews/?rate=5#new-post" target="_blank">',
				'</a>'
			);
		}
		return $plugin_meta;
	}

	/**
	 * Plugin logo for rate messages
	 *
	 * @since 1.0.2
	 *
	 * @param string $logo Logo, can be empty.
	 * @param object $plugin Plugin basic data.
	 */
	public function filter_plugin_logo( $logo, $plugin ) {
		if ( is_object( $plugin ) ) {
			$plugin = (array) $plugin;
		}
		if ( 'omnibus' === $plugin['slug'] ) {
			return plugin_dir_url( dirname( __DIR__, 1 ) ) . 'assets/images/logo.svg';
		}
		return $logo;
	}

	/**
	 * Add settings link to plugin_row_meta.
	 *
	 * @since 1.0.2
	 *
	 * @param array  $actions An array of the plugin's metadata, including the version, author, author URI, and plugin URI.
	 */
	public function add_settings_link( $actions, $plugin_file, $plugin_data, $context ) {
		$actions['settings'] = sprintf(
			'<a href="%s">%s</a>',
			add_query_arg(
				array(
					'page' => 'wc-settings',
					'tab'  => 'omnibus',
				),
				admin_url( 'admin.php' )
			),
			__( 'Settings', 'omnibus' )
		);
		return $actions;
	}

	/**
	 * get template
	 *
	 * @since 2.3.4
	 */
	private function get_file( $file, $group = '' ) {
		return sprintf(
			'%s/assets/templates/%s%s.php',
			$this->root,
			'' === $group ? '' : sanitize_title( $group ) . '/',
			sanitize_title( $file )
		);
	}

	/**
	 * Show minimal WooCommerce version to run.
	 *
	 * @since 2.3.4
	 *
	 */
	public function action_admin_notices_show_woocommerce_version() {
		$file = $this->get_file( 'woocommerce-version' );
		$args = array(
			'version-current' => WC_VERSION,
			'version-minimal' => '5.5.0',
		);
		load_template( $file, true, $args );
	}

	/**
	 * check is nessary to make log conversion to v3
	 *
	 * @since 3.0.0
	 */
	public function migration_v3_filter_get_migration_status_to_version_3( $status ) {
		if ( $this->are_logs_migrated_to_version_3 ) {
			return 'migrated';
		}
		$is_migrated_v3 = get_option( $this->option_name_migration_3_status, false );
		if ( 'migrated' === $is_migrated_v3 ) {
			$this->are_logs_migrated_to_version_3 = true;
			return 'migrated';
		}
		return $is_migrated_v3;
	}

	/**
	 * Show migration message to v3
	 *
	 * @since 3.0.0
	 *
	 */
	public function action_admin_notices_show_migration_message_v3() {
		if ( 'dashboard' === get_current_screen()->base ) {
			$file = $this->get_file( 'message', 'migration-v3' );
			$args = array(
				'meta'   => $this->migration_v3_count_number_of_meta_fields(),
				'status' => get_option( $this->option_name_migration_3_status ),
			);
			load_template( $file, true, $args );
		}
	}

	/**
	 * add data migration page
	 *
	 * @since 3.0.0
	 */
	public function action_admin_menu_add_migration_v3_page() {
		$hook = add_management_page(
			__( 'Omnibus Migration', 'omnibus' ),
			__( 'Omnibus Migration', 'omnibus' ),
			'manage_options',
			'omnibus-migration-v3',
			array( $this, 'migration_v3_callback_omnibus_admin_page' )
		);
		add_action( 'load-' . $hook, array( $this, 'action_load_omnibus_migration_v3_admin_page' ) );
	}

	public function action_load_omnibus_migration_v3_admin_page() {
		wp_register_script(
			__FUNCTION__,
			plugins_url( 'assets/scripts/admin/migrate-v3.min.js', dirname( __DIR__ ) ),
			array( 'jquery' ),
			'PLUGIN_VERSION'
		);
		wp_enqueue_script( __FUNCTION__ );
	}

	private function build_place_holder( $array ) {
		$placeholders = array();
		foreach ( $array as $x ) {
			$placeholders[] = '%s';
		}
		return implode( ', ', $placeholders );
	}

	private function migration_v3_meta_keys_array() {
		return array(
			'_iwo_price_lowest',
			'_iwo_price_last_change',
			'_iwo_last_price_drop_timestamp',
			'_iwo_price_log',
			// '_iwo_price_lowest_is_short',
		);
	}

	private function migration_v3_migrate_batch() {
		/**
		 * Known limitation of the v3 -> v4 migration: the legacy metas
		 * (`_iwo_price_lowest`, `_iwo_price_log`, `_iwo_price_last_change`)
		 * hold only one snapshot per product - the lowest price seen and
		 * the last change - not the full change history. Regular-price
		 * changes that happened between logged sale prices (e.g. 100 ->
		 * 70 -> 100) were never stored by v3 and cannot be recovered by
		 * the migration; the migrated history starts from the single
		 * imported snapshot. From v4 on every save is logged, so the
		 * history builds up completely going forward.
		 *
		 * @since 4.0.0
		 */
		global $wpdb;
		$names   = $this->migration_v3_meta_keys_array();
		$query   = sprintf(
			'select * from %s where meta_key in ( %s ) order by rand() limit 10',
			$wpdb->postmeta,
			$this->build_place_holder( $names )
		);
		$query   = $wpdb->prepare( $query, $names );
		$results = $wpdb->get_results( $query, 'ARRAY_A' );
		/**
		 * The meta rows are deleted only after a confirmed import: the
		 * official listener (the v3 post type) must be loaded and its
		 * add_log() must report that the log entry was really created.
		 * Without the listener - e.g. after the v4 migration disabled
		 * the post type - deleting the meta would destroy the price
		 * history with nothing to show for it, and without the
		 * confirmation a skipped or failed insert (a duplicate entry,
		 * a broken wp_insert_post()) would destroy it too.
		 *
		 * @since 4.0.0
		 */
		$has_log_listener = has_action( 'iworks/omnibus/v3/add/log' );
		$listener         = $this->objects['iw_omnibus_price_log'] ?? null;
		foreach ( $results as $one ) {
			switch ( $one['meta_key'] ) {
				case '_iwo_price_lowest':
				case '_iwo_price_log':
				case '_iwo_price_last_change':
					if ( ! $has_log_listener || ! $listener ) {
						break;
					}
					$data = maybe_unserialize( $one['meta_value'] );
					if ( isset( $data['timestamp'] ) ) {
						$data['post_date'] = $data['timestamp'];
					}
					if ( $listener->add_log( $one['post_id'], $data ) ) {
						delete_metadata_by_mid( 'post', $one['meta_id'] );
					}
					break;
				case '_iwo_last_price_drop_timestamp':
					delete_metadata_by_mid( 'post', $one['meta_id'] );
					break;
				default:
			}
		}
	}

	private function migration_v3_count_number_of_meta_fields() {
		global $wpdb;
		$names = $this->migration_v3_meta_keys_array();
		$query = sprintf(
			'select count(*) from %s where meta_key in ( %s )',
			$wpdb->postmeta,
			$this->build_place_holder( $names )
		);
		$query = $wpdb->prepare( $query, $names );
		return intval( $wpdb->get_var( $query ) );
	}

	public function migration_v3_callback_omnibus_admin_page() {
		$file = $this->get_file( 'admin-page', 'migration-v3' );
		$args = array(
			'meta'    => $this->migration_v3_count_number_of_meta_fields(),
			'status'  => get_option( $this->option_name_migration_3_status ),
			'message' => '',
		);
		if ( 0 === $args['meta'] ) {
			$this->migration_v3_update_status( 'migrated' );
			$args['status'] = 'migrated';
		}
		load_template( $file, true, $args );
	}

	/**
	 * Store the v3 migration status option.
	 *
	 * Only the known statuses are stored; any other value deletes the
	 * option, which makes the plugin fall back to unmigrated behavior.
	 *
	 * @since 3.0.0
	 *
	 * @param string $status One of: started, migrated; anything else resets the option.
	 */
	private function migration_v3_update_status( $status ) {
		switch ( $status ) {
			case 'started':
			case 'migrated':
				$result = update_option( $this->option_name_migration_3_status, $status );
				if ( ! $result ) {
					add_option( $this->option_name_migration_3_status, $status );
				}
				return;
		}
		delete_option( $this->option_name_migration_3_status );
	}

	/**
	 * AJAX handler for the v3 migration.
	 *
	 * Security: requires the manage_options capability (403 JSON error
	 * otherwise) and a valid `omnibus-migration-v3` nonce before any
	 * migration batch runs.
	 *
	 * @since 3.0.0
	 */
	public function migration_v3_action_wp_ajax_iworks_omnibus_migrate_v3() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Failed Security Check', 'omnibus' ) ), 403 );
		}
		$nonce_value = $this->get_post_nonce();
		if ( ! wp_verify_nonce( $nonce_value, 'omnibus-migration-v3' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Failed Security Check', 'omnibus' ) ) );
		}
		$this->migration_v3_migrate_batch();
		$this->migration_v3_update_status( 'started' );
		$count = $this->migration_v3_count_number_of_meta_fields();
		if ( 0 < $count ) {
			wp_send_json_success(
				array(
					'action' => 'continue',
					'count'  => $count,
				)
			);
		} else {
			$this->migration_v3_update_status( 'migrated' );
			wp_send_json_success(
				array(
					'action'  => 'done',
					'message' => esc_html__( 'Data migration to version 3 of the database was successfully completed!', 'omnibus' ),
				)
			);
		}
		wp_send_json_error( array( 'message' => esc_html__( 'Unknown Error Occurred', 'omnibus' ) ) );
	}

	public function db_install() {
		require_once __DIR__ . '/omnibus/class-iworks-omnibus-db.php';
		( new iworks_omnibus_db() )->install();
	}

	/**
	 * check is nessary to make log conversion to v4
	 *
	 * @since 4.0.0
	 */
	public function is_migrated_v4() {
		return get_option( 'iworks_omnibus_data_migration_v4', false ) === 'migrated';
	}

	/**
	 * Delete price log entries when a post is permanently deleted.
	 *
	 * The log rows of a deleted product have no owner anymore: without
	 * this cleanup they would stay in the table forever, and a future
	 * post reusing the ID would inherit a foreign price history.
	 *
	 * Fires only on permanent deletion, so a trashed product keeps its
	 * history and can be published again with the Omnibus data intact.
	 * No post-type check is needed: a row's post_id belongs to exactly
	 * one post, and rows exist only for posts the plugin logs.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Post ID.
	 * @param WP_Post|null $post Post object.
	 */
	public function action_deleted_post_delete_price_log( $post_id, $post = null ) {
		if ( empty( $post_id ) || ! $post instanceof WP_Post ) {
			return;
		}
		global $wpdb;
		$query = $wpdb->prepare(
			"delete from $wpdb->iworks_omnibus where post_id = %d",
			$post_id
		);
		$wpdb->query( $query );
	}

	/**
	 * AJAX handler: mark a price log row as a "wrong price" (or undo it).
	 *
	 * The row is never deleted: it stays in the history flagged with who
	 * excluded it, when and why, and the lowest-price lookup skips it.
	 *
	 * Security: requires the manage_options capability (403 JSON error
	 * otherwise) and a valid `omnibus-exclude-log-row` nonce.
	 *
	 * @since 4.0.0
	 */
	public function action_wp_ajax_iworks_omnibus_exclude_log_row() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Failed Security Check', 'omnibus' ) ), 403 );
		}
		/**
		 * Excluding a wrong price from the lowest-price calculation is a
		 * Pro feature; the free version answers politely.
		 *
		 * @since 4.0.0
		 */
		if ( ! $GLOBALS['iworks_omnibus']->is_pro() ) {
			wp_send_json_error(
				array(
					'message' => __(
						'Marking a price entry as wrong and excluding it from the lowest price calculation is available in the Pro version.',
						'omnibus'
					),
					'pro'     => true,
				)
			);
		}
		$nonce_value = $this->get_post_nonce( 'nonce' );
		if ( ! wp_verify_nonce( $nonce_value, 'omnibus-exclude-log-row' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Failed Security Check', 'omnibus' ) ) );
		}
		$omnibus_id = $this->get_post_int( 'omnibus_id' );
		$excluded   = $this->get_post_int( 'excluded' );
		if ( ! $omnibus_id || ! in_array( $excluded, array( 0, 1 ), true ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Wrong request data.', 'omnibus' ) ) );
		}
		$note = sanitize_text_field( wp_unslash( (string) $this->get_post_var( 'note' ) ) );
		global $wpdb;
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"select omnibus_id from $wpdb->iworks_omnibus where omnibus_id = %d",
				$omnibus_id
			)
		);
		if ( empty( $exists ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Log entry not found.', 'omnibus' ) ) );
		}
		$result = $wpdb->update(
			$wpdb->iworks_omnibus,
			array(
				'excluded'    => $excluded,
				'excluded_by' => get_current_user_id(),
				'excluded_at' => current_time( 'mysql', true ),
				'note'        => $note,
			),
			array( 'omnibus_id' => $omnibus_id ),
			array( '%d', '%d', '%s', '%s' ),
			array( '%d' )
		);
		if ( false === $result ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Database error.', 'omnibus' ) ) );
		}
		wp_send_json_success(
			array(
				'omnibus_id' => intval( $omnibus_id ),
				'excluded'   => intval( $excluded ),
				'note'       => $note,
			)
		);
	}

	/**
	 * POST input readers (overridable in tests: filter_input() cannot
	 * read superglobals from the CLI SAPI).
	 *
	 * @since 4.0.0
	 */
	protected function get_post_int( $name ) {
		return filter_input( INPUT_POST, $name, FILTER_VALIDATE_INT );
	}

	protected function get_post_var( $name ) {
		return filter_input( INPUT_POST, $name );
	}

	/**
	 * Nonce reader: unslashes and sanitizes before wp_verify_nonce().
	 *
	 * @since 4.0.0
	 */
	protected function get_post_nonce( $name = '_wpnonce' ) {
		return sanitize_text_field( wp_unslash( $this->get_post_var( $name ) ) );
	}

	/**
	 * Auto-complete the migration flags when there is nothing to migrate.
	 *
	 * Runs on admin_init so a fresh install, or one whose flags were lost
	 * (e.g. a pre-4.0.1 deactivation wiped them), self-heals on the first
	 * admin request: with no legacy postmeta fields and no legacy log
	 * posts there is nothing v3 or v4 could migrate, so both statuses are
	 * set to "migrated" and the v4 integration loads. A migration that is
	 * actually pending or in progress ("started") is never overridden -
	 * the notice flow stays in charge. The v4 flag is only set after the
	 * v3 status reads "migrated": a 3.0.5 install with price history has
	 * no log posts yet, but its postmeta must reach the posts (v3) and
	 * the posts the table (v4) in order.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_init_auto_migrate() {
		$v3 = get_option( $this->option_name_migration_3_status, false );
		if ( 'migrated' !== $v3 && 'started' !== $v3 ) {
			if ( 0 === $this->migration_v3_count_number_of_meta_fields() ) {
				$this->migration_v3_update_status( 'migrated' );
			}
		}
		/**
		 * The v4 self-heal must not run while v2/v3 data still waits in
		 * postmeta: the v3 migration tool moves that meta into log
		 * posts, and the v4 migration moves the posts into the table.
		 * Marking v4 as migrated here would leave the post-type empty
		 * (a 3.0.5 install with price history has no log posts yet),
		 * so the later v3 migration would fire its add-log action with
		 * no listener and the history would be lost.
		 *
		 * @since 4.0.0
		 */
		if ( 'migrated' !== get_option( $this->option_name_migration_3_status, false ) ) {
			return;
		}
		if ( ! $this->is_migrated_v4() ) {
			$count = 0;
			foreach ( (array) wp_count_posts( 'iw_omnibus_price_log' ) as $value ) {
				$count += intval( $value );
			}
			if ( 0 === $count ) {
				update_option( 'iworks_omnibus_data_migration_v4', 'migrated' );
			}
		}
	}

	/**
	 * Seed initial price log entries after install.
	 *
	 * On a fresh install (or a fresh v4 migration) existing products have
	 * no price log rows at all: the modal shows no history and the
	 * Omnibus lowest price has no baseline. One batch of products per
	 * admin request is recorded with the prices as of the last product
	 * save (post modified time), attributed to the system. When the last
	 * batch is processed, the flag option is set and the seeding never
	 * runs again.
	 *
	 * The flag remembers the flavor it was seeded with: replacing the
	 * free flavor by Pro re-runs the seeding, so the other currencies of
	 * a multi-currency setup get their initial rows too. Already-seeded
	 * currencies are skipped by the golden rule.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_init_seed_initial_log() {
		$flavor = $this->is_pro() ? 'pro' : 'free';
		if ( get_option( $this->option_name_initial_log_seeded ) === $flavor ) {
			return;
		}
		if ( ! $this->is_migrated_v4() ) {
			return;
		}
		if ( ! isset( $this->objects['woocommerce'] ) || ! is_object( $this->objects['woocommerce'] ) ) {
			return;
		}
		/**
		 * The v4 status can flip in this very request: admin_init runs
		 * after plugins_loaded, so the loaded WooCommerce integration
		 * may still be the v3 class without the seeding method. The v4
		 * class (with seeding) loads on the next admin request.
		 *
		 * @since 4.0.0
		 */
		if ( ! method_exists( $this->objects['woocommerce'], 'seed_initial_log_entries' ) ) {
			return;
		}
		$this->objects['woocommerce']->seed_initial_log_entries( 50, $flavor );
	}

	/**
	 * Remember the first activation time, lazily.
	 *
	 * Installations activated before this option existed get their
	 * timestamp on the first admin request: their one-month window
	 * starts there.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_init_record_activation_time() {
		add_option( $this->option_name_activated_at, time() );
	}

	/**
	 * Is at least one month since the first activation?
	 *
	 * Shared gate for the free-flavor upsell notices: a fresh install
	 * should not be nagged right away.
	 *
	 * @since 4.0.0
	 */
	public function is_one_month_after_activation(): bool {
		$activated_at = (int) get_option( $this->option_name_activated_at, 0 );
		return 0 !== $activated_at && time() >= $activated_at + MONTH_IN_SECONDS;
	}

	/**
	 * Free flavor: ask to update to the Pro version.
	 *
	 * Shows one month after the first activation, to users who can
	 * install updates, until they dismiss it. Pro installations never
	 * see it.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_notices_update_to_pro() {
		if ( $this->is_pro() ) {
			return;
		}
		if ( ! current_user_can( 'update_plugins' ) ) {
			return;
		}
		if ( ! $this->is_one_month_after_activation() ) {
			return;
		}
		$user_id = get_current_user_id();		if ( $user_id && get_user_meta( $user_id, 'iworks_omnibus_pro_notice_dismissed', true ) ) {
			return;
		}
		$dismiss_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'iworks_omnibus_dismiss_pro_notice',
				),
				admin_url( 'admin-post.php' )
			),
			'iworks-omnibus-dismiss-pro-notice'
		);
		printf(
			'<div class="notice notice-info is-dismissible omnibus-pro-upsell"><p>%1$s <a href="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a> | <a href="%4$s">%5$s</a></p></div>',
			esc_html__( 'Update the Omnibus plugin to the Pro version.', 'omnibus' ),
			esc_url( 'https://premium.iworks.pl/product/omnibus-pro/' ),
			esc_html__( 'Buy Omnibus Pro', 'omnibus' ),
			esc_url( $dismiss_url ),
			esc_html__( 'Do not show this message again.', 'omnibus' )
		);
	}

	/**
	 * Dismiss the "update to Pro" notice for the current user.
	 *
	 * Security: requires the update_plugins capability and a valid
	 * nonce; stores a per-user flag only.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_post_dismiss_pro_notice() {
		if ( ! current_user_can( 'update_plugins' ) ) {
			wp_die( esc_html__( 'Failed Security Check', 'omnibus' ), 403 );
		}
		check_admin_referer( 'iworks-omnibus-dismiss-pro-notice' );
		update_user_meta( get_current_user_id(), 'iworks_omnibus_pro_notice_dismissed', time() );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Option name of the usage-stats consent checkbox. It must match
	 * the Advanced settings field registered by the WooCommerce
	 * integration (meta name prefix + name, both sides filterable the
	 * same way).
	 *
	 * @since 4.0.0
	 */
	private function get_usage_stats_option_name(): string {
		$name = sanitize_title( sprintf( '%s_%s', '_iwo_price_lowest', 'usage_stats' ) );
		return apply_filters( 'iworks/omnibus/option/name/' . $name, $name );
	}

	/**
	 * The plugin's minor version (major.minor) for the usage-stats
	 * ask. The dev build's PLUGIN_VERSION placeholder does not parse,
	 * which keeps the ask visible during development.
	 *
	 * @since 4.0.0
	 */
	private function get_usage_stats_minor_version(): string {
		if ( preg_match( '/^(\d+\.\d+)/', (string) IWORKS_OMNIBUS_VERSION, $matches ) ) {
			return $matches[1];
		}
		// The dev build's PLUGIN_VERSION placeholder: the ask still
		// hides once ignored, until the placeholder changes.
		return (string) IWORKS_OMNIBUS_VERSION;
	}

	/**
	 * The one-time-per-minor-version ask for sharing anonymous usage
	 * statistics. Shown to admins who have not allowed it yet, until
	 * they click Allow (consent stored) or Ignore (hidden until the
	 * plugin's next minor version). The same consent backs the
	 * WooCommerce Advanced settings checkbox.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_notices_usage_stats() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! class_exists( 'iworks_license_gate_client' ) ) {
			return;
		}
		if ( 'yes' === get_option( $this->get_usage_stats_option_name(), 'no' ) ) {
			return;
		}
		$minor = $this->get_usage_stats_minor_version();
		if ( get_option( $this->option_name_usage_stats_ask, '' ) === $minor ) {
			return;
		}
		$allow_url  = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'iworks_omnibus_usage_allow',
				),
				admin_url( 'admin-post.php' )
			),
			'iworks-omnibus-usage-stats'
		);
		$ignore_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'iworks_omnibus_usage_ignore',
				),
				admin_url( 'admin-post.php' )
			),
			'iworks-omnibus-usage-stats'
		);
		printf(
			'<div class="notice notice-info omnibus-usage-stats"><p>%1$s <a href="%2$s" class="button button-primary">%3$s</a> <a href="%4$s" class="button">%5$s</a></p></div>',
			esc_html__( 'Help us improve Omnibus? Please allow sharing anonymous usage data (once a month; never the license key, e-mails or personal data).', 'omnibus' ),
			esc_url( $allow_url ),
			esc_html__( 'Allow', 'omnibus' ),
			esc_url( $ignore_url ),
			esc_html__( 'Ignore', 'omnibus' )
		);
	}

	/**
	 * The usage-stats consent lives in the WooCommerce Advanced
	 * settings; the ping stays off unless the admin allowed it there
	 * (or a code filter forces it). Registered by omnibus.php when
	 * the license-gate client is present.
	 *
	 * @since 4.0.0
	 */
	public function filter_usage_send( $enabled, $slug ) {
		if ( $enabled || 'omnibus' !== $slug ) {
			return $enabled;
		}
		return 'yes' === get_option( $this->get_usage_stats_option_name(), 'no' );
	}

	/**
	 * The usage-payload currency meta: the store's default currency
	 * and the currencies actually used in the price log (default
	 * first, deduplicated, comma-separated). Registered together with
	 * the usage_send filter; other products pass through untouched.
	 *
	 * @since 4.0.0
	 */
	public function filter_usage_data( array $payload, $slug ) {
		if ( 'omnibus' !== $slug ) {
			return $payload;
		}
		$default = function_exists( 'get_woocommerce_currency' )
			? (string) get_woocommerce_currency()
			: '';
		$used = array();
		if ( '' !== $default ) {
			$used[] = $default;
		}
		global $wpdb;
		if ( isset( $wpdb->iworks_omnibus ) ) {
			$rows = (array) $wpdb->get_col( "select distinct currency from {$wpdb->iworks_omnibus}" );
			foreach ( $rows as $currency ) {
				$currency = trim( (string) $currency );
				if ( '' !== $currency && ! in_array( $currency, $used, true ) ) {
					$used[] = $currency;
				}
			}
		}
		$payload['currency_default'] = mb_substr( $default, 0, 64 );
		$payload['currency_used']    = mb_substr( implode( ',', $used ), 0, 64 );
		return $payload;
	}

	/**
	 * "Allow" on the usage-stats ask: stores the consent (the same
	 * option the Advanced settings checkbox uses) and records the
	 * minor version so the ask never returns.
	 *
	 * Security: requires the manage_options capability and a valid
	 * nonce; stores plugin options only.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_post_usage_allow() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Failed Security Check', 'omnibus' ), 403 );
		}
		check_admin_referer( 'iworks-omnibus-usage-stats' );
		update_option( $this->get_usage_stats_option_name(), 'yes' );
		update_option( $this->option_name_usage_stats_ask, $this->get_usage_stats_minor_version() );
		$this->finish_admin_post();
	}

	/**
	 * "Ignore" on the usage-stats ask: hides it until the plugin's
	 * next minor version. No consent is stored.
	 *
	 * Security: requires the manage_options capability and a valid
	 * nonce; stores the minor version only.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_post_usage_ignore() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Failed Security Check', 'omnibus' ), 403 );
		}
		check_admin_referer( 'iworks-omnibus-usage-stats' );
		update_option( $this->option_name_usage_stats_ask, $this->get_usage_stats_minor_version() );
		$this->finish_admin_post();
	}

	/**
	 * The redirect back after an admin-post usage-stats action.
	 * Overridable in tests: the exit would end the test runner.
	 *
	 * @since 4.0.0
	 */
	protected function finish_admin_post() {
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * check is nessary to make log conversion to v4
	 *
	 * @since 4.0.0
	 */
	public function migration_v4_filter_get_migration_status_to_version_4( $status ) {
		return $this->is_migrated_v4() ? 'migrated' : false;
	}

	/**
	 * register_activation_hook
	 *
	 * @since 4.0.0
	 */
	public function register_activation_hook() {
		/**
		 * Remember the first activation date: the free flavor shows the
		 * "update to Pro" notice one month after activation. add_option()
		 * keeps the original date on re-activations.
		 *
		 * @since 4.0.0
		 */
		add_option( $this->option_name_activated_at, time() );
		delete_option( '_iwo_price_lowest_delete' );
		$this->db_install();
		$this->schedule_maintenance();
		do_action( 'iworks/omnibus/register_activation_hook' );
	}

	/**
	 * Schedule the weekly price log maintenance.
	 *
	 * @since 4.0.0
	 */
	private function schedule_maintenance() {
		if ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::CRON_HOOK );
	}

	/**
	 * Re-schedule the weekly price log maintenance if the event is
	 * missing: installs updated to 4.0.0 without re-activation, or a
	 * cron entry cleared by a cache flush.
	 *
	 * @since 4.0.0
	 */
	public function action_admin_init_schedule_maintenance() {
		$this->schedule_maintenance();
	}

	/**
	 * Weekly price log maintenance.
	 *
	 * Two jobs, both running without a logged-in user (no capability
	 * checks; the stored settings are the only authority):
	 *
	 * 1. delete entries older than the retention period configured on
	 *    the WooCommerce settings page ("Delete Log Items" +
	 *    "Delete After N years"; the period is never below 30 days per
	 *    the Omnibus directive). The newest row of each product and
	 *    currency always survives, no matter how old it is: it holds
	 *    the price currently in effect, so the product keeps an
	 *    Omnibus baseline even when nothing changed for years, and the
	 *    protection moves to the new row when the price changes.
	 * 2. purge entries of posts that no longer exist - orphans the
	 *    deleted_post cleanup cannot see (database-level deletes,
	 *    migration leftovers, imported data).
	 *
	 * @since 4.0.0
	 */
	public function action_cron_delete_old_prices() {
		global $wpdb;
		/**
		 * Retention: only when "Delete Log Items" is enabled. The
		 * "Delete After" years are clamped to the directive's 30-day
		 * minimum.
		 *
		 * @since 4.0.0
		 *
		 * @param int $days Retention in days; 0 disables the cleanup.
		 */
		$days = 0;
		if ( get_option( '_iwo_price_lowest_allow_to_delete' ) ) {
			$years = (int) get_option( '_iwo_price_lowest_delete_years', 2 );
			if ( $years > 0 ) {
				$days = max( 30, $years * 365 );
			}
		}
		$days = (int) apply_filters( 'iworks/omnibus/log/retention_days', $days );
		if ( $days > 0 ) {
			$days  = max( 30, $days );
			/**
			 * The newest row of each product and currency (by the price
			 * date, not the insertion id: imports and migrations can
			 * add rows out of chronological order) always survives, no
			 * matter how old it is: it holds the price currently in
			 * effect, so the product keeps an Omnibus baseline even
			 * when nothing changed for years, and the protection moves
			 * to the new row when the price changes.
			 *
			 * @since 4.0.0
			 */
			$query = $wpdb->prepare(
				"delete from $wpdb->iworks_omnibus
				where price_sale_from < %s
					and omnibus_id not in (
						select keep_rows.omnibus_id from (
							select t2.omnibus_id
							from $wpdb->iworks_omnibus t2
							join (
								select post_id, currency, max( price_sale_from ) as max_from
								from $wpdb->iworks_omnibus
								group by post_id, currency
							) as newest
								on newest.post_id = t2.post_id
								and newest.currency = t2.currency
								and newest.max_from = t2.price_sale_from
						) as keep_rows
					)",
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
			);
			$wpdb->query( $query );
		}
		/**
		 * Orphaned entries: post IDs missing from the posts table.
		 * Posts of any status count as existing, so a trashed product
		 * keeps its history.
		 *
		 * @since 4.0.0
		 */
		$batch_size = (int) apply_filters( 'iworks/omnibus/log/orphan_batch_size', 500 );
		$orphans    = $wpdb->get_col(
			$wpdb->prepare(
				"select distinct t.post_id
				from $wpdb->iworks_omnibus t
				left join $wpdb->posts p on p.ID = t.post_id
				where p.ID is null
				limit %d",
				$batch_size
			)
		);
		if ( empty( $orphans ) ) {
			return;
		}
		$orphans = array_map( 'intval', $orphans );
		$wpdb->query(
			sprintf(
				'delete from %s where post_id in ( %s )',
				$wpdb->iworks_omnibus,
				implode( ', ', $orphans )
			)
		);
	}

	/**
	 * register_deactivation_hook
	 *
	 * @since 4.0.0
	 */
	public function register_deactivation_hook() {
		do_action( 'iworks/omnibus/register_deactivation_hook' );
		/**
		 * No maintenance while the plugin is inactive; the schedule is
		 * re-created lazily on the next activation or admin request.
		 *
		 * @since 4.0.0
		 */
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Load translation
	 *
	 * @since 4.0.0
	 */
	public function action_init_load_plugin_textdomain() {
		load_plugin_textdomain( 'omnibus', false, plugin_basename( $this->root ) . '/languages' );
	}

	/**
	 * Check for WP Desk Omnibus plugin
	 *
	 * @since 4.0.0
	 */
	public function action_shutdown_check_wp_desk_omnibus() {
		switch ( get_option( $this->option_name_migration_wp_desc_omnibus ) ) {
			case 'active':
			case 'done':
				return;
		}
		if ( class_exists( 'ComposerAutoloaderInitWPDeskOmnibus' ) ) {
			update_option( $this->option_name_migration_wp_desc_omnibus, 'active' );
			return;
		}
		$plugins = get_option( 'active_plugins' );
	}

	/**
	 * Check for WP Desk Omnibus plugin
	 *
	 * @since 4.0.0
	 */
	public function action_plugins_loaded_maybe_import_wp_desk_omnibus() {
		if ( ! is_admin() ) {
			return;
		}
		switch ( get_option( $this->option_name_migration_wp_desc_omnibus ) ) {
			case 'active':
				include_once __DIR__ . '/omnibus/migration/v4/class-iworks-omnibus-migration-wp-desk.php';
				new iworks_omnibus_migration_wp_desk();
				return;
		}
	}
}
