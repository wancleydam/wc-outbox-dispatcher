<?php
declare(strict_types=1);

require __DIR__ . '/sandbox.php';

use WcOutboxDispatcher\Config;
use WcOutboxDispatcher\Schema\Migrator;

check( '1.0.0' === WC_OUTBOX_VERSION && WC_OUTBOX_VERSION === WC_OUTBOX_DB_VERSION, 'runtime and initial schema versions' );
check( '1.0.0' === get_option( 'wc_outbox_db_version' ), 'installed schema version' );
$store = get_option( 'wc_outbox_store_id' );
check( wp_is_uuid( $store ), 'new store identity' );
check( '' === Config::secret() && '' === Config::target(), 'no sample credentials or target' );
check( 1 === $worker->process_batch()['paused'], 'worker is paused before setup' );
check( array( 'pending' => 0, 'claimed' => 0, 'delivered' => 0, 'dead' => 0 ) === $repo->counts_by_status(), 'empty queue' );
check( array( 'p50_ms' => null, 'p95_ms' => null, 'sample_size' => 0 ) === $repo->latency_percentiles_24h(), 'empty metrics' );
check( ! $repo->list_items(), 'no demo events' );
check( Migrator::upgrade() && get_option( 'wc_outbox_store_id' ) === $store, 'repeat install preserves identity' );
$events = array_filter( _get_cron_array(), static fn( $hooks ) => isset( $hooks['wc_outbox_cron_tick'] ) );
check( 1 === count( $events ) && 60 === wp_get_scheduled_event( 'wc_outbox_cron_tick' )->interval, 'one recurring minute schedule' );
foreach ( array( $q, $h ) as $name ) {
	check( 'InnoDB' === $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $name ) ), 'InnoDB ' . $name );
}
echo "SUCCESS $checks checks\n";
