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

if ( class_exists( 'iworks_omnibus_integration' ) ) {
	return;
}

abstract class iworks_omnibus_integration {

	/**
	 * Plugin version
	 *
	 * @since 3.0.0
	 */
	private $version = 'PLUGIN_VERSION';

	/**
	 * meta field name
	 *
	 * @since 1.0.0
	 */
	protected $meta_name = '_iwo_price_lowest';

	protected string $mysql_data_format = 'Y-m-d H:i:s';

	public function get_name( $name = '' ) {
		if ( empty( $name ) ) {
			return $this->meta_name;
		}
		$name = sanitize_title(
			sprintf(
				'%s_%s',
				$this->meta_name,
				$name
			)
		);
		return apply_filters(
			'iworks/omnibus/option/name/' . $name,
			$name
		);
	}

	/**
	 * Add price log
	 *
	 * All values are passed to $wpdb->insert() with a format array, so
	 * hostile input is stored as parameterized values, never as SQL. When
	 * a sale date is provided, any existing future log entries for the
	 * product are removed first; a missing or 'now' sale date is replaced
	 * with the current date.
	 *
	 * @since 4.0.0
	 *
	 * @param array $data Log row: post_id, product_origin, product_type, price_regular, price_sale, price_sale_from, currency, user_id, source.
	 */
	private function add_log( $data ) {
		global $wpdb;
		if ( empty( $data['source'] ) ) {
			$data['source'] = $this->detect_source();
		}
		/**
		 * The origin of the row: which integration wrote it. Declared
		 * by the integration's product_origin; rows without one (and
		 * legacy rows) stay null and show as "(unknown)".
		 *
		 * @since 4.0.0
		 */
		if ( ! isset( $data['origin'] ) || '' === $data['origin'] ) {
			$data['origin'] = property_exists( $this, 'product_origin' ) ? $this->product_origin : null;
		}
		if ( empty( $data['price_sale_from'] ) ) {
			$data['price_sale_from'] = date( $this->mysql_data_format );
		} else {
			$this->delete_future_logs( $data['post_id'] );
		}
		/**
		 * The 'now' marker from the normal save path means "the sale
		 * starts at save time". An explicitly provided date (e.g. the
		 * seeding pass uses the post modified time) is kept as is, also
		 * when the product has no sale price.
		 *
		 * @since 4.0.0
		 */
		if ( 'now' === $data['price_sale_from'] ) {
			$data['price_sale_from'] = date( $this->mysql_data_format );
		}
		/**
		 * An empty sale price means "no promotion": it must be stored as
		 * SQL NULL, not as zero. A zero here describes a genuine free
		 * promo, and a 0 in this column used to trigger the false
		 * "the product was free" message (see get_lowest_price_row()).
		 */
		if ( null === $data['price_sale'] || '' === $data['price_sale'] ) {
			$data['price_sale'] = null;
		}
		$wpdb->insert(
			$wpdb->iworks_omnibus,
			$data,
			array(
				'post_id'         => '%d',
				'product_origin'  => '%s',
				'product_type'    => '%s',
				'price_regular'   => '%f',
				'price_sale'      => '%f',
				'price_sale_from' => '%s',
				'currency'        => '%s',
				'user_id'         => '%d',
				'source'          => '%s',
				'origin'          => '%s',
			)
		);
	}

	/**
	 * Detect the source of the current price change.
	 *
	 * @return string One of: cron, api, ajax, edit, system.
	 * @since 4.0.0
	 */
	private function detect_source(): string {
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'api';
		}
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( is_admin() ) {
			return 'edit';
		}
		/**
		 * Filter the detected source of a price change.
		 *
		 * @since 4.0.0
		 *
		 * @param string $source Source of the price change.
		 */
		return (string) apply_filters( 'iworks/omnibus/log/source', 'system' );
	}

	/**
	 * helper to delete future logs when the sale has been changed
	 *
	 * @since 4.0.0
	 */
	private function delete_future_logs( $post_id ) {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				"delete from $wpdb->iworks_omnibus where post_id = %d and price_sale_from > %s",
				$post_id,
				date( $this->mysql_data_format )
			)
		);
	}

	/**
	 * get numbers of days
	 *
	 * @since 1.1.0
	 */
	protected function get_days( $shift = 0 ) {
		$shift = intval( $shift );
		return apply_filters(
			'iworks_omnibus_days',
			max( 30, $shift + intval( get_option( $this->get_name( 'days' ), 30 ) ) )
		);
	}

	/**
	 * Header helper
	 *
	 * @since 1.1.0
	 */
	protected function print_header( $class = '' ) {
		printf(
			'<h3%s>%s</h3>',
			empty( $class ) ? '' : sprintf( ' class="%s"', esc_attr( $class ) ),
			esc_html__( 'Omnibus Directive', 'omnibus' )
		);
	}

	protected function settings_title() {
		return array(
			'title' => __( 'Omnibus Directive Settings', 'omnibus' ),
			'type'  => 'title',
			'id'    => $this->meta_name,
		);
	}

	protected function settings_days() {
		return array(
			array(
				'title'             => __( 'Number of days', 'omnibus' ),
				'desc'              => __( 'This controls the number of days to show. According to the Omnibus Directive, minimum days is 30 after curent sale was started.', 'omnibus' ),
				'id'                => $this->get_name( 'days', '' ),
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
				'default' => 'no',
				'id'      => $this->get_name( 'allow_to_delete', '' ),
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
		);
	}

	protected function settings_messages() {
		return array(
			array(
				'type'  => 'title',
				'title' => __( 'Messages', 'omnibus' ),
			),
			$this->settings_message_settings(),
			$this->settings_message(),
			array(
				'type' => 'sectionend',
				'id'   => $this->get_name( 'sectionend' ),
			),
		);
	}

	protected function settings_message_settings() {
		return array(
			'title'         => __( 'Price Message', 'omnibus' ),
			'checkboxgroup' => 'start',
			'type'          => 'radio',
			'default'       => 'default',
			'id'            => $this->get_name( 'message_settings' ),
			'options'       => array(
				'default' => __( 'Default messages (recommended).', 'omnibus' ),
				'custom'  => __( 'Custom messages.', 'omnibus' ),
			),
			'desc'          => __( 'Custom messages will be used only when you choose "Custom messages." option.', 'omnibus' ),
		);
	}

	protected function settings_message() {
		$description = array();
		/* translators: Do not translate {price}, it is the replacement placeholder ! */
		$description[] = esc_html__( 'Use the {price} placeholder to display price.', 'omnibus' );
		/* translators: Do not translate {timestamp}, it is the replacement placeholder ! */
		$description[] = esc_html__( 'Use the {timestamp} placeholder to display timestamp.', 'omnibus' );
		/* translators: Do not translate {days}, it is the replacement placeholder ! */
		$description[] = esc_html__( 'Use the {days} placeholder to display days.', 'omnibus' );
		/* translators: Do not translate {when}, it is the replacement placeholder ! */
		$description[] = esc_html__( 'Use the {when} placeholder to display date.', 'omnibus' );
		return array(
			'type'          => 'text',
			'id'            => $this->get_name( 'message' ),
			'default'       => __( 'Previous lowest price: {price}.', 'omnibus' ),
			'checkboxgroup' => 'end',
			'desc'          => str_replace(
				array( '{', '}' ),
				array( '<code>{', '}</code>' ),
				implode( '<br />', $description )
			),
		);
	}

	/**
	 * check is turn on for different cases
	 *
	 * @since 2.3.2
	 */
	protected function is_on( $value ) {
		if ( empty( $value ) ) {
			return false;
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_numeric( $value ) ) {
			return 0 < $value;
		}
		if ( is_string( $value ) ) {
			switch ( $value ) {
				case 'yes':
				case '1':
				case 'on':
					return true;
			}
		}
		return false;
	}

	public function filter_get_log_array( $log, $id ) {
		/**
		 * v4 stores logs in its own table; the legacy post-type log array
		 * is always empty here and the real data is served by the
		 * `iworks/omnibus/logger/v4/get/log/array` filter.
		 *
		 * @since 4.0.0
		 *
		 * @param array $log Legacy log rows; always empty in v4.
		 * @param int $id Product ID.
		 */
		return apply_filters( 'iworks/omnibus/logger/v4/get/log/array', array(), $id );
	}

	/**
	 * Get the lowest recorded price for a product.
	 *
	 * The current effective price itself is excluded (a no-promo row's
	 * effective price is its regular price) so the result always
	 * describes an earlier price; the window is the configured number of
	 * days, shifted by the days since the last recorded discount.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Product ID.
	 * @param string $sale_price Current sale price; rows with this price are excluded.
	 * @return array|WP_Error Lowest price row as an associative array, or WP_Error when there is no history.
	 */
	protected function get_lowest_price_by_post_id( $post_id, $sale_price ) {
		/**
		 * Preferred currency for the lookup, e.g. the customer's active
		 * currency provided by a multi-currency integration. Empty means
		 * "no preference" and keeps the legacy behavior.
		 *
		 * @param string $currency Currency code or empty string.
		 * @param int $post_id Product ID.
		 *
		 * @since 4.0.0
		 */
		$currency = apply_filters( 'iworks/omnibus/logger/v4/get/currency', '', $post_id );
		$data     = null;
		if ( is_string( $currency ) && '' !== $currency ) {
			$data = $this->get_lowest_price_row( $post_id, $sale_price, $currency );
			/**
			 * Fallback: no row in the preferred currency, use the
			 * base-currency row instead (legacy data, or the currency
			 * was enabled after the history existed).
			 */
			if ( empty( $data ) ) {
				$data = $this->get_lowest_price_row( $post_id, $sale_price, (string) get_option( 'woocommerce_currency' ) );
			}
		} else {
			$data = $this->get_lowest_price_row( $post_id, $sale_price );
		}
		if ( empty( $data ) ) {
			return new WP_Error( 'no_price', __( 'There is no price data in history.', 'omnibus' ) );
		}
		/**
		 * Consumers (the product edit metabox, the {when} and
		 * {timestamp} message placeholders) expect a unix timestamp.
		 * The log row stores the date as a GMT MySQL string: convert
		 * it here once, at the source.
		 *
		 * @since 4.0.0
		 */
		if ( ! empty( $data['price_sale_from'] ) ) {
			$timestamp = strtotime( $data['price_sale_from'] );
			if ( false !== $timestamp ) {
				$data['timestamp'] = $timestamp;
			}
		}
		return $data;
	}

	/**
	 * Find when the ongoing promotion started.
	 *
	 * Everything after the last row with a different effective price
	 * belongs to the current promotion's run: rows priced like the
	 * current sale price that follow it were logged while the same
	 * promotion was running (e.g. a regular price change in the middle
	 * of a promotion). The run starts at the earliest such row.
	 *
	 * With no differing row at all, the whole history is one run and
	 * the earliest row is returned, so every same-price row is
	 * excluded. With no promotion, the far-future date disables the
	 * exclusion entirely.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Product ID.
	 * @param string $sale_price Current sale price.
	 * @param string|null $currency Optional currency code.
	 * @return string MySQL datetime: the promotion start, or the far
	 *                future when no promotion is active.
	 */
	private function get_current_promotion_start( $post_id, $sale_price, $currency = null ) {
		global $wpdb;
		if ( '' === (string) $sale_price || null === $sale_price || 0.0 === (float) $sale_price ) {
			return '9999-12-31 23:59:59';
		}
		$params                = array( $post_id );
		$currency_condition_t2 = '';
		$currency_condition_o3 = '';
		if ( is_string( $currency ) && '' !== $currency ) {
			$currency_condition_t2 = ' and t2.currency = %s';
			$currency_condition_o3 = ' and o3.currency = %s';
			array_push( $params, $currency );
		}
		array_push( $params, $sale_price, $post_id );
		if ( is_string( $currency ) && '' !== $currency ) {
			array_push( $params, $currency );
		}
		array_push( $params, $sale_price );
		$query = $wpdb->prepare(
			"select min( t2.price_sale_from )
			from $wpdb->iworks_omnibus t2 where
				t2.post_id = %d
				{$currency_condition_t2}
				and t2.excluded = 0
				and coalesce(nullif(t2.price_sale, 0), t2.price_regular) = %f
				and t2.price_sale_from >= coalesce(
					(
						select max( o3.price_sale_from )
						from $wpdb->iworks_omnibus o3 where
							o3.post_id = %d
							{$currency_condition_o3}
							and o3.excluded = 0
							and coalesce(nullif(o3.price_sale, 0), o3.price_regular) <> %f
					),
					'1000-01-01 00:00:00'
				)",
			$params
		);
		$start = $wpdb->get_var( $query );
		return is_string( $start ) && '' !== $start ? $start : '9999-12-31 23:59:59';
	}

	/**
	 * Fetch the lowest price row for a product.
	 *
	 * @since 4.0.0
	 *
	 * @param int $post_id Product ID.
	 * @param string $sale_price Current sale price; the current promotion's rows are excluded.
	 * @param string|null $currency Optional currency code to restrict the lookup.
	 * @return array|null Lowest price row, or null when there is no history.
	 */
	private function get_lowest_price_row( $post_id, $sale_price, $currency = null ) {
		global $wpdb;
		$now             = date( $this->mysql_data_format );
		$promotion_start = $this->get_current_promotion_start( $post_id, $sale_price, $currency );
		/**
		 * The 30-day window counts from the promotion start, not from
		 * "now": the Omnibus reference price is the lowest price during
		 * the 30 days before the discount began. Anchoring at now and
		 * shifting the window by the age of the last log entry (the
		 * previous hack) let regular-price changes made during the
		 * promotion alter the reported result.
		 *
		 * When there is no ongoing promotion (or the history is a
		 * single same-price run, which reports the sentinel), fall
		 * back to a now-anchored window.
		 *
		 * @since 4.0.0
		 */
		if ( is_string( $promotion_start ) && '9999-12-31 23:59:59' !== $promotion_start ) {
			$window_end   = $promotion_start;
			$window_start = date( $this->mysql_data_format, strtotime( $promotion_start . sprintf( ' -%d days', $this->get_days() ) ) );
		} else {
			$window_end   = $now;
			$window_start = date( $this->mysql_data_format, strtotime( sprintf( '-%d days', $this->get_days() ) ) );
		}
		$currency_condition_t = '';
		$params               = array(
			$post_id,
			$window_end,
		);
		if ( is_string( $currency ) && '' !== $currency ) {
			$currency_condition_t = ' and t.currency = %s';
			$params[]             = $currency;
		}
		/**
		 * Placeholder order: the current sale price and the promotion
		 * start appear twice - once for the rows inside the window and
		 * once for the "last row before the window" subquery - and the
		 * window start appears twice as well.
		 */
		array_push( $params, $sale_price, $promotion_start, $window_start, $window_start, $sale_price, $promotion_start );
		/**
		 * An empty or zero sale price means "no promotion" (legacy rows
		 * stored 0, current rows store NULL): the applied price of such a
		 * row is the regular price. Comparing and ordering by the
		 * effective price keeps a legacy no-promo row from surfacing as
		 * "the product was free", and a real free promo (regular = 0)
		 * still works.
		 *
		 * The ongoing promotion must not be reported as its own lowest
		 * prior price, but an EARLIER promotion at the same price is a
		 * real price the customer paid within the window and counts.
		 * So instead of dropping every row matching the current sale
		 * price, drop only the current promotion's run: rows priced like
		 * the current sale price that came after the last row with a
		 * different effective price. Changing the regular price in the
		 * middle of a promotion adds such a row, but the promotion
		 * itself did not restart - the window still counts from the
		 * promotion start.
		 *
		 * @since 4.0.0
		 */
		$query = $wpdb->prepare(
			"select t.*,
				coalesce(nullif(t.price_sale, 0), t.price_regular) as price_effective
			from $wpdb->iworks_omnibus t where
				t.post_id = %d
				and t.price_sale_from <= %s
				{$currency_condition_t}
				and t.excluded = 0
				and (
					coalesce(nullif(t.price_sale, 0), t.price_regular) <> %f
					or t.price_sale_from < %s
				)
				and (
					t.price_sale_from > %s
					/**
					 * A price that started before the window but was
					 * still in effect at the window start counts too:
					 * the last entry from before the window (per
					 * product and currency) is the price that was
					 * binding during the early part of the window.
					 * The ongoing promotion is skipped here as well,
					 * so its pre-promotion price is what surfaces.
					 *
					 * @since 4.0.0
					 */
					or t.omnibus_id = (
						select max( o2.omnibus_id )
						from $wpdb->iworks_omnibus o2
						where o2.post_id = t.post_id
							and o2.currency = t.currency
							and o2.price_sale_from <= %s
							and o2.excluded = 0
							and (
								coalesce(nullif(o2.price_sale, 0), o2.price_regular) <> %f
								or o2.price_sale_from < %s
							)
					)
				)
			order by price_effective asc limit 1",
			$params
		);
		$data = $wpdb->get_row( $query, ARRAY_A );
		if ( ! empty( $data ) ) {
			/**
			 * The consumer API reads the applied price from
			 * price_lowest['price_sale']: expose the effective price
			 * there, so a no-promo row reports its regular price.
			 */
			$data['price_sale'] = $data['price_effective'] ?? $data['price_sale'];
		}
		return $data;
	}

	/**
	 * Add Omnibus message to price.
	 *
	 * @since 4.0.0
	 *
	 * @param $price_html
	 * @param $price_sale
	 * @param $price_lowest
	 * @param callback $format_price_callback Price format callback function.
	 */
	protected function add_message( $price_html, $price_regular, $price_sale, $price_lowest, $format_price_callback = null, $message = null ) {
		if ( is_wp_error( $price_lowest ) ) {
			$missing_price_messsage_status = get_option( $this->get_name( 'missing' ) );
			switch ( $missing_price_messsage_status ) {
				case 'inform':
				case 'current':
				case 'regular':
					return $this->add_message_runner(
						$price_html,
						$price_regular,
						$price_sale,
						$price_lowest,
						$format_price_callback,
						$this->get_message_text( $missing_price_messsage_status, $price_regular, $price_sale, $format_price_callback )
					);
			}
			return $price_html;
		}
		if ( ! is_array( $price_lowest ) ) {
			return $price_html;
		}
		if ( ! isset( $price_lowest['price_sale'] ) ) {
			return $price_html;
		}
		if ( empty( $price_lowest['price_sale'] ) ) {
			return $price_html;
		}
		/**
		 * free product
		 *
		 * @since 4.0.0
		 */
		if ( floatval( 0 ) === floatval( $price_lowest['price_sale'] ) ) {
			return $this->add_message_runner(
				$price_html,
				$price_regular,
				$price_sale,
				$price_lowest,
				$format_price_callback,
				$this->get_message_text( 'free_product', $price_regular, $price_sale, $format_price_callback )
			);
		}
		/**
		 * run
		 */
		return $this->add_message_runner( $price_html, $price_regular, $price_sale, $price_lowest, $format_price_callback, $message );
	}

	/**
	 * Build the final message around the price HTML.
	 *
	 * When no message template is provided, the admin-configurable
	 * "message" option is used after wp_kses_post() sanitization; it is
	 * admin input, but it is still stored data that must not carry active
	 * markup into the page.
	 *
	 * @since 4.0.0
	 *
	 * @param string $price_html Original price HTML.
	 * @param string $price_regular Regular price.
	 * @param string $price_sale Sale price.
	 * @param array $price_lowest Lowest price data; must contain a non-empty 'price_sale'.
	 * @param callback|null $format_price_callback Optional price formatting callback.
	 * @param string|null $message Optional custom message template.
	 * @return string Price HTML with the message appended, or the untouched price HTML.
	 */
	private function add_message_runner( $price_html, $price_regular, $price_sale, $price_lowest, $format_price_callback, $message ) {
		/**
		 * Set message template if it is needed
		 */
		if ( empty( $message ) ) {
			/* translators: do not translate placeholders in braces */
			$message         = __( '{price} Lowest price from {days} days before the discount.', 'omnibus' );
			$message_setting = get_option( $this->get_name( 'message_settings' ), 'no' );
			if ( 'custom' === $message_setting || $this->is_on( $message_setting ) ) {
				/**
				 * The option is admin-configurable HTML; keep only safe
				 * markup before it is sprintf'ed into the page.
				 */
				$message = wp_kses_post( get_option( $this->get_name( 'message' ), $message ) );
			}
		}
		/**
		 * message template filter
		 *
		 * @since 2.3.0
		 */
		$message = apply_filters( 'iworks_omnibus_message_template', $message, $price_html, $price_regular, $price_sale, $price_lowest, $format_price_callback );
		if ( empty( $message ) ) {
			return $price_html;
		}
		/**
		 * handle no price but message
		 */
		if ( is_wp_error( $price_lowest ) ) {
			return $price_html . $message;
		}
		/**
		 * price to show
		 */
		$price_to_show = $price_lowest['price_sale'];
		/**
		 * Allow integrations to convert the lowest price into the
		 * customer's currency before formatting (multi-currency plugins
		 * store logs in the shop base currency).
		 *
		 * @param float $price_lowest_price The lowest price in the shop base currency.
		 * @param int|null $post_id Product (or variation) post ID.
		 * @param array $price_lowest Lowest price data.
		 *
		 * @since 4.0.0
		 */
		$price_to_show = (float) apply_filters( 'iworks/omnibus/message/lowest_price', $price_to_show, $price_lowest['post_id'] ?? null, $price_lowest );
		if ( is_callable( $format_price_callback ) ) {
			$price_to_show = $format_price_callback( $price_to_show );
		}
		/**
		 * sprintf() only when the message actually contains a printf
		 * specifier. A custom message with a literal percent sign
		 * (e.g. "100% sure") would otherwise make sprintf() treat
		 * "% s" (or any "%x") as a conversion specification and throw
		 * a ValueError fatal on the product page in PHP 8.
		 *
		 * @since 4.0.0
		 */
		if ( preg_match( '/%(?:[0-9]+\$)?[bcdeEfFgGosuxX]/', $message ) ) {
			$price_html .= $this->message_wrapper(
				sprintf(
					$message,
					$this->get_days(),
					$price_to_show
				)
			);
		} else {
			$price_html .= $this->message_wrapper( $message );
		}
		/**
		 * replace
		 *
		 * @since 2.1.7
		 */
		$price_html = $this->replace_options_based_placeholders( $price_html );
		$price_html = preg_replace( '/{price}/', $price_to_show, $price_html );
		if ( isset( $price_lowest['timestamp'] ) ) {
			$price_html = preg_replace( '/{timestamp}/', $price_lowest['timestamp'], $price_html );
			$price_html = preg_replace( '/{when}/', date_i18n( get_option( 'date_format' ), $price_lowest['timestamp'] ), $price_html );
		}
		/**
		 * use filter `iworks_omnibus_message_html`
		 */
		$message = apply_filters( 'iworks_omnibus_message_html', $price_html, $price_lowest );
		/**
		 * use filter `orphan_replace`
		 *
		 * @since 2.2.2
		 */
		$message = apply_filters( 'orphan_replace', $message );
		/**
		 * return
		 */
		return $message;
	}

	/**
	 * Get the message text for a given message type.
	 *
	 * The message, message_no_data and message_free options are
	 * admin-configurable HTML; they are sanitized with wp_kses_post() at
	 * the point of use so only safe markup can reach the page.
	 *
	 * @since 4.0.0
	 *
	 * @param string $type Message type: no_data, inform, current, regular or free_product.
	 * @param string $price_regular Regular price, used by the {price} placeholder for the "regular" type.
	 * @param string $price_sale Sale price, used by the {price} placeholder for the "current" type.
	 * @param callback|null $format_price_callback Optional price formatting callback.
	 * @return string Sanitized, wrapper-marked message; empty string for unknown types.
	 */
	protected function get_message_text( $type, $price_regular = null, $price_sale = null, $format_price_callback = null ) {
		$message = '';
		switch ( $type ) {
			case 'no_data':
			case 'inform':
				$message = esc_html__( 'There is no recorded price from {days} days before the discount.', 'omnibus' );
				if ( $this->is_on( get_option( $this->get_name( 'message_settings' ) ) ) ) {
					$message = wp_kses_post( get_option( $this->get_name( 'message_no_data' ) ) );
				}
				break;
			case 'current':
			case 'regular':
				$message = __( '{price} Lowest price from {days} days before the discount.', 'omnibus' );
				if ( $this->is_on( get_option( $this->get_name( 'message_settings' ) ) ) ) {
					$message = wp_kses_post( get_option( $this->get_name( 'message' ) ) );
				}
				$price_to_show = 'regular' === $type ? $price_regular : $price_sale;
				if ( is_callable( $format_price_callback ) ) {
					$price_to_show = $format_price_callback( $price_to_show );
				}
				$message = preg_replace( '/{price}/', $price_to_show, $message );
				break;
			case 'free_product':
				$message = __( 'The product was free in the last {days} days.', 'omnibus' );
				if ( $this->is_on( get_option( $this->get_name( 'message_settings' ) ) ) ) {
					$message = wp_kses_post( get_option( $this->get_name( 'message_free' ) ) );
				}
				break;
		}
		if ( ! empty( $message ) ) {
			$message = $this->replace_options_based_placeholders( $message );
			$message = $this->message_wrapper( $message );
		}
		return $message;
	}

	/**
	 * wrapper
	 *
	 * @since 4.0.0
	 */
	protected function message_wrapper( $text ) {
		return apply_filters(
			'iworks/omnibus/message/wrapper',
			sprintf(
				'<br class="iworks-omnibus-br"><%3$s class="iworks-omnibus" data-iwo-version="%2$s">%1$s</%3$s>',
				$text,
				esc_attr( $this->version ),
				apply_filters( 'iworks/omnibus/message/wrapper/tag', 'span' )
			)
		);
	}

	/**
	 * maybe update log price table
	 *
	 * Golden rule: a row is recorded only when it differs from the last
	 * recorded row of the same product and currency — same regular price,
	 * same sale price, same currency means no change, just table mess.
	 *
	 * @since 4.0.0
	 *
	 * @param array $data Log row, see add_log().
	 */
	protected function maybe_add_last_saved_prices( $data ) {
		$this->add_log_rows( $data );
	}

	/**
	 * Add one or more price log rows for a single price change.
	 *
	 * The base-currency row is always the first element; multi-currency
	 * integrations may extend the array with one row per currency, priced
	 * at the time of the change.
	 *
	 * @since 4.0.0
	 *
	 * @param array $data Log row, see add_log().
	 */
	private function add_log_rows( $data ) {
		/**
		 * Allow multi-currency integrations to log one row per currency.
		 *
		 * @param array $rows Rows to insert; the base-currency row is first.
		 * @param array $data The base-currency log row, see add_log().
		 *
		 * @since 4.0.0
		 */
		$rows = apply_filters( 'iworks/omnibus/logger/v4/log/rows', array( $data ), $data );
		foreach ( $rows as $row ) {
			if ( $this->is_same_as_last_saved( $row ) ) {
				continue;
			}
			$this->add_log( $row );
		}
	}

	/**
	 * Golden rule check: does the last recorded row for this product and
	 * currency carry exactly the same prices?
	 *
	 * @since 4.0.0
	 *
	 * @param array $row Log row with post_id, currency, price_regular and
	 *                    price_sale.
	 * @return bool True when nothing changed for this currency.
	 */
	private function is_same_as_last_saved( $row ): bool {
		$currency = isset( $row['currency'] ) ? (string) $row['currency'] : '';
		$last     = $this->get_last_saved_prices_by_id( $row['post_id'], $currency );
		if ( is_wp_error( $last ) ) {
			return false;
		}
		return floatval( $last['price_regular'] ) === floatval( $row['price_regular'] )
			&& floatval( $last['price_sale'] ) === floatval( $row['price_sale'] );
	}

	/**
	 * get last saved prices by id
	 *
	 * @since 4.0.0
	 */
	protected function get_last_saved_prices_by_id( $post_id, $currency = null ) {
		global $wpdb;
		$currency_condition = '';
		$params             = array( $post_id, date( $this->mysql_data_format ) );
		if ( is_string( $currency ) && '' !== $currency ) {
			$currency_condition = ' and currency = %s';
			$params[]           = $currency;
		}
		$query = $wpdb->prepare(
			"select * from $wpdb->iworks_omnibus where
				post_id = %d
				and price_sale_from <= %s
				{$currency_condition}
				and excluded = 0
			order by price_sale_from desc, omnibus_id desc limit 1",
			$params
		);
		$data  = $wpdb->get_row( $query, ARRAY_A );
		if ( empty( $data ) ) {
			return $this->__return_error_no_saved_prices( $post_id );
		}
		return $data;
	}

	/**
	 * get last saved prices by id
	 *
	 * @since 4.0.0
	 */
	protected function get_last_date_of_saved_prices_by_id( $post_id ) {
		global $wpdb;
		$query = $wpdb->prepare(
			"select datediff( now(), max( price_sale_from ) ) from $wpdb->iworks_omnibus where
				post_id = %d
				and price_sale_from <= %s
				and excluded = 0",
			$post_id,
			date( $this->mysql_data_format )
		);
		return intval( $wpdb->get_var( $query ) );
	}

	/**
	 * WP Error helper for "no saved prices"
	 *
	 * @since 4.0.0
	 */
	private function __return_error_no_saved_prices( $post_id ) {
		return new WP_Error(
			'omnibus_no_saved_prices',
			sprintf(
				/* translators: %d object ID */
				esc_html__( 'There is no saved prices for id: %d.', 'omnibus' ),
				$post_id
			)
		);
	}

	/**
	 * replace options based placeholder in a message
	 *
	 * @since 4.0.0
	 */
	private function replace_options_based_placeholders( $message ) {
		$message = preg_replace( '/{days}/', $this->get_days(), $message );
		return $message;
	}
}
