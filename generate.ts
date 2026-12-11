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
		if (p === 0) {
			// Product 0 becomes the frontend demo: it must end on sale with a
			// distinct, *lower* sale-price row inside the 30-day window, or
			// get_lowest_price() has nothing to show (it excludes the current
			// sale price itself).
			const last = changes[changes.length - 1];
			if (last.price_sale === "") {
				last.price_sale = String(salePrice(last.price_regular));
			}
			changes.push({
				ts: Math.floor(Date.now() / 1000) - 10 * DAY,
				price_regular: last.price_regular,
				// A past, higher sale price: stays inside the window and
				// differs from the current sale, so the message has data.
				price_sale: String(Math.round(parseFloat(last.price_sale) * 1.2 * 100) / 100),
			});
		}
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
$wpdb->query( "truncate table {$wpdb->iworks_omnibus}" );
delete_option( 'iworks_omnibus_data_migration_v4' );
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

/** Post-seed payload: run the real v4 migration over the seeded v3 logs and
 * put product 0 on sale so the frontend demo always shows the message. */
function postSeedPayload(plans: Plan[]): string {
	const json = JSON.stringify(plans).replace(/'/g, "\\'");
	return `<?php
$_SERVER['HTTP_HOST'] = '${HOST}';
$_SERVER['SERVER_PORT'] = 443;
define( 'WP_USE_THEMES', false );
chdir( '${WP_ROOT}' );
require '${WP_ROOT}/wp-load.php';
global $wpdb;

$result = array( 'ok' => false, 'log' => array(), 'error' => '' );
$plans = json_decode( '${json}', true );

/**
 * 1. Migrate the v3 history with the real production code (the plugin does
 *    not load the migration class once the status option is 'migrated').
 */
if ( ! class_exists( 'iworks_omnibus_migration_v4' ) ) {
	require_once '${WP_ROOT}/wp-content/plugins/omnibus-dev/includes/iworks/omnibus/migration/class-iworks-omnibus-migration-v4.php';
}
$migration = new iworks_omnibus_migration_v4();
$batch = new ReflectionMethod( $migration, 'batch' );
$batch->setAccessible( true );
$loops = 0;
do {
	$batch->invoke( $migration );
	$remaining = (int) $wpdb->get_var( "select count(*) from {$wpdb->posts} where post_type = 'iw_omnibus_price_log'" );
} while ( $remaining > 0 && $loops++ < 200 );
$rows = (int) $wpdb->get_var( "select count(*) from {$wpdb->iworks_omnibus}" );
$result['log'][] = "migrated v3 history: {$rows} rows in the v4 table, {$remaining} log posts left ({$loops} batch loops)";
// Finalize the migration like the AJAX 'done' branch, so the plugin loads
// the v4 integration classes on the next request.
$update_status = new ReflectionMethod( $migration, 'migration_update_status' );
$update_status->setAccessible( true );
$update_status->invoke( $migration, 'iworks_omnibus_data_migration_v4', 'migrated' );

/**
 * 2. Put product 0 on sale via WooCommerce CRUD - the save triggers the v4
 *    logger, which writes the current price into the v4 table, so the
 *    frontend message shows the lowest price from the migrated history.
 */
$product_id = (int) get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) )[0];
$newest     = end( $plans[0]['changes'] );
$product    = wc_get_product( $product_id );
$product->set_regular_price( (string) $newest['price_regular'] );
$product->set_sale_price( (string) $newest['price_sale'] );
$product->set_price( (string) $newest['price_sale'] );
$product->save();
$result['log'][] = sprintf(
	'product %d (%s) on sale: %s -> %s | %s',
	$product_id,
	get_the_title( $product_id ),
	$newest['price_regular'],
	$newest['price_sale'],
	get_permalink( $product_id )
);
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

	// Seed.
	await runPhpFile("/tmp/opencode/omnibus-generate.php", payload(plans));
	// Migrate the v3 history into the v4 table and put product 0 on sale.
	await runPhpFile("/tmp/opencode/omnibus-generate-post.php", postSeedPayload(plans));
	console.log("check: https://omnibus.test/ (admin:admin)");
}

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

await main();
