<?php
declare(strict_types=1);

use WcOutboxDispatcher\Dispatcher\Worker;
use WcOutboxDispatcher\Outbox\Repository;

if ( 'cli' !== PHP_SAPI || ! getenv( 'OUTBOX_TEST_ROOT' ) || 'outbox_ci' !== getenv( 'OUTBOX_TEST_DB' ) ) {
	throw new RuntimeException( 'Requires an isolated outbox_ci site.' );
}
require getenv( 'OUTBOX_TEST_ROOT' ) . '/wp-load.php';
if ( DB_NAME !== 'outbox_ci' || 'local' !== wp_get_environment_type() || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || defined( 'WC_OUTBOX_TARGET_URL' ) || defined( 'WC_OUTBOX_SIGNING_SECRET' ) ) {
	throw new RuntimeException( 'Refusing to run outside the test sandbox.' );
}
global $wpdb;
$q = $wpdb->prefix . 'wc_webhook_outbox';
$h = $wpdb->prefix . 'wc_webhook_attempts';
$url = 'https://outbox.example.org/hooks';
$secret = str_repeat( 'test-only-', 5 );
$repo = new Repository();
$worker = new Worker( $repo );
$checks = 0;
function check( bool $ok, string $message ): void {
	global $checks;
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL $message\n" );
		exit( 1 );
	}
	++$checks;
	echo "PASS $message\n";
}
function reset_queue(): void {
	global $wpdb, $q, $h;
	foreach ( array( $h, $q ) as $table ) {
		if ( false === $wpdb->query( "TRUNCATE TABLE $table" ) ) {
			throw new RuntimeException( 'Unable to reset test tables.' );
		}
	}
}
function fixture( int $id ): bool {
	global $repo, $url;
	return $repo->enqueue( 'order.created', $id, $url, array( 'event' => 'order.created', 'order_id' => $id ) );
}
function configure_test(): void {
	global $url, $secret;
	update_option( 'wc_outbox_target_url', $url, false );
	update_option( 'wc_outbox_signing_secret', $secret, false );
}
add_filter( 'pre_wp_mail', '__return_true' );
