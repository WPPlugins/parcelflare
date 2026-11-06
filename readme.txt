=== Parcelflare – Order Sync for Click & Drop ===
Contributors: parcelflare
Tags: woocommerce, shipping, order sync, fulfilment, shipping labels
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 0.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Orders sent to Click & Drop automatically, and a flare goes up if one fails.

== Description ==

Parcelflare pushes your WooCommerce orders into your Royal Mail Click & Drop account using the official Click & Drop API, so you can print labels without copying addresses by hand.

**Features**

* Automatic sync when an order reaches the statuses you choose (default: Processing).
* Background queue (Action Scheduler) with automatic retries and exponential back-off, honouring API rate limits. You choose how many attempts to make.
* Duplicate protection: an order is never created twice in Click & Drop, even after timeouts.
* Email digest and admin notice when an order fails to sync, with a one-click retry.
* Sync log page with filtering, search and CSV export. You choose how long to keep it, or keep it forever.
* Health check every 6 hours: warns you if the API key stops working and sends any recent order that was missed.
* Default parcel weight for products with no weight, and a 30 kg per-parcel safety check.
* International orders: customs line items, HS codes, country of origin and IOSS for EU destinations.
* Map WooCommerce shipping methods to Click & Drop service codes.
* Manual "Send to Click & Drop" order action and bulk action.
* Works with High-Performance Order Storage (HPOS) and legacy order storage.

All of the above is free, with no limits; you only need your own Click & Drop API key. A separate add-on from the author, Parcelflare Pro, adds tracking numbers written back to orders and is not needed for anything described here.

Royal Mail and Click & Drop are trademarks of Royal Mail Group Ltd. Parcelflare is an independent product and is not affiliated with, endorsed by or sponsored by Royal Mail Group Ltd.

== External services ==

This plugin connects to the Royal Mail Click & Drop API (https://api.parcel.royalmail.com/api/v1) to create orders in your Click & Drop account and to check your API key (when you press "Test connection", and every 6 hours while the health check is on).

* What is sent: the order number, date, customer name, shipping (and billing) address, email address and phone number if present, order items (name, SKU, quantity, value, weight, customs data) and order totals.
* When: whenever an order reaches one of the trigger statuses you configure, or when you send it manually.
* The health check uses your API key to confirm it still works, and sends any recent order that should have been sent but was missed (the same order data as above). It can be turned off on the settings page.
* Data is only sent once you have entered your own Click & Drop API key and enabled sync.

Royal Mail Click & Drop terms: https://www.royalmail.com/terms-and-conditions
Royal Mail privacy notice: https://www.royalmail.com/privacy-notice

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate this plugin.
3. In Click & Drop, go to Settings > Integrations, add a "Click & Drop API" integration and copy the API key.
4. In WordPress go to WooCommerce > Parcelflare, paste the key, press "Test connection", then tick "Enable sync".

== Frequently Asked Questions ==

= Do I need a Click & Drop account? =

Yes. Click & Drop is free to use with a Royal Mail account; you pay Royal Mail for postage as usual.

= What happens if Click & Drop is down? =

The order stays in the queue and is retried automatically with increasing delays. If it still fails you get an email and an admin notice with a retry button.

= Will an order ever be sent twice? =

The plugin stores the Click & Drop order identifier on the WooCommerce order and, after any uncertain failure such as a timeout, checks Click & Drop for the order reference before re-sending.

= How many times is a failed order retried? =

10 times by default, with the wait between attempts growing from about 2 minutes to at most 6 hours. Change "Retry attempts" under WooCommerce > Parcelflare to any number you like. Problems that retrying cannot fix, such as a rejected address, are flagged straight away instead.

= How long is the sync log kept? =

90 days by default. Change "Keep log for (days)" to any number, or 0 to keep it forever. Use "Export log (CSV)" on the Sync log tab to download it.

= What about products without a weight? =

Set a default item weight on the settings page. Orders over 30 kg are flagged rather than sent.

== Screenshots ==

1. Settings: connection status, API key, which order statuses are sent to Click & Drop, and parcel weights.
2. Alerts, log retention and the Reliability section, with retry attempts and the 6-hourly health check.
3. Sync log with filters, search, one-click retry and CSV export.
4. The sync log exported as a CSV file.
5. Orders list with the Click & Drop sync status column.
6. Order screen with the Click & Drop box, showing an order that was sent after an automatic retry.

== Upgrade Notice ==

= 0.1.1 =
Retry attempts and log retention are now settings with no upper limit. Adds CSV export of the sync log and a health check.

== Changelog ==

= 0.1.1 =
* Retry attempts and log retention are now settings with no upper limit (log can be kept forever).
* Added CSV export of the sync log.
* Added a health check that detects a rejected API key and sends recent orders that were missed.
* The setup reminder now appears only on the Dashboard, Plugins and WooCommerce screens and can be dismissed.
* Corrected menu name in messages (WooCommerce > Parcelflare).
* Deleting or trashing an order now clears its failure alert.

= 0.1.0 =
* First release.
