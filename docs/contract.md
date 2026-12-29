# Receiver and REST contract

## Delivery sequence

1. The WooCommerce creation or status hook reads the order through its CRUD getters. The plugin builds a snapshot and inserts it into the current site's outbox.
2. A worker claims one eligible row and commits the claim. It verifies the current destination and payload digest. A mismatch becomes a dead letter without a network request.
3. The worker sends an HTTPS POST using the exact stored JSON. The HTTP timeout is eight seconds. Redirects are disabled. The client limits the response body to 1,024 bytes and discards its contents.
4. The worker compares its token and stores the new state and outcome within one local transaction. Another worker may recover the row after 120 seconds. Late completions report `lost`.

## Signed JSON

| Field | Type | Meaning |
|---|---|---|
| `event` | string | `order.created` or `order.status_changed` |
| `order_id` | positive integer | WooCommerce ID within a store |
| `store_id` | UUID | Stable site identity created at activation |
| `event_id` | UUID | Identity of the accepted queue snapshot |
| `idempotency_key` | 64 lowercase hex characters | Stable consumer key across attempts and manual replay |
| `total` | decimal string | WooCommerce total. Use decimal arithmetic. |
| `currency` | string | Currency code supplied by the order |
| `status` | string | Creation status, creation only |
| `created_at` | ISO 8601 string or null | Order creation time, creation only |
| `old_status`, `new_status` | strings | Previous and current status, transition only |

The capture uses an early WooCommerce creation hook. A creation snapshot may precede final checkout totals. It is unsuitable as a payment confirmation. The body omits names, addresses, payment credentials and line items. Treat order IDs and commercial amounts as sensitive. The body limit is 16,384 bytes.

## Verification procedure

Use the unmodified POST bytes. Set `Content-Type` to `application/json; charset=utf-8`. The sender provides five headers with the prefix `X-WC-Outbox-`.

| Suffix | How to check |
|---|---|
| `Timestamp` | Unix seconds as decimal text. Reject malformed timestamps and excessive drift. A 300 second window is a suggested starting point. |
| `Signature` | Compare `v1=` plus the lowercase hex HMAC-SHA256 of `timestamp + "." + raw_body` using the shared secret and constant-time comparison. |
| `Event-ID` | Match the signed `event_id`. |
| `Topic` | Match the signed `event`. |
| `Idempotency-Key` | Match the signed `idempotency_key`. |

Select the secret from trusted receiver configuration. Compare the signed store ID with the expected store. Reject duplicate or inconsistent headers, invalid encodings and oversized bodies. Parse JSON only after authenticating the raw bytes. The PHP helper `verify_signature` checks equality only. The receiver enforces freshness and durable replay protection.

For creation, the producer identity is `store_id:order.created:order_id`. For a status change it is a new UUID per observed transition. The key is SHA-256 over `identity|exact_target_url|v1`. A repeated creation hook for the same target collides with the existing key while the row exists. After purge, an identical creation key can return with a new event ID. Keep the inbox key beyond the replay and restore horizon. A redundant status hook can create a second transition. For irreversible effects, check authoritative order state and an independent business key.

## Receiver transaction

Begin a receiver transaction. Insert a record with a unique constraint on `(store_id, idempotency_key)`. Apply the business change in that transaction or atomically persist a durable downstream task. Commit before returning 2xx. On a duplicate, confirm the earlier commit and return 2xx. If work cannot be committed, roll back and return a transient failure. A timeout after commit is ambiguous to the sender. Two deliveries can still mean one effect. Never rely on the arrival sequence for final financial state.

## Result policy

| Outcome | State and next operation |
|---|---|
| 200–299 | Delivered. Record latency and delivery time. |
| Transport error, 408, 425, 429 or 5xx | Pending unless the attempt budget is exhausted. |
| Redirect or other 4xx | Dead. Inspect before manual replay. A receiver should acknowledge known duplicates with 2xx. |
| Target mismatch or corrupted body | Dead with `invalid_snapshot`. No outbound call. |
| Missing valid target or secret | Pause before claiming. |
| Expired claim | Increment attempts and return to pending or dead. No HTTP outcome can be inferred. |
| Wrong owner token | Report `lost`. Preserve the current owner's state. |

Eight attempts form one automatic cycle. The default delay in seconds is `min(3600, 5 × 2^attempts + jitter)`. Jitter is an integer from zero through one quarter of the base, rounded down. Positive Retry-After seconds or a future GMT HTTP date override that calculation up to one hour. Actual delivery depends on the next worker run.

## REST reference

The namespace is `/wp-json/wc-outbox/v1` on sites with pretty permalinks. Use `rest_url()` for other configurations. Every route requires `manage_woocommerce`. WordPress authenticates the caller. Cookie-based clients must also supply the WordPress REST nonce. The server-rendered dashboard uses a separate form nonce.

| Method and suffix | Input | Result |
|---|---|---|
| GET `/metrics` | None | `counts`, `count_limit`, `latency_24h` and UTC `generated_at` |
| GET `/items` | Optional `status`, `topic`, `search`, `page`, `per_page`, `before` | `items` sorted by descending queue ID |
| POST `/requeue` | JSON object such as `{"ids":[21,45]}` | `{"requeued":2}` if both were dead |

Search accepts a positive order ID or exact event UUID. Status must be one of the four states. Topic must be one of the two topics. Page and size accept 1–100 and default to 1 and 25. For older pages pass the last ID as `before` with page 1. Replay accepts 1–100 positive integer IDs or canonical decimal strings. Duplicates collapse. Any invalid entry rejects the entire request. A concurrent replay can legitimately return zero.

Items include queue ID, event UUID, topic, order ID as `resource_id`, status, cycle attempts, last HTTP status, latency in milliseconds, error code, creation time and next eligibility. Timestamps from SQL are UTC. A pending row can be scheduled in the future. Payload, URL, signing material and claim token are excluded. Invalid parameters return 400. Anonymous or unauthorized requests return 401 or 403. A caught storage failure returns 503.
