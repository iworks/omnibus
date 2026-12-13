/**
 * Generate test data for the Omnibus price log.
 *
 * Usage:
 *   bun run generate.ts [options]
 *
 * Options:
 *   --version 3|4     v3: seed log posts only, keep the plugin on the v3
 *                     integration. v4 (default): seed + run the real
 *                     migration into the v4 table.
 *   --number <digits> Exact number of products for this run (default 10).
 *   --clear yes|no    yes: wipe all products + logs first (default no).
 *   --mode add|modify modify (default): reuse existing products, import only
 *                     the missing difference. add: import new products and
 *                     leave existing ones untouched.
 *
 * Product mix (product 0 = frontend demo, excluded from the split):
 *   ~20% no price changes at all,
 *   ~5%  rich history (50-70 changes),
 *   ~75% normal (2-10 changes).
 * Grouped products always get no changes (they have no price of their own).
 *
 * Price changes form a chain: 1h-5d gap between consecutive changes,
 * most recent change ~now, and at least one change older than 3 months
 * per product. Every product's history has an exact 50/50
 * regular/on-sale split (the demo product is forced to end on sale).
 *
 * 1. (--clear yes) deletes all products and all iw_omnibus_price_log
 *    entries; otherwise reuses/imports per --mode,
 * 2. imports WooCommerce sample products (sample_products.xml, no images),
 *    including variable products with their variations and grouped
 *    products,
 * 3. per product: backdated price changes (post_date + post_date_gmt),
 * 4. backdates each product with changes to just before its oldest change,
 * 5. mirrors the newest change onto the product price meta (simple) or all
 *    variations (variable), so active sales render on the frontend,
 * 6. (v4 only) runs the real v4 migration over the seeded v3 logs.
 */

import fs from "node:fs/promises";
import path from "node:path";

const WP_ROOT = "/var/virtuals/wordpress";
const PLUGIN_DIR = path.join(WP_ROOT, "wp-content", "plugins", "omnibus-dev");
const HOST = "omnibus.test";
const SAMPLE_XML = path.join(
	WP_ROOT,
	"wp-content",
	"plugins",
	"woocommerce",
	"sample-data",
	"sample_products.xml",
);
const RESULT_FILE = "/tmp/opencode/omnibus-generate-result.json";

const HOUR = 3600;
const DAY = 86400;
const rnd = (min: number, max: number) => Math.floor(Math.random() * (max - min + 1)) + min;
const regularPrice = () => rnd(29, 499) + 0.99;
const salePrice = (regular: number) =>
	Math.max(0.99, Math.round((regular * (0.6 + Math.random() * 0.3) - 0.01) * 100) / 100);

type Change = { ts: number; price_regular: number; price_sale: string };
type Plan = {
	id: number;
	type: string; // wc product type: simple|variable|grouped|external
	kind: "demo" | "rich" | "normal" | "none";
	changes: Change[];
};
type Resolved = Array<{ id: number; type: string }>;

/* ------------------------------------------------------------------ */
/* CLI                                                                 */
/* ------------------------------------------------------------------ */

function usage(): string {
	return [
		"Usage: bun run generate.ts [options]",
		"",
		"  --version 3|4      target data version (default: 4)",
		"  --number <digits>  number of products (default: 10)",
		"  --clear yes|no     wipe all products and logs first (default: no)",
		"  --mode add|modify  add new products or reuse existing ones (default: modify)",
		"  --currencies LIST  comma-separated currency codes for log rows",
		"                     (default: PLN; the shop base currency is always included;",
		"                     extra currencies need a WPML rate, otherwise skipped)",
	].join("\n");
}

function parseArgs(): {
	version: "3" | "4";
	number: number;
	clear: boolean;
	mode: "add" | "modify";
	currencies: string[];
} {
	const argv = process.argv.slice(2);
	let version: "3" | "4" = "4";
	let number = 10;
	let clear = false;
	let mode: "add" | "modify" = "modify";
	let currencies: string[] = ["PLN"];
	for (let i = 0; i < argv.length; i++) {
		const arg = argv[i];
		const value = argv[++i];
		switch (arg) {
			case "--version":
				if (value !== "3" && value !== "4") {
					throw new Error(`--version must be 3 or 4, got: ${value}\n\n${usage()}`);
				}
				version = value;
				break;
			case "--number":
				if (!/^\d+$/.test(value ?? "") || parseInt(value, 10) < 1) {
					throw new Error(`--number must be a positive integer, got: ${value}\n\n${usage()}`);
				}
				number = parseInt(value, 10);
				break;
			case "--clear":
				if (value !== "yes" && value !== "no") {
					throw new Error(`--clear must be yes or no, got: ${value}\n\n${usage()}`);
				}
				clear = value === "yes";
				break;
			case "--mode":
				if (value !== "add" && value !== "modify") {
					throw new Error(`--mode must be add or modify, got: ${value}\n\n${usage()}`);
				}
				mode = value;
				break;
			case "--currencies": {
				const list = (value ?? "")
					.split(",")
					.map((code) => code.trim().toUpperCase())
					.filter((code) => code.length > 0);
				const invalid = list.find((code) => !/^[A-Z]{3}$/.test(code));
				if (invalid) {
					throw new Error(`--currencies must be a comma-separated list of 3-letter codes, got: ${value}\n\n${usage()}`);
				}
				if (list.length === 0) {
					throw new Error(`--currencies must not be empty\n\n${usage()}`);
				}
				currencies = [...new Set(list)];
				break;
			}
			case "-h":
			case "--help":
				console.log(usage());
				process.exit(0);
			default:
				throw new Error(`unknown argument: ${arg}\n\n${usage()}`);
		}
	}
	return { version, number, clear, mode, currencies };
}

/* ------------------------------------------------------------------ */
/* Plans                                                               */
/* ------------------------------------------------------------------ */

/**
 * A chain of `count` timestamps: most recent ~now, each older change
 * 1h-5d before the previous one. Returned oldest-first.
 */
function chainTimestamps(count: number): number[] {
	const now = Math.floor(Date.now() / 1000);
	const stamps = [now - rnd(HOUR, 24 * HOUR)];
	for (let i = 1; i < count; i++) {
		stamps.push(stamps[i - 1] - rnd(HOUR, 5 * DAY));
	}
	return stamps.reverse();
}

/** Exact 50/50 regular/on-sale split across the chain (±1 for odd counts).
 * Every product gets at least one change older than 3 months: when the
 * chain is too short to reach that far (2-10 changes x <=5d gaps), an
 * extra change is prepended at 3-4 months back — the gap to the rest of
 * the chain may then exceed 5d, which is fine: the 1h-5d rule is about
 * spacing between consecutive recent changes. */
function buildChanges(count: number): Change[] {
	const stamps = chainTimestamps(count);
	const saleCount = Math.floor(count / 2);
	const positions = new Set<number>();
	while (positions.size < saleCount) positions.add(rnd(0, count - 1));
	const changes: Change[] = stamps.map((ts, i) => {
		const regular = regularPrice();
		const onSale = positions.has(i);
		return {
			ts,
			price_regular: regular,
			price_sale: onSale ? String(salePrice(regular)) : "",
		};
	});
	// Guarantee a pre-3-months entry.
	const now = Math.floor(Date.now() / 1000);
	const oldest = changes[0].ts;
	const threeMonths = 90 * DAY;
	if (now - oldest <= threeMonths) {
		const ts = Math.min(oldest - DAY, now - rnd(threeMonths + DAY, threeMonths + 30 * DAY));
		const regular = regularPrice();
		changes.unshift({
			ts,
			price_regular: regular,
			price_sale: saleCount > 0 ? String(salePrice(regular)) : "",
		});
	}
	return changes;
}

/** The frontend demo: ends on sale with a distinct, *lower* sale price than
 * the preceding sale row, so get_lowest_price() has data to show. */
function demoChanges(count: number): Change[] {
	const changes = buildChanges(Math.max(2, count));
	changes.sort((a, b) => a.ts - b.ts);
	const last = changes[changes.length - 1];
	if (last.price_sale === "") {
		last.price_sale = String(salePrice(last.price_regular));
	}
	// Second-most-recent change: also on sale but *more expensive*, so it
	// stays the "lowest price from the last 30 days" reference.
	const prev = changes[changes.length - 2];
	prev.price_sale = String(Math.round(parseFloat(last.price_sale) * 1.2 * 100) / 100);
	return changes;
}

/** Rich history: 50-70 changes. */
function richChanges(): Change[] {
	return buildChanges(rnd(50, 70));
}

/** Normal history: 2-10 changes. */
function normalChanges(): Change[] {
	return buildChanges(rnd(2, 10));
}

/** Assign plan kinds to the resolved products:
 * grouped -> none; ~5% rich; ~20% none; rest normal; demo = first simple. */
function buildPlans(resolved: Resolved): Plan[] {
	const plans: Plan[] = resolved.map((p) => ({ ...p, kind: "normal" as const, changes: [] }));
	const demo = plans.find((p) => p.type === "simple") ?? plans.find((p) => p.type !== "grouped");
	if (demo) demo.kind = "demo";
	const others = plans.filter((p) => p !== demo);
	const shuffled = [...others].sort(() => Math.random() - 0.5);
	const nonGrouped = shuffled.filter((p) => p.type !== "grouped");

	const nRich = Math.round(others.length * 0.05);
	const nNone = Math.round(others.length * 0.2);

	for (const plan of shuffled) {
		if (plan.type === "grouped") plan.kind = "none";
	}
	for (const plan of nonGrouped.splice(0, nRich)) plan.kind = "rich";
	// Grouped products already count toward the "none" share.
	const noneLeft = Math.max(0, nNone - shuffled.filter((p) => p.type === "grouped").length);
	for (const plan of shuffled.filter((p) => p.kind === "normal").slice(0, noneLeft)) {
		plan.kind = "none";
	}

	for (const plan of plans) {
		switch (plan.kind) {
			case "demo":
				plan.changes = demoChanges(rnd(4, 10));
				break;
			case "rich":
				plan.changes = richChanges();
				break;
			case "normal":
				plan.changes = normalChanges();
				break;
			case "none":
				plan.changes = [];
				break;
		}
	}
	return plans;
}

/* ------------------------------------------------------------------ */
/* PHP payloads                                                        */
/* ------------------------------------------------------------------ */

const HEAD = `<?php
$_SERVER['HTTP_HOST'] = '${HOST}';
$_SERVER['SERVER_PORT'] = 443;
define( 'WP_USE_THEMES', false );
chdir( '${WP_ROOT}' );
require '${WP_ROOT}/wp-load.php';
`;

/** Pass 1: wipe/reuse/import. Returns resolved products as JSON. */
function resolvePayload(args: {
	version: string;
	number: number;
	clear: boolean;
	mode: string;
}): string {
	const json = JSON.stringify(args).replace(/'/g, "\\'");
	return `${HEAD}
global $wpdb;

$cfg = json_decode( '${json}', true );
$result = array( 'ok' => false, 'log' => array(), 'deleted_products' => 0, 'deleted_logs' => 0, 'imported' => 0, 'resolved' => array() );

/**
 * Optional wipe: all products, variations and price logs.
 */
if ( $cfg['clear'] ) {
	foreach ( array( 'product', 'product_variation' ) as $pt ) {
		foreach ( get_posts( array( 'post_type' => $pt, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
			if ( wp_delete_post( $id, true ) ) {
				$result['deleted_products']++;
			}
		}
	}
	foreach ( get_posts( array( 'post_type' => 'iw_omnibus_price_log', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
		if ( wp_delete_post( $id, true ) ) {
			$result['deleted_logs']++;
		}
	}
	$wpdb->query( "truncate table {$wpdb->iworks_omnibus}" );
	delete_option( 'iworks_omnibus_data_migration_v4' );
	$result['log'][] = "deleted {$result['deleted_products']} products/variations, {$result['deleted_logs']} price log entries";
}

/**
 * Import WooCommerce sample products, including variations and grouped
 * products. Variation post_parent and grouped _children are remapped from
 * the original export IDs to the freshly created post IDs.
 */
function omnibus_generate_parse_xml() {
	$xml = new DOMDocument();
	$xml->load( '${SAMPLE_XML}' );
	$ns_wp = 'http://wordpress.org/export/1.2/';
	$ns_content = 'http://purl.org/rss/1.0/modules/content/';
	$ns_excerpt = 'http://wordpress.org/export/1.2/excerpt/';
	$products = array();
	$variations = array();
	foreach ( $xml->getElementsByTagName( 'item' ) as $item ) {
		$type_node = $item->getElementsByTagNameNS( $ns_wp, 'post_type' )->item( 0 );
		if ( ! $type_node ) {
			continue;
		}
		$orig_id = (int) $item->getElementsByTagNameNS( $ns_wp, 'post_id' )->item( 0 )->nodeValue;
		$metas = array();
		foreach ( $item->getElementsByTagNameNS( $ns_wp, 'postmeta' ) as $meta ) {
			$key = $meta->getElementsByTagNameNS( $ns_wp, 'meta_key' )->item( 0 )->nodeValue ?? '';
			$value = $meta->getElementsByTagNameNS( $ns_wp, 'meta_value' )->item( 0 )->nodeValue ?? '';
			$metas[ $key ] = $value;
		}
		if ( 'product_variation' === $type_node->nodeValue ) {
			$variations[] = array(
				'orig_id'   => $orig_id,
				'parent'    => (int) $item->getElementsByTagNameNS( $ns_wp, 'post_parent' )->item( 0 )->nodeValue,
				'title'     => $item->getElementsByTagName( 'title' )->item( 0 )->nodeValue ?? '',
				'metas'     => $metas,
			);
		} elseif ( 'product' === $type_node->nodeValue ) {
			$cats = array();
			foreach ( $item->getElementsByTagName( 'category' ) as $cat ) {
				if ( 'product_type' === $cat->getAttribute( 'domain' ) ) {
					$cats[] = $cat->nodeValue;
				}
			}
			$products[] = array(
				'orig_id'   => $orig_id,
				'title'     => $item->getElementsByTagName( 'title' )->item( 0 )->nodeValue ?? '',
				'content'   => $item->getElementsByTagNameNS( $ns_content, 'encoded' )->item( 0 )->nodeValue ?? '',
				'excerpt'   => $item->getElementsByTagNameNS( $ns_excerpt, 'encoded' )->item( 0 )->nodeValue ?? '',
				'ptype'     => $cats ? $cats[0] : 'simple',
				'metas'     => $metas,
			);
		}
	}
	return array( $products, $variations );
}

function omnibus_generate_import( $need, &$result ) {
	list( $xml_products, $xml_variations ) = omnibus_generate_parse_xml();
	if ( empty( $xml_products ) ) {
		$result['log'][] = 'GENERATE_ERROR sample XML has no products';
		return array();
	}
	$skip_metas = array( '_thumbnail_id', '_product_image_gallery', '_wp_old_slug', '_wpcom_is_markdown', '_product_version', 'total_sales' );
	$map = array(); // original export id => new post id
	$pending_children = array(); // new grouped id => original child ids
	$imported = array();
	$cycle = 0;
	while ( count( $imported ) < $need && $cycle < 50 ) {
		foreach ( $xml_products as $product ) {
			$new_id = wp_insert_post(
				array(
					'post_type'    => 'product',
					'post_title'   => $product['title'],
					'post_content' => $product['content'],
					'post_excerpt' => $product['excerpt'],
					'post_status'  => 'publish',
				)
			);
			if ( ! $new_id || is_wp_error( $new_id ) ) {
				$result['log'][] = "GENERATE_ERROR failed to import product: {$product['title']}";
				continue;
			}
			$map[ $product['orig_id'] ] = $new_id;
			$imported[] = $new_id;
			$result['imported']++;
			wp_set_object_terms( $new_id, $product['ptype'], 'product_type' );
			foreach ( $product['metas'] as $key => $value ) {
				if ( in_array( $key, $skip_metas, true ) || '' === $value ) {
					continue;
				}
				if ( '_children' === $key ) {
					$pending_children[ $new_id ] = unserialize( $value, array( 'allowed_classes' => false ) );
					continue;
				}
				update_post_meta( $new_id, $key, $value );
			}
			foreach ( $xml_variations as $variation ) {
				if ( $variation['parent'] !== $product['orig_id'] ) {
					continue;
				}
				$variation_id = wp_insert_post(
					array(
						'post_type'   => 'product_variation',
						'post_title'  => $variation['title'],
						'post_status' => 'publish',
						'post_parent' => $new_id,
					)
				);
				if ( ! $variation_id || is_wp_error( $variation_id ) ) {
					continue;
				}
				$map[ $variation['orig_id'] ] = $variation_id;
				foreach ( $variation['metas'] as $key => $value ) {
					if ( in_array( $key, $skip_metas, true ) || '' === $value ) {
						continue;
					}
					update_post_meta( $variation_id, $key, $value );
				}
			}
			if ( count( $imported ) >= $need ) {
				break;
			}
		}
		$cycle++;
	}
	// Remap grouped children now that the whole map exists.
	foreach ( $pending_children as $grouped_id => $children ) {
		$remapped = array();
		foreach ( $children as $child ) {
			if ( isset( $map[ $child ] ) ) {
				$remapped[] = $map[ $child ];
			}
		}
		if ( ! empty( $remapped ) ) {
			update_post_meta( $grouped_id, '_children', $remapped );
		}
	}
	return $imported;
}

$existing = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) );
$need = 'add' === $cfg['mode'] ? $cfg['number'] : max( 0, $cfg['number'] - count( $existing ) );
$imported = $need > 0 ? omnibus_generate_import( $need, $result ) : array();
$ids = 'add' === $cfg['mode'] ? $imported : array_slice( array_merge( $existing, $imported ), 0, $cfg['number'] );
if ( count( $ids ) < $cfg['number'] ) {
	$result['log'][] = 'GENERATE_ERROR not enough products: ' . count( $ids ) . ' < ' . $cfg['number'];
}
foreach ( $ids as $id ) {
	$product = wc_get_product( $id );
	$result['resolved'][] = array(
		'id'   => (int) $id,
		'type' => $product ? $product->get_type() : 'simple',
	);
}
$result['log'][] = sprintf( 'resolved %d products (%d existing, %d imported, mode %s)', count( $ids ), count( $existing ), count( $imported ), $cfg['mode'] );
$result['ok'] = true;
file_put_contents( '${RESULT_FILE}', json_encode( $result ) );
`;
}

/** Pass 2: seed logs, backdate, mirror meta, migrate (v4) or stay on v3. */
function seedPayload(plans: Plan[], version: "3" | "4", currencies: string[]): string {
	const json = JSON.stringify(plans).replace(/'/g, "\\'");
	const currenciesJson = JSON.stringify(currencies);
	return `${HEAD}
global $wpdb;

$plans = json_decode( '${json}', true );
$currencies = json_decode( '${currenciesJson}', true );
$version = '${version}';
$result = array( 'ok' => false, 'log' => array(), 'logs' => 0, 'products' => 0 );

/**
 * 0. Resolve conversion rates for the requested currencies.
 *
 * The shop base currency always converts at 1 (the base row). Any other
 * currency needs a rate; WPML Multicurrency settings are used when
 * available, otherwise the currency is skipped with a note.
 */
$base_currency = get_option( 'woocommerce_currency', 'USD' );
$rates = array( $base_currency => 1.0 );
$woocommerce_wpml_global = isset( $woocommerce_wpml ) ? $woocommerce_wpml : ( isset( $GLOBALS['woocommerce_wpml'] ) ? $GLOBALS['woocommerce_wpml'] : null );
$mc_settings = ( $woocommerce_wpml_global && method_exists( $woocommerce_wpml_global, 'get_settings' ) ) ? (array) $woocommerce_wpml_global->get_settings() : array();
foreach ( $currencies as $code ) {
	if ( isset( $rates[ $code ] ) ) {
		continue;
	}
	$rate = isset( $mc_settings['currency_options'][ $code ]['rate'] ) ? (float) $mc_settings['currency_options'][ $code ]['rate'] : 0.0;
	if ( $rate > 0 ) {
		$rates[ $code ] = $rate;
	} else {
		$result['log'][] = "no exchange rate for {$code} (WPML rate missing), skipped";
	}
}
if ( ! isset( $rates[ $base_currency ] ) ) {
	$rates = array_merge( array( $base_currency => 1.0 ), $rates );
}
$result['log'][] = 'currencies: ' . implode( ', ', array_keys( $rates ) );

/**
 * 1. Price logs (v3-style posts; the v4 migration converts them below).
 */
foreach ( $plans as $plan ) {
	if ( empty( $plan['changes'] ) || 'none' === $plan['kind'] ) {
		$result['log'][] = sprintf(
			'%s %s product %d: no changes | %s',
			$plan['kind'],
			$plan['type'],
			(int) $plan['id'],
			get_permalink( (int) $plan['id'] )
		);
		continue;
	}
	$product_id = (int) $plan['id'];
	$title      = get_the_title( $product_id );
	$result['products']++;
	$oldest = PHP_INT_MAX;
	$newest = null;
	$change_count = 0;
	foreach ( $plan['changes'] as $change ) {
		$change_count++;
		$oldest = min( $oldest, $change['ts'] );
		$newest = $change;
	foreach ( $rates as $code => $rate ) {
		$change_code = $change;
		$change_code['price_regular'] = round( (float) $change['price_regular'] * $rate, 2 );
		$change_code['price_sale']    = '' !== $change['price_sale'] ? round( (float) $change['price_sale'] * $rate, 2 ) : '';
		$date_gmt   = gmdate( 'Y-m-d H:i:s', $change['ts'] );
		$date_local = get_date_from_gmt( $date_gmt );
		$log_id = wp_insert_post(
			array(
				'post_type'      => 'iw_omnibus_price_log',
				'post_title'     => $title . ' - ' . $date_local . ' - ' . $code,
				'post_status'    => 'publish',
				'post_parent'    => $product_id,
				'post_date'      => $date_local,
				'post_date_gmt'  => $date_gmt,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			)
		);
		if ( ! $log_id || is_wp_error( $log_id ) ) {
			$result['log'][] = "GENERATE_ERROR log insert failed for product {$product_id} at {$date_local} ({$code})";
			continue;
		}
		add_post_meta( $log_id, 'price_regular', $change_code['price_regular'], true );
		// Legacy format also carried a plain "price" key; add_message() requires it.
		add_post_meta( $log_id, 'price', '' !== $change_code['price_sale'] ? $change_code['price_sale'] : $change_code['price_regular'], true );
		if ( '' !== $change_code['price_sale'] ) {
			add_post_meta( $log_id, 'price_sale', $change_code['price_sale'], true );
		}
		add_post_meta( $log_id, 'currency', $code, true );
		add_post_meta( $log_id, 'user_id', 1, true );
		// Legacy log format keys: "timestamp" (unix) and "human" (ISO date).
		add_post_meta( $log_id, 'timestamp', $change['ts'], true );
		add_post_meta( $log_id, 'human', gmdate( 'c', $change['ts'] ), true );
		$result['logs']++;
		$log_ids[] = $log_id;
		// wp_insert_post may normalize the date; force it back if it did.
		$stored = get_post( $log_id );
		if ( $stored && $stored->post_date_gmt !== $date_gmt ) {
			wp_update_post(
				array(
					'ID'            => $log_id,
					'post_date'     => $date_local,
					'post_date_gmt' => $date_gmt,
					'edit_date'     => true,
				)
			);
		}
	}
	}
	$result['log'][] = sprintf(
		'%s %s product %d: %d changes | %s',
		$plan['kind'],
		$plan['type'],
		$product_id,
		$change_count,
		get_permalink( $product_id )
	);

	// 2. Backdate the product to just before its oldest change.
	$product_date_gmt   = gmdate( 'Y-m-d H:i:s', $oldest - 7200 );
	$product_date_local = get_date_from_gmt( $product_date_gmt );
	wp_update_post(
		array(
			'ID'                => $product_id,
			'post_date'         => $product_date_local,
			'post_date_gmt'     => $product_date_gmt,
			'post_modified'     => $product_date_local,
			'post_modified_gmt' => $product_date_gmt,
			'edit_date'         => true,
		)
	);

	// 3. Mirror the newest change onto price meta so active sales render.
	if ( 'variable' === $plan['type'] ) {
		$children = get_posts(
			array(
				'post_type'   => 'product_variation',
				'post_parent' => $product_id,
				'post_status' => array( 'publish', 'private' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $children as $child ) {
			update_post_meta( $child, '_regular_price', $newest['price_regular'] );
			update_post_meta( $child, '_price', '' !== $newest['price_sale'] ? $newest['price_sale'] : $newest['price_regular'] );
			if ( '' !== $newest['price_sale'] ) {
				update_post_meta( $child, '_sale_price', $newest['price_sale'] );
				update_post_meta( $child, '_sale_price_dates_from', gmdate( 'Y-m-d', $newest['ts'] ) );
				update_post_meta( $child, '_sale_price_dates_to', '' );
			} else {
				update_post_meta( $child, '_sale_price', '' );
				delete_post_meta( $child, '_sale_price_dates_from' );
				delete_post_meta( $child, '_sale_price_dates_to' );
			}
			wc_delete_product_transients( $child );
		}
		update_post_meta( $product_id, '_price', '' !== $newest['price_sale'] ? $newest['price_sale'] : $newest['price_regular'] );
		wc_delete_product_transients( $product_id );
	} else {
		if ( '' !== $newest['price_sale'] ) {
			update_post_meta( $product_id, '_price', $newest['price_sale'] );
			update_post_meta( $product_id, '_sale_price', $newest['price_sale'] );
			update_post_meta( $product_id, '_regular_price', $newest['price_regular'] );
			update_post_meta( $product_id, '_sale_price_dates_from', gmdate( 'Y-m-d', $newest['ts'] ) );
			update_post_meta( $product_id, '_sale_price_dates_to', '' );
		} else {
			update_post_meta( $product_id, '_price', $newest['price_regular'] );
			update_post_meta( $product_id, '_sale_price', '' );
			update_post_meta( $product_id, '_regular_price', $newest['price_regular'] );
			delete_post_meta( $product_id, '_sale_price_dates_from' );
			delete_post_meta( $product_id, '_sale_price_dates_to' );
		}
		wc_delete_product_transients( $product_id );
	}
}

/**
 * 4. Demo product (kind=demo): save via WooCommerce CRUD so the real
 *    logger records the current price.
 */
foreach ( $plans as $plan ) {
	if ( 'demo' !== $plan['kind'] || empty( $plan['changes'] ) ) {
		continue;
	}
	$newest     = end( $plan['changes'] );
	$product    = wc_get_product( (int) $plan['id'] );
	if ( ! $product ) {
		continue;
	}
	$product->set_regular_price( (string) $newest['price_regular'] );
	$product->set_sale_price( (string) $newest['price_sale'] );
	$product->set_price( (string) ( '' !== $newest['price_sale'] ? $newest['price_sale'] : $newest['price_regular'] ) );
	$product->save();
	$result['log'][] = sprintf(
		'demo product %d (%s) on sale: %s -> %s | %s',
		$plan['id'],
		get_the_title( $plan['id'] ),
		$newest['price_regular'],
		$newest['price_sale'],
		get_permalink( $plan['id'] )
	);
}

/**
 * 5. Data version.
 */
if ( '4' === $version ) {
	if ( ! class_exists( 'iworks_omnibus_migration_v4' ) ) {
		require_once '${PLUGIN_DIR}/includes/iworks/omnibus/migration/class-iworks-omnibus-migration-v4.php';
	}
	$migration = new iworks_omnibus_migration_v4();
	$batch = new ReflectionMethod( $migration, 'batch' );
	$batch->setAccessible( true );
	$loops = 0;
	do {
		$batch->invoke( $migration );
		$remaining = (int) $wpdb->get_var( "select count(*) from {$wpdb->posts} where post_type = 'iw_omnibus_price_log'" );
	} while ( $remaining > 0 && $loops++ < 500 );
	$rows = (int) $wpdb->get_var( "select count(*) from {$wpdb->iworks_omnibus}" );
	$result['log'][] = "migrated v3 history: {$rows} rows in the v4 table, {$remaining} log posts left ({$loops} batch loops)";
	$update_status = new ReflectionMethod( $migration, 'migration_update_status' );
	$update_status->setAccessible( true );
	$update_status->invoke( $migration, 'iworks_omnibus_data_migration_v4', 'migrated' );
} else {
	// Stay on the v3 integration: drop the v4 status and table content.
	$wpdb->query( "truncate table {$wpdb->iworks_omnibus}" );
	delete_option( 'iworks_omnibus_data_migration_v4' );
	$result['log'][] = 'v3 mode: v4 table truncated, migration status option deleted';
}

$result['ok'] = true;
file_put_contents( '${RESULT_FILE}', json_encode( $result ) );
`;
}

/* ------------------------------------------------------------------ */
/* Runner                                                              */
/* ------------------------------------------------------------------ */

async function runPhpFile(file: string, contents: string): Promise<any> {
	await fs.writeFile(file, contents);
	await fs.rm(RESULT_FILE, { force: true });
	const proc = Bun.spawnSync(["php", file], { stdout: "pipe", stderr: "pipe" });
	if (proc.exitCode !== 0) {
		await fs.cp(file, file.replace(/\.php$/, "-failed.php"), { force: true });
		process.stderr.write(proc.stderr.toString() || "(php stderr empty)\n");
		throw new Error(`php payload failed (payload kept at ${file.replace(/\.php$/, "-failed.php")})`);
	}
	try {
		const result = JSON.parse(await fs.readFile(RESULT_FILE, "utf8"));
		if (result.log) console.log(result.log.join("\n"));
		return result;
	} catch {
		throw new Error("generation did not finish cleanly (no result file)");
	}
}

async function main() {
	const args = parseArgs();
	try {
		await fs.access(SAMPLE_XML);
	} catch {
		throw new Error(`sample data not found: ${SAMPLE_XML}`);
	}
	console.log(
		`generate: version ${args.version}, number ${args.number}, clear ${args.clear ? "yes" : "no"}, mode ${args.mode}, currencies ${args.currencies.join(",")}`,
	);

	// Pass 1: wipe/reuse/import -> resolved products.
	const resolvedResult = await runPhpFile("/tmp/opencode/omnibus-generate-resolve.php", resolvePayload(args));
	const resolved: Resolved = resolvedResult.resolved ?? [];
	if (resolved.length === 0) {
		throw new Error("no products resolved, nothing to seed");
	}

	// Pass 2: seed logs + migrate (v4) or stay on v3.
	const plans = buildPlans(resolved);
	// Progress: @ = product, . = one price change.
	for (const plan of plans) {
		process.stdout.write("@");
		for (let i = 0; i < plan.changes.length; i++) process.stdout.write(".");
		process.stdout.write("\n");
	}
	const total = plans.reduce((sum, p) => sum + p.changes.length, 0);
	console.log(`generate: ${plans.length} products, ${total} price changes`);
	await runPhpFile("/tmp/opencode/omnibus-generate-seed.php", seedPayload(plans, args.version, args.currencies));
	console.log("check: https://omnibus.test/ (admin:admin)");
}

try {
	await main();
} catch (error) {
	process.stderr.write((error instanceof Error ? error.message : String(error)) + "\n");
	process.exit(1);
}
