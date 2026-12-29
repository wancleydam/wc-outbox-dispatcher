<?php
declare(strict_types=1);

require __DIR__ . '/sandbox.php';
$mode = $argv[1] ?? '';
$n = (int) ( $argv[2] ?? 1000 );
if ( $n < 1 || $n > 1000000 ) {
	exit( 1 );
}
if ( 'seed' === $mode ) {
	reset_queue();
	configure_test();
	$times = array();
	for ( $i = 1; $i <= $n; ++$i ) {
		$start = hrtime( true );
		if ( ! fixture( $i ) ) {
			exit( 1 );
		}
		$times[] = ( hrtime( true ) - $start ) / 1e6;
	}
	sort( $times );
	printf( "enqueue n=%d p50_ms=%.3f p95_ms=%.3f p99_ms=%.3f\n", $n, $times[(int) ( $n * 0.5 )], $times[(int) ( $n * 0.95 )], $times[(int) ( $n * 0.99 )] );
} elseif ( 'consume' === $mode ) {
	$sent = 0;
	$pause = (int) ( $argv[3] ?? 0 );
	add_filter( 'pre_http_request', function ( $pre, $args, $target ) use ( &$sent, $pause, $url ) {
		if ( $target !== $url ) {
			return new WP_Error( 'blocked' );
		}
		++$sent;
		if ( $pause > 0 ) {
			usleep( $pause );
		}
		return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '' );
	}, 10, 3 );
	$start = microtime( true );
	$total = 0;
	do {
		$stats = $worker->process_batch( 100 );
		$total += $stats['delivered'];
		if ( $stats['claimed'] !== $stats['delivered'] || $stats['paused'] ) {
			exit( 1 );
		}
	} while ( $stats['claimed'] );
	if ( $sent !== $total ) {
		exit( 1 );
	}
	echo json_encode( array( 'start' => $start, 'end' => microtime( true ), 'delivered' => $total, 'peak_bytes' => memory_get_peak_usage( true ) ) ) . "\n";
} elseif ( 'verify' === $mode ) {
	check( $n === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $q WHERE status='delivered' AND attempts=1" ), 'all delivered once' );
	check( $n === (int) $wpdb->get_var( "SELECT COUNT(DISTINCT outbox_id) FROM $h" ) && $n === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $h" ), 'exactly one ledger row per event in this run' );
	check( min( $n, 2048 ) === $repo->latency_percentiles_24h()['sample_size'], 'bounded sample' );
} elseif ( 'history' === $mode ) {
	reset_queue();
	configure_test();
	$wpdb->query( 'CREATE TEMPORARY TABLE digits (d int PRIMARY KEY)' );
	$wpdb->query( 'INSERT INTO digits VALUES(0),(1),(2),(3),(4),(5),(6),(7),(8),(9)' );
	$digits = '(SELECT 0 d UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4 UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
	for ( $i = 0; $i < $n; $i += 10000 ) {
		$limit = min( $n - $i, 10000 );
		$sql = "INSERT INTO $q (event_uuid,idempotency_key,topic,resource_id,target_url,payload_hash,payload_json,status,next_attempt_at,created_at,delivered_at)
		SELECT CONCAT('00000000-0000-4000-8000-',LPAD(k,12,'0')),LPAD(k,64,'0'),'order.created',k,'$url',SHA2('{}',256),'{}','delivered',UTC_TIMESTAMP(3),UTC_TIMESTAMP(3),UTC_TIMESTAMP(3)
		FROM (SELECT $i+1+a.d+10*b.d+100*c.d+1000*d.d k FROM digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d LIMIT $limit) gen";
		if ( $limit !== $wpdb->query( $sql ) ) {
			exit( 1 );
		}
	}
	check( $n === (int) $wpdb->get_var( "SELECT COUNT(*) FROM $q" ), "synthetic history $n rows" );
	check( 10001 === $repo->counts_by_status()['delivered'], 'bounded count' );
	$times = array();
	for ( $i = 0; $i < 100; ++$i ) {
		fixture( $n + $i + 1 );
		$start = hrtime( true );
		$job = $repo->claim();
		$times[] = ( hrtime( true ) - $start ) / 1e6;
		if ( ! $job || 'delivered' !== $repo->finish( $job, 200, 1, 0 ) ) {
			exit( 1 );
		}
	}
	sort( $times );
	printf( "claim n=100 p50_ms=%.3f p95_ms=%.3f p99_ms=%.3f\n", $times[49], $times[94], $times[98] );
	$plan = $wpdb->get_row( "EXPLAIN FORMAT=TRADITIONAL SELECT id,payload_json FROM $q FORCE INDEX (idx_poll) WHERE status='pending' AND next_attempt_at<=UTC_TIMESTAMP(3) ORDER BY next_attempt_at,id LIMIT 1 FOR UPDATE SKIP LOCKED", ARRAY_A );
	echo json_encode( $plan ) . "\n";
	check( 'idx_poll' === $plan['key'] && ! str_contains( $plan['Extra'] ?? '', 'filesort' ), 'poll index without filesort' );
} else {
	exit( 1 );
}

