# Local qualification report

**Build 1.0.0 · 29 December 2026 · Local release checks passed**

Installer SHA-256 `78b4aa2aef1f4bccfe85f9078ceb2a3013ba89807c5fedeb259851c2c4ea92eb`. The 14-file installer was installed and activated through WP-CLI on a new site with no queue tables, credentials or events. Its extracted contents matched the release source byte for byte.

See the [submission review](wordpress-review.md) for outstanding warnings and the scope of the local checks.

## Environment

Windows x64, PHP 8.4.28 CLI with 256 MiB configured memory limit, WordPress 7.2, WooCommerce 11.4.1, MySQL Community Server 9.7.4 with a 128 MiB InnoDB buffer pool and binary logging disabled, WP-CLI 3.0.1, PHPUnit 10.5.67, Python 3.12.10, Chrome with Playwright Core 1.66.1. These results are local observations from short runs. Production networking and checkout load remain deployment gates.

| Check | Evidence | Result |
|---|---|---|
| First installation | Empty queue, UUID, schema, schedule, InnoDB and paused worker | 12 checks passed |
| Metrics | Exact known distributions, empty window, number of SQL calls and returned rows, cursors | 9 checks passed |
| Syntax | All runtime and test PHP files | 20 passed |
| Unit | URL, identity, HMAC, delay policy, ID validation | 26 tests, 70 assertions passed |
| URL parity | Original and updated parser decisions on 3,600 combinations | All matched, 25 accepted |
| SQL retry behavior | Lock timeout, simulated deadlock, permanent failure, diagnostic loss, failed rollback, uncertain commit | 17 checks passed |
| Plugin Check 2.2.0 | Default local CLI checks, same WordPress site | 2 errors and 32 warnings before, 0 errors and 28 warnings after |
| Classic WooCommerce | HPOS 0, real CRUD hooks and MySQL | 60 checks passed |
| HPOS | HPOS 1, same scenarios | 60 checks passed |
| Packaged runtime | Install via WP-CLI, activate, HPOS integration | 60 checks passed |
| CLI | Statistics, no-work run, explicit replay, purge with no eligible rows, reject zero ID and batch | Passed |
| Browser | Initial setup, style isolation, accent, login, UUID, invalid search, nonce 403, authorized POST, redirect and responsive layout from 320 to 1,024 px | Passed |
| Receiver model | Separate Python HMAC, stale timestamp, changed bytes, topic mismatch, rollback, 64 duplicates | One simulated business effect |
| Internationalization | WP-CLI POT generation with translator notes | 52 translatable entries |
| GitHub | Parsed workflow YAML locally | Hosted jobs pending |

## Concurrency and latency

All listed reruns had one stored outcome per seeded event, no duplicate completion and a bounded latency sample. The worker fixture intercepts WordPress HTTP before external transport. The zero-delay cases measure local queue processing with a synthetic response. The wait case adds 50 ms in the test callback. Seeding ran before draining.

| Workers | Events | Injected wait | Elapsed | Events/s | Seed p50 / p95 / p99 ms |
|---:|---:|---:|---:|---:|---:|
| 4 | 3,000 | 0 ms | 2.204 s | 1361.03 | 0.732 / 1.097 / 1.785 |
| 6 | 3,000 | 0 ms | 1.560 s | 1923.15 | 0.724 / 1.110 / 1.755 |
| 4 | 400 | 50 ms | 6.225 s | 64.25 | 0.649 / 1.072 / 2.451 |

The local workers each reported peak PHP allocation of 82 MiB, including WordPress and WooCommerce. This measure differs from OS resident memory and the incremental cost of the plugin alone. The metrics test confirms that the bounded latency query returns one result row. The four counts share one SQL statement.

The fresh history fixture inserted **1,000,000 delivered rows** with small synthetic bodies. For 100 further claims the measured reservation latency was **1.310 ms p50, 1.765 ms p95 and 4.811 ms p99**. EXPLAIN reported range access through `idx_poll` with no filesort. Only the reservation was timed. This fixture establishes no guarantee about real checkout volume.

## Test boundaries

The test site blocked external updates. Setup logs included blocked updates, early WooCommerce translations and a WooCommerce attribute table lookup during activation. The subsequent site tests ran against the installed tables. The tests intercepted webhooks before external transport. No live store credentials or order payloads were used. The forced database failure checked rollback. Concurrent runs checked durable outcomes for the supplied fixtures. The receiver is an independent local model.

## Scope of release

The runtime and repository are suitable for review and a controlled deployment on the stated stack. No claim is made for a specific number of real visitors per minute, continuous failover, a live ERP, hosted GitHub Actions, third-party security certification, WPCS conformance or a long-duration soak. Require real receiver verification, order reconciliation and representative load evidence before full production traffic. See the action plan and the raw transcripts under `docs/evidence/`.
