/**
 * Integration test (NOT a unit test): seed old v3 price history, import it
 * with the real v4 migration, and check propriety and integrity.
 *
 * Usage: bun run test-migration
 *
 * Local only - requires the live omnibus.test WordPress installation.
 * Not part of the GitHub Actions pipeline.
 *
 * Phases (each run twice: once with $_POST['older']='true', once without):
 *   1. Seed: wipe products / price logs / v4 table / migration status,
 *      import WooCommerce sample products, insert v3-style
 *      iw_omnibus_price_log entries including deliberate edge cases:
 *        - duplicate price pair        -> must be skipped as duplicate
 *        - entries older than 40 days  -> deleted with older=true, kept otherwise
 *        - orphan entry (no parent)    -> deleted
 *        - empty-price entry           -> deleted
 *        - SQLi string in currency     -> must land parameterized, no breakout
 *   2. Migrate: call the real private batch() + migration_update_status()
 *      via reflection (what the AJAX handler does, minus wp_send_json).
 *   3. Verify: count parity, row fidelity, dedupe, cleanup, 40-day rule,
 *      status option, SQLi containment, frontend get_lowest_price correctness.
 *   4. Restore demo data via generate.ts.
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
const STATUS_OPTION = "iworks_omnibus_data_migration_v4";
const RESULT_FILE = "/tmp/opencode/omnibus-test-migration-result.json";
const PAYLOAD_FILE = "/tmp/opencode/omnibus-test-migration.php";

const HOUR = 3600;
const DAY = 86400;
const rnd = (min: number, max: number) => Math.floor(Math.random() * (max - min + 1)) + min;
const SQLI_CURRENCY = `PRO'"); DROP TABLE wp_iworks_omnibus; --`;

type Kind = "normal" | "duplicate" | "older40" | "orphan" | "empty" | "sqli";
type Entry = {
	kind: Kind;
	ts: number;
	price_regular: number | "";
	price_sale: string;
	currency: string;
	user_id: number;
	log_id?: number;
	date_local?: string;
};
type Plan = { entries: Entry[] };

/** Timestamps in the last 1-N days, unique days, >= 1h apart, oldest first. */
function timestamps(maxDays: number, n: number): number[] {
	const now = Math.floor(Date.now() / 1000);
	const days = new Set<number>();
	while (days.size < n) days.add(rnd(1, maxDays));
	const stamps = [...days]
		.sort((a, b) => b - a)
		.map((d) => now - d * DAY - rnd(0, 23) * HOUR - rnd(0, 59) * 60)
		.sort((a, b) => a - b);
	for (let i = 1; i < stamps.length; i++) {
		if (stamps[i] <= stamps[i - 1] + HOUR) stamps[i] = stamps[i - 1] + HOUR + rnd(1, 59) * 60;
	}
	return stamps;
}

const regularPrice = () => rnd(29, 499) + 0.99;
const salePrice = (regular: number) =>
	Math.max(0.99, Math.round((regular * (0.6 + Math.random() * 0.3) - 0.01) * 100) / 100);

/** Six products with deterministic edge-case coverage. */
function buildSeed(): Plan[] {
	const normal = (ts: number): Entry => {
		const regular = regularPrice();
		const onSale = Math.random() < 0.5;
		return {
			kind: "normal",
			ts,
			price_regular: regular,
			price_sale: onSale ? String(salePrice(regular)) : "",
			currency: "USD",
			user_id: 1,
		};
	};
	// Product 0: 3 entries within 1-20 days, >= 2 distinct sale prices
	// (frontend lowest-price check target).
	const p0stamps = timestamps(20, 3);
	const p0 = [normal(p0stamps[0]), normal(p0stamps[1]), normal(p0stamps[2])];
	const saleCount = p0.filter((e) => e.price_sale !== "").length;
	if (saleCount < 2) {
		// Force the last entries to be sales with distinct prices.
		p0[1] = { ...p0[1], price_sale: String(salePrice(Number(p0[1].price_regular)) + 5.55) };
		if (saleCount < 1 || p0[1].price_sale === p0[0].price_sale) {
			p0[2] = { ...p0[2], price_sale: String(salePrice(Number(p0[2].price_regular)) + 11.11) };
		}
	}
	if (p0[1].price_sale === p0[2].price_sale && p0[2].price_sale !== "") {
		p0[2] = { ...p0[2], price_sale: String(Number(p0[2].price_sale) + 7.77) };
	}

	// Product 1: 2 normal + duplicate pair (identical prices, 1h after last).
	const p1stamps = timestamps(30, 2);
	const p1 = [
		normal(p1stamps[0]),
		normal(p1stamps[1]),
		{ ...normal(p1stamps[1] + HOUR + 60) },
	];
	// The duplicate pair: same prices as the immediately preceding entry.
	p1[2] = { ...p1[1], ts: p1stamps[1] + HOUR + 60, kind: "duplicate" as Kind };

	// Product 2: 2 normal (fresh) + 2 entries older than 40 days.
	const p2stamps = timestamps(30, 2);
	const p2 = [
		normal(p2stamps[0]),
		normal(p2stamps[1]),
		{ ...normal(Date.now() / 1000 - rnd(50, 90) * DAY) },
		{ ...normal(Date.now() / 1000 - rnd(50, 90) * DAY), kind: "older40" as Kind },
	];
	p2[2].kind = "older40";

	// Product 3: 1 normal + orphan (no parent post).
	const p3 = [normal(timestamps(30, 1)[0]), { ...normal(timestamps(30, 1)[0]), kind: "orphan" as Kind }];

	// Product 4: 1 normal + empty-price entry (all price meta empty).
	const p4 = [
		normal(timestamps(30, 1)[0]),
		{ ...normal(timestamps(30, 1)[0]), price_regular: "", price_sale: "", kind: "empty" as Kind },
	];

	// Product 5: 1 normal + SQLi-in-currency entry.
	const p5 = [normal(timestamps(30, 1)[0]), { ...normal(timestamps(30, 1)[0]), currency: SQLI_CURRENCY, kind: "sqli" as Kind }];

	return [
		{ entries: p0 },
		{ entries: p1 },
		{ entries: p2 },
		{ entries: p3 },
		{ entries: p4 },
		{ entries: p5 },
	];
}

function commonWipePhp(): string {
	return `
foreach ( array( 'product', 'product_variation' ) as $pt ) {
	foreach ( get_posts( array( 'post_type' => $pt, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
		wp_delete_post( $id, true );
	}
}
foreach ( get_posts( array( 'post_type' => 'iw_omnibus_price_log', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) ) as $id ) {
	wp_delete_post( $id, true );
}
$wpdb->query( "truncate table {$wpdb->iworks_omnibus}" );
delete_option( '${STATUS_OPTION}' );
update_option( '_iwo_price_lowest_days', 30 );
`;
}

function importProductsPhp(): string {
	return `
$xml = new DOMDocument();
$xml->load( '${SAMPLE_XML}' );
$ns_wp      = 'http://wordpress.org/export/1.2/';
$ns_content = 'http://purl.org/rss/1.0/modules/content/';
$ns_excerpt = 'http://wordpress.org/export/1.2/excerpt/';
$metas = array( '_regular_price', '_sale_price', '_price', '_sku', '_stock', '_stock_status', '_manage_stock', '_visibility', '_virtual', '_downloadable', '_tax_status', '_tax_class' );
foreach ( $xml->getElementsByTagName( 'item' ) as $item ) {
	$type_node = $item->getElementsByTagNameNS( $ns_wp, 'post_type' )->item( 0 );
	if ( ! $type_node || 'product' !== $type_node->nodeValue ) {
		continue;
	}
	$product_id = wp_insert_post(
		array(
			'post_type'    => 'product',
			'post_title'   => $item->getElementsByTagName( 'title' )->item( 0 )->nodeValue ?? '',
			'post_content' => $item->getElementsByTagNameNS( $ns_content, 'encoded' )->item( 0 )->nodeValue ?? '',
			'post_excerpt' => $item->getElementsByTagNameNS( $ns_excerpt, 'encoded' )->item( 0 )->nodeValue ?? '',
			'post_status'  => 'publish',
		)
	);
	if ( ! $product_id || is_wp_error( $product_id ) ) {
		continue;
	}
	foreach ( $item->getElementsByTagNameNS( $ns_wp, 'postmeta' ) as $meta ) {
		$key = $meta->getElementsByTagNameNS( $ns_wp, 'meta_key' )->item( 0 )->nodeValue ?? '';
		if ( in_array( $key, $metas, true ) ) {
			$value = $meta->getElementsByTagNameNS( $ns_wp, 'meta_value' )->item( 0 )->nodeValue ?? '';
			if ( '' !== $value ) {
				update_post_meta( $product_id, $key, $value );
			}
		}
	}
}
`;
}

/** Seed payload: wipe, import products, insert v3 log entries, report metadata. */
function seedPayload(plans: Plan[]): string {
	const json = JSON.stringify(plans).replace(/'/g, "\\'");
	return `<?php
$_SERVER['HTTP_HOST'] = '${HOST}';
$_SERVER['SERVER_PORT'] = 443;
define( 'WP_USE_THEMES', false );
chdir( '${WP_ROOT}' );
require '${WP_ROOT}/wp-load.php';
global $wpdb;

$result = array( 'ok' => false, 'products' => array(), 'error' => '' );
$plans = json_decode( '${json}', true );
${commonWipePhp()}
${importProductsPhp()}

$product_ids = get_posts( array( 'post_type' => 'product', 'post_status' => 'publish', 'numberposts' => count( $plans ), 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ids' ) );
if ( count( $product_ids ) < count( $plans ) ) {
	$result['error'] = 'not enough products: ' . count( $product_ids );
	file_put_contents( '${RESULT_FILE}', json_encode( $result ) );
	exit( 1 );
}
foreach ( $plans as $index => $plan ) {
	$product_id = intval( $product_ids[ $index ] );
	$title      = get_the_title( $product_id );
	$product    = array( 'product_id' => $product_id, 'entries' => array() );
	$oldest     = PHP_INT_MAX;
	foreach ( $plan['entries'] as $entry ) {
		$oldest     = min( $oldest, $entry['ts'] );
		$date_gmt   = gmdate( 'Y-m-d H:i:s', $entry['ts'] );
		$date_local = get_date_from_gmt( $date_gmt );
		$parent     = 'orphan' === $entry['kind'] ? 0 : $product_id;
		$log_id     = wp_insert_post(
			array(
				'post_type'      => 'iw_omnibus_price_log',
				'post_title'     => $title . ' - ' . $date_local,
				'post_status'    => 'publish',
				'post_parent'    => $parent,
				'post_date'      => $date_local,
				'post_date_gmt'  => $date_gmt,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
			)
		);
		if ( ! $log_id || is_wp_error( $log_id ) ) {
			$result['error'] = "log insert failed for product {$product_id}";
			file_put_contents( '${RESULT_FILE}', json_encode( $result ) );
			exit( 1 );
		}
		// Force the date back if wp_insert_post normalized it.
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
		if ( 'empty' !== $entry['kind'] ) {
			add_post_meta( $log_id, 'price_regular', (string) $entry['price_regular'], true );
			// Legacy format also carried a plain "price" key; add_message() requires it.
			add_post_meta( $log_id, 'price', '' !== $entry['price_sale'] ? $entry['price_sale'] : (string) $entry['price_regular'], true );
			if ( '' !== $entry['price_sale'] ) {
				add_post_meta( $log_id, 'price_sale', $entry['price_sale'], true );
			}
		}
		add_post_meta( $log_id, 'currency', $entry['currency'], true );
		add_post_meta( $log_id, 'user_id', $entry['user_id'], true );
		add_post_meta( $log_id, 'timestamp', $entry['ts'], true );
		add_post_meta( $log_id, 'human', gmdate( 'c', $entry['ts'] ), true );
		$product['entries'][] = array(
			'log_id'     => intval( $log_id ),
			'kind'       => $entry['kind'],
			'ts'         => $entry['ts'],
			'regular'    => $entry['price_regular'],
			'sale'       => $entry['price_sale'],
			'currency'   => $entry['currency'],
			'user_id'    => $entry['user_id'],
			'date_local' => $date_local,
		);
	}
	// Backdate the product to just before its oldest change.
	wp_update_post(
		array(
			'ID'                => $product_id,
			'post_date'         => get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $oldest - 7200 ) ),
			'post_date_gmt'     => gmdate( 'Y-m-d H:i:s', $oldest - 7200 ),
			'edit_date'         => true,
		)
	);
	$result['products'][] = $product;
}
$result['ok'] = true;
file_put_contents( '${RESULT_FILE}', json_encode( $result ) );
`;
}

/** Migration payload: run the real batch() via reflection, dump the table state.
 *
 * The `older` flag arrives as a real HTTP POST body (the payload is served
 * through a local php -S instance): filter_input( INPUT_POST ) does not see
 * a runtime-modified $_POST in CLI, and we test the real input path.
 *
 * NOTE: with the v4 status option not 'migrated', the plugin loads the
 * migration class but the integration classes from the v3 tree (class-name
 * collision), so the frontend check happens in verifyPayload() instead -
 * in a fresh request, after the status option is 'migrated', when the
 * plugin loads the real v4 integration.
 */
function migratePayload(): string {
	return `<?php
$_SERVER['HTTP_HOST'] = '${HOST}';
$_SERVER['SERVER_PORT'] = 443;
define( 'WP_USE_THEMES', false );
chdir( '${WP_ROOT}' );
require '${WP_ROOT}/wp-load.php';
global $wpdb;

$result = array( 'ok' => false, 'error' => '' );
$result['older_input'] = filter_input( INPUT_POST, 'older' );

// Run the real production migration code. With the v4 status not
// 'migrated' the plugin already loads this class; require it as fallback.
if ( ! class_exists( 'iworks_omnibus_migration_v4' ) ) {
	require_once '${WP_ROOT}/wp-content/plugins/omnibus-dev/includes/iworks/omnibus/migration/class-iworks-omnibus-migration-v4.php';
}
$migration = new iworks_omnibus_migration_v4();
$batch = new ReflectionMethod( $migration, 'batch' );
$batch->setAccessible( true );
// batch() processes 12 posts per call; loop like the AJAX runner until done.
$loops = 0;
do {
	$batch->invoke( $migration );
	$remaining = intval( $wpdb->get_var( "select count(*) from {$wpdb->posts} where post_type = 'iw_omnibus_price_log'" ) );
} while ( $remaining > 0 && $loops++ < 200 );
$result['loops'] = $loops;
$result['remaining_log_posts'] = $remaining;

// Set final status exactly like the AJAX 'done' branch does.
$update_status = new ReflectionMethod( $migration, 'migration_update_status' );
$update_status->setAccessible( true );
$update_status->invoke( $migration, '${STATUS_OPTION}', 'migrated' );
$result['status_option'] = get_option( '${STATUS_OPTION}' );

// Dump the migrated table.
$result['rows'] = $wpdb->get_results(
	"select omnibus_id, product_origin, product_type, post_id, user_id, currency,
		price_regular, price_sale, price_sale_from
	from {$wpdb->iworks_omnibus} order by omnibus_id",
	ARRAY_A
);
$result['table_exists'] = empty( $wpdb->last_error );

$result['ok'] = true;
file_put_contents( '${RESULT_FILE}', json_encode( $result ) );
`;
}

/** Verify payload: fresh request after status='migrated' - the plugin now
 * loads the real v4 integration, used for the frontend correctness check. */
function verifyPayload(): string {
	return `<?php
$_SERVER['HTTP_HOST'] = '${HOST}';
$_SERVER['SERVER_PORT'] = 443;
define( 'WP_USE_THEMES', false );
chdir( '${WP_ROOT}' );
require '${WP_ROOT}/wp-load.php';
global $wpdb;

$result = array( 'ok' => false, 'error' => '' );
$result['status_option'] = get_option( '${STATUS_OPTION}' );
$result['remaining_log_posts'] = intval( $wpdb->get_var( "select count(*) from {$wpdb->posts} where post_type = 'iw_omnibus_price_log'" ) );
$result['rows'] = $wpdb->get_results(
	"select omnibus_id, product_origin, product_type, post_id, user_id, currency,
		price_regular, price_sale, price_sale_from
	from {$wpdb->iworks_omnibus} order by omnibus_id",
	ARRAY_A
);
$result['table_exists'] = empty( $wpdb->last_error );

// Frontend correctness: lowest sale price via the real integration class
// (loaded from the v4 tree because the status option is now 'migrated').
$result['frontend'] = null;
$reflection = new ReflectionClass( 'iworks_omnibus_integration_woocommerce' );
$result['integration_file'] = $reflection->getFileName();
$integration = new iworks_omnibus_integration_woocommerce();
// Seed product 0 = lowest post id in the table (products were assigned in
// ascending id order); it is seeded with >= 2 distinct sale prices.
$frontend_pid = intval( min( array_map( 'intval', array_column( $result['rows'], 'post_id' ) ) ) );
$current = null;
foreach ( $result['rows'] as $row ) {
	if ( intval( $row['post_id'] ) === $frontend_pid && $row['price_sale'] !== null && floatval( $row['price_sale'] ) > 0 ) {
		// Newest sale for the product becomes "current" sale price.
		$current = $row;
	}
}
if ( isset( $current ) ) {
	$days = intval( $wpdb->get_var(
		$wpdb->prepare(
			"select datediff( now(), max( price_sale_from ) ) from {$wpdb->iworks_omnibus} where post_id = %d and price_sale_from <= %s",
			$frontend_pid,
			current_time( 'mysql' )
		)
	) );
	$window = intval( ( new ReflectionMethod( $integration, 'get_days' ) )->invoke( $integration, $days ) );
	$lowest = new ReflectionMethod( $integration, 'get_lowest_price_by_post_id' );
	$value  = $lowest->invoke( $integration, $frontend_pid, floatval( $current['price_sale'] ) );
	$result['frontend'] = array(
		'post_id'      => $frontend_pid,
		'current_sale' => floatval( $current['price_sale'] ),
		'window_days'  => $window,
		'is_error'     => is_wp_error( $value ),
		'lowest'       => is_wp_error( $value ) ? null : $value['price_sale'],
	);
}

$result['ok'] = true;
file_put_contents( '${RESULT_FILE}', json_encode( $result ) );
`;
}

async function runPhp(payload: string, label: string, post?: Record<string, string>): Promise<any> {
	await fs.writeFile(PAYLOAD_FILE, payload);
	await fs.rm(RESULT_FILE, { force: true });
	let proc: Bun.SyncSpawnProc;
	if (post) {
		// filter_input( INPUT_POST ) ignores a runtime-set $_POST in CLI,
		// so POST requests go through a local php -S instance.
		const server = Bun.spawn(["php", "-S", "127.0.0.1:18099", "-t", "/tmp/opencode"], {
			stdout: "ignore",
			stderr: "ignore",
		});
		try {
			let ready = false;
			for (let i = 0; i < 50 && !ready; i++) {
				await new Promise((r) => setTimeout(r, 100));
				const probe = Bun.spawnSync(["curl", "-s", "-o", "/dev/null", "http://127.0.0.1:18099/nonexistent.php"]);
				ready = probe.exitCode === 0;
			}
			if (!ready) throw new Error(`${label}: local php -S did not start`);
			proc = Bun.spawnSync(
				["curl", "-s", "-f", "-X", "POST", "-d", new URLSearchParams(post).toString(), `http://127.0.0.1:18099/${path.basename(PAYLOAD_FILE)}`],
				{ stdout: "pipe", stderr: "pipe" },
			);
		} finally {
			server.kill();
		}
	} else {
		proc = Bun.spawnSync(["php", PAYLOAD_FILE], { stdout: "pipe", stderr: "pipe" });
	}
	const err = proc.stderr.toString();
	if (proc.exitCode !== 0) {
		await fs.cp(PAYLOAD_FILE, PAYLOAD_FILE.replace(/\.php$/, "-failed.php"), { force: true });
		process.stderr.write(err || "(php stderr empty)\n");
		throw new Error(`${label}: php payload failed (kept at ${PAYLOAD_FILE.replace(/\.php$/, "-failed.php")})`);
	}
	try {
		const result = JSON.parse(await fs.readFile(RESULT_FILE, "utf8"));
		if (result.error) throw new Error(`${label}: ${result.error}`);
		return result;
	} catch (e: any) {
		if (String(e.message).startsWith(label)) throw e;
		throw new Error(`${label}: no result file (payload may have died)`);
	} finally {
		await fs.rm(RESULT_FILE, { force: true });
	}
}

// ---------------------------------------------------------------- assertions

let failures = 0;
let checks = 0;
function check(name: string, ok: boolean, detail = "") {
	checks++;
	if (ok) {
		console.log(`  ok    ${name}`);
	} else {
		failures++;
		console.log(`  FAIL  ${name}${detail ? ` — ${detail}` : ""}`);
	}
}

type Row = {
	omnibus_id: string;
	product_origin: string;
	product_type: string;
	post_id: string;
	user_id: string;
	currency: string;
	price_regular: string | null;
	price_sale: string | null;
	price_sale_from: string;
};

async function runPhase(older: boolean, label: string) {
	console.log(`\n=== ${label} (older=${older}) ===`);
	const plans = buildSeed();

	// 1. Seed.
	const seed = await runPhp(seedPayload(plans), `seed ${label}`);
	for (const p of seed.products) {
		for (const e of p.entries) e.product_id = p.product_id;
	}
	const allEntries: any[] = seed.products.flatMap((p: any) =>
		p.entries.map((e: any) => ({ ...e, product_id: p.product_id })),
	);
	console.log(
		`seeded ${seed.products.length} products, ${allEntries.length} v3 log entries (` +
			`normal ${allEntries.filter((e) => e.kind === "normal").length}, ` +
			`dup ${allEntries.filter((e) => e.kind === "duplicate").length}, ` +
			`older40 ${allEntries.filter((e) => e.kind === "older40").length}, ` +
			`orphan ${allEntries.filter((e) => e.kind === "orphan").length}, ` +
			`empty ${allEntries.filter((e) => e.kind === "empty").length}, ` +
			`sqli ${allEntries.filter((e) => e.kind === "sqli").length})`,
	);

	// Expected migrated entries: duplicates/orphans/empties never migrate;
	// older40 entries migrate only without older=true.
	const expected = allEntries.filter(
		(e) =>
			e.kind !== "orphan" &&
			e.kind !== "empty" &&
			e.kind !== "duplicate" &&
			(!older || e.kind !== "older40"),
	);

	// 2. Migrate with the real code, then verify in a fresh request (the
	// plugin loads the v4 integration only once the status is 'migrated').
	const migratedRaw = await runPhp(migratePayload(), `migrate ${label}`, older ? { older: "true" } : {});
	const migrated = await runPhp(verifyPayload(), `verify ${label}`);
	const rows: Row[] = migrated.rows ?? [];

	// 3a. Count parity.
	check(
		"count parity: table rows == expected migrated entries",
		rows.length === expected.length,
		`table ${rows.length}, expected ${expected.length}`,
	);
	check("v3 log posts fully cleaned up", migrated.remaining_log_posts === 0, `${migrated.remaining_log_posts} left`);
	check("migration status option is 'migrated'", migrated.status_option === "migrated", `${migrated.status_option}`);
	check("frontend check used the v4 integration class", String(migrated.integration_file).includes("/v4/"), `${migrated.integration_file}`);
	check(
		"real POST input for 'older' flag reached filter_input()",
		older ? migratedRaw.older_input === "true" : migratedRaw.older_input == null,
		`${migratedRaw.older_input}`,
	);

	// 3b. Row fidelity: every expected entry has exactly one matching row.
	for (const e of expected) {
		const match = rows.filter(
			(r) =>
				intval(r.post_id) === e.product_id &&
				floateq(r.price_regular, e.regular) &&
				floateq(r.price_sale, e.sale) &&
				r.price_sale_from === e.date_local &&
				r.user_id === String(e.user_id) &&
				r.currency === (e.kind === "sqli" ? r.currency : e.currency),
		);
		check(
			`row fidelity: ${e.kind} entry for product ${e.product_id} @ ${e.date_local}`,
			match.length === 1,
			match.length === 0
				? `no row; entry=${JSON.stringify(e)}; productRows=${JSON.stringify(rows.filter((r) => intval(r.post_id) === e.product_id))}`
				: `matches ${match.length}`,
		);
		if (match.length === 1) {
			const r = match[0];
			check(
				`  product_origin/product_type for post ${r.post_id}`,
				r.product_origin === "woocommerce" &&
					(r.product_type === "product" || r.product_type === "product_variation"),
				`${r.product_origin}/${r.product_type}`,
			);
		}
	}

	// 3c. Deduplication: duplicate pair produced no additional row.
	const dupEntries = allEntries.filter((e) => e.kind === "duplicate");
	if (dupEntries.length > 0) {
		const dup = dupEntries[0];
		const dupRows = rows.filter(
			(r) =>
				intval(r.post_id) === dup.product_id &&
				floateq(r.price_regular, dup.regular) &&
				floateq(r.price_sale, dup.sale) &&
				r.price_sale_from === dup.date_local,
		);
		check(
			"duplicate pair skipped: no extra row for the duplicated entry",
			dupRows.length === 0,
			`${dupRows.length}`,
		);
	}

	// 3d. Cleanup: no rows from deleted entries.
	const excluded = allEntries.filter(
		(e) =>
			e.kind === "orphan" ||
			e.kind === "empty" ||
			e.kind === "duplicate" ||
			(older && e.kind === "older40"),
	);
	for (const e of excluded) {
		const leaked = rows.filter(
			(r) =>
				intval(r.post_id) === e.product_id &&
				floateq(r.price_regular, e.regular) &&
				r.price_sale_from === e.date_local,
		);
		check(
			`excluded entry (${e.kind}) produced no row: product ${e.product_id} @ ${e.date_local}`,
			leaked.length === 0,
			`${leaked.length} found`,
		);
	}

	// 3e. SQLi containment: table intact, no injected content.
	check("table still exists after SQLi currency", migrated.table_exists);
	const sqliLeak = rows.some(
		(r) => /DROP\s+TABLE/i.test(r.currency) || /wp_iworks_omnibus/i.test(r.currency),
	);
	check("no SQLi breakout in currency column", !sqliLeak);
	const sqliRows = rows.filter((r) => r.currency.includes("'"));
	check(
		"hostile currency value stored as parameterized literal (quote preserved)",
		sqliRows.length === 1,
		`rows with quote: ${sqliRows.length}`,
	);

	// 3f. Frontend correctness.
	const fe = migrated.frontend;
	if (!fe) {
		check("frontend lowest-price check ran", false, "no frontend result");
	} else {
		const p0 = allEntries.filter((e) => e.product_id === fe.post_id && e.kind !== "duplicate");
		// Window: price_sale_from within (now - window_days, now].
		const nowS = Math.floor(Date.now() / 1000);
		const cutoff = nowS - fe.window_days * DAY;
		const candidates = rows
			.filter(
				(r) =>
					intval(r.post_id) === fe.post_id &&
					r.price_sale !== null &&
					floatval(r.price_sale) > 0 &&
					floatval(r.price_sale) !== fe.current_sale &&
					tsOf(r.price_sale_from) > cutoff - DAY &&
					tsOf(r.price_sale_from) <= nowS + DAY,
			)
			.map((r) => floatval(r.price_sale));
		const expectedLowest = candidates.length ? Math.min(...candidates) : null;
		check(
			"frontend get_lowest_price returned data (not WP_Error)",
			!fe.is_error,
			"WP_Error returned",
		);
		if (!fe.is_error && expectedLowest !== null) {
			check(
				`frontend lowest price == expected (${expectedLowest})`,
				floateq(String(fe.lowest), expectedLowest),
				`got ${fe.lowest}`,
			);
		}
	}
}

const intval = (v: any) => parseInt(String(v), 10) || 0;
const floatval = (v: any) => parseFloat(String(v ?? "0")) || 0;
const floateq = (a: any, b: any) => Math.abs(floatval(a) - floatval(b)) < 0.0001;
const tsOf = (mysqlLocal: string) => Math.floor(new Date(mysqlLocal + "Z").getTime() / 1000);

async function main() {
	try {
		await fs.access(SAMPLE_XML);
	} catch {
		throw new Error(`sample data not found: ${SAMPLE_XML}`);
	}
	console.log("test-migration: seed v3 history -> real v4 migration -> integrity checks");

	await runPhase(true, "phase 1");
	await runPhase(false, "phase 2");

	console.log(`\n${failures === 0 ? "PASS" : "FAIL"}: ${checks - failures}/${checks} checks passed`);
	if (failures > 0) process.exit(1);

	// 4. Restore a sane demo dataset.
	console.log("\nrestoring demo data (bun run generate)...");
	const gen = Bun.spawnSync(["bun", "run", "generate"], { stdout: "inherit", stderr: "inherit" });
	if (gen.exitCode !== 0) {
		console.error("generate failed — run `bun run generate` manually");
		process.exit(1);
	}
}

await main();
