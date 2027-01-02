<?php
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

if ( class_exists( 'iworks_omnibus_integration_woocommerce' ) ) {
	return;
}

require_once 'class-iworks-omnibus-integration.php';

class iworks_omnibus_integration_woocommerce extends iworks_omnibus_integration {

	/**
	 * Omnibus Product Origin
	 *
	 * @since 4.0.0
	 */
	protected $product_origin = 'woocommerce';

	/**
	 * Flag indicating whether WooCommerce is currently updating order stock.
	 *
	 * @var bool
	 */
	private $is_updating_order_stock = false;

	/**
	 * Product IDs whose save should not trigger Omnibus price logging.
	 *
	 * @var array<int, bool>
	 */
	private $skip_save_price_history = array();

	public function __construct() {
		/**
		 * add Settings Section
		 *
		 * @since 2.3.0
		 */
		add_filter( 'woocommerce_get_settings_pages', array( $this, 'filter_woocommerce_get_settings_pages' ) );
		/**
		 * Show message
		 *
		 * @since 1.2.3
		 */
		add_shortcode( 'omnibus_price_message', array( $this, 'shortcode' ) );
		/**
		 * get lowest price
		 *
		 * @since 2.3.2
		 */
		add_filter( 'iworks_omnibus_wc_get_lowest_price', array( $this, 'filter_wc_get_lowest_price' ), 10, 2 );
		/**
		 * own action
		 */
		add_action( 'iworks_omnibus_wc_lowest_price_message', array( $this, 'action_get_message' ) );
		add_filter( 'iworks_omnibus_get_name', array( $this, 'get_name' ) );
		add_filter( 'iworks_omnibus_message_template', array( $this, 'filter_iworks_omnibus_message_template_for_admin_list' ), 10, 6 );
		/**
		 * action to call save_price_history()
		 *
		 * @since 2.5.2
		 */
		add_action( 'iworks_omnibus/wc/save_price_history/action', array( $this, 'action_iworks_omnibus_wc_save_price_history' ), 10, 2 );
		/**
		 * Advanced settings fields. Registered on plugins_loaded, not in
		 * admin_init: WooCommerce may save the settings before admin_init
		 * callbacks run, and the save reads exactly these fields - with
		 * the filter not yet registered, the save sees an empty settings
		 * array and silently saves nothing.
		 *
		 * @since 4.0.0
		 */
		add_filter( 'iworks/omnibus/woocommerce/settings', array( $this, 'filter_settings_fields' ) );
		/**
		 * admin init
		 *
		 * @since 2.1.0
		 */
		add_action( 'admin_init', array( $this, 'action_admin_init' ) );
		/**
		 * WooCommerce
		 *
		 * @since 1.0.0
		 */
		add_action( 'woocommerce_after_product_object_save', array( $this, 'action_woocommerce_save_maybe_save_short' ), 10, 1 );
		add_action( 'woocommerce_before_product_object_save', array( $this, 'action_woocommerce_before_product_object_save' ), 10, 1 );
		add_filter( 'woocommerce_can_reduce_order_stock', array( $this, 'filter_woocommerce_can_update_order_stock' ), PHP_INT_MAX, 1 );
		add_filter( 'woocommerce_can_restore_order_stock', array( $this, 'filter_woocommerce_can_update_order_stock' ), PHP_INT_MAX, 1 );
		add_action( 'woocommerce_reduce_order_stock', array( $this, 'action_woocommerce_finish_order_stock_update' ), 10, 0 );
		add_action( 'woocommerce_restore_order_stock', array( $this, 'action_woocommerce_finish_order_stock_update' ), 10, 0 );
		add_action( 'woocommerce_product_options_pricing', array( $this, 'action_woocommerce_product_options_pricing' ) );
		add_action( 'woocommerce_variation_options_pricing', array( $this, 'action_woocommerce_variation_options_pricing' ), 10, 3 );
		/**
		 * maybe add price log
		 */
		add_action( 'woocommerce_product_quick_edit_save', array( $this, 'action_save_product' ) );
		add_action( 'woocommerce_product_bulk_edit_save', array( $this, 'action_save_product' ) );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'action_save_product' ) );
		/**
		 * Settings
		 *
		 * @depreacated since 2.3.0
		 */
		add_filter( 'woocommerce_get_sections_products', array( $this, 'filter_woocommerce_get_sections_products' ), 999 );
		add_filter( 'woocommerce_get_settings_products', array( $this, 'filter_woocommerce_get_settings_for_section' ), 10, 2 );
		/**
		 * WooCommerce bind message
		 *
		 * @since 1.1.0
		 */
		$where = get_option( $this->get_name( 'where' ), 'woocommerce_get_price_html' );
		switch ( $where ) {
			case 'do_not_show':
				break;
			case 'woocommerce_after_add_to_cart_button':
			case 'woocommerce_after_add_to_cart_quantity':
			case 'woocommerce_after_single_product_summary':
			case 'woocommerce_before_add_to_cart_button':
			case 'woocommerce_before_add_to_cart_form':
			case 'woocommerce_before_add_to_cart_quantity':
			case 'woocommerce_before_single_product_summary':
			case 'woocommerce_product_meta_end':
			case 'woocommerce_product_meta_start':
			case 'woocommerce_single_product_summary':
				add_action( $where, array( $this, 'action_check_and_add_message' ) );
				break;
			case 'the_content_start':
			case 'the_content_end':
				add_filter( 'the_content', array( $this, 'filter_the_content' ) );
				break;
			default:
				add_filter( 'woocommerce_get_price_html', array( $this, 'filter_woocommerce_get_price_html' ), 10, 2 );
				break;
		}
		/**
		 * WooCommerce show in cart
		 *
		 * @since 2.1.5
		 */
		if ( $this->is_on( get_option( $this->get_name( 'cart' ), 'no' ) ) ) {
			add_filter( 'woocommerce_cart_item_price', array( $this, 'filter_woocommerce_cart_item_price' ), 10, 3 );
		}
		/**
		 * Tutor LMS (as relatedo to WooCommerce)
		 *
		 * @since 1.0.1
		 */
		add_filter( 'tutor_course_details_wc_add_to_cart_price', array( $this, 'filter_tutor_course_details_wc_add_to_cart_price' ), 10, 2 );
		/**
		 * YITH WooCommerce Product Bundles
		 *
		 * @since 1.1.0
		 */
		add_action( 'yith_wcpb_after_product_bundle_options_tab', array( $this, 'action_woocommerce_product_options_pricing' ) );
		/**
		 * get price log
		 */
		add_filter( 'iworks_omnibus_price_log_array', array( $this, 'filter_get_log_array' ), 10, 2 );
		add_filter( 'iworks_omnibus_prices_array', array( $this, 'filter_get_prices_array' ), 10, 2 );
		/**
		 * register hooks
		 *
		 * @since 4.0.0
		 *
		 * The data deletion runs from uninstall.php (a real
		 * uninstall), NOT on deactivation: deactivating the plugin
		 * must never wipe the price history.
		 */
		add_action( 'iworks/omnibus/uninstall_delete_data', array( $this, 'uninstall_delete_data' ) );
		/**
		 * delete older logs
		 *
		 * @since 4.0.0
		 */
		add_filter( 'iworks/omnibus/action/delete_older_records/configuration', array( $this, 'add_configuration_to_delete_older_records' ) );
	}

	public function action_admin_head() {
		?>
<style type="text/css" media="screen" id="iworks_omnibus">
.woocommerce_variable_attributes .iworks_omnibus_field_checkbox {
	display: grid;
	grid-template-columns: 2em auto;
	grid-template-areas: "checkbox label" "description description";
	align-items: center;
	clear: both;
}
.woocommerce_variable_attributes .iworks_omnibus_field_checkbox .checkbox {
	grid-area: checkbox;
}
.woocommerce_variable_attributes .iworks_omnibus_field_checkbox .description {
	grid-area: description;
}
#omnibus-migration-v3-form progress {
	border-radius: 0;
	height: 20px;
	max-width: 400px;
	width: 100%;
}
</style>
		<?php
	}

	/**
	 * Track when WooCommerce starts reducing or restoring order stock.
	 *
	 * @since 4.0.0
	 *
	 * @param bool $can_update Whether order stock can be updated.
	 * @return bool
	 */
	public function filter_woocommerce_can_update_order_stock( $can_update ) {
		if ( $can_update ) {
			$this->is_updating_order_stock = true;
		}
		return $can_update;
	}

	/**
	 * Reset the order stock update flag after stock changes finish.
	 *
	 * @since 4.0.0
	 */
	public function action_woocommerce_finish_order_stock_update() {
		$this->is_updating_order_stock = false;
	}

	/**
	 * Inspect pending product changes before WooCommerce saves the object.
	 *
	 * Stock and sales-count updates during checkout or payment webhooks
	 * trigger `woocommerce_after_product_object_save` without any price
	 * change; such saves must not write price log rows.
	 *
	 * @since 4.0.0
	 *
	 * @param WC_Product $product Product object being saved.
	 */
	public function action_woocommerce_before_product_object_save( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) || ! method_exists( $product, 'get_changes' ) ) {
			return;
		}
		$product_id = $product->get_id();
		unset( $this->skip_save_price_history[ $product_id ] );
		$changes = $product->get_changes();
		if ( empty( $changes ) || ! is_array( $changes ) ) {
			return;
		}
		$changed_keys      = array_keys( $changes );
		$price_keys        = array( 'price', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' );
		$stock_sales_keys  = array( 'stock_quantity', 'stock_status', 'total_sales', 'low_stock_amount' );
		$has_price_change  = ! empty( array_intersect( $changed_keys, $price_keys ) );
		$has_stock_or_sale = ! empty( array_intersect( $changed_keys, $stock_sales_keys ) );
		if ( ! $has_price_change && $has_stock_or_sale ) {
			$this->skip_save_price_history[ $product_id ] = true;
		}
	}

	/**
	 * Determine whether saving this product should skip Omnibus price log
	 * updates.
	 *
	 * @since 4.0.0
	 *
	 * @param WC_Product $product Product object.
	 * @return bool
	 */
	private function should_skip_product_save( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
			return true;
		}
		$product_id = $product->get_id();
		if ( ! empty( $this->skip_save_price_history[ $product_id ] ) ) {
			return true;
		}
		if ( $this->is_updating_order_stock ) {
			return true;
		}
		$order_actions = array(
			'woocommerce_payment_complete',
			'woocommerce_checkout_order_processed',
			'woocommerce_store_api_checkout_order_processed',
			'woocommerce_recorded_sales',
			'woocommerce_reduce_order_stock',
			'woocommerce_restore_order_stock',
		);
		foreach ( $order_actions as $order_action ) {
			if ( doing_action( $order_action ) ) {
				return true;
			}
		}
		return (bool) apply_filters( 'iworks_omnibus/wc/skip_save_price_history', false, $product );
	}

	/**
	 * save product action
	 *
	 * @since 4.0.0
	 */
	public function action_save_product( $product ) {
		if ( $this->should_skip_product_save( $product ) ) {
			return;
		}
		switch ( $product->get_type() ) {
			case 'simple':
				$this->maybe_add_price_log( $product );
				break;
			case 'variable':
				/**
				 * get_children() instead of get_available_variations():
				 * with "hide out of stock products" enabled, WooCommerce
				 * filters hidden variations out of the available list —
				 * their price changes would never reach the log. Every
				 * child variation must be logged, visible or not.
				 *
				 * @since 4.0.0
				 */
				foreach ( $product->get_children() as $variation_id ) {
					$variant = wc_get_product( $variation_id );
					if ( $variant ) {
						$this->maybe_add_price_log( $variant );
					}
				}
				break;
		}
	}

	/**
	 * Maybe add price log
	 *
	 * @since 4.0.0
	 *
	 */
	protected function maybe_add_price_log( $product ) {
		if ( 'publish' !== get_post_status( $product ) ) {
			return;
		}
		$sale_from = $product->get_date_on_sale_from();
		if ( is_a( $sale_from, 'WC_DateTime' ) ) {
			$sale_from = $sale_from->date( $this->mysql_data_format );
		} else {
			$sale_from = 'now';
		}
		/**
		 * Use the 'edit' context: multi-currency plugins convert prices in the
		 * 'view' context, but the price log must keep the base currency.
		 */
		$price_regular = $product->get_regular_price( 'edit' );
		$price_sale    = $product->get_sale_price( 'edit' );
		$price_now     = $product->get_price( 'edit' );
		/**
		 * A promotion is in effect only when the applied price differs
		 * from the regular price. WooCommerce's scheduled sale end
		 * (wc_scheduled_sales) reverts only the applied price back to
		 * the regular price: the stale sale price and the sale dates
		 * stay in place. Without this check the log row would look
		 * unchanged, so the return to the regular price would never be
		 * recorded and the next promotion, even at the same price, would
		 * be dropped by the golden rule. When no promotion is in effect,
		 * record the row as a no-promotion row dated "now", regardless
		 * of stale sale data.
		 *
		 * @since 4.0.0
		 */
		if ( '' === (string) $price_sale
			|| null === $price_sale
			|| (float) $price_now === (float) $price_regular
		) {
			$price_sale = null;
			$sale_from  = 'now';
		}
		$data = array(
			'post_id'         => $product->get_id(),
			'product_origin'  => $this->product_origin,
			'product_type'    => $product->get_type(),
			'price_regular'   => $price_regular,
			'price_sale'      => $price_sale,
			'price_sale_from' => $sale_from,
			'currency'        => get_option( 'woocommerce_currency' ),
			'user_id'         => get_current_user_id(),
		);
		$this->maybe_add_last_saved_prices( $data );
	}

	/**
	 * Seed the initial price log entry for one product.
	 *
	 * On install existing products have no log rows, so the price log is
	 * empty and the Omnibus lowest price has no baseline. This records
	 * one entry per product with the prices as of the last product save:
	 * the price date is the product's "post modified" time, no matter if
	 * the product has no promotion, an active sale or a planned sale.
	 *
	 * The entry is attributed to the system (user 0, source "system")
	 * and goes through the normal logging pipeline, so the golden rule
	 * and the multi-currency row expansion apply.
	 *
	 * @since 4.0.0
	 *
	 * @param WC_Product $product Product or variation object.
	 */
	private function seed_initial_log_entry( $product ) {
		if ( ! is_a( $product, 'WC_Product' ) || 'publish' !== get_post_status( $product ) ) {
			return;
		}
		$post = get_post( $product->get_id() );
		if ( ! $post ) {
			return;
		}
		/**
		 * A scheduled promotion has not started yet: log the row as a
		 * no-promotion row. Seeding the sale price would put the
		 * not-yet-running promotion into the history as if it were
		 * already live; when it actually starts, the golden rule
		 * would drop the real entry (same values) and the product
		 * would have no reference price.
		 *
		 * @since 4.0.0
		 */
		$sale_from = $product->get_date_on_sale_from();
		$scheduled = is_a( $sale_from, 'WC_DateTime' ) && $sale_from->getTimestamp() > time();
		$data      = array(
			'post_id'         => $product->get_id(),
			'product_origin'  => $this->product_origin,
			'product_type'    => $product->get_type(),
			'price_regular'   => $product->get_regular_price( 'edit' ),
			'price_sale'      => $scheduled ? null : $product->get_sale_price( 'edit' ),
			'price_sale_from' => $post->post_modified_gmt,
			'currency'        => get_option( 'woocommerce_currency' ),
			'user_id'         => 0,
			'source'          => 'system',
		);
		$this->maybe_add_last_saved_prices( $data );
	}

	/**
	 * Seed initial price log entries, in batches.
	 *
	 * Runs on admin_init after install: one batch per admin request
	 * keeps the request short even on large catalogs. A cursor option
	 * remembers the progress; when the last batch is processed the
	 * "seeded" flag is set. Already-seeded products produce no duplicate
	 * rows (golden rule), so an interrupted pass can simply resume.
	 *
	 * @since 4.0.0
	 *
	 * @param int    $limit  Batch size.
	 * @param string $flavor Flavor to stamp into the "seeded" flag, so
	 *                       replacing free by Pro re-runs the seeding.
	 * @return bool True when the seeding is complete.
	 */
	public function seed_initial_log_entries( $limit = 50, $flavor = '' ): bool {
		$cursor_option = 'iworks_omnibus_initial_log_cursor';
		$cursor        = intval( get_option( $cursor_option, 0 ) );
		$query         = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => $limit,
				'offset'         => $cursor,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		foreach ( $query->posts as $product_id ) {
			$product = wc_get_product( $product_id );
			if ( ! $product ) {
				continue;
			}
			switch ( $product->get_type() ) {
				case 'simple':
					$this->seed_initial_log_entry( $product );
					break;
				case 'variable':
					foreach ( $product->get_children() as $variation_id ) {
						$variant = wc_get_product( $variation_id );
						if ( $variant ) {
							$this->seed_initial_log_entry( $variant );
						}
					}
					break;
			}
		}
		if ( count( $query->posts ) < $limit ) {
			if ( '' === $flavor ) {
				$flavor = $GLOBALS['iworks_omnibus']->is_pro() ? 'pro' : 'free';
			}
			update_option( 'iworks_omnibus_initial_log_seeded', $flavor );
			delete_option( $cursor_option );
			return true;
		}
		update_option( $cursor_option, $cursor + $limit );
		return false;
	}

	/**
	 * admin init
	 *
	 * @since 2.1.0
	 */
	public function action_admin_init() {
		add_filter( 'plugin_action_links', array( $this, 'filter_add_link_omnibus_configuration' ), PHP_INT_MAX, 4 );
		add_action( 'admin_enqueue_scripts', array( $this, 'action_admin_enqueue_scripts_register' ) );
		add_action( 'load-woocommerce_page_wc-settings', array( $this, 'enqueue_scripts' ) );
		add_action( 'admin_head', array( $this, 'action_admin_head' ) );
	}

	public function enqueue_scripts() {
		wp_enqueue_script( $this->get_name( __CLASS__ ) );
	}

	/**
	 * Enqueue scripts for all admin pages.
	 *
	 * @since 2.3.0
	 */
	public function action_admin_enqueue_scripts_register() {
		wp_register_script(
			$this->get_name( __CLASS__ ),
			plugins_url( 'assets/scripts/admin/woocommerce.min.js', dirname( __DIR__, 3 ) ),
			array( 'jquery' ),
			'PLUGIN_VERSION'
		);
	}

	/**
	 * WooCommerce: show Omnibus price & date for regular product
	 *
	 * @since 1.0.0
	 */
	public function action_woocommerce_product_options_pricing() {
		global $post_id;
		if ( ! $this->should_it_show_up( $post_id ) ) {
			return;
		}
		$product      = wc_get_product( $post_id );
		$price_lowest = $this->get_lowest_price_by_post_id( $post_id, $product->get_sale_price() );
		$this->print_header( 'description' );
		$this->woocommerce_wp_text_input_price( $price_lowest );
		$this->woocommerce_wp_text_input_date( $price_lowest );
		$this->woocommerce_wp_checkbox_short( $post_id );
	}

	/**
	 * WooCommerce: show Omnibus price & date for variable product
	 *
	 * @since 1.0.0
	 */
	public function action_woocommerce_variation_options_pricing( $loop, $variation_data, $variation ) {
		$post_id = $variation->ID;
		if ( ! $this->should_it_show_up( $post_id ) ) {
			return;
		}
		$product      = wc_get_product( $post_id );
		$price_lowest = $this->get_lowest_price_by_post_id( $post_id, $product->get_sale_price() );
		$this->print_header( 'form-row form-row-full' );
		$configuration = array(
			'wrapper_class' => 'form-row form-row-first',
		);
		$this->woocommerce_wp_text_input_price( $price_lowest, $configuration );
		$configuration = array(
			'wrapper_class' => 'form-row form-row-last',
		);
		$this->woocommerce_wp_text_input_date( $price_lowest, $configuration );
		// echo '</div>';
		// echo '<div>';
		$configuration = array(
			'wrapper_class' => 'form-row form-row-full',
		);
		$this->woocommerce_wp_checkbox_short( $post_id, $configuration, $loop );
	}

	/**
	 * helper to decide show it or no
	 */
	protected function should_it_show_up( $post_id ) {
		/**
		 * for admin
		 */
		if ( is_admin() ) {
			if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
				if ( isset( $_POST['action'] ) ) {
					if ( 'woocommerce_load_variations' === $_POST['action'] ) {
						check_ajax_referer( 'load-variations', 'security' );
						if ( $this->is_on( get_option( $this->get_name( 'admin_edit' ), 'yes' ) ) ) {
							return apply_filters( 'iworks_omnibus_show', true );
						}
					}
				}
			} elseif ( function_exists( 'get_current_screen' ) ) {
				$screen = get_current_screen();
				if ( 'product' === $screen->id ) {
					if ( $this->is_on( get_option( $this->get_name( 'admin_edit' ), 'yes' ) ) ) {
						return apply_filters( 'iworks_omnibus_show', true );
					}
				}
				if ( 'edit-product' === $screen->id ) {
					if ( $this->is_on( get_option( $this->get_name( 'admin_list' ), 'no' ) ) ) {
						return apply_filters( 'iworks_omnibus_show', true );
					}
				}
			}
			return apply_filters( 'iworks_omnibus_show', false );
		}
		/**
		 * front-end short term good
		 */
		if ( $this->is_on( get_option( $this->get_name( 'admin_short' ), 'no' ) ) ) {
			if ( $this->is_on( get_post_meta( $post_id, $this->get_name( 'is_short' ), 'yes' ) ) ) {
				if ( ! $this->is_on( get_option( $this->get_name( 'short_message' ), 'no' ) ) ) {
					return apply_filters( 'iworks_omnibus_show', false );
				}
			}
		}
		/**
		 * front-end on sale
		 */
		if ( $this->is_on( get_option( $this->get_name( 'on_sale' ), 'yes' ) ) ) {
			$product = wc_get_product( $post_id );
			if (
				! is_object( $product )
				|| ! $product->is_on_sale()
			) {
				return apply_filters( 'iworks_omnibus_show', false );
			}
		}
		/**
		 * single product
		 */
		if ( is_single() && is_main_query() ) {
			if ( is_product() ) {
				global $woocommerce_loop;
				if (
					is_array( $woocommerce_loop )
					&& isset( $woocommerce_loop['name'] )
					&& 'related' === $woocommerce_loop['name']
				) {
					if ( 'no' === get_option( $this->get_name( 'related' ), 'no' ) ) {
						return apply_filters( 'iworks_omnibus_show', false );
					}
				}
				/**
				 * variation
				 */
				$product = wc_get_product( $post_id );
				switch ( $product->get_type() ) {
					case 'grouped':
						return apply_filters( 'iworks_omnibus_show', false );
					case 'variable':
						if ( 2 > count( $product->get_available_variations() ) ) {
							if ( $this->is_on( get_option( $this->get_name( 'variation' ), 'yes' ) ) ) {
								return apply_filters( 'iworks_omnibus_show', true );
							}
						}
						return apply_filters( 'iworks_omnibus_show', false );
					case 'variation':
						if ( $this->is_on( get_option( $this->get_name( 'variation' ), 'yes' ) ) ) {
							return apply_filters( 'iworks_omnibus_show', true );
						}
						return apply_filters( 'iworks_omnibus_show', false );
				}
			}
			if ( 'yes' === get_option( $this->get_name( 'single' ), 'yes' ) ) {
				return apply_filters( 'iworks_omnibus_show', true );
			}
			return apply_filters( 'iworks_omnibus_show', false );
		}
		/**
		 * shop page
		 */
		if ( is_shop() ) {
			if ( 'yes' === get_option( $this->get_name( 'shop' ), 'no' ) ) {
				return apply_filters( 'iworks_omnibus_show', true );
			}
			return apply_filters( 'iworks_omnibus_show', false );
		}
		/**
		 * Taxonomy Page
		 */
		if ( is_tax() ) {
			if ( 'yes' === get_option( $this->get_name( 'tax' ), 'no' ) ) {
				return apply_filters( 'iworks_omnibus_show', true );
			}
			return apply_filters( 'iworks_omnibus_show', false );
		}
		/**
		 * any loop
		 */
		if ( in_the_loop() ) {
			if ( $this->is_on( get_option( $this->get_name( 'loop' ), 'no' ) ) ) {
				return apply_filters( 'iworks_omnibus_show', true );
			}
			return apply_filters( 'iworks_omnibus_show', false );
		}
		/**
		 * at least add filter
		 */
		$show = $this->is_on( get_option( $this->get_name( 'default' ), 'no' ) );
		return apply_filters( 'iworks_omnibus_show', $show );
	}

	/**
	 * WooCommerce: filter for HTML price
	 *
	 * @since 1.0.0
	 */
	public function filter_woocommerce_get_price_html( $price, $product ) {
		if ( ! is_object( $product ) ) {
			return $price;
		}
		$should_it_show_up = $this->should_it_show_up( $product->get_id() );
		if ( false === $should_it_show_up ) {
			return $price;
		}
		if ( is_string( $should_it_show_up ) ) {
			return $price . $should_it_show_up;
		}
		return $this->add_message_helper( $price, $product );
	}

	/**
	 * Tutor LMS with WooCommerce integration
	 *
	 * @since 1.0.1
	 */
	public function filter_tutor_course_details_wc_add_to_cart_price( $content, $product ) {
		return $this->filter_woocommerce_get_price_html( $content, $product );
	}

	/**
	 * Add section tab to WooCommerce Settings
	 *
	 * @since 1.1.0
	 */
	public function filter_woocommerce_get_sections_products( $sections ) {
		$sections[ $this->meta_name ] = __( 'Omnibus Directive', 'omnibus' );
		return $sections;
	}

	/**
	 * WooCommerce: get price HTML for variable product
	 *
	 * @since 1.0.0
	 */
	private function woocommerce_get_price_html_for_variable( $price, $product ) {
		if ( 'no' === get_option( $this->get_name( 'variable' ), 'yes' ) ) {
			return $price;
		}
		$price_lowest = $this->get_lowest_price_by_post_id( $product->get_id(), $product->get_sale_price() );
		foreach ( $product->get_available_variations() as $variable ) {
			$o = $this->get_lowest_price_by_post_id( $variable['variation_id'] );
			if ( empty( $o ) ) {
				continue;
			}
			if (
				! isset( $price_lowest['price'] )
				|| empty( $price_lowest['price'] )
			) {
				$price_lowest = $o;
				continue;
			}
			if ( $o['price'] < $price_lowest['price'] ) {
				$price_lowest = $o;
			}
		}
		return $price_lowest;
	}

	/**
	 * WooCommerce: price HTML input
	 *
	 * @since 1.0.0
	 */
	private function woocommerce_wp_text_input_price( $price_lowest, $configuration = array() ) {
		$value = __( 'no data', 'omnibus' );
		if (
			! is_wp_error( $price_lowest )
			&& is_array( $price_lowest )
			&& isset( $price_lowest['price_sale'] )
			&& ! empty( $price_lowest['price_sale'] )
		) {
			$value = $price_lowest['price_sale'];
		}
		woocommerce_wp_text_input(
			wp_parse_args(
				array(
					'id'                => $this->meta_name . '_price',
					'custom_attributes' => array( 'disabled' => 'disabled' ),
					'value'             => $value,
					'data_type'         => 'price',
					'label'             => __( 'Price', 'omnibus' ) . ' (' . get_woocommerce_currency_symbol() . ')',
					'desc_tip'          => true,
					'description'       => sprintf(
						/* translators: %d: nuber of days */
						__( 'The lowest price in %d days.', 'omnibus' ),
						$this->get_days()
					),
				),
				$configuration
			)
		);
	}

	/**
	 * WooCommerce text field helper
	 *
	 * @since 1.1.0
	 */
	private function woocommerce_wp_text_input_date( $price_lowest, $configuration = array() ) {
		woocommerce_wp_text_input(
			wp_parse_args(
				array(
					'id'                => $this->meta_name . '_date',
					'custom_attributes' => array( 'disabled' => 'disabled' ),
					'value'             => is_wp_error( $price_lowest ) ?
						esc_html__( 'no data', 'omnibus' ) :
						date_i18n( get_option( 'date_format' ), isset( $price_lowest['timestamp'] ) ? $price_lowest['timestamp'] : '' ),
					'data_type'         => 'text',
					'label'             => __( 'Date', 'omnibus' ),
					'desc_tip'          => true,
					'description'       => sprintf(
						/* translators: %d: nuber of days */
						__( 'The date when lowest price in %d days occurred.', 'omnibus' ),
						$this->get_days()
					),
				),
				$configuration
			)
		);
	}

	/**
	 * WooCommerce: Settings Page
	 *
	 * @since 1.1.0
	 */
	public function filter_woocommerce_get_settings_for_section( $settings, $section_id ) {
		if ( $section_id !== $this->meta_name ) {
			return $settings;
		}
		$settings = array(
			array(
				'title' => __( 'Settings has been moved', 'omnibus' ),
				'id'    => $this->get_name( 'moved' ),
				'type'  => 'title',
				'desc'  => sprintf(
					/* translators: %1$s: a tag begin, %2$s: a tag end */
					esc_html__( 'Please visit new %1$ssettings page%2$s.', 'omnibus' ),
					sprintf( '<a href="%s">', remove_query_arg( 'section', add_query_arg( 'tab', 'omnibus' ) ) ),
					'</a>'
				),
			),
			array(
				'type' => 'sectionend',
				'id'   => $this->get_name( 'sectionend' ),
			),
		);
		return $settings;
	}

	/**
	 * run helper
	 *
	 * @since 1.1.0
	 * @since 2.3.2 Param $message has been added.
	 *
	 * @param string $context Content: view or return.
	 * @param integer $post_id Product ID.
	 * @param string $message Message template.
	 */
	public function run( $context = 'view', $post_id = null, $message = null ) {
		if ( empty( $post_id ) ) {
			$post_id = get_the_ID();
		}
		$product = wc_get_product( $post_id );
		if ( empty( $product ) ) {
			return;
		}
		$message = $this->add_message_helper( '', $product, $message );
		if ( 'return' === $context ) {
			return $message;
		}
		echo $message;
	}

	/**
	 * the_content filter
	 *
	 * @since 1.1.0
	 */
	public function filter_the_content( $content ) {
		if ( 'product' !== get_post_type() ) {
			return $content;
		}
		if ( ! $this->should_it_show_up( get_the_ID() ) ) {
			return $content;
		}
		$message = $this->run( 'return' );
		switch ( get_option( $this->get_name( 'where' ), 'woocommerce_get_price_html' ) ) {
			case 'the_content_start':
				$content = $message . $content;
				break;
			case 'the_content_end':
				$content .= $message;
				break;
		}
		return $content;
	}

	/**
	 * get message by id
	 */
	public function action_get_message( $post_id = null ) {
		$this->run( 'view', $post_id );
	}

	/**
	 * shortcode to get message
	 *
	 * @since 1.2.3
	 *
	 * @param array $atts Array of param
	 * @param string $content Shortcode content
	 */
	public function shortcode( $atts, $content = '' ) {
		$atts = shortcode_atts(
			array(
				'id'         => null,
				'strip_tags' => 'no',
				'template'   => null,
			),
			$atts,
			'iworks_omnibus_wc_lowest_price_message'
		);
		if ( empty( $atts['id'] ) ) {
			$atts['id'] = get_the_ID();
		}
		if ( empty( $atts['id'] ) ) {
			return $content;
		}
		if ( ! $this->should_it_show_up( $atts['id'] ) ) {
			return $content;
		}
		$content = $this->run( 'return', $atts['id'], $atts['template'] );
		/**
		 * strip html
		 *
		 * @since 2.3.2
		 */
		if ( $this->is_on( $atts['strip_tags'] ) ) {
			$content = wp_strip_all_tags( $content );
		}
		/**
		 * return
		 */
		return $content;
	}

	/**
	 * Add configuration link to plugin_row_meta.
	 *
	 * @since 2.1.0
	 *
	 */
	public function filter_add_link_omnibus_configuration( $actions, $plugin_file, $plugin_data, $context ) {
		if ( 'woocommerce/woocommerce.php' !== $plugin_file ) {
			return $actions;
		}
		$settings_page_url  = add_query_arg(
			array(
				'page'    => 'wc-settings',
				'tab'     => 'products',
				'section' => $this->get_name(),
			),
			admin_url( 'admin.php' )
		);
		$actions['omnibus'] = sprintf(
			'<a href="%s">%s</a>',
			$settings_page_url,
			__( 'Omnibus', 'omnibus' )
		);
		return $actions;
	}

	/**
	 * WooCommerce show in cart
	 *
	 * @since 2.1.5
	 */
	public function filter_woocommerce_cart_item_price( $price_html, $cart_item, $cart_item_key ) {
		if ( $this->is_on( get_option( $this->get_name( 'on_sale' ), 'yes' ) ) ) {
			if ( ! $cart_item['data']->is_on_sale() ) {
				return $price_html;
			}
		}
		return $this->add_message_helper( $price_html, wc_get_product( $cart_item['product_id'] ) );
	}

	/**
	 * WooCommerce show at start or end of product meta
	 *
	 * @since 2.1.7
	 */
	public function action_check_and_add_message() {
		if ( ! is_singular( 'product' ) ) {
			return;
		}
		if ( ! is_main_query() ) {
			return;
		}
		if ( ! $this->should_it_show_up( get_the_ID() ) ) {
			return;
		}
		$this->run( get_the_ID() );
	}

	/**
	 * Add settings
	 *
	 */
	public function filter_woocommerce_get_settings_pages( $settings ) {
		$settings[] = include __DIR__ . '/class-iworks-omnibus-integration-woocommerce-settings.php';
		return $settings;
	}

	/**
	 * add data on admin list
	 *
	 */
	public function filter_iworks_omnibus_message_template_for_admin_list( $message, $price_html, $price_regular, $price_sale, $price_lowest, $format_price_callback ) {
		if ( ! is_admin() ) {
			return $message;
		}
		if ( 'no' === get_option( $this->get_name( 'admin_list_short' ), 'no' ) ) {
		} else {
			$message = __( 'OD: {price}', 'omnibus' );
		}
		$message = preg_replace( '/{price}/', wc_price( $price_sale ), $message );
		return $this->message_wrapper( $message );
	}

	/**
	 * is short-term product
	 *
	 */
	public function woocommerce_wp_checkbox_short( $post_id, $configuration = array(), $loop = null ) {
		if ( 'not applicable' === get_option( $this->get_name( 'is_short' ), 'no' ) ) {
			return;
		}
		$name = $id = $this->get_name( 'is_short' );
		if ( is_numeric( $loop ) ) {
			$id   .= sprintf( '_%d', $loop );
			$name .= sprintf( '[%d]', $loop );
		}
		woocommerce_wp_checkbox(
			wp_parse_args(
				array(
					'id'            => $id,
					'name'          => $name,
					'value'         => get_post_meta( $post_id, $this->get_name( 'is_short' ), true ),
					'label'         => __( 'Short Term', 'omnibus' ),
					'description'   => __( 'This is a short-term product.', 'omnibus' ),
					'wrapper_class' => 'iworks_omnibus_field_checkbox',
				),
				$configuration
			)
		);
	}

	/**
	 * Add or update post_meta short term product
	 *
	 * @since 2.5.2
	 *
	 * @param integer $post_id post id
	 * @param string $meta_value meta value to save, but only "yes".
	 */
	private function update_post_meta_short( $post_id, $meta_value ) {
		$meta_key = $this->get_name( 'is_short' );
		if ( $this->is_on( $meta_value ) ) {
			if ( ! update_post_meta( $post_id, $meta_key, 'yes' ) ) {
				add_post_meta( $post_id, $meta_key, 'yes', true );
			}
			return;
		}
		delete_post_meta( $post_id, $meta_key );
	}

	/**
	 * Save short term product
	 *
	 * @since 2.3.0
	 */
	public function action_woocommerce_save_maybe_save_short( $product ) {
		if ( $this->should_skip_product_save( $product ) ) {
			return;
		}
		$id       = $product->get_id();
		$meta_key = $this->get_name( 'is_short' );
		/**
		 * variation
		 */
		switch ( $product->get_type() ) {
			case 'variable':
			case 'variation':
				if ( ! isset( $_POST['variable_post_id'] ) ) {
					return;
				}
				if ( ! isset( $_POST[ $meta_key ] ) ) {
					return;
				}
				foreach ( wp_unslash( $_POST['variable_post_id'] ) as $index => $post_id ) {
					$meta_value = 'no';
					if ( isset( $_POST[ $meta_key ][ $index ] ) ) {
						$meta_value = wp_unslash( $_POST[ $meta_key ][ $index ] );
					}
					$this->update_post_meta_short( absint( $post_id ), $meta_value );
				}
				return;
		}
		/**
		 * any other
		 */
		$this->update_post_meta_short( $id, filter_input( INPUT_POST, $meta_key ) );
	}
	/**
	 * get WooCommerce product lowest price
	 *
	 * @sinc 2.3.2
	 *
	 */
	public function filter_wc_get_lowest_price( $price = array(), $product_id = null ) {
		if ( empty( $product_id ) ) {
			$product_id = get_the_ID();
		}
		$product = wc_get_product( $product_id );
		if ( empty( $product ) ) {
			return $price;
		}
		return $this->get_lowest_price( $product );
	}

	/**
	 * action to call save_price_history()
	 *
	 * @since 2.5.2
	 */
	public function action_iworks_omnibus_wc_save_price_history( $post_id, $price ) {
		$this->save_price_history( $post_id, $price );
	}

	/**
	 * uninstall data deletion
	 *
	 * Fired by uninstall.php through the
	 * `iworks/omnibus/uninstall_delete_data` action. Deleting data on
	 * deactivation (the previous behavior) destroyed the price
	 * history whenever the plugin was merely switched off.
	 *
	 * @since 4.0.0
	 */
	public function uninstall_delete_data() {
		if ( $this->is_on( get_option( $this->get_name( 'delete' ), 'no' ) ) ) {
			$this->delete_all();
		}
	}

	/**
	 * delete all data
	 *
	 * @since 4.0.0
	 */
	private function delete_all_data() {
	}

	/**
	 * delete all!!!
	 *
	 * @since 4.0.0
	 */
	private function delete_all() {
		$this->delete_settings();
		$this->drop_tables();
	}

	/**
	 * drop Omnibus tables
	 *
	 * @since 4.0.0
	 */
	private function drop_tables() {
		global $wpdb;
		$sql   = 'drop table %s';
		$query = sprintf( $sql, $wpdb->iworks_omnibus );
		$wpdb->query( $query );
		delete_option( 'iworks_omnibus_db_version' );
	}

	/**
	 * delete settings
	 *
	 * @since 4.0.0
	 */
	private function delete_settings() {
		global $wpdb;
		$sql   = sprintf(
			'delete from %s where option_name like %%s',
			$wpdb->options
		);
		$query = $wpdb->prepare( $sql, '_iwo_%' );
		$wpdb->query( $query );
		/**
		 * The initial-log seeding flag and cursor do not match the
		 * "_iwo_" pattern above: delete them explicitly, so after a
		 * full wipe and reinstall the initial entries are seeded
		 * again.
		 *
		 * @since 4.0.0
		 */
		delete_option( 'iworks_omnibus_initial_log_seeded' );
		delete_option( 'iworks_omnibus_initial_log_cursor' );
	}

	/**
	 * helper function to parent->add_message()
	 *
	 * @since 4.0.0
	 */
	private function add_message_helper( $price_html, $product, $message = null ) {
		$price_lowest = $this->get_lowest_price_by_post_id( $product->get_id(), $product->get_sale_price() );
		return $this->add_message(
			$price_html,
			$product->get_regular_price(),
			$product->get_sale_price(),
			$price_lowest,
			'wc_price',
			$message
		);
	}

	/**
	 * Define delete job
	 *
	 * @since 4.0.0
	 */
	public function add_configuration_to_delete_older_records( $configuration ) {
		if ( 'yes' === get_option( $this->get_name( 'allow_to_delete' ) ) ) {
			$configuration[ $this->product_origin ] = array(
				'product_origin' => $this->product_origin,
				'delete_years'   => get_option( $this->get_name( 'delete_years' ) ),
			);
		}
		return $configuration;
	}

	public function filter_settings_fields( $settings ) {
		return apply_filters(
			'iworks_omnibus_admin_settings',
			array(
				array(
					'title' => esc_html__( 'Log Price Changes', 'omnibus' ),
					'type'  => 'title',
					'id'    => $this->get_name( 'log-price-changes' ),
				),
				array(
					'title'             => __( 'Number Of Days', 'omnibus' ),
					'desc'              => __( 'This controls the number of days to show. According to the Omnibus Directive, minimum days is 30 after curent sale was started.', 'omnibus' ),
					'id'                => $this->get_name( 'days' ),
					'default'           => '30',
					'type'              => 'number',
					'css'               => 'width: 80px;',
					'custom_attributes' => array(
						'min' => 30,
					),
				),
				array(
					'title'   => __( 'Delete Log Items', 'omnibus' ),
					'type'    => 'checkbox',
					'default' => false,
					'id'      => $this->get_name( 'allow_to_delete' ),
					'desc'    => __( 'Allow to delete older items', 'omnibus' ),
					'class'   => 'iworks_omnibus_delete_older',
				),
				array(
					'title'             => __( 'Delete After', 'omnibus' ),
					'desc'              => __( 'This controls the number of years to delete changes.', 'omnibus' ),
					'id'                => $this->get_name( 'delete_years', '' ),
					'default'           => '2',
					'type'              => 'number',
					'css'               => 'width: 80px;',
					'custom_attributes' => array(
						'min' => 1,
					),
					'class'             => 'iworks_omnibus_delete_older_field',
				),
				array(
					'type' => 'sectionend',
					'id'   => $this->get_name( 'log-price-changes-end' ),
				),
				array(
					'title' => esc_html__( 'Delete Data', 'omnibus' ),
					'type'  => 'title',
					'id'    => $this->get_name( 'uninstall-delete-data' ),
				),
				array(
					'title'    => __( 'Uninstall', 'omnibus' ),
					'id'       => $this->get_name( 'delete' ),
					'default'  => 'no',
					'type'     => 'checkbox',
					'desc'     => __( 'Delete Omnibus data during uninstall.', 'omnibus' ),
					'desc_tip' => __( 'When enabled, all omnibus pricing data will be deleted when uninstalling the plugin Omnibus.', 'omnibus' ),
				),
				array(
					'type' => 'sectionend',
					'id'   => $this->get_name( 'uninstall-delete-data-end' ),
				),
				/**
				 * The usage-statistics consent: the same option the
				 * "Allow" button on the admin notice stores. Off by
				 * default; the license-gate client reads it through
				 * the iworks/license-gate-client/usage_send filter.
				 *
				 * @since 4.0.0
				 */
				array(
					'title' => esc_html__( 'Usage Statistics', 'omnibus' ),
					'type'  => 'title',
					'id'    => $this->get_name( 'usage-stats' ),
				),
				array(
					'title'   => __( 'Help us improve Omnibus?', 'omnibus' ),
					'id'      => $this->get_name( 'usage_stats' ),
					'default' => 'no',
					'type'    => 'checkbox',
					'desc'    => sprintf(
						/* translators: %s: url to the voluntary technical data sharing privacy note. */
						__( 'Allow sharing anonymous usage data (site URL, WordPress and PHP versions, plugin list, post-type counts) once a month. No license key, e-mails or personal data are sent. <a href="%s" target="_blank" rel="noopener noreferrer">What data do we collect?</a>', 'omnibus' ),
						esc_url(
							add_query_arg(
								array(
									'utm_source'   => 'omnibus',
									'utm_medium'   => 'plugin-settings',
									'utm_campaign' => 'usage-stats',
								),
								'https://premium.iworks.pl/polityka-prywatnosci/dobrowolne-udostepnianie-danych-technicznych/'
							)
						)
					),
				),
				array(
					'type' => 'sectionend',
					'id'   => $this->get_name( 'usage-stats-end' ),
				),
			),
		);
	}
}
