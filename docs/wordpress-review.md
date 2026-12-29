# WordPress submission review

**1.0.0 · 29 December 2026**. Both reported calls were present in the supplied installer. Plugin Check 2.2.0 reproduced both errors locally. The corrected installed copy produced zero errors and 28 warnings in the same default CLI checks. No rule was excluded or silenced. The directory service and human reviewers make their own decisions.

## Decisions by operation

| Location | Finding | Change and invariant |
|---|---|---|
| src/Outbox/Repository.php, original line 77 | WordPress.DB.RestrictedFunctions.mysql_mysqli_errno | Remove driver handle access. On an eligible failed statement, read column 1 (Code) of SHOW ERRORS LIMIT 1 through wpdb on the same session. Read before rollback. |
| src/Outbox/Repository.php, lines 76–85 and 276–287 | Retry boundary | Always attempt rollback after a body failure. Only 1205 (lock timeout) or 1213 (deadlock) with a successful rollback can trigger another attempt. Keep two retries, jitter and the original commit boundary. |
| src/Security/Signer.php, line 27 | WordPress.WP.AlternativeFunctions.parse_url_parse_url | Use wp_parse_url() after the length, syntax and backslash checks. Retain HTTPS, port 443, hostname and forbidden-component checks. Network validation remains in the worker. |

The extra database read runs only after a SQL failure with a retry left. It returns at most one diagnostic row. No extra read runs during normal checkout or a successful claim. A missing code or failed rollback ends the retry loop. Do not route diagnostics to a read replica. A custom database drop-in that changes sessions or issues intervening SQL may lose the diagnostic. Verify session affinity before rollout.

No schema, wire format, key, signature, delivery limit or option changed. A database retry never repeats the HTTP call. A later delivery after an uncertain outcome still requires receiver-side idempotency.

## Action plan and acceptance criteria

1. **Reproduce.** Inventory the supplied files, compare the packaged PHP to the project, run the default checker and record file, line and rule. Preserve both reports.
2. **Correct.** Change the parser call, move SQL diagnostics behind wpdb, check rollback and preserve numbering of existing operations. Normalize mixed line endings without changing behavior.
3. **Exercise failure paths.** Hold an InnoDB row on a second connection, force a real timeout and count ledger rows. Use MySQL SIGNAL to simulate 1213 with neutral text and a different error with misleading text. Verify exhaustion, unavailable code, failed rollback and uncertain commit. Confirm the SQL trace on success.
4. **Recheck the package.** Build a runtime-only ZIP, install on an empty site, run Plugin Check without exclusions and inspect errors and warnings separately. Run the unit, storage, browser, CLI, receiver, concurrency and history suites. Compare installed bytes and the recorded SHA-256 digest.
5. **Submit for review.** Extract the complete bundle. Select only wc-outbox-dispatcher-1.0.0.zip for submission. Confirm directory naming with the review team before changing the plugin identity. Check the hosted result, retain the report and resolve any new findings before publishing.

## Warnings still open

| Count | Location | Review notes |
|---:|---|---|
| 14 | src/Admin/Page.php | Eight nonce recommendations, four input sanitization flags and two unslashing flags. Review read-only filters separately from replay. Replay checks permissions, nonce and IDs. The browser test rejects a bad nonce. |
| 10 | src/Schema/Migrator.php | Five direct-query and five cache warnings for schema inspection and advisory locks. Check live database state on the same session. A cached lock result cannot establish ownership. |
| 3 | Plugin header, readme and slug | The checker flags WC in the name and slug. The current identity is preserved. Directory acceptance is unresolved. |
| 1 | src/Plugin.php | Review explicit text-domain loading for local language files when switching to directory language packs. |

The original report also listed four mixed-line-ending warnings. Those cleared with consistent file endings. Reports in docs/evidence/plugin-check-before.txt and docs/evidence/plugin-check-after.txt omit the local path prefix. The earlier archive remains outside this distribution.

## References

See [Plugin Check](https://wordpress.org/plugins/plugin-check/), [WordPress URL parsing](https://developer.wordpress.org/reference/functions/wp_parse_url/), [wpdb](https://developer.wordpress.org/reference/classes/wpdb/) and [MySQL SHOW ERRORS](https://dev.mysql.com/doc/refman/9.7/en/show-errors.html).
