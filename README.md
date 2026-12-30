# Omnibus - WordPress Plugin

This plugin keeps your shop compliant with the EU Omnibus Directive (2019/2161), which requires showing the lowest price from the last 30 days during a sale. It works with WooCommerce, Easy Digital Downloads, LearnPress, Tutor LMS (with WooCommerce) and YITH WooCommerce Product Bundles.

The plugin saves every price change automatically in a dedicated, indexed database table and displays the lowest price wherever the customer sees a price. Multi-currency price history is available in the Pro version.

Read more about [Directive 2019/2161](https://eur-lex.europa.eu/eli/dir/2019/2161/oj).

## What's new in 4.0?

The full list lives in [CHANGELOG.md](CHANGELOG.md). The headline changes:

- A dedicated price log table replaces the v3 postmeta storage, so lookups are fast and postmeta stays clean.
- The price log is seeded on install, so existing products get a baseline lowest price immediately.
- The price log modal: a "Price log" node in the admin bar opens the full history of a product, rendered client-side from a JSON endpoint.
- A weekly maintenance task applies the configured retention period and removes orphaned entries.
- Older (v3) price logs are migrated into the new storage automatically.

## Installation

### Standard installation (from WP repository)

This plugin is available in the WordPress repository [Omnibus: show the lowest price in your shop](https://wordpress.org/plugins/omnibus/) for free, so you can find it there.

You can also find it in your existing WordPress installation (WPA > Plugins > Add new > Search).

### GitHub release version

Please click [Releases](https://github.com/iworks/omnibus/releases) and download the selected version.

### Development version (from GitHub)

Clone this repository:
```
git clone git@github.com:iworks/omnibus.git
```

It is ready to use.

## How does it work?

The plugin logs every price change in the `wp_iworks_omnibus` table: one row per logged price, with the product ID, the regular price, the sale price and the timestamp. When a promotion ends and the price returns to the regular level, that return is logged too, so the next promotion gets a correct baseline.

The lowest price shown to the customer is computed from this log over the last 30 days (or the configured range), and the product edit view shows two additional fields: the lowest price and its effective date.

On the front end, on a single product page and product listings page, just under the product price, your visitors will see the lowest price in the 30 days before promotion:

![Single Product Page screenshot](https://ps.w.org/omnibus/assets/screenshot-1.png?rev=2840826)

### Migration from v3

The plugin migrates older (v3) price logs from postmeta into the new table automatically. The migration status and the tool page live under Tools > Omnibus: Data Migration. The free version logs prices in the shop's base currency; a separate price history for every currency is handled by the [Pro version](https://premium.iworks.pl/product/omnibus-pro/).

### ⚠️ Migration test — test site only

The repository ships a special integration test:

```
bun run test-migration
```

**Warning:** this is *not* a unit test. It runs against the live WordPress installation of the working directory and it **destroys the site data**: it wipes **all products, product variations and price logs**, truncates the `wp_iworks_omnibus` table, resets the migration status option, then seeds synthetic v3 price history and runs the real v4 migration.

**Run it only on a disposable test site** (e.g. a local `wp-env`/Playground instance or a dedicated dev database). Never run it on a production or staging site with real data — there is no backup, no confirmation prompt and no way to restore your content afterwards. The test restores only its own generated demo data (via `bun run generate`), not your original products.

### Shortcode

If you want to display the lowest product price in another place than the default, you can use the shortcode `omnibus_price_message`. A few examples:

Display the lowest price message on the WooCommerce single product page (without passing the product ID as an argument), currency symbol attached:
```
[omnibus_price_message]
```

will show:
```
Previous lowest price: $18.00.
```

Display the lowest price of the other WooCommerce product, along with the currency symbol:

The product with ID 11 had the lowest price:
```
[omnibus_price_message id="11"]
```

### Action

You can also use action for the WooCommerce product:
```
<?php
do_action( 'iworks_omnibus_wc_lowest_price_message' );
?>
```

For any WooCommerce product:
`
do_action( 'iworks_omnibus_wc_lowest_price_message', $product_ID );
`

### Price log modal

On every product single page (front end and the wp-admin edit screen) logged-in administrators get a **"Price log"** node in the admin bar. Clicking it opens a modal with the full price history of the product: regular and sale prices, dates, currencies and sources, rendered from the log data served by an AJAX endpoint. The Debug Bar panel, if installed, shows the same read-only history.

### Wrong price (Pro)

A mistaken price (a typo, a broken import) would poison the lowest price calculation forever. The Pro version lets administrators mark a log entry as a *wrong price* directly from the price log modal: the entry stays in the history with an audit trail (who, when and why), is struck through in the log, but is skipped by the lowest price lookup. The change is reversible at any time. In the free version clicking the toggle shows a notice that this ability is available in the [Pro version](https://premium.iworks.pl/product/omnibus-pro/).
