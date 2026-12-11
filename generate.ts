/**
 * Generate test data for the Omnibus price log.
 *
 * Usage: bun run generate
 *
 * 1. deletes all products and all iw_omnibus_price_log entries (fresh start),
 * 2. imports WooCommerce sample products (sample_products.xml, no images),
 * 3. per product: 2-10 price changes dated 1-90 days ago, at least 1h apart,
 *    backdated (post_date + post_date_gmt),
 * 4. backdates each product to just before its oldest change,
 * 5. mirrors the newest change onto the product price meta so active sales
 *    render on the frontend.
 */

import fs from "node:fs/promises";
import path from "node:path";

const WP_ROOT = "/var/virtuals/wordpress";
const HOST = "omnibus.test";
const SAMPLE_XML = path.join(
	WP_ROOT,
	"wp-content",
	"plugins",
	"woocommerce",
	"sample-data",
	"sample_products.xml",
);
const PRODUCTS_MIN = 10;
const TITLE_PREFIX = "[omnibus-test]";
const RESULT_FILE = "/tmp/opencode/omnibus-generate-result.json";

const HOUR = 3600;
const DAY = 86400;
const rnd = (min: number, max: number) => Math.floor(Math.random() * (max - min + 1)) + min;
const regularPrice = () => rnd(29, 499) + 0.99;
const salePrice = (regular: number) =>
	Math.max(0.99, Math.round((regular * (0.6 + Math.random() * 0.3) - 0.01) * 100) / 100);

type Plan = { changes: Array<{ ts: number; price_regular: number; price_sale: string }> };

/**
 * Timestamps in the last 1-90 days, unique days, consecutive entries at
 * least 1 hour apart, oldest first.
 */
function changeTimestamps(): number[] {
	const now = Math.floor(Date.now() / 1000);
	const n = rnd(2, 10);
	const days = new Set<number>();
	while (days.size < n) days.add(rnd(1, 90));
	const stamps = [...days]
		.sort((a, b) => b - a)
		.map((d) => now - d * DAY - rnd(0, 23) * HOUR - rnd(0, 59) * 60)
		.sort((a, b) => a - b);
	// Enforce >= 1h gaps (same-day entries may otherwise collide).
	for (let i = 1; i < stamps.length; i++) {
		if (stamps[i] <= stamps[i - 1] + HOUR) {
			stamps[i] = stamps[i - 1] + HOUR + rnd(1, 59) * 60;
		}
	}
	return stamps;
}

function buildPlan(): Plan[] {
	const plans: Plan[] = [];
	for (let p = 0; p < rnd(PRODUCTS_MIN, PRODUCTS_MIN + 5); p++) {
		const changes = changeTimestamps().map((ts) => {
			const regular = regularPrice();
			const onSale = Math.random() < 0.5;
			return {
				ts,
				price_regular: regular,
				price_sale: onSale ? String(salePrice(regular)) : "",
			};
		});
		plans.push({ changes });
	}
	return plans;
}

/** PHP payload: wipe, import sample products, insert backdated price logs. */
function payload(plans: Plan[]): string {
	const json = JSON.stringify(plans).replace(/'/g, "\\'");
	return `<?php
$_SERVER['HTTP_HOST'] = '${HOST}';
$_SERVER['SERVER_PORT'] = 443;
define( 'WP_USE_THEMES', false );
chdir( '${WP_ROOT}' );
require '${WP_ROOT}/wp-load.php';

$plans = json_decode( '${json}', true );
$currency = get_option( 'woocommerce_currency', 'USD' );
$result = array( 'ok' => false, 'log' => array(), 'deleted_products' => 0, 'deleted_logs' => 0, 'imported' => 0, 'products' => 0, 'logs' => 0 );

/**
 * 1. Wipe: all products and all price logs.
 */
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
$result['log'][] = "deleted {$result['deleted_products']} products/variations, {$result['deleted_logs']} price log entries";

/**
 * 2. Import WooCommerce sample products (no images).
 */
$xml = new DOMDocument();
$xml->load( '${SAMPLE_XML}' );
$ns_wp      = 'http://wordpress.org/export/1.2/';
$ns_content = 'http://purl.org/rss/1.0/modules/content/';
$ns_excerpt = 'http://wordpress.org/export/1.2/excerpt/';
$metas = array( '_regular_price', '_sale_price', '_price', '_sku', '_stock', '_stock_status', '_manage_stock', '_visibility', '_virtual', '_downloadable', '_tax_status', '_tax_class', '_weight', '_length', '_width', '_height' );
foreach ( $xml->getElementsByTagName( 'item' ) as $item ) {
	$type_node = $item->getElementsByTagNameNS( $ns_wp, 'post_type' )->item( 0 );
	if ( ! $type_node || 'product' !== $type_node->nodeValue ) {
		continue;
	}
	$title   = $item->getElementsByTagName( 'title' )->item( 0 )->nodeValue ?? '';
	$content = $item->getElementsByTagNameNS( $ns_content, 'encoded' )->item( 0 )->nodeValue ?? '';
	$excerpt = $item->getElementsByTagNameNS( $ns_excerpt, 'encoded' )->item( 0 )->nodeValue ?? '';
	$product_id = wp_insert_post(
		array(
			'post_type'    => 'product',
			'post_title'   => $title,
			'post_content' => $content,
			'post_excerpt' => $excerpt,
			'post_status'  => 'publish',
		)
	);
	if ( ! $product_id || is_wp_error( $product_id ) ) {
		$result['log'][] = "GENERATE_ERROR failed to import product: {$title}";
		continue;
	}
	$result['imported']++;
	foreach ( $item->getElementsByTagNameNS( $ns_wp, 'postmeta' ) as $meta ) {
		$key = $meta->getElementsByTagNameNS( $ns_wp, 'meta_key' )->item( 0 )->nodeValue ?? '';
		if ( ! in_array( $key, $metas, true ) ) {
			continue;
		}
		$value = $meta->getElementsByTagNameNS( $ns_wp, 'meta_value' )->item( 0 )->nodeValue ?? '';
		if ( '' !== $value ) {
			update_post_meta( $product_id, $key, $value );
		}
	}
}

/**
 * 3-5. Price logs, product backdating, price meta mirroring.
 */
$product_ids = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => count( $plans ), 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) );
if ( count( $product_ids ) < count( $plans ) ) {
	$result['log'][] = 'GENERATE_ERROR not enough products: ' . count( $product_ids ) . ' < ' . count( $plans );
}
foreach ( $plans as $index => $plan ) {
	if ( ! isset( $product_ids[ $index ] ) ) {
		break;
	}
	$product_id = $product_ids[ $index ];
	$title      = get_the_title( $product_id );
	$result['products']++;
	$oldest = PHP_INT_MAX;
	$newest = null;
	foreach ( $plan['changes'] as $change ) {
		$oldest = min( $oldest, $change['ts'] );
		$newest = $change;
		$date_gmt  = gmdate( 'Y-m-d H:i:s', $change['ts'] );
		$date_local = get_date_from_gmt( $date_gmt );
		$log_id = wp_insert_post(
			array(
				'post_type'      => 'iw_omnibus_price_log',
				'post_title'     => $title . ' - ' . $date_local,
				'post_status'    => 'publish',
				'post_parent'    => $product_id,
				'post_date'      => $date_local,
				'post_date_gmt'  => $date_gmt,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			)
		);
		if ( ! $log_id || is_wp_error( $log_id ) ) {
			$result['log'][] = "GENERATE_ERROR log insert failed for product {$product_id} at {$date_local}";
			continue;
		}
		add_post_meta( $log_id, 'price_regular', $change['price_regular'], true );
		// Legacy format also carried a plain "price" key; add_message() requires it.
		add_post_meta( $log_id, 'price', '' !== $change['price_sale'] ? $change['price_sale'] : $change['price_regular'], true );
		if ( '' !== $change['price_sale'] ) {
			add_post_meta( $log_id, 'price_sale', $change['price_sale'], true );
		}
		add_post_meta( $log_id, 'currency', $currency, true );
		add_post_meta( $log_id, 'user_id', 1, true );
		// Legacy log format keys: "timestamp" (unix) and "human" (ISO date).
		add_post_meta( $log_id, 'timestamp', $change['ts'], true );
		add_post_meta( $log_id, 'human', gmdate( 'c', $change['ts'] ), true );
		$result['logs']++;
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
		$sale = '' === $change['price_sale'] ? '-' : $change['price_sale'];
		$result['log'][] = sprintf( '  product %d log %d: %s | regular %.2f | sale %s', $product_id, $log_id, $date_local, $change['price_regular'], $sale );
	}

	// 4. Backdate the product to just before its oldest change.
	$product_date_gmt  = gmdate( 'Y-m-d H:i:s', $oldest - 7200 ); // 2h before oldest change.
	$product_date_local = get_date_from_gmt( $product_date_gmt );
	wp_update_post(
		array(
			'ID'            => $product_id,
			'post_date'     => $product_date_local,
			'post_date_gmt' => $product_date_gmt,
			'post_modified' => $product_date_local,
			'post_modified_gmt' => $product_date_gmt,
			'edit_date'     => true,
		)
	);

	// 5. Mirror the newest change onto the product price meta.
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
}
$result['ok'] = true;
file_put_contents( '${RESULT_FILE}', json_encode( $result ) );
`;
}

async function main() {
	try {
		await fs.access(SAMPLE_XML);
	} catch {
		throw new Error(`sample data not found: ${SAMPLE_XML}`);
	}
	const plans = buildPlan();
	const total = plans.reduce((sum, p) => sum + p.changes.length, 0);
	console.log(`generate: ${plans.length} products, ${total} price changes`);

	await fs.writeFile("/tmp/opencode/omnibus-generate.php", payload(plans));
	await fs.rm(RESULT_FILE, { force: true });

	const proc = Bun.spawnSync(["php", "/tmp/opencode/omnibus-generate.php"], {
		stdout: "pipe",
		stderr: "pipe",
	});
	const phpErr = proc.stderr.toString();
	if (proc.exitCode !== 0) {
		await fs.cp("/tmp/opencode/omnibus-generate.php", "/tmp/opencode/omnibus-generate-failed.php", { force: true });
		process.stderr.write(phpErr || "(php stderr empty)\n");
		throw new Error("php payload failed (payload kept at /tmp/opencode/omnibus-generate-failed.php)");
	}
	let result: {
		deleted_products: number;
		deleted_logs: number;
		imported: number;
		products: number;
		logs: number;
		log: string[];
	};
	try {
		result = JSON.parse(await fs.readFile(RESULT_FILE, "utf8"));
	} catch {
		throw new Error("generation did not finish cleanly (no result file)");
	}
	await fs.rm(RESULT_FILE, { force: true });
	console.log(result.log.join("\n"));
	console.log(
		`\nOK: deleted ${result.deleted_products} products / ${result.deleted_logs} logs, imported ${result.imported} sample products, ${result.products} products with ${result.logs} price log entries`,
	);
	console.log("check: https://omnibus.test/ (admin:admin)");
}

await main();
