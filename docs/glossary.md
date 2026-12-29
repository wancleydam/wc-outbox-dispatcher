# Terms and reference map

| Term | Precise meaning in this implementation |
|---|---|
| Outbox | A durable queue row containing the captured snapshot. Atomicity with the WooCommerce save is outside the plugin's control. |
| Inbox | Receiver-side record committed with a business effect to suppress duplicate processing. |
| Idempotency | Repeating the same operation with the same key leaves the intended effect unchanged. |
| Occurrence | One observed hook event. Repeated status cycles are distinct occurrences. |
| Hook / action | A WordPress callback triggered at a defined point in the WooCommerce lifecycle. |
| HPOS | High-Performance Order Storage. WooCommerce can use dedicated order tables. The plugin consumes CRUD getters. |
| CRUD | Create, read, update and delete through WooCommerce's order API. |
| InnoDB | MySQL engine providing transactions and row-level locking for the plugin tables. |
| Claim | A committed reservation of one queue row. |
| Lease | 120-second ownership window before a claim is eligible for recovery. |
| Fencing | A completion must match both the row ID and the active random token. |
| SKIP LOCKED | A locking read skips rows held by other transactions. Parallel processing can reorder work. |
| Deadlock | A cycle of competing locks. MySQL can abort one transaction so the others proceed. |
| DLQ | Dead-letter queue. Here it is the dead status within the main table. |
| Replay | Operator action returning a dead row to pending using the original identity and snapshot. |
| Backoff / jitter | Increasing delay between attempts plus a randomized offset to spread load. |
| HMAC | A keyed message authentication code over the timestamp and exact JSON bytes. It does not encrypt the message. |
| Nonce | WordPress request-intent token used alongside capability checks. |
| Digest | SHA-256 fingerprint stored separately from the body to detect accidental changes. |
| UTC | Shared database time basis for scheduling and expiry. |
| Cursor | The last queue ID of a page supplied as the exclusive upper bound of the next page. |
| p50 / p95 / p99 | Median, 95th and 99th percentiles. Always consider the sample window and operation measured. |
| SLO | Service level objective agreed with operations for latency, errors, loss and backlog. |
| POT / PO / MO | Translation template, locale text file and compiled runtime catalog. |

## Official references

- [WooCommerce HPOS extension guidance](https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/recipe-book/)
- [WordPress database migration](https://developer.wordpress.org/reference/functions/dbdelta/)
- [Scheduling events](https://developer.wordpress.org/reference/functions/wp_schedule_event/)
- [WordPress internationalization](https://developer.wordpress.org/plugins/internationalization/how-to-internationalize-your-plugin/)
- [Safe HTTP POST](https://developer.wordpress.org/reference/functions/wp_safe_remote_post/)
- [REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/)
- [InnoDB locking reads](https://dev.mysql.com/doc/refman/9.7/en/innodb-locking-reads.html)
