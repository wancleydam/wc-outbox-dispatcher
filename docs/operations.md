# Operations and recovery

## First launch

The main screen starts empty. If the target is absent, a setup panel explains how to enable capture. If the signing key is absent, sending stays paused. Use a unique HTTPS destination and a secret generated from at least 32 random bytes. The screen never displays the secret. Once configured, test one real staging order and verify its receipt.

## Daily operation

Check the site, SQL marker `1.0.0`, UTC clocks, receiver health and the next scheduled tick. **WooCommerce → Outbox Dispatcher** opens on dead letters. Inspect the error code before selecting a row and clicking Requeue selected. Refresh reloads the current page and clears the selection. Each summary card opens a status and removes prior search terms. Choose All events to search across the queue. Filter by the exact order ID or event UUID. Expand a numbered event to see its UUID. Smaller screens show labeled records in place of the wide table. Older and Newest use a cursor. Replay resets the cycle but preserves the original key and body.

| Command | Expected behavior |
|---|---|
| `wp wc-outbox stats` | State counts capped at 10,000+. |
| `wp wc-outbox run --batch=50 --loops=1` | Process up to 50 due events, with a 60-second start budget per batch. |
| `wp wc-outbox run --batch=100 --loops=10` | Bounded execution. Maximum 500 events per batch and 10,000 loops. |
| `wp wc-outbox run --loops=0` | Continue until no due rows remain. May never exit with continuous traffic. |
| `wp wc-outbox requeue --ids=17,18` | Reset only the specified dead rows. Review the returned count. |
| `wp wc-outbox purge --days=30` | Confirm deletion of up to 500 delivered rows and matching outcomes older than 30 days. Reserve `--yes` for approved automation. |

The minute schedule is a fallback. WP-Cron depends on the site's trigger. The cron worker starts up to 50 jobs within 15 seconds. A final call can extend past the start budget. Use staggered, supervised CLI workers, finite loops, process recycling and idle backoff for sustained traffic. Limit concurrency by RAM, MySQL connections and receiver capacity.

## Demand model

Estimate `requests/s = orders/s × events/order × attempts/event`. Initial concurrency is `ceil(requests/s × mean service seconds / target utilization)`. For illustration assume one million visits in each period, 2% conversion, three events per order, 1.1 attempts per event, 150 ms service and 65% utilization. These values are hypothetical.

| Period | Orders/s | Requests/s | Initial synchronous consumers |
|---|---:|---:|---:|
| Day | 0.23 | 0.76 | 1 |
| Hour | 5.56 | 18.33 | 5 |
| Minute | 333.33 | 1,100 | 254 |

The minute scenario exceeds the verified envelope. At 82 MiB allocated per PHP process in the fixture, 254 processes imply about 20.3 GiB of aggregate PHP allocation before other services. This differs from resident memory. Avoid provisioning solely from this calculation. If measured demand exceeds capacity, benchmark a dedicated relay with bounded concurrent I/O, per-destination limits and a durable receiver inbox. Preserve keys. Shadow traffic without live side effects and compare before cutover.

Budget storage using measured data and index bytes per row. At 60,000 events/day, 30 days imply about 1.8 million delivered rows plus attempts. A single daily purge of 500 cannot maintain that window. Run repeated, rate-limited purges while monitoring replication and disk. Dead letters and their history accumulate until explicitly resolved. Back up before deletion.

## Incident guide

| Symptom | Recovery |
|---|---|
| No events | Compare target configuration in web and CLI processes. Restore the endpoint and reconcile missed orders. There is no automatic backfill. |
| Growing pending age | Check the schedule, worker exits, 429 responses and receiver latency. Scale only with spare capacity. |
| Stale claims or lost ownership | Check the inbox and process logs. Allow lease expiry. Verify deduplication before replay. |
| HTTP 401 or 403 | Verify clock, secret bytes and raw body verification. Correct the receiver and replay one canary. |
| invalid_snapshot | Compare destination and digest in a protected session. Investigate corruption. Never edit signed bodies in place. |
| Schema issue | Stop workers, inspect locks, privileges and engine, restore verified schema, reactivate and verify cron. |
| Failed insert | Check the WooCommerce log source `wc-outbox` and hook `wc_outbox_enqueue_failed`. Reconcile order IDs against the queue and receiver. |

Alert on capture failures, dead-letter growth, repeated lease losses, age above the agreed service objective and absent workers. Use independent monitoring for full-window histograms. Disable verbose production debugging.

## Changes and rollback

Drain and reconcile before changing destinations. Preserve orders, queue, attempts, store identity and receiver inbox together. Change the endpoint across processes and send one canary. Queued snapshots cannot silently move to a new destination. For rotation, allow old and new secrets temporarily on the receiver, change the sender, recycle workers and retire the old secret after the allowed drift and in-flight requests.

Stop supervisors and deactivate to roll back the first deployment. Preserve the tables. Check schema compatibility before restoring files. Reconcile the receiver inbox before resuming delivery from backups. Isolate staging clones. Provision distinct site identities for independent stores.

## Localization

English is the source language. Translate `languages/wc-outbox-dispatcher.pot` with gettext tooling, preserving numbered placeholders. Save `wc-outbox-dispatcher-LOCALE.po` and its compiled MO in the plugin languages directory or WordPress plugin language directory. Select the locale and test headings, filters, messages, long strings and right-to-left layout. Machine codes, protocol headers and topics stay stable across languages. The POT contains a template for translations.
