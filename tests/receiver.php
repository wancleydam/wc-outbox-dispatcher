<?php
/** Emit two intercepted HTTP attempts to a local verifier. No external requests. */
declare(strict_types=1);

require __DIR__ . '/sandbox.php';
reset_queue();
configure_test();
fixture( 987 );
$sent = array();
add_filter( 'pre_http_request', static function ( $pre, $args, $target ) use ( $url, &$sent ) {
	if ( $url !== $target ) {
		return new WP_Error( 'blocked' );
	}
	$sent[] = array( 'headers' => $args['headers'], 'body' => $args['body'] );
	return 1 === count( $sent ) ? new WP_Error( 'lost_ack' ) : array( 'response' => array( 'code' => 200 ), 'headers' => array() );
}, 10, 3 );
$first = $worker->process_batch( 1 );
$wpdb->query( "UPDATE $q SET next_attempt_at=UTC_TIMESTAMP(3)" );
$second = $worker->process_batch( 1 );
if ( ! $first['retried'] || ! $second['delivered'] ) {
	exit( 1 );
}
echo json_encode( $sent, JSON_THROW_ON_ERROR );
