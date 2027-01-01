=== PLUGIN_TITLE ===
Contributors: iworks
Donate link: https://ko-fi.com/iworks?utm_source=omnibus&utm_medium=readme-donate
Tags: WooCommerce, omnibus, price, shop, e-commerce
Requires at least: PLUGIN_REQUIRES_WORDPRESS
Tested up to: PLUGIN_TESTED_WORDPRESS
Stable tag: PLUGIN_VERSION
Requires PHP: PLUGIN_REQUIRES_PHP
License: GPLv3 or later

PLUGIN_TAGLINE

== Description ==

Keeps your shop compliant with the EU Omnibus Directive (2019/2161), which requires showing the lowest price from the last 30 days during a sale.

This plugin:

* Saves every price change automatically in a dedicated, indexed database table, with one row per currency, so lookups stay fast.
* Displays the lowest price from the last 30 days (or your own range) wherever the customer sees a price: the product page (10 available positions), shop and category archives, the cart, or anywhere via the `[omnibus_price_message]` shortcode.
* Adds two additional fields in the product or course edit view: the lowest price and the effective date.
* Works with simple products, variations (each variant has its own history), grouped and external products.
* Logs prices in the shop's base currency and, with the Pro version, keeps a separate price history for every currency, including WPML Multi-Currency manual prices, converted prices and estimated-price notes.
* Sends the message in the theme's price styling and allows full control over the message template via options and filters.
* Integrates with the Debug Bar plugin: full price history and currency information right on the product screen.
* Migrates older (v3) price logs into the new storage automatically.
* Cleans up old log entries automatically after a configurable number of days.

Supported plugins:

* **[WooCommerce](https://wordpress.org/plugins/woocommerce/)**
* [Easy Digital Downloads](https://wordpress.org/plugins/easy-digital-downloads/)
* [LearnPress](https://wordpress.org/plugins/learnpress/)
* [Tutor LMS](https://wordpress.org/plugins/tutor/) with WooCommerce
* [YITH WooCommerce Product Bundles](https://wordpress.org/plugins/yith-woocommerce-product-bundles/)
* [Debug Bar](https://wordpress.org/plugins/debug-bar/)

= Pro version =

The Pro flavor adds multi-currency price history (WPML Multi-Currency support, one log per currency, manual prices per currency), the iWorks License Gate client and a *Settings → iWorks Licenses* screen for license keys, with license-gated updates from [premium.iworks.pl](https://premium.iworks.pl/). It also enables the **wrong price** feature: marking a price log entry as a wrong price and excluding it from the lowest price calculation (see *Price log modal* below).

= Price log modal =

On every product single page (front end and the wp-admin edit screen) logged-in administrators get a **"Price log"** node in the admin bar. Clicking it opens a modal with the full price history of the product — regular and sale prices, dates, currencies, sources — rendered from the log data. The Debug Bar panel, if installed, shows the same read-only history.

The free version tracks the shop's base currency only. A separate price history for every currency is handled by the [Pro version](https://premium.iworks.pl/product/omnibus-pro/).

= Wrong price (Pro) =

A mistaken price (a typo, a broken import) would poison the lowest price calculation forever. The Pro version lets administrators mark a log entry as a *wrong price* directly from the price log modal: the entry stays in the history with an audit trail (who, when and why), is struck through in the log, but is skipped by the lowest price lookup. The change is reversible at any time. In the free version clicking the toggle shows a polite notice that this ability is available in the [Pro version](https://premium.iworks.pl/product/omnibus-pro/).

= Directive (EU) 2019/2161 of the European Parliament =

> Article 6a
> 1. Any announcement of a price reduction shall indicate the prior price applied by the trader for a determined period of time prior to the application of the price reduction.
> 2. The prior price means the lowest price applied by the trader during a period of time not shorter than 30 days prior to the application of the price reduction.

Read more: [Directive 2019/2161](https://eur-lex.europa.eu/eli/dir/2019/2161/oj).

= See room for improvement? =

Great! There are several ways you can get involved to help make PLUGIN_TITLE better:

1. **Report Bugs:** If you find a bug, error or other problem, please report it! You can do this by [creating a new topic](https://wordpress.org/support/plugin/omnibus/) in the plugin forum. Once a developer can verify the bug by reproducing it, they will create an official bug report in [GitHub](PLUGIN_GITHUB_WEBSITE) where the bug will be worked on.
2. **Suggest New Features:** Have an awesome idea? Please share it! Simply [create a new topic](https://wordpress.org/support/plugin/omnibus/) in the plugin forum to express your thoughts on why the feature should be included and get a discussion going around your idea.
3. **Issue Pull Requests:** If you're a developer, the easiest way to get involved is to help out on [issues already reported](PLUGIN_GITHUB_WEBSITE/issues) in GitHub. Be sure to check out the [contributing guide](PLUGIN_GITHUB_WEBSITE/blob/master/contributing.md) for developers.

Thank you for wanting to make PLUGIN_TITLE better for everyone!

== Installation ==

There are 3 ways to install this plugin:

= 1. The super-easy way =

1. Navigate to WPA > the Plugins and click the `Add New` button.
1. Search for `PLUGIN_TITLE`.
1. Click to install.
1. Activate the plugin.
1. WooCommerce: Check the configuration by going to WPA > WooCommerce > Settings > Omnibus.
1. LearnPress: Check the configuration by going to WPA > LearnPress > Settings > Courses > Omnibus Directive Settings.

= 2. The easy way =

1. Download the plugin (.zip file) on the right column of this page.
1. Navigate to WPA > the Plugins and click the `Add New` button.
1. Select the button `Upload Plugin`.
1. Upload the .zip file you just downloaded.
1. Activate the plugin.
1. WooCommerce: Check the configuration by going to WPA > WooCommerce > Settings > Omnibus.
1. LearnPress: Check the configuration by going to WPA > LearnPress > Settings > Courses > Omnibus Directive Settings.

= 3. The old and reliable way (FTP) =

1. Upload the `omnibus` folder to the `/wp-content/plugins/` directory.
1. Activate the plugin through the 'Plugins' menu in WordPress.
1. WooCommerce: Check the configuration by going to WPA > WooCommerce > Settings > Omnibus.
1. LearnPress: Check the configuration by going to WPA > LearnPress > Settings > Courses > Omnibus Directive Settings.

== Frequently Asked Questions ==

= How can I display the Omnibus message anywhere? =

You can use the `omnibus_price_message` shortcode:

Just edit your product and insert it into the content:

`
[omnibus_price_message]
`

If you need the Omnibus message outside of a product, you have to add the `id` param with the product ID.

`
[omnibus_price_message id="example-id"]
`

= How can I use an action to display the Omnibus message anywhere? =

Use the `iworks_omnibus_wc_lowest_price_message` action with the product ID or on a single product page.

For a single product:
`
do_action( 'iworks_omnibus_wc_lowest_price_message' );
`

For any WooCommerce product:
`
do_action( 'iworks_omnibus_wc_lowest_price_message', $product_ID );
`

= I have a problem with the plugin, or I want to suggest a feature. Where can I do this? =

You can do it on [Support Threads](https://wordpress.org/support/plugin/omnibus/#new-topic-0), but please add your ticket to [Github Issues](PLUGIN_GITHUB_WEBSITE/issues).


= How can I avoid saving the price log? =

When you want to skip saving a price during the insert or update product, you can use `iworks_omnibus_add_price_log_skip` filter to avoid price logging.

`
<?php
add_filter( 'iworks_omnibus_add_price_log_skip', '__return_false' );
?>
`

= How can I get lowest price log data? =

You should use `iworks_omnibus_wc_get_lowest_price` filter to get array.

On single product page, without product ID:
`
<?php
$lowest_price_log = apply_filters( 'iworks_omnibus_wc_get_lowest_price', array() );
?>
`
Anywhere with the product ID:
`
<?php
$lowest_price_log = apply_filters( 'iworks_omnibus_wc_get_lowest_price', array(), $product_ID );
?>
`

= How can I strip HTML from a shortcode message? =

Please set the "strip_tags" parameter to "yes":
`
[omnibus_price_message strip_tags="yes"]
`

= How can I use my own template in the shortcode message? =

Please add `template` param with needed format:
`
[omnibus_price_message template="This is price: {price}!"]
`

= How can I remove all this plugin related data? =

To remove all data saved by this plugin, you should use the SQL command.

Warning: This operation can be undone.

Please be sure you have the database backup before you try to use the command below:

`
delete from {$wpdb->postmeta} where meta_key in (
    '_iwo_price_lowest_is_short',
    '_iwo_last_price_drop_timestamp',
    '_iwo_price_last_change',
    '_iwo_price_lowest'
);
`

= What is the minimum WooCommerce version required? =

The minimum WooCommerce version required is 5.5.0.

== Screenshots ==

1. A simple WooCommerce product on the shop page with the lowest price in 30 days message.
1. A simple WooCommerce product in the admin panel with the Omnibus Price fields (price and date).
1. A variable WooCommerce product on the shop page with the lowest price in 30 days message.
1. A variable product on the shop page — after choosing a variation, the message shows that variation's lowest price.
1. A product variation in the admin panel with the Omnibus Price fields (price and date).
1. A Tutor LMS course on the site with the price and the lowest price in 30 days.
1. A LearnPress course on the site with the lowest price in 30 days message.
1. A YITH WooCommerce Bundle on the site with the lowest price message for a bundled product.
1. The plugin settings in WooCommerce — the "Display Price" screen: when and where to show the price, taxes, product types.
1. The plugin settings — the "Where on site" screen: message display places (product page, shop, cart, loops, taxonomies).
1. The plugin settings — the "Messages" screen: no previous price behavior, short term products, custom messages.
1. The plugin settings — the "Admin Dashboard" screen: product list and edit screen display, message opt-out, number of days.

== Changelog ==

Project maintained on github at [iworks/omnibus](PLUGIN_GITHUB_WEBSITE).

= 4.0.0 (2024-xx-xx) =
* A price log modal has been added: a vivid admin bar node on product single pages (front end and wp-admin) opens the price history, rendered client-side from a JSON endpoint.
* The wrong price feature has been added (Pro): a mistaken price entry can be excluded from the lowest price calculation with an audit trail (who, when, why) and is reversible; the free version shows a polite notice that this ability is available in the Pro version.
* The price log is now seeded on install: existing products get an initial entry dated with the product's last save, so the lowest price has a baseline immediately.
* The price log modal in the free version shows the 10 most recent entries per currency; older history is available in the Pro version.
* The free version now shows an "update to Pro" notice one month after activation.
* The lowest price now also counts a price that was still in effect when the 30-day window started, even if its entry is older than the window.
* An earlier, completed promotion at the same price as the current one now counts as the lowest price; only the ongoing promotion is excluded.
* Changing the regular price in the middle of a promotion no longer changes the reported lowest price: the window counts from the promotion start.
* The end of a scheduled promotion is now recorded: the return to the regular price gets its own log entry, so the next promotion, even at the same price, is logged too.
* The price log is deleted when a product is permanently deleted; trashed products keep their history and can be published again with the Omnibus data intact.
* A weekly maintenance task removes entries of the configured retention period ("Delete Log Items") and clears orphaned entries of products that no longer exist.
* The product edit "Date" field shows the real date of the lowest price from the log instead of the current date.
* The Omnibus message `{when}` and `{timestamp}` placeholders are now replaced with the date of the lowest price.
* The Advanced settings page saves correctly again.
* A dedicated price log table has been added to increase performance and stability.
* Display Omnibus with or without tax has been removed.
* Missing Omnibus message for variable product with only one variant has been fixed. [#27](https://github.com/iworks/omnibus/issues/27). Props for [pmaroszek](https://wordpress.org/support/users/pmaroszek/).
* Removed the option to show the omnibus price for the variant product.
* The ability to auto clear older prices has been added. [#23](https://github.com/iworks/omnibus/issues/23).
* The [iWorks Rate](https://github.com/iworks/iworks-rate) module is now version 2.4.0. The first anniversary notice now appears after one year of usage. The code froze the anniversary day counter at the first registration, so the notice never appeared.
* The LearnPress and Uncaught Error after update has been fixed. [#34](https://github.com/iworks/omnibus/issues/34). Props for [Michał Kowalik](https://wordpress.org/support/users/klapaucius4/).
* The LearnPress Omnibus configuration has been improved.
* The `load_plugin_textdomain()` function call has been fixed.
* The proper message has been added when product was free. [#3](https://github.com/iworks/omnibus/issues/3). Props for [md-hs-io](https://github.com/md-hs-io).
* The date scope for Omnibus Directive has been fixed. [#30](https://github.com/iworks/omnibus/issues/30). Props for [tomaszaleksandrzakom](https://github.com/tomaszaleksandrzak).
* The price history is now logged in the shop's base currency, even when a multi-currency plugin converts prices for the visitor. [#50](https://github.com/iworks/omnibus/pull/50). Props for [ignacyhologa](https://github.com/ignacyhologa).
* The Omnibus price history is no longer logged during purchases, stock updates and other product saves that do not change the price. [#52](https://github.com/iworks/omnibus/pull/52). Props for [damadorPL](https://github.com/damadorPL).
* The price log has been registered as internal storage - it no longer generates frontend rewrite rules and is no longer detected by multilingual plugins. [#46](https://github.com/iworks/omnibus/issues/46). Props for [ignacyhologa](https://github.com/ignacyhologa).
* The LearnPress integration has been hardened against empty course prices. [#36](https://github.com/iworks/omnibus/pull/36). Props for [cold2425](https://github.com/cold2425).
* The build system has been migrated from Grunt to Bun.
* A PHPUnit test suite and a GitHub Actions CI pipeline have been added.
* The Polish translation has been updated with the new strings (pending review).

= 3.0.3 (2024-08-09) =
* The omnibus price for variant in admin panel has been fixed.
* Error calling `wp_rand()` function has been fixed. Props for [mcdeth](https://wordpress.org/support/users/mcdeth/).

= 3.0.2 (2024-03-14) =
* The general omnibus price for variable products has been fixed. Props for [Bartek Konopka](https://wordpress.org/support/users/bartekkonopka/).
* The translators strings where been added.
* The function `date()` has been replaced by the function `gmdate()`.
* The output sanitization where been added.
* The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.1.9.

= 3.0.1 (2024-03-12) =
* The zero variant price has been fixed.

= 3.0.0 (2024-01-19) =
* A new way of logging changes - more efficient, faster, more flexible. Complete overhaul of the way changes are saved.
* A support for promotion schedule has been added.
* Price history chart has been added to [Debug Bar] panel.
* The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.1.8.

The changelog for versions 1.x and 2.x has been moved to [CHANGELOG.md](https://github.com/iworks/omnibus/blob/main/CHANGELOG.md).
== Upgrade Notice ==

= 2.5.0 =
* The ability to show the regular price as the last one available before the promotion was introduced. Check it on WordPress Admin -> WooCommerce -> Settings -> Omnibus -> Messages.

= 2.1.0 =

Better integration with the LearnPress plugin has been added.

= 2.0.0 =

The most important change is the correct implementation of the directive, which says that the last lowest price from 30 days after the activation of the promotion should be presented. This means that the price may be earlier than the last 30 days and may be higher than the current promotional price.

