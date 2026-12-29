<?php
declare(strict_types=1);

use WcOutboxDispatcher\Schema\Migrator;
use Automattic\WooCommerce\Utilities\OrderUtil;

require __DIR__ . '/sandbox.php';
echo 'PHP ' . PHP_VERSION . ' WP ' . get_bloginfo( 'version' ) . ' WC ' . WC_VERSION . ' MySQL ' . $wpdb->db_version() . ' HPOS ' . (int) OrderUtil::custom_orders_table_usage_is_enabled() . "\n";
check( Migrator::upgrade() && Migrator::upgrade(), 'repeatable installation' );
check( 'wc_outbox_minute' === wp_get_schedule( 'wc_outbox_cron_tick' ), 'minute schedule' );
reset_queue();
configure_test();
$requests = array();
$reply = 204;
add_filter( 'pre_http_request', function ( $pre, $args, $target ) use ( &$requests, &$reply, $url ) {
	if ( $url !== $target ) {
		return new WP_Error( 'blocked' );
	}
	$requests[] = $args;
	return $reply ? array( 'headers' => array( 'retry-after' => '45' ), 'response' => array( 'code' => $reply ), 'body' => '' ) : new WP_Error( 'transport', 'Private data' );
}, 10, 3 );
$order = wc_create_order();
check( $order instanceof WC_Order, 'WooCommerce order persisted' );
$id = $order->get_id();
do_action( 'woocommerce_new_order', $id, $order );
check( 1 === $repo->counts_by_status()['pending'], 'creation deduplicated' );
$order->update_status( 'processing' );
$order->update_status( 'on-hold' );
$order->update_status( 'processing' );
$order->update_status( 'on-hold' );
check( 5 === $repo->counts_by_status()['pending'], 'recurring transitions preserved' );
check( ! $requests, 'no HTTP in checkout hooks' );
check( 5 === $worker->process_batch()['delivered'], 'dispatch 204' );
check( 5 === count( $requests ) && 5 === $repo->latency_percentiles_24h()['sample_size'], 'attempt ledger' );
foreach ( $requests as $args ) {
	$headers = $args['headers'];
	$data = json_decode( $args['body'], true, 16, JSON_THROW_ON_ERROR );
	check( $headers['X-WC-Outbox-Signature'] === 'v1=' . hash_hmac( 'sha256', $headers['X-WC-Outbox-Timestamp'] . '.' . $args['body'], $secret )
		&& $data['event_id'] === $headers['X-WC-Outbox-Event-ID'] && $data['idempotency_key'] === $headers['X-WC-Outbox-Idempotency-Key']
		&& $data['event'] === $headers['X-WC-Outbox-Topic'] && ! isset( $data['billing'] ), 'signed identity and body' );
}
check( $args['reject_unsafe_urls'] && 0 === $args['redirection'] && 1024 === $args['limit_response_size'] && $args['sslverify'], 'HTTP policy' );
check( 4 === count( $repo->list_items( 'delivered', 'order.status_changed', (string) $id ) ), 'exact filters' );
check( 2 === count( $repo->list_items( '', '', '', 2, 2 ) ) && 1 === count( $repo->list_items( '', '', '', 1, 10, 2 ) ), 'offset and cursor' );
check( 0 === $repo->requeue_items( array( 1 ) ), 'delivered replay blocked' );
check( 0 === $repo->purge_delivered_older_than( 30 ), 'fresh rows protected' );
$wpdb->query( "UPDATE $q SET delivered_at=UTC_TIMESTAMP()-INTERVAL 31 DAY" );
check( 5 === $repo->purge_delivered_older_than( 30 ) && 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $h" ), 'retention and dependent cleanup' );
check( ! $repo->enqueue( 'order.created', 2, $url, array( str_repeat( 'x', 16385 ) ) ), 'oversize body rejected' );
check( ! $repo->enqueue( 'order.created', 2, $url, array( INF ) ), 'encoding failure' );
reset_queue();
fixture( 1 );
update_option( 'wc_outbox_signing_secret', 'weak' );
check( 1 === $worker->process_batch()['paused'] && 1 === $repo->counts_by_status()['pending'], 'no signing key pauses before claim' );
configure_test();
foreach ( array( 0, 408, 425, 429, 500, 503, 504, 500 ) as $index => $reply ) {
	$wpdb->query( "UPDATE $q SET next_attempt_at=UTC_TIMESTAMP(3)" );
	$stats = $worker->process_batch();
	check( 1 === $stats[ 7 === $index ? 'dead' : 'retried' ], "attempt $index response $reply" );
	if ( 0 === $index ) {
		$first = end( $requests );
		check( 'transport_error' === $repo->list_items()[0]['last_error'], 'no raw transport error' );
	}
	if ( 429 === $reply ) {
		check( 42 <= (int) $wpdb->get_var( "SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),next_attempt_at) FROM $q" ), 'retry-after honored' );
		check( 0 === $worker->process_batch()['claimed'], 'future event skipped' );
	}
}
check( $first['body'] === end( $requests )['body'], 'retry uses immutable snapshot' );
check( 1 === $repo->requeue_items( array( 1, 1 ) ) && 0 === $repo->list_items()[0]['attempts'], 'replay reset' );
$reply = 201;
do_action( 'wc_outbox_cron_tick' );
check( 1 === $repo->counts_by_status()['delivered'] && $first['body'] === end( $requests )['body'], 'cron replay preserves identity' );
foreach ( array( 301, 400, 401, 404, 422 ) as $reply ) {
	fixture( $reply );
	check( 1 === $worker->process_batch()['dead'], "permanent status $reply" );
}
fixture( 700 );
$job = $repo->claim();
check( ! $repo->claim() && 0 === $repo->reap_stale_claims(), 'exclusive live claim' );
$wpdb->query( "UPDATE $q SET claimed_at=UTC_TIMESTAMP()-INTERVAL 121 SECOND WHERE status='claimed'" );
check( 1 === $repo->reap_stale_claims(), 'expired lease recovered' );
$new = $repo->claim();
check( 'lost' === $repo->finish( $job, 200, 10, 0 ), 'late worker fenced' );
check( 'delivered' === $repo->finish( $new, 200, 10, 0 ), 'new owner can commit' );
fixture( 799 );
$owner = $repo->claim();
$break_ledger = static function ( $query ) use ( $h ) {
	return str_contains( $query, "INSERT INTO " . chr( 96 ) . $h . chr( 96 ) ) ? 'INSERT INTO outbox_ci_missing_test_table (id) VALUES (1)' : $query;
};
add_filter( 'query', $break_ledger );
$failed = false;
try {
	$repo->finish( $owner, 200, 10, 0 );
} catch ( RuntimeException $error ) {
	$failed = true;
} finally {
	remove_filter( 'query', $break_ledger );
}
check( $failed && 1 === $repo->counts_by_status()['claimed'], 'ledger failure rolls back status' );
check( 'delivered' === $repo->finish( $owner, 200, 10, 0 ), 'same owner after rollback' );
fixture( 701 );
$wpdb->query( "UPDATE $q SET payload_json='{}' WHERE status='pending'" );
$prior = count( $requests );
check( 1 === $worker->process_batch()['dead'] && $prior === count( $requests ), 'corrupt snapshot blocked' );
fixture( 702 );
update_option( 'wc_outbox_target_url', 'https://changed.example.org/receiver' );
check( 1 === $worker->process_batch()['dead'] && $prior === count( $requests ), 'destination changes quarantined' );
configure_test();
function api( string $path, array $params = array() ): WP_REST_Response {
	$r = new WP_REST_Request( 'requeue' === $path ? 'POST' : 'GET', '/wc-outbox/v1/' . $path );
	foreach ( $params as $key => $value ) {
		$r->set_param( $key, $value );
	}
	return rest_do_request( $r );
}
wp_set_current_user( 0 );
foreach ( array( 'metrics', 'items', 'requeue' ) as $route ) {
	check( 401 === api( $route )->get_status(), "anonymous $route denied" );
}
$subscriber = username_exists( 'outbox_reader' ) ?: wp_create_user( 'outbox_reader', wp_generate_password() );
wp_set_current_user( $subscriber );
check( 403 === api( 'items' )->get_status(), 'subscriber denied' );
wp_set_current_user( get_users( array( 'role' => 'administrator', 'number' => 1 ) )[0]->ID );
check( 200 === api( 'metrics' )->get_status() && 7 === api( 'metrics' )->get_data()['counts']['dead'], 'admin metrics' );
check( 400 === api( 'items', array( 'per_page' => 101 ) )->get_status(), 'page limit enforced' );
check( 400 === api( 'items', array( 'status' => array() ) )->get_status(), 'malformed filter rejected' );
check( 400 === api( 'requeue', array( 'ids' => array( 2, -3 ) ) )->get_status(), 'invalid replay rejected as a whole' );
$items = api( 'items', array( 'status' => 'dead' ) )->get_data()['items'];
check( 7 === count( $items ) && ! array_intersect( array_keys( $items[0] ), array( 'target_url', 'payload_json', 'claim_token', 'idempotency_key' ) ), 'list redaction' );
check( 1 === api( 'requeue', array( 'ids' => array( 2 ) ) )->get_data()['requeued'], 'authorized replay' );
check( 0 === api( 'requeue', array( 'ids' => array( 2 ) ) )->get_data()['requeued'], 'double replay suppressed' );
echo "SUCCESS $checks checks\n";
