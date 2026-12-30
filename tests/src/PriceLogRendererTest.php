<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the reusable price-log table renderer: the days window,
 * the product-log dispatch by product type, the table layout with
 * lowest-price marking and exclusion audit rows, the lowest-id lookup
 * and the exclusion dialog markup.
 *
 * @since 4.0.0
 */
class PriceLogRendererTest extends TestCase {

	private $renderer;

	protected function setUp(): void {
		$GLOBALS['__test_options']      = array();
		$GLOBALS['__test_products']     = array();
		$GLOBALS['__test_filters']      = array();
		$GLOBALS['__test_titles']       = array();
		$GLOBALS['__test_post_types']   = array();
		$this->renderer                 = new iworks_omnibus_price_log_renderer();
	}

	/**
	 * A log row with the fields the renderer reads.
	 *
	 * @since 4.0.0
	 */
	private function row( $id, $days = 5, $sale = '80.00', $regular = '100.00', $currency = 'PLN', $extra = array() ) {
		return array_merge(
			array(
				'omnibus_id'     => $id,
				'price_regular'  => $regular,
				'price_sale'     => $sale,
				'currency'       => $currency,
				'days'           => $days,
				'price_sale_from' => '2026-01-01 00:00:00',
				'source'         => 'checkout',
				'excluded'       => 0,
			),
			$extra
		);
	}

	/**
	 * The constructor reads the days window from the option, clamps it
	 * to the 30-day minimum and honors the filter.
	 *
	 * @since 4.0.0
	 */
	public function test_constructor_reads_days_window(): void {
		$GLOBALS['__test_options']['_iwo_price_lowest_days'] = 60;
		$this->assertSame( 60, $this->get_property( 'days' )->getValue( new iworks_omnibus_price_log_renderer() ), 'the option sets the window' );
		$GLOBALS['__test_options']['_iwo_price_lowest_days'] = 0;
		$this->assertSame( 30, $this->get_property( 'days' )->getValue( new iworks_omnibus_price_log_renderer() ), 'the window clamps to 30 days' );
		$GLOBALS['__test_filters']['iworks_omnibus_days'] = array(
			array( 'callback' => fn () => 90 ),
		);
		$this->assertSame( 90, $this->get_property( 'days' )->getValue( new iworks_omnibus_price_log_renderer() ), 'the filter overrides the window' );
	}

	/**
	 * render_product_log(): an unknown product id prints the
	 * unsupported-content message.
	 *
	 * @since 4.0.0
	 */
	public function test_render_product_log_unknown_product(): void {
		ob_start();
		$this->renderer->render_product_log( 5515 );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'The selected content is not supported', $out );
	}

	/**
	 * render_product_log(): a simple product renders one table fed by
	 * the price-log filter with the product id.
	 *
	 * @since 4.0.0
	 */
	public function test_render_product_log_simple_product(): void {
		$GLOBALS['__test_products'][5515] = new FakeProduct( 5515, '100', '80', true, 'simple' );
		$seen_ids                         = array();
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => function ( $log, $post_id ) use ( &$seen_ids ) {
				$seen_ids[] = $post_id;
				return array( $this->row( 1 ) );
			} ),
		);
		ob_start();
		$this->renderer->render_product_log( 5515 );
		$out = ob_get_clean();
		$this->assertSame( array( 5515 ), $seen_ids, 'the filter receives the product id' );
		$this->assertStringContainsString( '<table', $out, 'the log table is rendered' );
		$this->assertStringContainsString( '<dialog id="omnibus-exclude-dialog">', $out, 'the exclusion dialog prints by default' );
	}

	/**
	 * render_product_log(): a variable product renders one titled table
	 * per variation.
	 *
	 * @since 4.0.0
	 */
	public function test_render_product_log_variable_product(): void {
		$variable = new FakeProduct( 5500, '100', '80', true, 'variable' );
		$GLOBALS['__test_products'][5500] = new class( 5500, '100', '80', true, 'variable' ) extends FakeProduct {
			public $available_variations = array();
			public function __construct( $id, $regular, $sale, $on_sale, $type ) {
				parent::__construct( $id, $regular, $sale, $on_sale );
				$this->type = $type;
			}
			public function get_available_variations() {
				return $this->available_variations;
			}
		};
		$GLOBALS['__test_products'][5500]->available_variations = array(
			array( 'variation_id' => 5501 ),
			array( 'variation_id' => 5502 ),
		);
		$GLOBALS['__test_titles'][5501] = 'Blue - S';
		$GLOBALS['__test_titles'][5502] = 'Blue - M';
		$seen_ids                       = array();
		$GLOBALS['__test_filters']['iworks_omnibus_price_log_array'] = array(
			array( 'callback' => function ( $log, $post_id ) use ( &$seen_ids ) {
				$seen_ids[] = $post_id;
				return array( $this->row( 1 ) );
			} ),
		);
		ob_start();
		$this->renderer->render_product_log( 5500 );
		$out = ob_get_clean();
		$this->assertSame( array( 5501, 5502 ), $seen_ids, 'one log per variation' );
		$this->assertStringContainsString( '<h5>Blue - S</h5>', $out, 'variations are titled' );
		$this->assertStringContainsString( '<h5>Blue - M</h5>', $out );
	}

	/**
	 * render_product_log(): an unsupported product type prints the
	 * unsupported-type message.
	 *
	 * @since 4.0.0
	 */
	public function test_render_product_log_unsupported_type(): void {
		$GLOBALS['__test_products'][5515] = new class( 5515, '100', '80', true, 'external' ) extends FakeProduct {
			public function __construct( $id, $regular, $sale, $on_sale, $type ) {
				parent::__construct( $id, $regular, $sale, $on_sale );
				$this->type = $type;
			}
		};
		ob_start();
		$this->renderer->render_product_log( 5515 );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'The selected product type is not supported.', $out );
	}

	/**
	 * show_log_table(): an empty log prints the no-history message.
	 *
	 * @since 4.0.0
	 */
	public function test_show_log_table_empty_log(): void {
		ob_start();
		$this->renderer->show_log_table( array() );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'There is no price history recorded.', $out );
		$this->assertStringNotContainsString( '<table', $out );
	}

	/**
	 * show_log_table(): rows sort oldest first, the lowest-price row is
	 * highlighted with the star and the pink cell, and rows outside the
	 * window fade.
	 *
	 * @since 4.0.0
	 */
	public function test_show_log_table_sorts_and_marks_lowest(): void {
		ob_start();
		$this->renderer->show_log_table(
			array(
				$this->row( 2, 20, '80.00' ),
				$this->row( 1, 10, '90.00' ),
				$this->row( 3, 200, '10.00' ),
			),
			true,
			false
		);
		$out = ob_get_clean();
		$this->assertStringContainsString( '<th', $out, 'the table header is rendered' );
		$this->assertSame( 1, preg_match( '/1<\/td>.*?90\.00.*?2<\/td>.*?80\.00/s', $out ), 'rows sort oldest first' );
		$this->assertStringContainsString( '★', $out, 'the lowest row is starred' );
		$this->assertStringContainsString( 'background:#fde8e8', $out, 'the lowest row cell is highlighted' );
		$this->assertStringContainsString( 'opacity:.3', $out, 'rows outside the window fade' );
		$this->assertStringContainsString( '80.00', $out );
		$this->assertStringNotContainsString( '<dialog', $out, 'no dialog when requested' );
		$this->assertStringContainsString( '<th>Wrong price</th>', $out, 'the actions column is present' );
	}

	/**
	 * show_log_table(): a no-promotion row (NULL sale price) renders
	 * the regular price as the effective price and a dash in the sale
	 * column.
	 *
	 * @since 4.0.0
	 */
	public function test_show_log_table_null_sale_price_row(): void {
		ob_start();
		$this->renderer->show_log_table(
			array(
				$this->row( 1, 5, null, '100.00' ),
				$this->row( 2, 5, '80.00', '100.00' ),
			),
			true,
			false
		);
		$out = ob_get_clean();
		$this->assertSame( 1, preg_match( '/<strong style="color:#07d">100\.00<\/strong>/s', $out ), 'the effective regular price is bold blue' );
		$this->assertStringContainsString( '<td>&mdash;</td>', $out, 'the sale column shows a dash' );
		$this->assertStringContainsString( '★', $out, 'the no-promo row can still be the lowest' );
	}

	/**
	 * show_log_table(): without actions the wrong-price column and the
	 * dialog are omitted.
	 *
	 * @since 4.0.0
	 */
	public function test_show_log_table_without_actions(): void {
		ob_start();
		$this->renderer->show_log_table( array( $this->row( 1 ) ), false, true );
		$out = ob_get_clean();
		$this->assertStringContainsString( '<table', $out );
		$this->assertStringNotContainsString( 'omnibus-exclude-row', $out, 'no exclusion links without actions' );
		$this->assertStringNotContainsString( '<dialog', $out, 'no dialog without actions' );
	}

	/**
	 * show_log_table(): an excluded row is struck through, keeps the
	 * wrong-price/restore link and prints the audit line with the
	 * excluding user's login.
	 *
	 * @since 4.0.0
	 */
	public function test_show_log_table_excluded_row_audit(): void {
		ob_start();
		$this->renderer->show_log_table(
			array(
				$this->row( 1, 5, '10.00', '100.00', 'PLN', array(
					'excluded'     => 1,
					'excluded_by'  => 7,
					'excluded_at'  => '2026-01-02 03:04:05',
					'note'         => 'typo price',
				) ),
			),
			true,
			false
		);
		$out = ob_get_clean();
		$this->assertStringContainsString( 'text-decoration:line-through', $out, 'the excluded row is struck through' );
		$this->assertStringContainsString( 'data-excluded="1"', $out, 'the restore link carries the state' );
		$this->assertStringContainsString( 'restore', $out );
		$this->assertStringContainsString( 'Excluded from the lowest price', $out, 'the audit line prints' );
		$this->assertStringContainsString( 'typo price', $out );
		$this->assertStringContainsString( 'admin', $out, 'the excluding user login is resolved' );
		$this->assertStringContainsString( '2026-01-02 03:04:05', $out );
	}

	/**
	 * show_log_table(): with actions the exclusion link carries the
	 * nonce and the dialog prints after the table.
	 *
	 * @since 4.0.0
	 */
	public function test_show_log_table_with_dialog(): void {
		ob_start();
		$this->renderer->show_log_table( array( $this->row( 1 ) ), true, true );
		$out = ob_get_clean();
		$this->assertStringContainsString( 'omnibus-exclude-row', $out, 'the exclusion link is rendered' );
		$this->assertStringContainsString( 'data-nonce="nonce-omnibus-exclude-log-row"', $out, 'the link carries the nonce' );
		$this->assertStringContainsString( '<dialog id="omnibus-exclude-dialog">', $out, 'the dialog prints' );
		$this->assertStringContainsString( '<dialog id="omnibus-exclude-restore-dialog">', $out, 'the restore dialog prints' );
	}

	/**
	 * find_lowest_ids(): per currency, the minimal effective price wins;
	 * excluded and out-of-window rows are skipped and a null or zero
	 * sale price falls back to the regular price.
	 *
	 * @since 4.0.0
	 */
	public function test_find_lowest_ids(): void {
		$log   = array(
			$this->row( 1, 10, '80.00' ),                                 // PLN 80
			$this->row( 2, 20, '75.00' ),                                 // PLN 75: lowest
			$this->row( 3, 10, '70.00', '100.00', 'USD' ),                // USD 70: lowest for USD
			$this->row( 4, 5, '50.00', '100.00', 'PLN', array( 'excluded' => 1 ) ), // excluded
			$this->row( 5, 200, '40.00' ),                                // outside the window
			$this->row( 6, 15, null, '72.00' ),                           // PLN effective 72: lowest
		);
		$m = new ReflectionMethod( $this->renderer, 'find_lowest_ids' );
		$this->assertSame( array( 6, 3 ), $m->invoke( $this->renderer, $log ), 'the PLN 72.00 effective and USD 70.00 rows win' );
	}

	/**
	 * find_lowest_ids(): a zero sale price falls back to the regular
	 * price for the effective-price comparison.
	 *
	 * @since 4.0.0
	 */
	public function test_find_lowest_ids_zero_sale_uses_regular(): void {
		$log = array(
			$this->row( 1, 10, '0.00', '100.00' ),  // effective 100
			$this->row( 2, 20, '85.00', '100.00' ), // effective 85: lowest
			$this->row( 3, 15, '0.00', '84.00' ),   // effective 84: lowest
		);
		$m   = new ReflectionMethod( $this->renderer, 'find_lowest_ids' );
		$this->assertSame( array( 3 ), $m->invoke( $this->renderer, $log ), 'zero sale prices compare on the regular price' );
	}

	/**
	 * find_lowest_ids(): rows without a currency key group under the
	 * empty string, so a mixed log still yields one lowest row per
	 * currency.
	 *
	 * @since 4.0.0
	 */
	public function test_find_lowest_ids_missing_currency(): void {
		$log = array(
			$this->row( 1, 10, '80.00', '100.00', null ),
			$this->row( 2, 20, '90.00', '100.00', null ),
		);
		$m   = new ReflectionMethod( $this->renderer, 'find_lowest_ids' );
		$this->assertSame( array( 1 ), $m->invoke( $this->renderer, $log ), 'currency-less rows group together' );
	}

	/**
	 * show_log_table(): rows without a currency or source render an
	 * em-dash, not the double-escaped entity text.
	 *
	 * @since 4.0.0
	 */
	public function test_show_log_table_missing_currency_renders_em_dash(): void {
		ob_start();
		$this->renderer->show_log_table(
			array(
				array(
					'omnibus_id'     => 1,
					'price_regular'  => '100.00',
					'price_sale'     => '80.00',
					'currency'       => null,
					'source'         => null,
					'days'           => 5,
					'price_sale_from' => '2026-01-01 00:00:00',
					'excluded'       => 0,
				),
			),
			true,
			false
		);
		$out = ob_get_clean();
		$this->assertStringContainsString( '>—</td>', $out, 'a plain em-dash renders, not the escaped entity' );
		$this->assertStringNotContainsString( '&mdash;', $out, 'the entity is not double-escaped' );
	}

	/**
	 * The exclusion dialog prints once per renderer instance: a
	 * variable product renders one table per variation, but the
	 * dialog, styles and script (with fixed IDs and document-level
	 * listeners) print only with the first table.
	 *
	 * @since 4.0.0
	 */
	public function test_dialog_prints_once_per_instance(): void {
		ob_start();
		$this->renderer->print_exclusion_dialog();
		$this->renderer->print_exclusion_dialog();
		$out = ob_get_clean();
		$this->assertSame( 1, substr_count( $out, '<dialog id="omnibus-exclude-dialog">' ), 'the dialog prints once' );
		$this->assertSame( 1, substr_count( $out, '<script>' ), 'the script prints once' );
	}

	/**
	 * print_exclusion_dialog(): the dialog, restore dialog, script and
	 * the admin-ajax URL are printed.
	 *
	 * @since 4.0.0
	 */
	public function test_print_exclusion_dialog(): void {
		ob_start();
		$this->renderer->print_exclusion_dialog();
		$out = ob_get_clean();
		$this->assertStringContainsString( '<dialog id="omnibus-exclude-dialog">', $out );
		$this->assertStringContainsString( '<dialog id="omnibus-exclude-restore-dialog">', $out );
		$this->assertStringContainsString( '<script>', $out );
		$this->assertStringContainsString( 'omnibus-exclude-note', $out, 'the note input is present' );
		$this->assertStringContainsString( 'admin-ajax.php', $out, 'the AJAX URL is embedded as JSON' );
		$this->assertStringContainsString( 'iworks_omnibus_exclude_log_row', $out, 'the script posts to the exclusion endpoint' );
		$this->assertStringContainsString( 'iworksOmnibusPriceLogReload', $out, 'the script reloads the log' );
	}

	/**
	 * A ReflectionProperty helper.
	 *
	 * @since 4.0.0
	 */
	private function get_property( $name ) {
		return new ReflectionProperty( $this->renderer, $name );
	}

	/**
	 * The log table carries the Origin column: the header between
	 * Currency and Source, the human label per row, and "(unknown)"
	 * for rows without a declared origin.
	 *
	 * @since 4.0.0
	 */
	public function test_show_log_table_origin_column(): void {
		ob_start();
		$this->renderer->show_log_table(
			array(
				$this->row( 1, 5, '80.00', '100.00', 'PLN', array( 'origin' => 'woocommerce' ) ),
				$this->row( 2, 10, '70.00', '100.00', 'PLN' ),
				$this->row( 3, 20, '60.00', '100.00', 'PLN', array( 'excluded' => 1, 'excluded_by' => 7, 'note' => 'typo' ) ),
			)
		);
		$out = ob_get_clean();
		$this->assertStringContainsString( '<th>Origin</th>', $out, 'the Origin header is present' );
		$this->assertStringContainsString( '<td>WooCommerce</td>', $out, 'the declared origin gets its label' );
		$this->assertStringContainsString( '>(unknown)</td>', $out, 'a missing origin shows as (unknown)' );
		$this->assertStringContainsString( 'colspan="9"', $out, 'the audit row spans all nine columns' );
	}

	/**
	 * The origin label map: known integrations, the "(unknown)"
	 * fallbacks and the prettified unknown key, with a filter to
	 * extend or override the map.
	 *
	 * @since 4.0.0
	 */
	public function test_get_origin_label_map(): void {
		$this->assertSame( 'WooCommerce', iworks_omnibus_price_log_renderer::get_origin_label( 'woocommerce' ) );
		$this->assertSame( 'LearnPress', iworks_omnibus_price_log_renderer::get_origin_label( 'learnpress' ) );
		$this->assertSame( 'WP Desk', iworks_omnibus_price_log_renderer::get_origin_label( 'wp_desk' ) );
		$this->assertSame( 'Easy Digital Downloads', iworks_omnibus_price_log_renderer::get_origin_label( 'edd' ) );
		$this->assertSame( '(unknown)', iworks_omnibus_price_log_renderer::get_origin_label( null ), 'null: (unknown)' );
		$this->assertSame( '(unknown)', iworks_omnibus_price_log_renderer::get_origin_label( '' ), 'empty: (unknown)' );
		$this->assertSame( '(unknown)', iworks_omnibus_price_log_renderer::get_origin_label( 'unknown' ), 'the migration fallback: (unknown)' );
		$this->assertSame( 'Some New Plugin', iworks_omnibus_price_log_renderer::get_origin_label( 'some_new_plugin' ), 'an unmapped key is prettified' );
		add_filter(
			'iworks/omnibus/price-log/origin/labels',
			fn ( $labels ) => $labels + array( 'custom' => 'Custom Shop' )
		);
		$this->assertSame( 'Custom Shop', iworks_omnibus_price_log_renderer::get_origin_label( 'custom' ), 'the filter extends the map' );
	}
}
