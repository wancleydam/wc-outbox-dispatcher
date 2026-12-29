=== WC Outbox Dispatcher ===
Tags: woocommerce, webhooks, orders, retries, outbox
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Queue WooCommerce order events, send signed webhooks in the background and replay failed deliveries from the dashboard.

== Description ==

The plugin records order creation and status changes in a local MySQL queue. A scheduled worker or WP-CLI sends each saved event to the HTTPS receiver you configure. The receiver must verify the signature, deduplicate by store and idempotency key, and tolerate out-of-order events. An order creation event does not confirm payment.

Your receiver gets order identifiers, event metadata and the applicable order snapshot or status transition. Review the payload, retention policy and receiver permissions before enabling delivery. There is no preset destination. Configure a separate signing secret for each store.

Use a single site with WooCommerce 11.4.1 or later and a writable MySQL primary with InnoDB. The local test environment used MySQL 9.7.4. The queue and the WooCommerce order save are separate writes. Reconcile against the store to detect missing events.

== Installation ==

1. Back up your site and activate WooCommerce. Test on staging first.
2. Install and activate WC Outbox Dispatcher.
3. Define WC_OUTBOX_TARGET_URL and WC_OUTBOX_SIGNING_SECRET in wp-config.php before WordPress loads. Use a public HTTPS URL on port 443 without credentials, a query or a fragment. Use a secret generated from at least 32 random bytes.
4. Open WooCommerce > Outbox Dispatcher. Check the configuration, schedule and receiver before sending real orders.
5. Place a test order, change its status and verify that the receiver accepts the signed requests.

== Frequently Asked Questions ==

= How do I replay a failed event? =

Check the receiver for an existing result first. Resolve the failure, select the event under Dead letters and choose Requeue selected. Its idempotency key stays the same.

= What if the receiver is offline? =

The queue retains the saved event. Temporary failures use bounded retries. Inspect dead letters when attempts run out.

== Changelog ==

= 1.0.0 =
* Initial release with signed delivery, bounded retries, a queue dashboard and WP-CLI commands.
