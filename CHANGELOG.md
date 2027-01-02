# Changelog

All notable changes to this project are documented in this file.

Project maintained on GitHub at [iworks/omnibus](https://github.com/iworks/omnibus).

## 4.0.0 - 2024-xx-xx

- A dedicated price log table has been added to increase performance and stability.
- Display Omnibus with or without tax has been removed.
- Missing Omnibus message for variable product with only one variant has been fixed. [#27](https://github.com/iworks/omnibus/issues/27). Props for [pmaroszek](https://wordpress.org/support/users/pmaroszek/).
- Removed the option to show the omnibus price for the variant product.
- The ability to auto clear older prices has been added. [#23](https://github.com/iworks/omnibus/issues/23).
- The [iWorks Rate](https://github.com/iworks/iworks-rate) module is now version 2.4.0. The first anniversary notice now appears after one year of usage. The code froze the anniversary day counter at the first registration, so the notice never appeared.
- The LearnPress and Uncaught Error after update has been fixed. [#34](https://github.com/iworks/omnibus/issues/34). Props for [Michał Kowalik](https://wordpress.org/support/users/klapaucius4/).
- The LearnPress Omnibus configuration has been improved.
- The `load_plugin_textdomain()` function call has been fixed.
- The proper message has been added when product was free. [#3](https://github.com/iworks/omnibus/issues/3). Props for [md-hs-io](https://github.com/md-hs-io).
- The date scope for Omnibus Directive has been fixed. [#30](https://github.com/iworks/omnibus/issues/30). Props for [tomaszaleksandrzakom](https://github.com/tomaszaleksandrzak).
- The price history is now logged in the shop's base currency, even when a multi-currency plugin converts prices for the visitor. [#50](https://github.com/iworks/omnibus/pull/50). Props for [ignacyhologa](https://github.com/ignacyhologa).
- The Omnibus price history is no longer logged during purchases, stock updates and other product saves that do not change the price. [#52](https://github.com/iworks/omnibus/pull/52). Props for [damadorPL](https://github.com/damadorPL).
- The 30-day lowest-price window now counts from the promotion start, as declared, not from the age of the last log entry. A regular-price change made during an ongoing promotion no longer alters the reported result.
- A scheduled (future) promotion is no longer logged as if it were already running; when it starts, the reference price is available.
- The default of the "No Previous Price" option has been changed from "Display current sale price" to "Inform about it" - showing the sale price as the lowest price was misleading.
- Price changes of variations hidden by the "hide out of stock products" setting are now logged too.
- A literal percent sign in a custom message (e.g. "100% sure") no longer causes a fatal error on the product page.
- "Delete Omnibus data during uninstall" now really deletes during uninstall: the data is no longer wiped when the plugin is merely deactivated.
- The v3 to v4 migration documentation now states its known limitation: the legacy metas hold only one snapshot per product, so intermediate regular-price changes cannot be recovered.
- The price log has been registered as internal storage - it no longer generates frontend rewrite rules and is no longer detected by multilingual plugins. [#46](https://github.com/iworks/omnibus/issues/46). Props for [ignacyhologa](https://github.com/ignacyhologa).
- The LearnPress integration has been hardened against empty course prices. [#36](https://github.com/iworks/omnibus/pull/36). Props for [cold2425](https://github.com/cold2425).
- The build system has been migrated from Grunt to Bun.
- A PHPUnit test suite and a GitHub Actions CI pipeline have been added.
- The Polish translation has been updated with the new strings (pending review).
- A price log modal has been added: a vivid admin bar node on product single pages (front end and wp-admin) opens the price history, rendered client-side from a JSON endpoint.
- The wrong price feature has been added (Pro): a mistaken price entry can be excluded from the lowest price calculation with an audit trail (who, when, why) and is reversible; the free version shows a polite notice that this ability is available in the Pro version.
- The price log is now seeded on install: existing products get an initial entry dated with the product's last save, so the lowest price has a baseline immediately.
- The price log modal in the free version shows the 10 most recent entries per currency; older history is available in the Pro version.
- The free version now shows an "update to Pro" notice one month after activation.
- The lowest price now also counts a price that was still in effect when the 30-day window started, even if its entry is older than the window.
- An earlier, completed promotion at the same price as the current one now counts as the lowest price; only the ongoing promotion is excluded.
- Changing the regular price in the middle of a promotion no longer changes the reported lowest price: the window counts from the promotion start.
- The end of a scheduled promotion is now recorded: the return to the regular price gets its own log entry, so the next promotion, even at the same price, is logged too.
- The price log is deleted when a product is permanently deleted; trashed products keep their history and can be published again with the Omnibus data intact.
- A weekly maintenance task removes entries of the configured retention period ("Delete Log Items") and clears orphaned entries of products that no longer exist.
- The product edit "Date" field shows the real date of the lowest price from the log instead of the current date.
- The Omnibus message `{when}` and `{timestamp}` placeholders are now replaced with the date of the lowest price.
- The Advanced settings page saves correctly again.

## 3.0.5 - 2026-10-22

- The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.3.2.

## 3.0.4 - 2025-07-21

- The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.3.1.

## 3.0.3 - 2024-08-09

- The omnibus price for variant in admin panel has been fixed.
- Error calling `wp_rand()` function has been fixed. Props for [mcdeth](https://wordpress.org/support/users/mcdeth/).

## 3.0.2 - 2024-03-14

- The general omnibus price for variable products has been fixed. Props for [Bartek Konopka](https://wordpress.org/support/users/bartekkonopka/).
- The translators strings where been added.
- The function `date()` has been replaced by the function `gmdate()`.
- The output sanitization where been added.
- The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.1.9.

## 3.0.1 - 2024-03-12

- The zero variant price has been fixed.

## 3.0.0 - 2024-01-19

- A new way of logging changes - more efficient, faster, more flexible. Complete overhaul of the way changes are saved.
- A support for promotion schedule has been added.
- Price history chart has been added to [Debug Bar] panel.
- The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.1.8.

## 2.5.7 - 2024-01-16

- An extra check for the product has been added.

## 2.5.6 - 2024-01-16

- Issue with price display when tax rates are not defined has been fixed [#24](https://github.com/iworks/omnibus/issues/24). Props for [stalica](https://github.com/stalica).
- The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.1.7.

## 2.5.5 - 2024-01-10

- In some configurations with taxes, it was an issue to display the previous price with or without tax. Props for [Agata Wiatrowska](https://www.facebook.com/agatawiatr).

## 2.5.4 - 2024-01-09

- The unexpectedly growing database has been fixed. [#22](https://github.com/iworks/omnibus/issues/22). Props for [Karol](https://wordpress.org/support/users/lewshop/).

## 2.5.3 - 2024-01-05

- Fixed problem on quick edit screen. [#21](https://github.com/iworks/omnibus/issues/21). Props for [Igorjup](https://github.com/Igorjup).
- Names of integration classes has been changed.

## 2.5.2 - 2024-01-03

- Extra admin CSS has been improved.
- Handling "Short Term Products" has been fixed. Props for [Mychal](https://wordpress.org/support/users/mychal/).
- The action `iworks_omnibus/wc/save_price_history/action` has been added. It can be used to insert a price history change element.
- The option "I don't have this type of products" for "Short Term Products" has been added.
- The "Short Term Product" for variants has been added.

## 2.5.1 - 2024-01-02

- Checking before price comparison has been added. [#17](https://github.com/iworks/omnibus/issues/17). Props for [Niko Vittaniemi](https://wordpress.org/support/users/nikov/).
- The `data-iwo-product_id` for the price message has been added. [#14](https://github.com/iworks/omnibus/issues/14).
- The `data-iwo-variation_id` for the price message has been added. [#14](https://github.com/iworks/omnibus/issues/14).
- The function `check_ajax_referer()` has been added for checking expanded variant edits.
- The function `strip_tags()` has been replaced by the function `wp_strip_all_tags()`.
- The integration with the [Debug Bar] for variants has been improved.
- The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.1.6.

## 2.5.0 - 2023-11-19

- The ability to show the regular price as the last one available before the promotion was introduced.
- The check for function `get_current_screen()` has been added. Props for [mic22info](https://wordpress.org/support/users/mic22info/).
- The integration with the [Debug Bar] plugin has been added.

## 2.4.1 - 2023-11-09

- The critical error on product edit page has been removed.

## 2.4.0 - 2023-11-09

- Visibility of very old price has been fixed.
- Prices changes logging has been added.
- The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.1.3.

## 2.3.9 - 2023-06-22

- Proper handling of the `$content` param has been added to the `omnibus_price_message` shortcode.
- The data `date-iwo-diff-in-days` has been added.
- A warning during editing has been removed. Props for [slkaz](https://wordpress.org/support/users/slkaz/).

## 2.3.8 - 2023-06-14

- The product check added in version 2.3.5 has been removed.

## 2.3.7 - 2023-06-13

- The issue with missing Omnibus price has been fixed. Props for [Adrian](https://wordpress.org/support/users/cometto/).

## 2.3.6 - 2023-06-13

- The unnecessary extra argument from the `get_price()` function has been removed.

## 2.3.5 - 2023-06-12

- A full log of price changes has been added.
- An extra check for WooCommerce integration has been added to avoid critical errors when a shortcode is called with the wrong post type. Props for (wapozon11)[https://wordpress.org/support/users/wapozon11/].
- The critical error for old PHP has been fixed. Props for [mlodyno](https://github.com/mlodyno). [Issue #2](https://github.com/iworks/omnibus/issues/2).
- The deprecated `get_product` function has been updated with the `wc_get_product` function. Props for [kanlukasz](https://github.com/kanlukasz).
- The handling of products in the shortcode has been improved.
- The [iWorks Rate](https://github.com/iworks/iworks-rate) module has been updated to 2.1.2.
- The settings link on the plugins screen has been changed.
- The user ID has been added to the price log.
- Unnecessary use of the function `sprintf()` has been fixed. Props for [Aleksander Mirecki](https://geekroom.pl/).

## 2.3.4 - 2023-02-04

- Checking for the WooCommerce version has been added. The minimum WooCommerce version required is 5.5.0.

## 2.3.3 - 2023-02-03

- The fatal error on the options page has been fixed. Props for [nekodo88](https://wordpress.org/support/users/nekodo88/).

## 2.3.2 - 2023-01-27

- The `iworks_omnibus_add_price_log_data` filter has been added to allow for the modification of logged data.
- The `iworks_omnibus_wc_get_lowest_price` filter has been added to allow getting the lowest price log entry.
- The `strip_tags` param has been added to the `omnibus_price_message` to allow stripe HTML tags.
- The `template` param has been added to the `omnibus_price_message` to allow users to use their own message template.

## 2.3.1 - 2023-01-25

- An issue with the inform message when taxes are enabled has been fixed. Props for [Niko Vittaniemi](https://wordpress.org/support/users/nikov/).
- The `_iwo_price_last_change` custom field has been added.

## 2.3.0 - 2023-01-24

- The configuration for WooCommerce has been heavily remodeled.
- The plugin configuration has been moved from "WooCommerce/Settings/Products/Omnibus Directive" to "WooCommerce/Settings/Omnibus."
- The `iworks_omnibus_message_template` filter has been added to allow changing the message template.
- The `iworks_omnibus_add_price_log_skip` filter has been added to allow skip logging of prices.
- The short format for the admin products list page has been added.
- An issue with the shortcode ignoring configuration settings has been fixed. Props for [marktylczynski](https://wordpress.org/support/users/marktylczynski/).
- The integration with the "Tutor LMS" plugin has been improved.

## 2.2.3 - 2023-01-12

- To avoid incorrect filter calls without a second parameter, the `woocommerce_duplicate_product_exclude_meta` filter function now has a default value for the second parameter.
- Unquoted attribute values in HTML have been fixed. Props for [Michał](https://wordpress.org/support/users/mkrawczykowski/).

## 2.2.2 - 2023-01-10

- When browsing the products, the plugin will try to complete the data; if it is missing, it will save the current price with the date of the last modification of the product.
- The filter `orphan_replace` from the [Orphans](https://wordpress.org/plugins/sierotki/) plugins has been added to the price message.

## 2.2.1 - 2023-01-10

- An issue with ignoring taxes by price is replaced by a placeholder. Props for [Agniesz Kalukoszek](https://wordpress.org/support/users/agnieszkalukoszek/).

## 2.2.0 - 2023-01-09

- Placeholders: `{price}`, `{timestamp}`, `{days}` and `{when}` has been added to the price message.
- A few new message display positions have been added.
- An issue with saving the last price change has been fixed. It was saved only when the sale price was changed, not always when the price was changed. Props for [Rafał Bieleniewicz](https://wordpress.org/support/users/bielen2k/).

## 2.1.6 - 2023-01-08

- In order to reduce confusion, the default displayed data for a product in the admin panel that does not have a previous price saved has been changed.
- Resolved an issue with retrieving Omnibus price for variant. Props for [Mychal](https://wordpress.org/support/users/mychal/).
- The ability to toggle the Omnibus message when we do not have enough previous data available has been added. By default, it shows the current price.

## 2.1.5 - 2023-01-08

- Resolved an issue with retrieving Omnibus price for variants. Props for [Mychal](https://wordpress.org/support/users/mychal/).
- The ability to toggle the Omnibus message on WooCommerce Cart Page has been added. By default is hidden.
- The settings screen has been slightly improved.

## 2.1.4 - 2023-01-07

- Missing check for content has been fixed. Props for [kowaliix](https://wordpress.org/support/users/kowaliix/).
- Resolved an issue with retrieving Omnibus data for variants. Props for [Mychal](https://wordpress.org/support/users/mychal/).
- The action `omnibus/loaded` has been added. It is fired at the and of `plugins_loaded` action.
- The "do not show" option has been added for anybody who wants to use the action or the shortcode.

## 2.1.3 - 2023-01-05

- Fixed issue with getting ID. Props for [shamppi](https://wordpress.org/support/users/shamppi/).

## 2.1.2 - 2023-01-05

- Fixed typo.

## 2.1.1 - 2023-01-05

- The wrong default for the "Display only for the product on sale" field has been fixed. Props for [krzyszt](https://wordpress.org/support/users/krzyszt/).

## 2.1.0 - 2023-01-05

- Default values from the LearnPress configuration have been added.
- Exclude meta keys from WooCommerce product duplication has been added.
- The LearnPress plugin configuration has been added.
- The LearnPress plugin configuration has been removed from the WooCommerce configuration.
- The link to the LearnPress Omnibus configuration has been added to the plugin row actions.
- The link to the WooCommerce Omnibus configuration has been added to the plugin row actions.

## 2.0.2 - 2023-01-04

- Price-checking so as not to log it if it's not there has been added.
- The regular price is saved now when the on-sale price is empty.

## 2.0.1 - 2023-01-04

- Resolved a problem with empty prices in history.

## 2.0.0 - 2023-01-04

- Adequate implementation of Directive (EU) 2019/2161 - Article 6a.
- Custom tax-related messages have been removed.
- Data saving has been restricted to only published items.
- The `get_sale_price()` function has been used instead of `get_price()`.

## 1.2.6 - 2023-01-03

- Renamed the plugin "Omnibus — show the lowest price" instead of "Omnibus — Show the lowest price of a product."
- The ability to configure custom messages has been added.
- The options have been reordered.

## 1.2.5 - 2023-01-03

- The ability to handle product prices with or without taxes has been added.
- The ability to toggle the Omnibus message only for products on sale has been added. This is turned off by default.
- Two tax-related versions of the message have been added.

## 1.2.4 - 2023-01-02

- Clarified the meaning of the "Shop Page" setting.
- The ability to toggle the Omnibus message in any other place has been added. By default is hidden.
- The `is_main_query()` function check has been added to checking `is_single()`.

## 1.2.3 - 2023-01-02

- The ability to toggle the Omnibus message on any loop has been added. By default is hidden.
- The `omnibus_price_message` shortcode has been added.

## 1.2.2 - 2023-01-02

- A warning in the related products loop check has been fixed. Props for [pietrzyk25](https://wordpress.org/support/users/pietrzyk25/).
- If no data is available, displaying the current price as the lowest has been added.

## 1.2.1 - 2023-01-02

- Corrected a critical error that occurred while adding a new product. Props for [rask44](https://wordpress.org/support/users/rask44/).

## 1.2.0 - 2023-01-02

- Added support for the "Easy Digital Downloads" plugin.
- Renamed the plugin "Omnibus — Show the lowest price of a product" instead of "Omnibus."
- The `iworks_omnibus_days` filter has been added to the number of days amount.
- The `iworks_omnibus_integration_woocommerce_price_lowest` filter has been added.
- The `iworks_omnibus_message` filter has been added to the message.
- The `iworks_omnibus_show` filter has been added.
- The `iworks_omnibus_wc_lowest_price_message` action has been added to show the Omnibus message by product ID.
- The ability to toggle the Omnibus message on the taxonomy page has been added. By default is hidden.
- The ability to toggle the Omnibus message when the price was not changed has been added. By default is shown.

## 1.1.1 - 2022-12-31

- The ability to toggle the Omnibus message in related products has been added. By default is hidden.
- On the shop page, you can now toggle the Omnibus message. By default is hidden.
- Fixed a typo in the "Where to display" option.

## 1.1.0 - 2022-12-30

- Control over where Omnibus messages appear has been added. By default is after the price.
- Added the ability to toggle the Omnibus message when editing an admin product. By default is shown.
- Added the ability to toggle the Omnibus message on the admin products list. By default is shown.
- The ability to toggle the Omnibus message on a single product has been added. By default is shown.
- The ability to toggle the Omnibus message on variable products has been added. By default is shown.
- The ability to toggle the Omnibus message on the variant has been added. By default is shown.
- Added support for the "YITH WooCommerce Product Bundles" plugin.

## 1.0.1 - 2022-12-29

- Support for the "Tutor LMS" plugin has been added.
- Support for the "LearnPress" plugin has been added.

## 1.0.0 - 2022-12-29

- Support for the "WooCommerce" plugin has been added.
- Init.
