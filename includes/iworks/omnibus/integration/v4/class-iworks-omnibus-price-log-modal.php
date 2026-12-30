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

/**
 * Admin-bar price-log modal.
 *
 * A vivid admin-bar node on the product edit screen (wp-admin) opens
 * a modal with the price log. The log data comes from an AJAX
 * endpoint as JSON and is rendered on the browser side. In-page
 * elements with [data-iwo-price-log] (e.g. the Debug Bar panel
 * button) open the same modal.
 *
 * @since 4.0.0
 */
class iworks_omnibus_price_log_modal {

	const NONCE_ACTION = 'omnibus-price-log-modal';

	public function __construct() {
		add_action( 'admin_bar_menu', array( $this, 'action_admin_bar_menu' ), 100 );
		add_action( 'admin_enqueue_scripts', array( $this, 'action_print_modal' ) );
		add_action( 'wp_footer', array( $this, 'action_print_modal' ) );
		add_action( 'wp_ajax_iworks_omnibus_get_price_log', array( $this, 'action_wp_ajax_iworks_omnibus_get_price_log' ) );
	}

	/**
	 * May the current user open the price log? Administrators and
	 * shop managers by default, changeable with a filter.
	 *
	 * @since 4.0.0
	 *
	 * @param bool $can Whether the user may open the price log.
	 */
	private function user_can_manage_log() {
		/**
		 * Who may open the price log modal (and its admin bar node).
		 * Defaults to administrators and shop managers.
		 *
		 * @since 4.0.0
		 *
		 * @param bool $can Whether the user may open the price log.
		 */
		return (bool) apply_filters(
			'iworks/omnibus/price_log/user_can_manage',
			current_user_can( 'manage_options' ) || current_user_can( 'manage_woocommerce' )
		);
	}

	/**
	 * Is this a product screen with the modal available? The product
	 * edit screen in wp-admin, or a single product on the front end,
	 * for users allowed to manage the log.
	 *
	 * @since 4.0.0
	 */
	private function is_product_screen() {
		if ( ! $this->user_can_manage_log() ) {
			return false;
		}
		if ( is_admin() ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			return (bool) ( $screen && 'product' === $screen->post_type && in_array( $screen->base, array( 'post', 'post-new' ), true ) );
		}
		return is_singular( 'product' );
	}

	/**
	 * May the modal (markup + script) be printed on this request? The
	 * wp-admin product edit screen, and a front-end single product
	 * page where the Debug Bar panel offers the "Open price log"
	 * button. Same surface as the admin bar node.
	 *
	 * @since 4.0.0
	 */
	private function is_modal_available() {
		return $this->is_product_screen();
	}

	/**
	 * Add the admin bar node on the product edit screen (wp-admin).
	 *
	 * @since 4.0.0
	 *
	 * @param WP_Admin_Bar $wp_admin_bar Admin bar.
	 */
	public function action_admin_bar_menu( $wp_admin_bar ) {
		if ( ! $this->is_product_screen() ) {
			return;
		}
		$post_id = function_exists( 'get_current_screen' ) && null !== get_current_screen() ? ( isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0 ) : get_the_ID(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $post_id ) {
			return;
		}
		$wp_admin_bar->add_node(
			array(
				'id'     => 'iwo-omnibus-price-log',
				'parent' => 'top-secondary',
				'title'  => sprintf(
					'<span class="ab-icon" aria-hidden="true"></span>%s',
					esc_html__( 'Price log', 'omnibus' )
				),
				'href'   => '#',
				'meta'   => array(
					'class' => 'iwo-price-log-node',
					'title' => __( 'Show the Omnibus price history of this product', 'omnibus' ),
				),
			)
		);
	}

	/**
	 * Print modal markup + script on product screens (wp-admin edit and
	 * frontend single product).
	 *
	 * @since 4.0.0
	 */
	public function action_print_modal() {
		if ( ! $this->is_modal_available() ) {
			return;
		}
		$post_id = function_exists( 'get_current_screen' ) && null !== get_current_screen() ? ( isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0 ) : get_the_ID(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $post_id ) {
			return;
		}
		/**
		 * The exclusion dialog + script must live in the page itself:
		 * it is built here, next to the modal, so its delegated click
		 * handler also covers the log table rendered by JS.
		 *
		 * In the free version the "wrong price" toggle is a Pro feature:
		 * clicking it opens a polite upsell dialog instead.
		 *
		 * @since 4.0.0
		 */
		$is_pro = $GLOBALS['iworks_omnibus']->is_pro();
		if ( $is_pro ) {
			require_once __DIR__ . '/class-iworks-omnibus-price-log-renderer.php';
			$renderer = new iworks_omnibus_price_log_renderer();
			ob_start();
			$renderer->print_exclusion_dialog();
			$exclusion_ui = ob_get_clean();
		} else {
			$exclusion_ui = $this->get_upsell_dialog();
		}
		$config       = array(
			'pro'     => $is_pro,
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
			'postId'  => intval( $post_id ),
			'i18n'    => array(
				'title'       => __( 'Omnibus price log', 'omnibus' ),
				'close'       => __( 'Close', 'omnibus' ),
				'error'       => __( 'Failed to load the price log.', 'omnibus' ),
				'empty'       => __( 'There is no price history recorded.', 'omnibus' ),
				'unsupported' => __( 'The selected product type is not supported.', 'omnibus' ),
				'id'          => __( 'ID', 'omnibus' ),
				'regular'     => __( 'Regular Price', 'omnibus' ),
				'sale'        => __( 'Sale Price', 'omnibus' ),
				'days'        => __( 'Days', 'omnibus' ),
				'date'        => __( 'Date', 'omnibus' ),
				'currency'    => __( 'Currency', 'omnibus' ),
				'origin'      => __( 'Origin', 'omnibus' ),
				'source'      => __( 'Source', 'omnibus' ),
				'wrong'       => __( 'Wrong price', 'omnibus' ),
				'lowest'      => __( 'Omnibus lowest price', 'omnibus' ),
				'restored'    => __( 'Excluded from the lowest price', 'omnibus' ),
				'restore'     => __( 'restore', 'omnibus' ),
				'excluded'    => __( 'wrong price', 'omnibus' ),
				'more'        => __( 'Showing the 10 most recent entries, plus the lowest prices. Older history is available in the Pro version.', 'omnibus' ),
				'buy'         => __( 'Buy Omnibus Pro', 'omnibus' ),
				'proUrl'      => 'https://premium.iworks.pl/product/omnibus-pro/',
			),
		);
		printf(
			'<style>
			#wpadminbar .iwo-price-log-node > .ab-item { background: #d63638; color: #fff; font-weight: 600; }
			#wpadminbar .iwo-price-log-node > .ab-item:hover, #wpadminbar .iwo-price-log-node > .ab-item:focus { background: #b32d2e; color: #fff; }
			#wpadminbar .iwo-price-log-node .ab-icon:before { content: "\f333"; top: 2px; font: 400 16px/1 dashicons; }
			#omnibus-price-log-dialog { border: none; border-radius: 4px; box-shadow: 0 5px 30px rgba(0,0,0,.3); padding: 24px; width: 900px; max-width: 95vw; max-height: 85vh; overflow: auto; }
			#omnibus-price-log-dialog::backdrop { background: rgba(0,0,0,.4); }
			#omnibus-price-log-dialog h2 { margin: 0 0 16px; }
			#omnibus-price-log-dialog .omnibus-price-log-body table { margin: 8px 0 16px; border-collapse: collapse; width: 100%%; }
			#omnibus-price-log-dialog .omnibus-price-log-body th, #omnibus-price-log-dialog .omnibus-price-log-body td { border: 1px solid #c3c4c7; padding: 6px 10px; text-align: left; }
			#omnibus-price-log-dialog .omnibus-price-log-body th { background: #f0f0f1; }
			#omnibus-price-log-dialog .omnibus-price-log-body tbody tr:nth-child(even) td { background: #f6f7f7; }
			#omnibus-price-log-dialog .omnibus-price-log-body h5 { margin: 14px 0 4px; }
			#omnibus-price-log-dialog .omnibus-price-log-more { margin-top: 12px; padding: 8px 12px; background: #f0f6fc; border-left: 4px solid #2271b1; }
			#omnibus-price-log-dialog .omnibus-price-log-actions { margin-top: 16px; text-align: right; }
			#omnibus-exclude-pro-dialog { border: none; border-radius: 4px; box-shadow: 0 5px 30px rgba(0,0,0,.3); padding: 24px; min-width: 380px; max-width: 90vw; }
			#omnibus-exclude-pro-dialog::backdrop { background: rgba(0,0,0,.4); }
			#omnibus-exclude-pro-dialog h2 { margin: 0 0 8px; }
			#omnibus-exclude-pro-dialog .omnibus-exclude-pro-actions { margin-top: 16px; display: flex; gap: 8px; justify-content: flex-end; align-items: center; }
			</style>
			<dialog id="omnibus-price-log-dialog">
				<h2 class="omnibus-price-log-title"></h2>
				<div class="omnibus-price-log-body"></div>
				<div class="omnibus-price-log-actions">
					<button type="button" class="button button-primary" id="omnibus-price-log-close">%1$s</button>
				</div>
			</dialog>
			%2$s
			<script>
			(function() {
				/**
				 * Initialize after the DOM is ready: this script is
				 * printed in the page header, before the admin bar and
				 * the Debug Bar panel (footer) exist.
				 *
				 * @since 4.0.0
				 */
				function init() {
				var config = %3$s;
				var dialog = document.getElementById("omnibus-price-log-dialog");
				if (!dialog) { return; }
				var title = dialog.querySelector(".omnibus-price-log-title");
				var body = dialog.querySelector(".omnibus-price-log-body");
				var node = document.querySelector("#wpadminbar .iwo-price-log-node > .ab-item");
				if (!node) {
					/**
					 * No admin-bar node (e.g. the admin bar is hidden):
					 * in-page triggers still work via delegation below.
					 */
					if (!document.querySelector("[data-iwo-price-log]")) { return; }
				}
				function el(tag, className, text) {
					var n = document.createElement(tag);
					if (className) { n.className = className; }
					if (text !== null && text !== undefined) { n.textContent = text; }
					return n;
				}
				function cellRow(row, limit) {
					var tr = document.createElement("tr");
					var lowestMark = "";
					if (Number(row.excluded) === 1) {
						tr.style.textDecoration = "line-through";
						tr.style.opacity = ".5";
					} else if (parseInt(row.days, 10) > limit) {
						tr.style.opacity = ".3";
					} else if (row.lowest) {
						tr.title = config.i18n.lowest;
						lowestMark = true;
					}
					tr.appendChild(el("td", null, row.price_sale_from));
					tr.appendChild(el("td", null, String(row.days)));
					tr.appendChild(el("td", null, row.currency || "\\u2014"));
					tr.appendChild(el("td", null, row.origin_label || "\\u2014"));
					function lowestStar() {
						var star = document.createElement("strong");
						star.style.color = "#d63638";
						star.textContent = "\\u2605";
						star.title = config.i18n.lowest;
						return star;
					}
					if (row.price_sale === null) {
						var regCell = el("td", null, Number(row.price_regular).toFixed(2));
						if (lowestMark) {
							regCell.style.color = "#d63638";
							regCell.style.fontWeight = "700";
							regCell.appendChild(lowestStar());
						}
						tr.appendChild(regCell);
						tr.appendChild(el("td", null, "\\u2014"));
					} else {
						tr.appendChild(el("td", null, Number(row.price_regular).toFixed(2)));
						var saleCell = el("td", null, Number(row.price_sale).toFixed(2));
						if (lowestMark) {
							saleCell.style.color = "#d63638";
							saleCell.style.fontWeight = "700";
							saleCell.appendChild(lowestStar());
						}
						tr.appendChild(saleCell);
					}
					var td = document.createElement("td");
					var a = el("a", "omnibus-exclude-row", row.excluded ? config.i18n.restore : config.i18n.excluded);
					a.href = "#";
					a.dataset.id = row.omnibus_id;
					a.dataset.excluded = row.excluded ? "1" : "0";
					a.dataset.nonce = config.excludeNonce;
					td.appendChild(a);
					tr.appendChild(td);
					if (lowestMark) {
						Array.prototype.forEach.call(tr.children, function(cell) {
							cell.style.background = "#fde8e8";
						});
					}
					return tr;
				}
				function reasonRow(row) {
					var tr = document.createElement("tr");
					tr.style.opacity = ".6";
					var td = document.createElement("td");
					td.colSpan = 7;
					var who = row.excluded_by_login || "";
					var when = row.excluded_at || "";
					td.textContent = config.i18n.restored + ": " + (row.note || "") + (who || when ? " (" + [who, when].filter(Boolean).join(", ") + ")" : "");
					tr.appendChild(td);
					return tr;
				}
				function render(data) {
					title.textContent = config.i18n.title;
					body.innerHTML = "";
					config.excludeNonce = data.excludeNonce;
					if (!data.groups || !data.groups.length) {
						body.appendChild(el("p", null, config.i18n.empty));
						return;
					}					data.groups.forEach(function(group) {
						if (group.title) {
							body.appendChild(el("h5", null, group.title));
						}
						if (!group.rows || !group.rows.length) {
							body.appendChild(el("p", null, config.i18n.empty));
							return;
						}
						var table = el("table", "widefat fixed striped debug-bar-wp-query-list");
						var thead = document.createElement("thead");
						var hrow = document.createElement("tr");
						[config.i18n.date, config.i18n.days, config.i18n.currency, config.i18n.origin, config.i18n.regular, config.i18n.sale, config.i18n.wrong].forEach(function(label) {
							var th = el("th", null, label);
							hrow.appendChild(th);
						});
						thead.appendChild(hrow);
						table.appendChild(thead);
						var tbody = document.createElement("tbody");
						group.rows.forEach(function(row) {
							tbody.appendChild(cellRow(row, data.days));
							if (Number(row.excluded) === 1) {
								tbody.appendChild(reasonRow(row));
							}
						});
						table.appendChild(tbody);
						body.appendChild(table);
					});
					/**
					 * Free flavor: the history is limited to the 10
					 * most recent entries per group. A polite note
					 * points to the Pro version.
					 *
					 * @since 4.0.0
					 */
					if (!config.pro && data.truncated) {
						var note = el("p", "omnibus-price-log-more", config.i18n.more + " ");
						var buy = document.createElement("a");
						buy.href = config.i18n.proUrl;
						buy.target = "_blank";
						buy.rel = "noopener noreferrer";
						buy.textContent = config.i18n.buy;
						note.appendChild(buy);
						body.appendChild(note);
					}
				}
				function loadLog() {
					var params = new URLSearchParams({
						action: "iworks_omnibus_get_price_log",
						nonce: config.nonce,
						post_id: config.postId
					});
					/**
					 * The endpoint may die with a plain-text answer
					 * (e.g. "-1" on a stale session): never throw on
					 * JSON parsing, always return a parsed object.
					 *
					 * @since 4.0.0
					 */
					return fetch(config.ajaxUrl, { method: "POST", body: params, credentials: "same-origin" })
						.then(function(r) { return r.text(); })
						.then(function(text) {
							try { return JSON.parse(text); } catch (e) {
								return { success: false, data: { message: config.i18n.error } };
							}
						})
						.catch(function() {
							return { success: false, data: { message: config.i18n.error } };
						});
				}
				/**
				 * Reload hook used by the exclusion UI: after an exclude or
				 * restore, re-fetch the log data and re-render in place.
				 */
				window.iworksOmnibusPriceLogReload = function() {
					loadLog().then(function(r) {
						if (r && r.success) {
							render(r.data);
						}
					});
				};
				function openLog() {
					body.innerHTML = "";
					loadLog()
						.then(function(r) {
							if (r && r.success) {
								render(r.data);
							} else {
								var msg = r && r.data && r.data.message ? r.data.message : config.i18n.error;
								body.appendChild(el("p", null, msg));
							}
							dialog.showModal();
						});
				}
				if (node) {
					node.addEventListener("click", function(e) {
						e.preventDefault();
						openLog();
					});
				}
				/**
				 * In-page triggers: any element with [data-iwo-price-log]
				 * (e.g. the Debug Bar panel button) opens the modal for
				 * this product.
				 *
				 * @since 4.0.0
				 */
				document.addEventListener("click", function(e) {
					var trigger = e.target.closest("[data-iwo-price-log]");
					if (!trigger) { return; }
					e.preventDefault();
					openLog();
				});
				document.getElementById("omnibus-price-log-close").addEventListener("click", function() {
					dialog.close();
				});
				if (!config.pro) {
					var upsell = document.getElementById("omnibus-exclude-pro-dialog");
					document.addEventListener("click", function(e) {
						var link = e.target.closest("a.omnibus-exclude-row");
						if (!link) { return; }
						e.preventDefault();
						upsell.showModal();
					});
					upsell.querySelector(".omnibus-exclude-pro-actions button").addEventListener("click", function() {
						upsell.close();
					});
				}
				}
				if (document.readyState === "loading") {
					document.addEventListener("DOMContentLoaded", init);
				} else {
					init();
				}
			})();
			</script>',
			esc_html__( 'Close', 'omnibus' ),
			$exclusion_ui, // phpcs:ignore WordPress.Security.EscapeOutput -- pre-rendered, escaped inside the renderer.
			wp_json_encode( $config )
		);
	}

	/**
	 * AJAX handler: serve the price log data for one product as JSON;
	 * rendering happens on the browser side.
	 *
	 * Security: requires the manage_options or manage_woocommerce
	 * capability (403 JSON error otherwise) and a valid
	 * `omnibus-price-log-modal` nonce.
	 *
	 * @since 4.0.0
	 */
	public function action_wp_ajax_iworks_omnibus_get_price_log() {
		if ( ! $this->user_can_manage_log() ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Failed Security Check', 'omnibus' ) ), 403 );
		}
		check_ajax_referer( self::NONCE_ACTION, 'nonce' );
		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id || 'product' !== get_post_type( $post_id ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Wrong request data.', 'omnibus' ) ) );
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			wp_send_json_error( array( 'message' => esc_html__( 'Wrong request data.', 'omnibus' ) ) );
		}
		$is_pro = $GLOBALS['iworks_omnibus']->is_pro();
		$groups = array();
		switch ( $product->get_type() ) {
			case 'course':
			case 'grouped':
			case 'simple':
				$groups[] = array(
					'title' => '',
					'rows'  => $this->get_log_rows( $post_id ),
				);
				break;
			case 'variable':
				foreach ( $product->get_available_variations() as $variation ) {
					$groups[] = array(
						'title' => html_entity_decode( get_the_title( $variation['variation_id'] ), ENT_QUOTES ),
						'rows'  => $this->get_log_rows( $variation['variation_id'] ),
					);
				}
				break;
			default:
				wp_send_json_error( array( 'message' => esc_html__( 'The selected product type is not supported.', 'omnibus' ) ) );
		}
		/**
		 * The free version shows the 10 most recent entries per group:
		 * the full history is a Pro feature. The flag lets the client
		 * add a polite note with a link to Pro.
		 *
		 * @since 4.0.0
		 */
		$truncated = false;
		if ( ! $is_pro ) {
			foreach ( $groups as $key => $group ) {
				if ( count( $group['rows'] ) > 10 ) {
					$groups[ $key ]['rows'] = $this->limit_free_rows( $group['rows'] );
					$truncated              = true;
				}
			}
		}
		wp_send_json_success(
			array(
				'days'         => apply_filters(
					'iworks_omnibus_days',
					max( 30, intval( get_option( '_iwo_price_lowest_days', 30 ) ) )
				),
				'groups'       => $groups,
				'truncated'    => $truncated,
				'excludeNonce' => $is_pro ? wp_create_nonce( 'omnibus-exclude-log-row' ) : null,
			)
		);
	}

	/**
	 * The free flavor shows the 10 most recent entries per group -
	 * plus the Omnibus lowest-price rows, which are the whole point
	 * of the log: they are always shown, even when they are older
	 * than the limit.
	 *
	 * @since 4.0.0
	 *
	 * @param array[] $rows Log rows, newest first.
	 * @return array[] Limited rows.
	 */
	public function limit_free_rows( array $rows ) {
		$kept     = array_slice( $rows, 0, 10 );
		$kept_ids = wp_list_pluck( $kept, 'omnibus_id' );
		foreach ( $rows as $row ) {
			if ( empty( $row['lowest'] ) || in_array( $row['omnibus_id'], $kept_ids, true ) ) {
				continue;
			}
			$kept[]     = $row;
			$kept_ids[] = $row['omnibus_id'];
		}
		return $kept;
	}

	/**
	 * The "wrong price" upsell dialog for the free version: polite
	 * message that excluding a wrong price from the lowest-price
	 * calculation is available in the Pro version.
	 *
	 * @since 4.0.0
	 *
	 * @return string Dialog markup.
	 */
	private function get_upsell_dialog() {
		$title   = __( 'Wrong price is a Pro feature', 'omnibus' );
		$message = __(
			'Marking a price entry as wrong and excluding it from the lowest price calculation is available in the Pro version. Your price history is safe and stays exactly as it is.',
			'omnibus'
		);
		$button  = __( 'Close', 'omnibus' );
		$link    = __( 'Buy Omnibus Pro', 'omnibus' );
		$pro_url = 'https://premium.iworks.pl/product/omnibus-pro/';
		return sprintf(
			'<dialog id="omnibus-exclude-pro-dialog">
				<h2>%1$s</h2>
				<p>%2$s</p>
				<div class="omnibus-exclude-pro-actions">
					<a href="%3$s" target="_blank" rel="noopener noreferrer">%4$s</a>
					<button type="button" class="button button-primary">%5$s</button>
				</div>
			</dialog>',
			esc_html( $title ),
			esc_html( $message ),
			esc_url( $pro_url ),
			esc_html( $link ),
			esc_html( $button )
		);
	}

	/**
	 * Log rows for one product/variation, with the audit user resolved
	 * and the Omnibus lowest-price row marked.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Product or variation ID.
	 * @return array[] Log rows.
	 */
	private function get_log_rows( $post_id ) {
		require_once __DIR__ . '/class-iworks-omnibus-price-log-renderer.php';
		$log = apply_filters( 'iworks_omnibus_price_log_array', array(), $post_id );
		foreach ( $log as $key => $row ) {
			$log[ $key ]['origin_label'] = iworks_omnibus_price_log_renderer::get_origin_label( $row['origin'] ?? null );
		}
		$days_limit = apply_filters(
			'iworks_omnibus_days',
			max( 30, intval( get_option( '_iwo_price_lowest_days', 30 ) ) )
		);
		$lowest_ids = array();
		$lowest_by_currency = array();
		foreach ( $log as $key => $row ) {
			$login = '';
			if ( ! empty( $row['excluded_by'] ) ) {
				$user  = get_userdata( intval( $row['excluded_by'] ) );
				$login = $user ? $user->user_login : strval( $row['excluded_by'] );
			}
			$log[ $key ]['excluded_by_login'] = $login;
			$log[ $key ]['excluded']          = intval( $row['excluded'] );
			$log[ $key ]['lowest']            = false;
			if ( ! empty( $row['excluded'] ) || intval( $row['days'] ) > $days_limit ) {
				continue;
			}
			$effective = ( null === $row['price_sale'] || 0.0 === floatval( $row['price_sale'] ) )
				? floatval( $row['price_regular'] )
				: floatval( $row['price_sale'] );
			$currency  = $row['currency'] ?? '';
			$current   = $lowest_by_currency[ $currency ] ?? null;
			if ( null === $current || $effective < $current['effective'] ) {
				$lowest_by_currency[ $currency ] = array(
					'effective' => $effective,
					'id'        => intval( $row['omnibus_id'] ),
				);
			}
		}
		foreach ( $lowest_by_currency as $currency => $data ) {
			$lowest_ids[] = $data['id'];
		}
		foreach ( $log as $key => $row ) {
			if ( in_array( intval( $row['omnibus_id'] ), $lowest_ids, true ) ) {
				$log[ $key ]['lowest'] = true;
			}
		}
		/**
		 * Newest entries first: smallest days-since value, then the
		 * higher entry id.
		 *
		 * @since 4.0.0
		 */
		usort(
			$log,
			static function ( $a, $b ) {
				$diff = intval( $a['days'] ) - intval( $b['days'] );
				return 0 !== $diff ? $diff : intval( $b['omnibus_id'] ) - intval( $a['omnibus_id'] );
			}
		);
		return $log;
	}
}
