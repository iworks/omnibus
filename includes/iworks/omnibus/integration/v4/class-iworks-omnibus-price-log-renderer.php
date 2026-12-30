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
 * Reusable price-log table renderer.
 *
 * Used both by the Debug Bar panel and by the admin-bar price-log modal,
 * so the exclusion UI lives in exactly one place.
 *
 * @since 4.0.0
 */
class iworks_omnibus_price_log_renderer {

	private $days = 30;

	/** Whether the exclusion dialog markup was already printed. */
	private $dialog_printed = false;

	public function __construct() {
		$this->days = apply_filters(
			'iworks_omnibus_days',
			max( 30, intval( get_option( '_iwo_price_lowest_days', 30 ) ) )
		);
	}

	/**
	 * The human label of a log-row origin.
	 *
	 * The machine origin comes from the integration that wrote the row
	 * (the `origin` column). Null (legacy rows, unattributed migration
	 * rows) and unknown keys are handled: null shows as "(unknown)",
	 * an unrecognized key is prettified so a future integration is
	 * still readable.
	 *
	 * @since 4.0.0
	 *
	 * @param string|null $origin Machine origin, e.g. "woocommerce".
	 * @return string Human-readable origin label.
	 */
	public static function get_origin_label( $origin ) {
		$origin = sanitize_title( (string) $origin );
		$labels = apply_filters(
			'iworks/omnibus/price-log/origin/labels',
			array(
				'woocommerce' => __( 'WooCommerce', 'omnibus' ),
				'learnpress'  => __( 'LearnPress', 'omnibus' ),
				'edd'         => __( 'Easy Digital Downloads', 'omnibus' ),
				'wp_desk'     => __( 'WP Desk', 'omnibus' ),
			)
		);
		if ( '' === $origin ) {
			return __( '(unknown)', 'omnibus' );
		}
		if ( isset( $labels[ $origin ] ) ) {
			return $labels[ $origin ];
		}
		if ( 'unknown' === $origin ) {
			return __( '(unknown)', 'omnibus' );
		}
		return ucwords( str_replace( array( '-', '_' ), ' ', $origin ) );
	}

	/**
	 * Render the full log for a product: changes log (and saved prices)
	 * including variations, mirroring the Debug Bar panel layout.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Product ID.
	 * @param bool $with_dialog Print the exclusion dialog + script.
	 *        Must be false when the HTML is injected via innerHTML
	 *        (scripts do not execute); print it with the wrapper instead.
	 */
	public function render_product_log( $post_id, $with_dialog = true ) {
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			echo wp_kses_post( wpautop( esc_html__( 'The selected content is not supported by the Omnibus plugin.', 'omnibus' ) ) );
			return;
		}
		switch ( $product->get_type() ) {
			case 'course':
			case 'grouped':
			case 'simple':
				$this->show_log_table(
					apply_filters( 'iworks_omnibus_price_log_array', array(), $post_id ),
					true,
					$with_dialog
				);
				break;
			case 'variable':
				foreach ( $product->get_available_variations() as $variation ) {
					printf( '<h5>%s</h5>', esc_html( get_the_title( $variation['variation_id'] ) ) );
					$this->show_log_table(
						apply_filters( 'iworks_omnibus_price_log_array', array(), $variation['variation_id'] ),
						true,
						$with_dialog
					);
				}
				break;
			default:
				echo wp_kses_post( wpautop( esc_html__( 'The selected product type is not supported.', 'omnibus' ) ) );
				break;
		}
	}

	/**
	 * Render one log table with the "wrong price" exclusion UI.
	 *
	 * @since 4.0.0
	 *
	 * @param array $log Log rows.
	 * @param bool $with_actions Show the "wrong price" toggle column (the
	 *        admin-bar modal). The Debug Bar panel is read-only.
	 */
	public function show_log_table( $log, $with_actions = true, $with_dialog = true ) {
		if ( empty( $log ) ) {
			echo wp_kses_post( wpautop( esc_html__( 'There is no price history recorded.', 'omnibus' ) ) );
			return;
		}
		$lowest_ids = $this->find_lowest_ids( $log );
		usort(
			$log,
			static function ( $a, $b ) {
				$diff = intval( $a['days'] ) - intval( $b['days'] );
				return 0 !== $diff ? $diff : intval( $b['omnibus_id'] ) - intval( $a['omnibus_id'] );
			}
		);
		echo '<table class="widefat fixed striped debug-bar-wp-query-list">';
		echo '<thead>';
		echo '<tr>';
		printf( '<th>%s</th>', esc_html__( 'ID', 'omnibus' ) );
		printf( '<th style="color:#07d">%s</th>', esc_html__( 'Regular Price', 'omnibus' ) );
		printf( '<th style="color:#c20">%s</th>', esc_html__( 'Sale Price', 'omnibus' ) );
		printf( '<th>%s</th>', esc_html__( 'Days', 'omnibus' ) );
		printf( '<th>%s</th>', esc_html__( 'Date', 'omnibus' ) );
		printf( '<th>%s</th>', esc_html__( 'Currency', 'omnibus' ) );
		printf( '<th>%s</th>', esc_html__( 'Origin', 'omnibus' ) );
		printf( '<th>%s</th>', esc_html__( 'Source', 'omnibus' ) );
		if ( $with_actions ) {
			printf( '<th>%s</th>', esc_html__( 'Wrong price', 'omnibus' ) );
		}
		echo '</tr>';
		echo '</thead>';
		echo '<tbody>';
		$nonce = $with_actions ? wp_create_nonce( 'omnibus-exclude-log-row' ) : '';
		$cols  = $with_actions ? 9 : 8;
		foreach ( $log as $one ) {
			$excluded   = ! empty( $one['excluded'] );
			$is_lowest  = in_array( intval( $one['omnibus_id'] ), $lowest_ids, true );
			$row_style  = '';
			$cell_style = '';
			if ( $excluded ) {
				$row_style = 'text-decoration:line-through;opacity:.5';
			} elseif ( $one['days'] > $this->days ) {
				$row_style = 'opacity:.3';
			} elseif ( $is_lowest ) {
				$row_style  = '';
				$cell_style = ' style="background:#fde8e8"';
			}
			if ( '' !== $row_style ) {
				printf( '<tr style="%s" title="%s">', esc_attr( $row_style ), $is_lowest ? esc_attr( __( 'Omnibus lowest price', 'omnibus' ) ) : '' );
			} else {
				echo '<tr>';
			}
			$lowest_mark = $is_lowest ? sprintf( ' <strong style="color:#d63638" title="%s">★</strong>', esc_attr( __( 'Omnibus lowest price', 'omnibus' ) ) ) : '';
			printf( '<td%s>%s</td>', $cell_style, esc_html( $one['omnibus_id'] ) );
			if ( null === $one['price_sale'] ) {
				printf(
					'<td%s><strong style="color:#07d">%0.2f</strong>%s</td>',
					$cell_style,
					$one['price_regular'],
					$lowest_mark
				);
				printf( '<td%s>&mdash;</td>', $cell_style );
			} else {
				printf( '<td%s>%0.2f</td>', $cell_style, $one['price_regular'] );
				printf(
					'<td%s><strong style="color:#c20">%0.2f</strong>%s</td>',
					$cell_style,
					$one['price_sale'],
					$lowest_mark
				);
			}
			printf( '<td%s>%d</td>', $cell_style, $one['days'] );
			printf( '<td%s>%s</td>', $cell_style, esc_html( $one['price_sale_from'] ) );
			printf( '<td%s>%s</td>', $cell_style, esc_html( $one['currency'] ?? '—' ) );
			printf( '<td%s>%s</td>', $cell_style, esc_html( self::get_origin_label( $one['origin'] ?? null ) ) );
			printf( '<td%s>%s</td>', $cell_style, esc_html( $one['source'] ?? '—' ) );
			if ( $with_actions ) {
				printf(
					'<td%5$s><a href="#" class="omnibus-exclude-row" data-id="%1$d" data-excluded="%2$d" data-nonce="%3$s">%4$s</a></td>',
					esc_attr( $one['omnibus_id'] ),
					esc_attr( $excluded ? '1' : '0' ),
					esc_attr( $nonce ),
					esc_html( $excluded ? __( 'restore', 'omnibus' ) : __( 'wrong price', 'omnibus' ) ),
					$cell_style
				);
			}
			echo '</tr>';
			if ( $excluded ) {
				$excluded_by = $one['excluded_by'] ? get_userdata( intval( $one['excluded_by'] ) ) : false;
				printf(
					'<tr style="opacity:.6"><td colspan="%1$d">%2$s: %3$s (%4$s, %5$s)</td></tr>',
					esc_attr( $cols ),
					esc_html__( 'Excluded from the lowest price', 'omnibus' ),
					esc_html( $one['note'] ?? '' ),
					esc_html( $excluded_by ? $excluded_by->user_login : '' ),
					esc_html( $one['excluded_at'] ?? '' )
				);
			}
		}
		echo '</tbody>';
		echo '</table>';
		if ( ! $with_actions || ! $with_dialog ) {
			return;
		}
		$this->print_exclusion_dialog();
	}

	/**
	 * The rows that drive the Omnibus lowest price: among the rows
	 * visible to the lookup (not excluded, within the window), per
	 * currency, the one with the minimal effective price (sale, or
	 * regular when there is no promotion). With multiple currencies
	 * (Pro) every currency gets its own marked row.
	 *
	 * @since 4.0.0
	 *
	 * @param array[] $log Log rows.
	 * @return int[] The lowest rows' omnibus_id values.
	 */
	private function find_lowest_ids( $log ) {
		$lowest_by_currency = array();
		foreach ( $log as $one ) {
			if ( ! empty( $one['excluded'] ) || $one['days'] > $this->days ) {
				continue;
			}
			$effective = ( null === $one['price_sale'] || 0.0 === floatval( $one['price_sale'] ) )
				? floatval( $one['price_regular'] )
				: floatval( $one['price_sale'] );
			$currency   = $one['currency'] ?? '';
			$current    = $lowest_by_currency[ $currency ] ?? null;
			if ( null === $current || $effective < $current['effective'] ) {
				$lowest_by_currency[ $currency ] = array(
					'effective' => $effective,
					'id'        => intval( $one['omnibus_id'] ),
				);
			}
		}
		$ids = array();
		foreach ( $lowest_by_currency as $currency => $data ) {
			$ids[] = $data['id'];
		}
		return $ids;
	}

	/**
	 * Print the "wrong price" exclusion dialog and its script once per
	 * page. Scripts injected via innerHTML do not execute, so when the
	 * log HTML is fetched into a modal, print this with the wrapper
	 * markup instead.
	 *
	 * @since 4.0.0
	 */
	public function print_exclusion_dialog() {
		// The dialog and its script print once per page render: the
		// elements have fixed IDs and the script binds
		// document-level listeners, so repeating them (a variable
		// product renders one table per variation) would stack
		// handlers.
		if ( $this->dialog_printed ) {
			return;
		}
		$this->dialog_printed = true;
		$i18n                 = array(
			'title'           => __( 'Wrong price', 'omnibus' ),
			'info'            => __( 'Why is this price wrong? The entry stays in the history, but it will be skipped by the lowest price.', 'omnibus' ),
			'note'            => __( 'Note (optional)', 'omnibus' ),
			'exclude'         => __( 'Exclude', 'omnibus' ),
			'cancel'          => __( 'Cancel', 'omnibus' ),
			'restore_title'   => __( 'Restore this price entry?', 'omnibus' ),
			'restore_message' => __( 'The entry will be included in the lowest price calculation again.', 'omnibus' ),
			'restore_confirm' => __( 'Yes, restore', 'omnibus' ),
		);
		printf(
			'<style>
			#omnibus-exclude-dialog { border: none; border-radius: 4px; box-shadow: 0 5px 30px rgba(0,0,0,.3); padding: 24px; min-width: 380px; max-width: 90vw; }
			#omnibus-exclude-dialog::backdrop { background: rgba(0,0,0,.4); }
			#omnibus-exclude-dialog h2 { margin: 0 0 8px; }
			#omnibus-exclude-dialog label { display: block; margin: 12px 0 4px; }
			#omnibus-exclude-note { width: 100%%; }
			.omnibus-exclude-dialog-actions { margin-top: 16px; display: flex; gap: 8px; justify-content: flex-end; }
			.debug-bar-wp-query-list tbody tr:nth-child(even) td { background: #f6f7f7; }
			#omnibus-exclude-restore-dialog { border: none; border-radius: 4px; box-shadow: 0 5px 30px rgba(0,0,0,.3); padding: 24px; min-width: 380px; max-width: 90vw; }
			#omnibus-exclude-restore-dialog::backdrop { background: rgba(0,0,0,.4); }
			#omnibus-exclude-restore-dialog h2 { margin: 0 0 8px; }
			</style>
			<dialog id="omnibus-exclude-dialog">
				<form method="dialog">
					<h2>%1$s</h2>
					<p>%2$s</p>
					<label for="omnibus-exclude-note">%3$s</label>
					<input type="text" id="omnibus-exclude-note" maxlength="255" />
					<div class="omnibus-exclude-dialog-actions">
						<button type="button" class="button" id="omnibus-exclude-cancel">%5$s</button>
						<button type="submit" class="button button-primary" id="omnibus-exclude-submit">%4$s</button>
					</div>
				</form>
			</dialog>
			<dialog id="omnibus-exclude-restore-dialog">
				<h2>%7$s</h2>
				<p>%8$s</p>
				<div class="omnibus-exclude-dialog-actions">
					<button type="button" class="button" id="omnibus-exclude-restore-cancel">%5$s</button>
					<button type="button" class="button button-primary" id="omnibus-exclude-restore-confirm">%9$s</button>
				</div>
			</dialog>
			<script>
			(function() {
				var dialog = document.getElementById("omnibus-exclude-dialog");
				var restoreDialog = document.getElementById("omnibus-exclude-restore-dialog");
				var currentLink = null;
				document.addEventListener("click", function(e) {
					var link = e.target.closest("a.omnibus-exclude-row");
					if (!link) { return; }
					e.preventDefault();
					if (link.dataset.excluded === "1") {
						currentLink = link;
						restoreDialog.showModal();
						return;
					}
					currentLink = link;
					document.getElementById("omnibus-exclude-note").value = "";
					dialog.showModal();
				});
				document.getElementById("omnibus-exclude-cancel").addEventListener("click", function() {
					dialog.close();
				});
				document.getElementById("omnibus-exclude-restore-cancel").addEventListener("click", function() {
					restoreDialog.close();
					currentLink = null;
				});
				document.getElementById("omnibus-exclude-restore-confirm").addEventListener("click", function() {
					restoreDialog.close();
					if (!currentLink) { return; }
					send(currentLink, "0", "");
					currentLink = null;
				});
				dialog.querySelector("form").addEventListener("submit", function() {
					if (!currentLink) { return; }
					send(currentLink, "1", document.getElementById("omnibus-exclude-note").value);
					currentLink = null;
				});
				function send(link, excluded, note) {
					var body = new URLSearchParams({
						action: "iworks_omnibus_exclude_log_row",
						nonce: link.dataset.nonce,
						omnibus_id: link.dataset.id,
						excluded: excluded,
						note: note
					});
					fetch(wp_ajax_url(), { method: "POST", body: body, credentials: "same-origin" })
						.then(function(r) { return r.json(); })
						.then(function(r) {
							if (r.success && typeof window.iworksOmnibusPriceLogReload === "function") {
								window.iworksOmnibusPriceLogReload();
							}
						});
				}
				function wp_ajax_url() { return %6$s; }
			})();
			</script>',
			esc_html( $i18n['title'] ),
			esc_html( $i18n['info'] ),
			esc_html( $i18n['note'] ),
			esc_html( $i18n['exclude'] ),
			esc_html( $i18n['cancel'] ),
			wp_json_encode( admin_url( 'admin-ajax.php' ) ),
			esc_html( $i18n['restore_title'] ),
			esc_html( $i18n['restore_message'] ),
			esc_html( $i18n['restore_confirm'] )
		);
	}
}
