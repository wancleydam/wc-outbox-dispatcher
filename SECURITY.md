# Security and disclosure

Use private maintainer reporting. Enable GitHub private vulnerability reporting before public launch. Include version, expected behavior and a minimal synthetic reproduction. Keep customer payloads, credentials, real order details and database dumps out of public issues.

- Prefer constants provisioned by managed configuration. The fallback options are `wc_outbox_target_url` and `wc_outbox_signing_secret`. Constants take precedence even when empty. Protect database backups and production error logs.
- Syntax checks require HTTPS, a conventional alphabetic DNS suffix, port 443 and no credentials, query or fragment. Syntax cannot establish host trust. The worker compares the current destination to the snapshot, verifies TLS, uses WordPress safe HTTP and disables redirects. Enforce network egress controls independently.
- Use a distinct secret generated from at least 32 random bytes per store. The runtime minimum length check cannot measure entropy. Verify timestamps and signed fields and commit a durable inbox key with the business change.
- Limit shell and `manage_woocommerce` access. The admin form checks capability and nonce. REST checks capability and uses WordPress authentication. Rotate exposed secrets promptly.
- Store IDs, amounts and timestamps may be sensitive. Protect queue tables, CLI output, logs and backups. Never place secrets in URL paths. Deploy only runtime files.
- Installation requires DDL and advisory locks. Restrict database access to trusted operators. A payload checksum detects accidental damage. A privileged writer can alter both data and digest.

[Safe HTTP](https://developer.wordpress.org/reference/functions/wp_safe_remote_post/) · [URL validation](https://developer.wordpress.org/reference/functions/wp_http_validate_url/) · [REST authentication](https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/) · [MySQL locking reads](https://dev.mysql.com/doc/refman/9.7/en/innodb-locking-reads.html)
