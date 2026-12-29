# Reproduce the tests

**Use a disposable site only.** Integration scripts truncate both plugin tables, create test orders and a subscriber, and change plugin options. They require the local environment, an isolated database named `outbox_ci`, external HTTP blocking and no production configuration constants.

1. Provide PHP 8.4 with mysqli, curl, openssl, XML, DOM, intl, ZIP and mbstring. Install WP-CLI, PHPUnit 10.5.67 and Python 3.12. Give the test account rights only on the disposable MySQL 9.7.4 schema.
2. Install WordPress 7.2 and WooCommerce 11.4.1. Activate WooCommerce. Install the runtime ZIP with WP-CLI and keep the source tree outside the web root. Set `WP_ENVIRONMENT_TYPE` to `local`, `DISABLE_WP_CRON` and `WP_HTTP_BLOCK_EXTERNAL` to true. Activate this plugin.
3. Export `OUTBOX_TEST_ROOT` as the absolute WordPress path and `OUTBOX_TEST_DB` as `outbox_ci`. Run from the source root and stop on any error.

```sh
find . -name '*.php' -print0 | xargs -0 -n1 php -l
phpunit -c phpunit.xml.dist
php tests/first-install.php
php tests/metrics.php
php tests/transactions.php
wp --path="$OUTBOX_TEST_ROOT" option update woocommerce_custom_orders_table_data_sync_enabled yes
wp --path="$OUTBOX_TEST_ROOT" wc hpos sync
wp --path="$OUTBOX_TEST_ROOT" option update woocommerce_custom_orders_table_enabled no
php tests/integration.php
wp --path="$OUTBOX_TEST_ROOT" wc hpos sync
wp --path="$OUTBOX_TEST_ROOT" option update woocommerce_custom_orders_table_enabled yes
php tests/integration.php
```

On a new, unconfigured site, run first-install.php before any fixture scripts. The metrics test verifies empty and known percentiles, window boundaries, lookup filters and SQL round trips. Confirm HPOS 0 and HPOS 1 in the first output lines. The tests exercise real order saves, hooks, database transitions, failed outcome write, scheduling, REST authorization, replay and HTTP policy. `pre_http_request` supplies controlled responses.

## WordPress compatibility

The unit bootstrap imports the actual WordPress HTTP functions from OUTBOX_TEST_ROOT. It does not load the site or open a database connection. The transaction suite needs two local MySQL connections, a writable InnoDB primary and session-level lock timeouts. Run it before integration because it clears the queue.

On a disposable site with Plugin Check 2.2.0 active, run the following against the installed ZIP. Review every ERROR and WARNING row even when the CLI process exits successfully. Compare the reports with the [submission review](wordpress-review.md). Deactivate the checker before measuring performance.

```sh
wp --path="$OUTBOX_TEST_ROOT" plugin check wc-outbox-dispatcher --format=table
```

## Browser

Use the disposable site at `http://127.0.0.1:18494` with administrator `testadmin` and its temporary password in `OUTBOX_TEST_PASSWORD`. Bind the web server to loopback. Install `playwright-core@1.66.1` in the workspace and provide Chrome. Run `node tests/browser.cjs --setup` on an unconfigured site before the integration fixture. Run `node tests/browser.cjs` again after integration and before the next scripts reset fixtures. Verify the scoped stylesheet, empty view, invalid nonce, UUID search, dead-letter replay, redirect, status filter and document width from 320 to 1,024 pixels.

## Receiver and pressure

```sh
python tests/receiver.py
python tests/parallel.py 3000 4 0
python tests/parallel.py 3000 6 0
python tests/parallel.py 400 4 50000
php tests/pressure.php history 1000000
```

Run Python with assertions enabled. The receiver verifier reads two intercepted PHP deliveries and checks raw signatures against a serialized SQLite inbox model. The parallel arguments are events, workers and artificial microseconds per response. Timing excludes seeding and starts after the WordPress bootstrap. The history test inserts compact synthetic rows in groups of 10,000. It times 100 claims and uses traditional EXPLAIN to verify the polling index. Allocate disposable disk space for indexes and binary logs.

The GitHub workflow covers syntax, PHPUnit, both order storage modes, CLI, receiver checks and concurrency. Manual dispatch adds the million-row fixture. Run the browser test separately. Require a successful hosted run before tagging. Local evidence does not attest to the hosted runner.
