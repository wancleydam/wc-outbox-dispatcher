<?php
declare(strict_types=1);

require __DIR__ . '/sandbox.php';
reset_queue();
$baseline = $wpdb->num_queries;
$counts = $repo->counts_by_status();
check( 1 === $wpdb->num_queries - $baseline && 0 === array_sum( $counts ), 'four counts in one query' );
foreach ( range( 1, 20 ) as $i ) {
	if ( ! fixture( $i ) ) {
		exit( 1 );
	}
	$job = $repo->claim();
	if ( ! $job || 'delivered' !== $repo->finish( $job, 200, $i, 0 ) ) {
		exit( 1 );
	}
}
$baseline = $wpdb->num_queries;
$summary = $repo->latency_percentiles_24h();
check( 1 === $wpdb->num_queries - $baseline && 1 === $wpdb->num_rows, 'one summary row crosses the connection' );
check( array( 'p50_ms' => 10, 'p95_ms' => 19, 'sample_size' => 20 ) === $summary, 'even sample nearest ranks' );
$wpdb->query( "UPDATE $h SET created_at=UTC_TIMESTAMP()-INTERVAL 25 HOUR WHERE latency_ms>3" );
check( array( 'p50_ms' => 2, 'p95_ms' => 3, 'sample_size' => 3 ) === $repo->latency_percentiles_24h(), 'odd sample and 24-hour window' );
$wpdb->query( "UPDATE $h SET latency_ms=0" );
check( array( 'p50_ms' => 0, 'p95_ms' => 0, 'sample_size' => 3 ) === $repo->latency_percentiles_24h(), 'zero latency is distinct from no samples' );
check( 20 === $repo->counts_by_status()['delivered'], 'count delivered rows' );
check( 3 === count( $repo->list_items( 'delivered', '', '', 1, 20, 4 ) ), 'strict cursor boundary' );
check( 1 === count( $repo->list_items( '', '', $job['event_uuid'] ) ), 'UUID lookup' );
check( 1 === count( $repo->list_items( '', '', '20' ) ), 'order lookup' );
reset_queue();
echo "SUCCESS $checks checks\n";
