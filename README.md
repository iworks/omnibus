# Omnibus - WordPress Plugin

This plugin allows your WooCommerce shop to be compliant with the Directive of the European Parliament and of the Council (EU) 2019/2161 of November 27, 2019, known as the "Omnibus Directive".

This plugin saves the current price and stores it at least for 30 days.

This plugin adds two additional fields in the product edit view – for the lowest price and the effective date.

This information is displayed on the product page.

Read more about [Directive 2019/2161](https://eur-lex.europa.eu/eli/dir/2019/2161/oj).

## Installation

### Standard installation (from WP repository)

This plugin is available in the WordPress repository [Omnibus — show the lowest price](https://wordpress.org/plugins/omnibus/) for free, so you can find it there.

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

This plugin logs prior prices in the custom field `_iwo_price_lowest`. Every time you update your product, the price will be stored in the log (if it differs from the last stored price).

### ⚠️ Migration test — test site only

The repository ships a special integration test:

```
bun run test-migration
```

**Warning:** this is *not* a unit test. It runs against the live WordPress installation of the working directory and it **destroys the site data**: it wipes **all products, product variations and price logs**, truncates the `wp_iworks_omnibus` table, resets the migration status option, then seeds synthetic v3 price history and runs the real v4 migration.

**Run it only on a disposable test site** (e.g. a local `wp-env`/Playground instance or a dedicated dev database). Never run it on a production or staging site with real data — there is no backup, no confirmation prompt and no way to restore your content afterwards. The test restores only its own generated demo data (via `bun run generate`), not your original products.

On the `_iwo_last_price_drop_timestamp` plugin, it store a time when the last price was lowered.

On the front end, on a single product page and product listings page, just under the product price, your visitors will see the lowest price in the 30 days before promotion:

![Single Product Page screenshot](https://ps.w.org/omnibus/assets/screenshot-1.png?rev=2840826)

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

On every product single page (front end and the wp-admin edit screen) logged-in administrators get a vivid **"Price log"** node in the admin bar. Clicking it opens a modal with the full price history of the product — regular and sale prices, dates, currencies, sources — rendered from the log data served by an AJAX endpoint. The Debug Bar panel, if installed, shows the same read-only history.

### Wrong price (Pro)

A mistaken price (a typo, a broken import) would poison the lowest price calculation forever. The Pro version lets administrators mark a log entry as a *wrong price* directly from the price log modal: the entry stays in the history with an audit trail (who, when and why), is struck through in the log, but is skipped by the lowest price lookup. The change is reversible at any time. In the free version clicking the toggle shows a polite notice that this ability is available in the [Pro version](https://premium.iworks.pl/product/omnibus-pro/).
