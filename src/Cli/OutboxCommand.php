<?php
declare(strict_types=1);

namespace WcOutboxDispatcher\Cli;

use WcOutboxDispatcher\Dispatcher\Worker;
use WcOutboxDispatcher\Outbox\Repository;

final class OutboxCommand {
	public function __construct( private Repository $repo, private Worker $worker ) {}

	/**
	 * Drain due events. Use loops=0 to stop once no work is available.
	 *
	 * ## OPTIONS
	 *
	 * [--batch=<size>]
	 * : Maximum 500 per batch.
	 *
	 * [--loops=<count>]
	 * : Default 1.
	 */
	public function run( array $args, array $options ): void {
		$batch = self::number( $options['batch'] ?? '50', 1, 500 );
		$loops = self::number( $options['loops'] ?? '1', 0, 10000 );
		for ( $i = 0; 0 === $loops || $i < $loops; ++$i ) {
			$stats = $this->worker->process_batch( $batch );
			\WP_CLI::log( wp_json_encode( $stats ) );
			if ( $stats['paused'] || $stats['lost'] ) {
				\WP_CLI::error( __( 'Dispatch paused or claim lost. Check configuration and workers.', 'wc-outbox-dispatcher' ) );
			}
			if ( ! $stats['claimed'] ) {
				break;
			}
		}
	}

	/** Report queue counts. Values above 10000 are lower bounds. */
	public function stats(): void {
		foreach ( $this->repo->counts_by_status() as $state => $count ) {
			\WP_CLI::log( $state . '=' . ( $count > Repository::COUNT_LIMIT ? '10000+' : $count ) );
		}
	}

	/**
	 * Requeue explicit dead events only.
	 *
	 * ## OPTIONS
	 *
	 * --ids=<ids>
	 * : Up to 100 comma-separated IDs.
	 */
	public function requeue( array $args, array $options ): void {
		$ids = Repository::ids( explode( ',', $options['ids'] ?? '' ) );
		if ( ! $ids ) {
			\WP_CLI::error( __( 'Invalid event IDs.', 'wc-outbox-dispatcher' ) );
		}
		\WP_CLI::log( 'requeued=' . $this->repo->requeue_items( $ids ) );
	}

	/**
	 * Delete up to 500 delivered events and their attempts.
	 *
	 * ## OPTIONS
	 *
	 * [--days=<days>]
	 * : Retain 1 to 3650 days. Default 30.
	 *
	 * [--yes]
	 * : Skip confirmation.
	 */
	public function purge( array $args, array $options ): void {
		$days = self::number( $options['days'] ?? '30', 1, 3650 );
		\WP_CLI::confirm( __( 'Permanently delete eligible events and attempts?', 'wc-outbox-dispatcher' ), $options );
		\WP_CLI::log( 'deleted=' . $this->repo->purge_delivered_older_than( $days ) );
	}

	private static function number( string $value, int $min, int $max ): int {
		if ( ! ctype_digit( $value ) || (int) $value < $min || (int) $value > $max ) {
			\WP_CLI::error( __( 'Invalid numeric argument.', 'wc-outbox-dispatcher' ) );
		}
		return (int) $value;
	}
}
