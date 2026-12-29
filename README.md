# WC Outbox Dispatcher

License: GPL-2.0-or-later  
License URI: https://www.gnu.org/licenses/gpl-2.0.html  
Stable tag: 1.0.0  
Requires at least: 7.2  
Tested up to: 7.2  
Requires PHP: 8.4  
Tags: woocommerce, webhooks, orders, retries, outbox

Queue WooCommerce order webhooks, deliver signed requests in the background, and replay failed deliveries from the store dashboard.

## Description

WC Outbox Dispatcher records order events in a MySQL queue for each WordPress site. A background worker sends each saved event to one HTTPS receiver. Checkout can continue without waiting for the receiver to respond.

The plugin captures two topics:

- `order.created` records an order when WooCommerce creates it. The snapshot may precede final checkout totals. Use a separate payment check before fulfillment.
- `order.status_changed` records the previous and new statuses. Repeated transitions get distinct event IDs.

Each request carries a timestamp, an HMAC-SHA256 signature, and an idempotency key. The receiver must verify the signature and handle repeat deliveries safely. See the [webhook and REST contract](docs/contract.md) for the exact fields and headers.

## Videos

- [Store Brief](https://newlinky.com/store-brief-plugin-wc-outbox-dispatcher) — Find a missing delivery, investigate a failure, and requeue an event.
- [Engineering Report](https://newlinky.com/engineering-report-plugin-wc-outbox-dispatcher) — Follow an event through the order hooks, database transactions, delivery worker, and receiver.

## Package contents

Extract the complete distribution once. For WordPress.org, submit only the installer listed below. Review [the local checks and naming warnings](docs/wordpress-review.md) first.

| Item | Purpose |
| --- | --- |
| `wc-outbox-dispatcher-1.0.0.zip` | Install this ZIP in WordPress. |
| `START-HERE.html` | Open the offline guide, annotated source, and test results in a browser. |
| `wc-outbox-dispatcher/` | Review the GitHub project, documentation, tests, and workflow. |
| `SHA256SUMS.txt` | Verify the files in the original distribution. |

Keep the development tree and test fixtures outside the public web directory. The runtime requires no Composer, Node.js, or build step on the host.

## Deployment profile

Version 1.0.0 was tested locally with 64-bit PHP 8.4, WordPress 7.2, WooCommerce 11.4.1, and MySQL Community Server 9.7.4 with InnoDB. The test suite covers both classic order storage and High-Performance Order Storage (HPOS).

Use a single WordPress site with a writable database primary. Use row-based replication if replication is enabled. Synchronize the clocks on the store and receiver, and provision an independent signing secret for each store.

Review the [local test results and limits](docs/validation.md) before deployment. Measure your own order volume, receiver latency, and queue recovery time before increasing traffic.

## Installation

1. Back up the site and activate WooCommerce. Start on a staging site with a separate receiver.
2. Prepare the [receiver](docs/contract.md) to save the store ID and idempotency key in the same transaction as the business change. A repeated request for a committed event should receive a successful response without repeating the change.
3. Configure a public HTTPS destination on port 443. Omit credentials, query parameters, and fragments from the URL. Restrict outbound traffic to the intended receiver.
4. Generate a secret from at least 32 random bytes. Store it in the hosting environment and provide the same value to PHP-FPM, WP-CLI, and the receiver.
5. Add the following definitions to `wp-config.php` before WordPress loads. Replace the example address with the actual endpoint.

   ```php
   define( 'WC_OUTBOX_TARGET_URL', 'https://erp.example.org/webhooks/orders' );
   define( 'WC_OUTBOX_SIGNING_SECRET', (string) getenv( 'WC_OUTBOX_SIGNING_SECRET' ) );
   ```

6. Go to **Plugins → Add Plugin → Upload Plugin**. Upload `wc-outbox-dispatcher-1.0.0.zip` and activate WC Outbox Dispatcher on the site.
7. Open **WooCommerce → Outbox Dispatcher**. Resolve any configuration warnings before accepting orders.

## Verify delivery

1. Check the [tables and indexes](docs/storage.md). Run `wp cron event list` and look for `wc_outbox_cron_tick`.
2. Run `wp wc-outbox stats` to inspect the queue.
3. Place a staging order and change its status. Run `wp wc-outbox run --batch=10`.
4. Confirm that the receiver verified the signatures for both topics. Compare the queue outcomes with the records in the receiving system.
5. Simulate a lost acknowledgment in staging. Confirm that a retry produces only one business effect.

For sustained traffic, supervise WP-CLI workers and monitor the age of the oldest pending event. See the [operations guide](docs/operations.md) for worker sizing, retention, and recovery.

## Recover a failed delivery

Open **WooCommerce → Outbox Dispatcher → Dead letters**. Search by order ID or event UUID, then inspect the attempt count, HTTP status, and error code.

Check whether the receiver already committed the change. Once you have resolved the cause, select the affected event and click **Requeue selected**. Refresh the dashboard and verify the result in both systems. Manual replay resets the attempt count and preserves the event body and idempotency key.

## Guarantees and limits

- **Capture.** WooCommerce saves the order and the plugin inserts the queue row in separate operations. A crash between them can leave a gap. Reconcile orders with receiver records independently.
- **Persistence.** A successful insert preserves the snapshot under normal InnoDB durability settings.
- **Delivery.** A lost acknowledgment can cause a repeat delivery. Parallel processing and retries can change delivery order. Receivers must deduplicate events and tolerate out-of-order transitions.
- **Retries.** Temporary failures can trigger up to eight attempts per cycle by default. A permanent failure can move an event to dead letters on the first attempt.
- **Configuration.** An invalid target disables capture. A missing or short signing secret pauses dispatch and leaves captured events pending. A worker quarantines a snapshot if its saved destination differs from the current target.
- **Deactivation.** Deactivation clears the schedule and preserves the tables and settings. Uninstalling does not automatically purge queue data.

## Project guide

- [WordPress submission review and outstanding warnings](docs/wordpress-review.md)
- [Architecture and database design](docs/storage.md)
- [Webhook protocol, REST API, and idempotency](docs/contract.md)
- [Operations, scaling, localization, and recovery](docs/operations.md)
- [Runtime review and design decisions](docs/audit.md)
- [Action plan and release criteria](docs/plan.md)
- [Run the test suite on a disposable site](docs/testing.md)
- [Local results and limits](docs/validation.md)
- [Security and disclosure](SECURITY.md)

## Changelog

### 1.0.0

Initial release with signed WooCommerce order webhooks, a persistent event queue, automatic retries, manual replay, dashboard metrics, REST endpoints, and WP-CLI commands.

## License

WC Outbox Dispatcher is free software. You may redistribute it and modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 2 of the License or, at your option, any later version.

The plugin is distributed without warranty. See the [LICENSE](LICENSE) file for the full terms of the [GNU General Public License, version 2](https://www.gnu.org/licenses/gpl-2.0.html).

SPDX-License-Identifier: GPL-2.0-or-later
