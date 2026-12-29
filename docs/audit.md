# Runtime review and design decisions

## Read the source

Open the release guide and select a file in **Source**. The numbered lines are the installed source or development fixtures. Notes explain contiguous operations. Select any line number to create a local link to that line. Use the search box to find a method, hook, SQL field, label or error code. The glossary defines protocol and database terms. Each file displays its own SHA-256 digest.

## From activation to replay

| File | Operation | Invariant | Verification |
|---|---|---|---|
| wc-outbox-dispatcher.php | Register version, namespace loader, lifecycle, schedule, HPOS and boot callback | A fresh ZIP resolves its own classes without Composer. No third-party namespace interception. | First installation and plugin reactivation |
| src/Schema/Migrator.php | Acquire database lock, create InnoDB tables, inspect columns, verify uniqueness, schedule one worker and persist the store ID | The marker is set only after setup succeeds. Site identity survives repeat activation. | First-install checks, repeated installation, deactivation |
| src/Plugin.php | Hook WooCommerce CRUD events and wire REST, CLI, admin and cron | No webhook calls inside order hooks. No worker object for unrelated page requests. | Actual order creation and repeated status cycles with both storage engines |
| src/Config.php | Read the configured endpoint and shared secret | A missing endpoint disables capture. A missing signing key pauses sending. Configuration never goes to the dashboard. | Empty installation and weak-key fixture |
| src/Security/Signer.php | Screen URL syntax, build a key, sign exact bytes and compare the signature | URL policy stays local on checkout. Signing never substitutes an automatically generated key. | WordPress URL tests and independent receiver model |
| src/Outbox/Repository.php | Insert a stable snapshot, reserve work, complete with fencing, reclaim, replay and purge | Distinct ownership for each claim. State and recorded outcome share a short transaction. | Lock timeout, simulated deadlock, rollback, stale token, retention and concurrency |
| src/Dispatcher/Worker.php | Check snapshot, POST, classify and choose next eligibility | No DB locks during HTTP. A permanent failure goes to dead letters. Retry preserves the body. | Response matrix and recovered acknowledgement |
| src/Rest/MetricsController.php | Authorize three routes and validate filters and replay requests | No payload or token in the list. Malformed replay input rejects the whole request. | Anonymous, subscriber and administrator scenarios |
| src/Cli/OutboxCommand.php | Run bounded batches, inspect counts, replay selected dead rows and purge by age | Explicit selection and confirmation for retention. Invalid IDs fail. | Commands on disposable fixtures |
| src/Admin/Page.php | Render initial setup, bounded state counts, search, summary and replay | Capability and nonce guard writes. Read failures show an error. Empty data is distinct from zero latency. | Chrome, query tests and form authorization |
| assets/admin.css | Style the plugin screen only | White panels, light-gray surfaces and #0277A8 accents. Logical spacing, accessible focus and compact mobile rows. | Check style isolation, accent and viewport overflow |
| languages/wc-outbox-dispatcher.pot | Supply an English gettext template | Keep human labels translatable and protocol identifiers stable. | WP-CLI extraction with translator notes |

## WordPress compatibility

See the [submission review](wordpress-review.md) for the URL policy and the session diagnostic used before rollback.

## Performance choices

1. Use one short insert for each captured occurrence. No delivery, network validation or history aggregation runs in checkout.
2. Claim only one body at a time. The current token and state protect completion. No local retry block includes a network send.
3. Bound automatic recovery to 100 stale rows. A worker skips locked records. A lock conflict during a transaction body may retry twice after rollback. An ambiguous commit requires reconciliation.
4. Cap dashboard counts at 10,001 for each state. Combine four independent range scans in one statement. The plus sign represents a lower bound.
5. Rank at most 2,048 recent outcomes in MySQL. Transfer one aggregate row to PHP. This moves a bounded sort to MySQL and avoids allocating thousands of PHP result arrays.
6. Read 26 summaries for a 25-row screen and never fetch a payload for the list. Use a descending ID cursor for long queues.
7. Render native HTML controls. No application JavaScript, background polling, external fonts, analytics or bundled frontend framework is required.

## Product behavior

The initial screen explains the two configuration steps. No sample credentials, synthetic orders or demo rows ship in the installer. Choose a count to open that status. Filter accepts an exact order ID or event UUID. Select the event number to inspect its UUID. Checkboxes appear only beside eligible dead rows. A compact display presents labeled fields in place of an oversized table. Error codes remain stable for incident support.

The current state model is intentionally small. Pending means eligible now or later. Claimed means a worker owns the row. Delivered means the receiver returned a successful response. Dead means automatic dispatch has stopped. The protocol guide covers every transition and its recovery path.

## Residual risk

A process can stop after WooCommerce commits an order and before the capture hook writes an event. Reconcile order history against the receiver. A receiver can commit before a response reaches the sender. Commit business effects and inbox keys together. Status hooks do not supply a stable upstream occurrence ID. Merging events by order and status pair would lose valid recurring transitions. Use a business-level guard for irreversible effects.

## Standards and primary references

The design uses [WooCommerce order APIs](https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/recipe-book/), [WordPress schema management](https://developer.wordpress.org/reference/functions/dbdelta/), [safe HTTP](https://developer.wordpress.org/reference/functions/wp_safe_remote_post/), [WordPress translation conventions](https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/) and [MySQL locking reads](https://dev.mysql.com/doc/refman/9.7/en/innodb-locking-reads.html).
