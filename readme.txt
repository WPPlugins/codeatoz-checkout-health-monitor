=== CodeAtoZ Checkout Health Monitor ===
Contributors: codeatoz
Tags: woocommerce, checkout, monitoring, alerts, orders
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Know when your WooCommerce store stops taking orders. One clear health status, email alerts, and what changed just before.

== Description ==

A checkout can break without anyone noticing. A plugin update, a payment setting or a security rule can stop orders while your home page looks fine.

Checkout Health Monitor checks your store every hour and gives you one clear answer: **Healthy**, **Needs attention** or **Problem**. When something breaks, it tells you what is wrong, what to do, and what changed shortly before.

There is no account to create, and everything runs on your own site.

= What it checks =

* **Orders are coming in.** It learns your normal order pace and tells you when orders stop for unusually long.
* **Payments are going through.** It notices when one payment method starts failing for several shoppers.
* **Cart and checkout pages** load for shoppers.
* **Adding to the cart** works for a guest, with a real product.
* **Payment methods** are really offered to a guest who is ready to pay.
* **Delivery options** appear for an address in your own country.
* **Your store is open** and uses a secure connection.

= Alerts without noise =

You get one email when a problem starts and one when it is fixed. New faults are checked a second time before you are emailed. A few failed payments, quiet nights and slow weekends are treated as normal.

= What changed? =

The Activity screen lists problems next to plugin and theme updates, payment and delivery changes, and edits to your cart and checkout pages. A change shown before a problem may or may not be the cause, but it is a good place to start. Only names are recorded, never the values of your settings.

= What it cannot do =

The checks stop before payment. They never place an order or charge anyone, so they cannot prove that a real card payment works. Place a real test order after big changes. The plugin also cannot email you when your whole site is offline.

= For developers =

Under Settings → Advanced tools you will find a detailed settings scan, scan history with JSON and CSV downloads, an in-memory cart calculation, and a Test Mode with mock orders for staging sites.

WP-CLI commands for the settings scan and test orders:

* `wp cazchm health` prints a settings scan without saving it.
* `wp cazchm run` runs a settings scan and saves it.
* `wp cazchm list` prints recent saved scans.
* `wp cazchm cleanup --dry-run --user=<id>` previews test orders that can be removed.

Store managers can read the same scans through the REST API under `cazchm/v1`. These commands and routes do not return the Healthy or Problem status.

= Privacy =

The plugin sends nothing to outside services. To check your store, your server visits your own cart, checkout and WooCommerce cart API as a guest. If you use live shipping rates, your shipping plugin may ask its carrier for a price, just as it does for a shopper. These visits identify themselves as "CheckoutHealthMonitor".

To tell one shopper retrying from several shoppers, it compares the billing email or IP address of failed orders in memory and does not save them. It saves check results, times, order counts, and names of changed plugins and settings. Alert emails contain no customer details.

== Installation ==

1. Install and activate WooCommerce 9.0 or later.
2. Install and activate this plugin.
3. Open Checkout Health and choose **Start monitoring**. This checks your store now, repeats the check every hour and turns on email alerts.
4. Open Checkout Health → Settings and choose **Save and send a test email** to make sure alerts reach you.

== Frequently Asked Questions ==

= Does it create orders? =

No. Monitoring puts a product in a temporary guest cart and removes it again. Mock orders exist only in the optional Test Mode, which an administrator must turn on.

= Will it slow down my store? =

The checks run in the background once an hour and do not run while shoppers load your pages.

= When does it tell me that orders have stopped? =

When there has been no order for at least 2 hours, and you normally get about 5 or more orders in the same hours of the week. Only orders placed by shoppers at the checkout count.

= When does it tell me that payments are failing? =

When, within 24 hours, one payment method has at least 3 failed orders from at least 2 shoppers, at least half of its orders fail, and that is well above normal for your store.

= Which problems are emailed? =

Only a "Problem", when it starts and when it is solved. "Needs attention" is shown on the Health screen. Choosing **Check now** never sends email.

= Why does it say it is still learning? =

It needs about two weeks of orders before it can judge whether a quiet period is unusual. Stores with only a few orders a week may not get this alert, but every other check works from the first day.

= It says my server could not visit its own store. What does that mean? =

Your host or firewall blocks requests from your site to itself. Shoppers may not be affected, but the plugin cannot see what they see. Ask your host to allow "loopback requests".

= My shoppers must sign in before they can buy. Does it still help? =

Partly. The page checks, failed payments and the order pace still work. The cart, payment method and delivery checks act as a guest, so they are skipped when guests cannot buy.

= Who can change the settings? =

Shop managers can use the plugin and choose how often it checks. Only site administrators can change email alerts and saved data.

= The checks run late. Why? =

WordPress runs background tasks when someone visits your site. On a very quiet site, ask your host to set up a real cron job.

= What happens to my data when I delete the plugin? =

It is kept, unless you first tick **Delete this plugin's history and settings when I delete the plugin** in Settings.

= I did not get an email. =

Choose **Save and send a test email** in Settings. If it does not arrive, check your spam folder and your site's email setup.

= Does it work with the block checkout and the classic checkout? =

Yes, both. It also works with WooCommerce High-Performance Order Storage.

== Screenshots ==

1. One clear answer: your store is healthy, and what was checked.
2. When something breaks: what is wrong, what to do, and what changed shortly before.
3. One click starts monitoring.
4. Activity shows problems next to the changes made before them.
5. Settings for checks, email alerts and saved data.

== Changelog ==

= 1.0.0 =
* Added hourly monitoring of orders, failed payments, pages, cart, payment methods and delivery options.
* Added one clear health status with what to do and what changed shortly before.
* Added one-click setup, a choice of alert address, and a test email.
* Added payment, delivery and checkout page changes to the activity list.
* Reduced the menu to Health, Activity and Settings, with detailed tools under Settings.
* Fixed the Store API check, which could not finish in the WordPress admin.
* Fixed mock orders in Test Mode for the block checkout on recent WooCommerce versions.

= 0.23.0 =
* Added one-click Checkout Test Mode setup with automatic private fixture preparation.
* Made the isolated in-memory cart calculation available without environment configuration.
* Consolidated checkout tools under one responsive Checkout Health admin menu.
* Added clearer integration-risk guidance and retained verified cleanup access when Test Mode is disabled.

= 0.20.0 =
* Added a manual same-site page probe for response status, timings and cache hints.

= 0.19.1 =
* Made scrollable changes and test order tables accessible to keyboard users.

= 0.19.0 =
* Added diagnostic history filters, run details, and a local support bundle preview and export.

= 0.18.0 =
* Added local store visibility, cookie domain, required billing field and tax configuration checks.

= 0.17.0 =
* Added staging WP-CLI cleanup previews and confirmed removal by run UUID.

= 0.16.0 =
* Added optional guided setup and a dashboard for diagnostic outcomes, queue status, and the store environment.

= 0.15.0 =
* Added authenticated, versioned REST routes for checkout diagnostics and history.

= 0.14.0 =
* Added configurable history retention, CSV export, and explicit uninstall cleanup preferences.

= 0.13.0 =
* Added replay-resistant partial and full mock refund records for owned native test checkouts.

= 0.12.0 =
* Added a private checkout change history with redacted setting names and component identifiers.

= 0.11.0 =
* Added guarded native Store API and Blocks mock checkout with verified draft ownership.

= 0.10.0 =
* Added the dedicated staging tester and guarded Classic mock checkout.

= 0.9.0 =
* Added a staging order storage simulation, ownership ledger and confirmed test order cleanup.

= 0.8.0 =
* Added a staging-only private virtual fixture with ownership-checked removal.

= 0.7.0 =
* Added opt-in checkout page configuration failure and recovery emails.

= 0.6.0 =
* Added a shared admin screen registration method for extensions.

= 0.5.0 =
* Added opt-in hourly and daily diagnostic scans through Action Scheduler.

= 0.4.0 =
* Added local diagnostic history, JSON export, and WP-CLI commands.

= 0.3.0 =
* Added the staging and local cart calculation for a virtual fixture.

= 0.2.0 =
* Added a read-only diagnostic scan with remediation guidance.

= 0.1.0 =
* Added the environment overview and dependency checks.
