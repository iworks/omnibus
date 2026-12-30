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


class iworks_omnibus_integration_debug_bar_panel extends Debug_Bar_Panel {

	private $days = 30;

	function init() {
		$this->title( __( 'Omnibus', 'omnibus' ) );
	}

	function prerender() {
		$this->set_visible( true );
	}

	function render() {
		/**
		 * days
		 */
		$this->days = apply_filters(
			'iworks_omnibus_days',
			max( 30, intval( get_option( '_iwo_price_lowest_days', 30 ) ) )
		);
		echo '<div id="debug-bar-omnibus">';
		$this->show_plugin_info();
		$this->show_origin_stats();
		$post_id = is_admin() ? ( isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0 ) : get_the_ID(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! $post_id || 'product' !== get_post_type( $post_id ) ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen && 'product' === ( $screen->post_type ?? '' ) && in_array( $screen->base ?? '', array( 'post', 'post-new' ), true ) ) {
				echo wp_kses_post(
					wpautop(
						__(
							'Save the product first: the price log is available after the product exists.',
							'omnibus'
						)
					)
				);
			} else {
				echo wp_kses_post(
					wpautop(
						__(
							'The price log is available on the product edit screen: it opens from there with the data of the edited product.',
							'omnibus'
						)
					)
				);
			}
			echo '</div>';
			return;
		}
		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			echo '</div>';
			return;
		}
		printf(
			'<h3>%s</h3>',
			esc_html__( 'Product info', 'omnibus' )
		);
		echo '<dl>';
		printf( '<dt>%s</dt>', esc_html__( 'ID', 'omnibus' ) );
		printf( '<dd>%s</dd>', esc_html( $post_id ) );
		printf( '<dt>%s</dt>', esc_html__( 'Type', 'omnibus' ) );
		printf( '<dd>%s</dd>', esc_html( $product->get_type() ) );
		printf( '<dt>%s</dt>', esc_html__( 'Title', 'omnibus' ) );
		printf( '<dd>%s</dd>', esc_html( $product->get_title() ) );
		printf( '<dt>%s</dt>', esc_html__( 'Currency', 'omnibus' ) );
		printf( '<dd>%s</dd>', esc_html( $this->get_currency( $post_id ) ) );
		echo '</dl>';
		/**
		 * The price log itself opens in the modal: it is rendered on
		 * the browser side from fresh JSON data and carries the
		 * "wrong price" actions.
		 *
		 * @since 4.0.0
		 */
		printf(
			'<p><button type="button" class="button button-primary" data-iwo-price-log="%d">%s</button></p>',
			esc_attr( $post_id ),
			esc_html__( 'Open price log', 'omnibus' )
		);
		/**
		 * Product Saved Prices (legacy v3 tables, before the v4
		 * migration only)
		 *
		 * @since 4.0.0
		 */
		if ( 'migrated' !== apply_filters( 'iworks/omnibus/v3/get/migration/status', false ) ) {
			echo '<hr>';
			printf(
				'<h4>%s</h4>',
				esc_html__( 'Product saved prices', 'omnibus' )
			);
			/**
			 * product type
			 */
			switch ( $product->get_type() ) {
				case 'course':
				case 'grouped':
				case 'simple':
					$this->show_log_table(
						apply_filters( 'iworks_omnibus_prices_array', array(), $post_id )
					);
					break;
				case 'variable':
					foreach ( $product->get_children() as $variation_id ) {
						printf(
							'<p>%s (id: %d)</p>',
							esc_html( get_the_title( $variation_id ) ),
							esc_html( $variation_id )
						);
						$this->show_log_table(
							apply_filters( 'iworks_omnibus_prices_array', array(), $variation_id )
						);
					}
					break;
				default:
					echo wp_kses_post( wpautop( esc_html__( 'The selected product type is not supported.', 'omnibus' ) ) );
					break;
			}
		}
		echo '</div>';
	}

	/**
	 * Plugin info: version, build, flavor, license key,
	 * multi-currency and the update (license server) URL.
	 *
	 * @since 4.0.0
	 */
	/**
	 * Rows per origin: a small health metric. A large "(unknown)"
	 * bucket means unattributed rows - legacy data or a migration
	 * fallback; the named buckets show which integration writes.
	 *
	 * @since 4.0.0
	 */
	private function show_origin_stats() {
		global $wpdb;
		if ( ! isset( $wpdb->iworks_omnibus ) ) {
			return;
		}
		require_once __DIR__ . '/class-iworks-omnibus-price-log-renderer.php';
		$results = $wpdb->get_results(
			sprintf(
				'select origin, count(*) as rows_count from %s group by origin order by rows_count desc',
				$wpdb->iworks_omnibus
			),
			ARRAY_A
		);
		if ( empty( $results ) ) {
			return;
		}
		printf( '<h4>%s</h4>', esc_html__( 'Price log rows by origin', 'omnibus' ) );
		echo '<ul>';
		foreach ( $results as $one ) {
			printf(
				'<li>%s: %d</li>',
				esc_html( iworks_omnibus_price_log_renderer::get_origin_label( $one['origin'] ?? null ) ),
				intval( $one['rows_count'] )
			);
		}
		echo '</ul>';
	}

	private function show_plugin_info() {
		printf(
			'<h3>%s</h3>',
			esc_html__( 'Omnibus', 'omnibus' )
		);
		echo '<dl>';
		printf( '<dt>%s</dt>', esc_html__( 'Version', 'omnibus' ) );
		printf( '<dd>%s</dd>', esc_html( IWORKS_OMNIBUS_VERSION ) );
		printf( '<dt>%s</dt>', esc_html__( 'Build', 'omnibus' ) );
		// The dev marker is split so the build replacement
		// (which bakes the timestamp into the constant) does not
		// rewrite this comparison.
		$dev_marker = 'PLUGIN' . '_BUILDTIME';
		if ( defined( 'IWORKS_OMNIBUS_BUILDTIME' ) && $dev_marker !== IWORKS_OMNIBUS_BUILDTIME ) {
			printf(
				'<dd>%s</dd>',
				esc_html( date_i18n( get_option( 'date_format' ) . ' H:i', strtotime( IWORKS_OMNIBUS_BUILDTIME ) ) )
			);
		} else {
			printf(
				'<dd>%s</dd>',
				esc_html__( 'development checkout', 'omnibus' )
			);
		}
		printf( '<dt>%s</dt>', esc_html__( 'Flavor', 'omnibus' ) );
		printf(
			'<dd>%s</dd>',
			esc_html( $GLOBALS['iworks_omnibus']->is_pro() ? __( 'Pro', 'omnibus' ) : __( 'Free', 'omnibus' ) )
		);
		/**
		 * License key + update URL (license gate client)
		 */
		if ( class_exists( 'iworks_license_gate_client' ) ) {
			$client = iworks_license_gate_client::get_instance(
				array(
					'slug'       => 'omnibus',
					'version'    => IWORKS_OMNIBUS_VERSION,
					'update_url' => '',
				)
			);
			printf( '<dt>%s</dt>', esc_html__( 'License key', 'omnibus' ) );
			$key = $client->get_license_key();
			printf(
				'<dd>%s</dd>',
				esc_html( '' !== $key ? $key : __( 'not set', 'omnibus' ) )
			);
			printf( '<dt>%s</dt>', esc_html__( 'Update URL', 'omnibus' ) );
			printf(
				'<dd>%s</dd>',
				esc_html( $client->get_update_url() )
			);
		}
		/**
		 * Multi-currency
		 */
		printf( '<dt>%s</dt>', esc_html__( 'Multi-currency', 'omnibus' ) );
		printf(
			'<dd>%s</dd>',
			esc_html( $this->get_multicurrency_status() )
		);
		echo '</dl>';
		echo '<hr>';
	}

	/**
	 * Human-readable multi-currency status.
	 *
	 * @since 4.0.0
	 * @return string
	 */
	private function get_multicurrency_status() {
		if ( ! $GLOBALS['iworks_omnibus']->is_pro() ) {
			return __( 'Not available in the Free flavor.', 'omnibus' );
		}
		if ( ! class_exists( 'iworks_omnibus_multi_currency' ) ) {
			return __( 'No multi-currency integrations shipped.', 'omnibus' );
		}
		$loader       = new iworks_omnibus_multi_currency();
		$integrations = $loader->get_active_integrations();
		if ( empty( $integrations ) ) {
			return __( 'No multi-currency plugin detected.', 'omnibus' );
		}
		$names = array();
		foreach ( $integrations as $integration ) {
			$names[] = strtolower(
				str_replace(
					array( 'iworks_omnibus_multi_currency_', '_' ),
					array( '', ' ' ),
					get_class( $integration )
				)
			);
		}
		return sprintf(
			/* translators: %s: list of detected multi-currency plugins */
			__( 'Active (%s).', 'omnibus' ),
			implode( ', ', $names )
		);
	}

	private function show_log_table( $log ) {
		require_once __DIR__ . '/class-iworks-omnibus-price-log-renderer.php';
		$renderer = new iworks_omnibus_price_log_renderer();
		$renderer->show_log_table( $log, false );
	}

	/**
	 * Base and active currency for display.
	 *
	 * @return string
	 */
	private function get_currency( $post_id ) {
		$base   = (string) get_option( 'woocommerce_currency' );
		$active = apply_filters( 'iworks/omnibus/logger/v4/get/currency', '', $post_id );
		if ( ! is_string( $active ) || '' === $active || $active === $base ) {
			return $base;
		}
		return sprintf( '%s (%s: %s)', $base, __( 'active', 'omnibus' ), $active );
	}
}
