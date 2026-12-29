# Storage architecture

## Decision record 0001 · dedicated InnoDB tables

Keep the queue separate from order storage. The polling path needs an ordered range over status, eligibility and ID. The history path needs a time-ordered sample without payload data. Separate tables support these reads and allow retention without touching WooCommerce records. Every index adds write and disk cost. Measure storage latency on the target hardware before setting a service objective.

Use WordPress `dbDelta` for installation, then inspect engine, required names, primary keys and the two single-column uniqueness constraints. A database advisory lock serializes installers. The version marker is written after verification and scheduling. Existing unrelated indexes are retained by dbDelta. The installer does not fully compare legacy column definitions. This is a first-release schema. Rehearse upgrades on a restored copy.

## Queue dictionary

Replace `wp_` with the site's actual prefix. `wp_wc_webhook_outbox` contains one retained event per unique key.

| Column | Type | Owner and invariant |
|---|---|---|
| id | unsigned bigint | Auto-increment primary key and pagination cursor. Gaps are expected. |
| event_uuid | ASCII char(36) | Unique event identifier generated on capture. |
| idempotency_key | ASCII char(64) | Unique, target-scoped key. Retained during replay. |
| topic | ASCII varchar(48) | One of two machine-readable event names. |
| resource_id | unsigned bigint | Order reference, independent of storage engine. |
| target_url | text | Exact configured HTTPS URL at capture. Never embed secrets. |
| payload_hash | ASCII char(64) | Digest of stored bytes for corruption checks. A database administrator can change both values. |
| payload_json | text | Immutable UTF-8 snapshot, capped at 16 KiB by the producer. |
| status | ASCII varchar(12) | pending, claimed, delivered or dead |
| attempts / max_attempts | unsigned smallint | Completed outcomes and expired claims in this cycle / limit, default 8 |
| next_attempt_at | datetime(3) | Earliest eligible database time in UTC. Used only for pending rows. |
| claim_token | nullable ASCII char(64) | Random 32-byte ownership token encoded as hex. Cleared on completion. |
| claimed_at | nullable datetime(3) | Start of the active lease. |
| last_http_status | nullable smallint | HTTP code or null without a response. |
| last_latency_ms | nullable unsigned int | Most recent outcome duration. |
| last_error | nullable varchar(64) | Stable machine code. Never the response body. |
| created_at / delivered_at | datetime(3) | Insert time and nullable successful completion time. |

## Outcome dictionary

`wp_wc_webhook_attempts` stores completed worker outcomes. A lease expiry is tracked on the queue row. The history may have fewer entries than the attempts counter. Manual replay starts another cycle, so attempt numbers may repeat.

| Column | Meaning |
|---|---|
| id | Unsigned bigint primary key. Tie breaker for same-millisecond outcomes. |
| outbox_id | Unsigned bigint queue reference. Application-managed retention. |
| attempt_no | Unsigned smallint, one-based attempt within the current cycle. |
| http_status | Nullable smallint. Missing on a transport or snapshot failure. |
| latency_ms | Unsigned integer, elapsed time from the monotonic clock. Snapshot rejection records zero. |
| error_code | Nullable varchar(100), same controlled code as the queue row. |
| created_at | UTC datetime(3) written with the outcome. |

## Access paths and isolation

| Index | Used by |
|---|---|
| uniq_event_uuid / uniq_idempotency_key | Exact event search and deduplication |
| idx_poll (status, next_attempt_at, id) | Next eligible event and deterministic tie breaking |
| idx_claim_reaper (status, claimed_at) | Up to 100 stale claims, skipping locked rows |
| idx_list (status, id) | State filter with descending cursor and bounded counts |
| idx_topic (topic, id) / idx_resource (resource_id) | Topic listings and order history |
| idx_retention (status, delivered_at, id) | Up to 500 expired delivered rows per purge |
| idx_outbox_attempt (outbox_id, attempt_no) | Matching attempts on deletion |
| idx_latency (created_at, id, latency_ms) | Recent latency sample without response bodies |

A worker opens a short READ COMMITTED transaction, selects one due row with `FOR UPDATE SKIP LOCKED`, updates its token and commits. It performs HTTP outside locks. Completion updates by ID, state and token, then writes the outcome in the same transaction. A failed outcome insert rolls back the state change. A lock timeout or deadlock during the body permits at most two additional local attempts with randomized delay. An ambiguous commit is not retried by this loop.

Run workers and purge commands in their own sessions. Do not nest them inside application transactions. Use a primary connection throughout. An outage or transparent reconnection between statements needs reconciliation. Recovery may redeliver. Polling prioritizes due time, while parallel processing and retries can reorder outcomes.

## Resource bounds

The checkout path performs no webhook requests or DNS lookups. It creates one small snapshot per observed event. Each active worker holds at most one claimed body at a time. The dashboard selects 26 summary rows, displays 25 and uses the extra row to determine whether older pages exist. One SQL statement combines four index ranges via UNION ALL. Each range stops at 10,001 rows. A value of 10,001 means at least that many. The count statement reads all states in one database snapshot. Items and latency are read in separate statements. Percentiles use the nearest rank of up to 2,048 latest completed outcomes in 24 hours. The database ranks the bounded sample and returns a single summary row. Empty samples return null. Dashboard values do not replace an external latency histogram.
