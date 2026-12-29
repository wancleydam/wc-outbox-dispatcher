# Implementation and release plan

**Completed** indicates local evidence in the supplied build. **Deployment** requires the target environment. **Conditional** work depends on measured demand. No external repository or production system was changed.

| Phase | Owner | Steps in dependency order | Exit evidence |
|---|---|---|---|
| 01 · Completed | Engineering | Inventory runtime files → map hooks and callbacks → declare the first schema → isolate test tooling from the installer | Runtime inventory and installation checks |
| 02 · Completed | Architecture | Fix runtime target → define hook boundary → define receiver ownership → separate creation identity from transitions → specify signed fields | Contract and idempotency tests |
| 03 · Completed | Data | Define queue and history → declare indexes → serialize upgrades → verify engine and unique keys → version schema → test repeat activation | Clean schema, preserved marker, minute cron |
| 04 · Completed | Backend | Read CRUD values → cap JSON → generate keys → insert with duplicate handling → log rejected storage operations | Real creation and transition tests in both storage modes |
| 05 · Completed | Backend | Claim one due row → fence with random token → release DB locks → check digest and destination → sign bytes → bound HTTP → classify results | Expiry, retry, replay and response matrix |
| 06 · Completed | Data | Persist outcome atomically → inject ledger failure → reproduce lock collision → bound local transaction retries → run competing workers → inspect query plan | Rollback, concurrency and million-row evidence |
| 07 · Completed | Product | Implement REST permissions → validate IDs and filters → limit projection → render accessible controls → localize strings → test browser form and narrow screen | POT, redaction checks and browser log |
| 08 · Completed | Operations | Add CLI guardrails → restrict replay → join retention lifecycle → verify deactivation → document incident recovery | CLI and retention smoke checks |
| 09 · Completed | QA | Run unit suite → integrate both storage engines → compare receiver bytes → test duplicate acknowledgements → record distributions and limits | Validation report |
| 10 · Deployment | Maintainer | Create or choose GitHub repository → verify ownership and license → review branch rules and workflow actions → push reviewed source → run CI and manual history job → verify hashes → create signed tag and attach runtime ZIP | Green hosted jobs and verified release digest |
| 11 · Deployment | Receiver team | Provision staging endpoint → restrict outbound destinations → set unique secret → validate certificates and drift → test commit followed by timeout → verify inbox with one business effect | Staging receiver trace and reconciliation report |
| 12 · Deployment | Reliability | Measure peak orders/s, event mix, retry probability and service time → agree checkout and queue-age budgets → compare plugin-disabled checkout → ramp through peak → isolate outages → soak → validate restore | No unexplained gaps, duplicate effects or unbounded backlog within accepted budgets |
| 13 · Deployment | Store operator | Back up → pause competing integrations → activate on one store → send test order → compare queue and receiver → ramp in controlled windows → monitor oldest age, error count, memory and disk | Recorded owner approval. Stop on missed events, duplicate effects or breached budgets. |
| 14 · Conditional | Platform | If the synchronous envelope is exceeded, prototype a relay → preserve keys → add rate control and backpressure → compare under bursts → shadow without side effects → canary → retire old path | Throughput, reliability and cost within agreed targets |
| 15 · Conditional | Data owner | If atomic creation capture is mandatory, define a transaction boundary supported by the order writer or add a durable upstream event journal → design reconciliation → test crash recovery before promising it | Independent proof for every order-write path |

## Release discipline

Keep the runtime archive separate from source, tests and the HTML reference. Avoid committing secrets, local settings, generated test databases or package caches. The source directory contains the GitHub workflow. Publish its contents at the repository root. Verify the read-only workflow permissions, required branch checks and release ownership before publishing.

## Directory submission

Follow the [WordPress submission checklist](wordpress-review.md) before upload. The local checker found no errors. Resolve the remaining warnings with the review team, especially the name and slug.

## Stop and recover

Stop increasing traffic if checkout regresses beyond the agreed budget, the receiver reports duplicate effects, dead letters grow unexpectedly or backlog fails to drain. Preserve evidence, stop consumers, reconcile the receiver and queue, then restore compatible files or deactivate. Do not erase the queue to suppress alerts.
