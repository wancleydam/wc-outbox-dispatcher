<?php
declare(strict_types=1);

namespace WcOutboxDispatcher\Outbox;

use WcOutboxDispatcher\Security\Signer;

final class Repository {
	public const STATES = array( 'pending', 'claimed', 'delivered', 'dead' );
	public const COUNT_LIMIT = 10000;
	private string $queue;
	private string $history;
	private \wpdb $db;

	public function __construct() {
		global $wpdb;
		$this->db = $wpdb;
		$this->queue = $wpdb->prefix . 'wc_webhook_outbox';
		$this->history = $wpdb->prefix . 'wc_webhook_attempts';
	}

	/** Repeated creation hooks share a key. Each observed transition is a separate occurrence. */
	public function enqueue( string $topic, int $id, string $url, array $data ): bool {
		if ( $id < 1 || ! in_array( $topic, array( 'order.created', 'order.status_changed' ), true )
			|| ! Signer::is_safe_target_url( $url ) ) {
			return false;
		}
		$uuid = wp_generate_uuid4();
		$store = get_option( 'wc_outbox_store_id' );
		if ( ! is_string( $store ) || ! wp_is_uuid( $store ) ) {
			return false;
		}
		$identity = 'order.created' === $topic ? "$store:order.created:$id" : $uuid;
		$key = Signer::build_idempotency_key( $identity, $url );
		$data['store_id'] = $store;
		$data['event_id'] = $uuid;
		$data['idempotency_key'] = $key;
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json || strlen( $json ) > 16384 ) {
			return false;
		}
		return false !== $this->db->query( $this->db->prepare(
			"INSERT INTO %i (event_uuid,idempotency_key,topic,resource_id,target_url,payload_hash,payload_json,status,next_attempt_at,created_at)
			VALUES (%s,%s,%s,%d,%s,%s,%s,'pending',UTC_TIMESTAMP(3),UTC_TIMESTAMP(3))
			ON DUPLICATE KEY UPDATE id=id",
			$this->queue, $uuid, $key, $topic, $id, $url, hash( 'sha256', $json ), $json
		) );
	}

	private function execute( string $sql ): int {
		$n = $this->db->query( $sql );
		if ( false === $n ) {
			throw new \RuntimeException( 'Outbox write failed.' );
		}
		return (int) $n;
	}

	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( '' !== $this->db->last_error || ! is_array( $rows ) ) {
			throw new \RuntimeException( 'Outbox read failed.' );
		}
		return $rows;
	}

	/** Worker and maintenance commands own a short, independent transaction. */
	private function transaction( callable $body ): mixed {
		$previous = $this->db->suppress_errors();
		try {
			for ( $round = 0; ; ++$round ) {
				$this->execute( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
				$this->execute( 'START TRANSACTION' );
				try {
					$result = $body();
				} catch ( \Throwable $error ) {
					// Read the session diagnostic before rollback replaces it.
					// Skip the extra query when the retry budget is exhausted.
					$errno = $this->rollback_after_error( $round < 2 );
					// Retry only a known lock conflict before COMMIT. HTTP is outside this closure.
					if ( $round >= 2 || ! in_array( $errno, array( 1205, 1213 ), true ) ) {
						throw $error;
					}
					usleep( random_int( 2000, 12000 ) * ( $round + 1 ) );
					continue;
				}
				$this->execute( 'COMMIT' );
				return $result;
			}
		} finally {
			$this->db->suppress_errors( $previous );
		}
	}

	public function claim(): ?array {
		return $this->transaction( function (): ?array {
			$rows = $this->rows( $this->db->prepare(
				"SELECT id,event_uuid,idempotency_key,topic,target_url,payload_hash,payload_json,attempts,max_attempts
				FROM %i FORCE INDEX (idx_poll) WHERE status='pending' AND next_attempt_at<=UTC_TIMESTAMP(3)
				ORDER BY next_attempt_at,id LIMIT 1 FOR UPDATE SKIP LOCKED", $this->queue
			) );
			if ( ! $rows ) {
				return null;
			}
			$job = $rows[0];
			$job['claim_token'] = bin2hex( random_bytes( 32 ) );
			$n = $this->execute( $this->db->prepare(
				"UPDATE %i SET status='claimed',claim_token=%s,claimed_at=UTC_TIMESTAMP(3) WHERE id=%d AND status='pending'",
				$this->queue, $job['claim_token'], $job['id']
			) );
			return 1 === $n ? $job : null;
		} );
	}

	/** Return the persisted outcome, including loss of ownership. Never hold a lock during HTTP. */
	public function finish( array $job, int $code, int $ms, int $delay, string $error = '', bool $permanent = false ): string {
		$attempt = 1 + (int) $job['attempts'];
		$ok = $code >= 200 && $code < 300;
		$state = $ok ? 'delivered' : ( $permanent || $attempt >= (int) $job['max_attempts'] ? 'dead' : 'pending' );
		return $this->transaction( function () use ( $job, $code, $ms, $delay, $error, $attempt, $state ): string {
			$n = $this->execute( $this->db->prepare(
				"UPDATE %i SET status=%s,attempts=%d,last_http_status=NULLIF(%d,0),last_latency_ms=%d,
				last_error=NULLIF(%s,''),delivered_at=IF(%s='delivered',UTC_TIMESTAMP(3),NULL),
				next_attempt_at=DATE_ADD(UTC_TIMESTAMP(3),INTERVAL %d SECOND),claim_token=NULL,claimed_at=NULL
				WHERE id=%d AND status='claimed' AND claim_token=%s",
				$this->queue, $state, $attempt, $code, $ms, $error, $state, $delay, $job['id'], $job['claim_token']
			) );
			if ( 1 !== $n ) {
				return 'lost';
			}
			$this->execute( $this->db->prepare(
				"INSERT INTO %i (outbox_id,attempt_no,http_status,latency_ms,error_code,created_at)
				VALUES (%d,%d,NULLIF(%d,0),%d,NULLIF(%s,''),UTC_TIMESTAMP(3))",
				$this->history, $job['id'], $attempt, $code, $ms, $error
			) );
			return $state;
		} );
	}

	public function reap_stale_claims(): int {
		return $this->transaction( function (): int {
			$ids = array_column( $this->rows( $this->db->prepare(
				"SELECT id FROM %i FORCE INDEX (idx_claim_reaper)
				WHERE status='claimed' AND claimed_at<UTC_TIMESTAMP(3)-INTERVAL 120 SECOND
				ORDER BY claimed_at,id LIMIT 100 FOR UPDATE SKIP LOCKED", $this->queue
			) ), 'id' );
			if ( ! $ids ) {
				return 0;
			}
			$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			return $this->execute( $this->db->prepare(
				"UPDATE %i SET status=IF(attempts+1>=max_attempts,'dead','pending'),attempts=attempts+1,
				next_attempt_at=UTC_TIMESTAMP(3),last_error='lease_expired',last_http_status=NULL,last_latency_ms=NULL,
				claim_token=NULL,claimed_at=NULL WHERE status='claimed' AND id IN ($marks)",
				$this->queue, ...$ids
			) );
		} );
	}

	public static function ids( mixed $input ): array {
		if ( ! is_array( $input ) || ! array_is_list( $input ) || ! $input || count( $input ) > 100 ) {
			return array();
		}
		$result = array();
		foreach ( $input as $id ) {
			if ( ( ! is_string( $id ) && ! is_int( $id ) ) || (int) $id <= 0 || (string) (int) $id !== (string) $id ) {
				return array();
			}
			$result[] = (int) $id;
		}
		return array_values( array_unique( $result ) );
	}

	public function requeue_items( array $input ): int {
		$ids = self::ids( $input );
		if ( ! $ids ) {
			return 0;
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		return $this->execute( $this->db->prepare(
			"UPDATE %i SET status='pending',attempts=0,next_attempt_at=UTC_TIMESTAMP(3),
			last_http_status=NULL,last_latency_ms=NULL,last_error=NULL WHERE status='dead' AND id IN ($marks)",
			$this->queue, ...$ids
		) );
	}

	public function purge_delivered_older_than( int $days ): int {
		if ( $days < 1 || $days > 3650 ) {
			throw new \InvalidArgumentException( 'Invalid retention.' );
		}
		return $this->transaction( function () use ( $days ): int {
			$ids = array_column( $this->rows( $this->db->prepare(
				"SELECT id FROM %i WHERE status='delivered' AND delivered_at<UTC_TIMESTAMP(3)-INTERVAL %d DAY
				ORDER BY delivered_at,id LIMIT 500 FOR UPDATE SKIP LOCKED", $this->queue, $days
			) ), 'id' );
			if ( ! $ids ) {
				return 0;
			}
			$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$this->execute( $this->db->prepare( "DELETE FROM %i WHERE outbox_id IN ($marks)", $this->history, ...$ids ) );
			return $this->execute( $this->db->prepare( "DELETE FROM %i WHERE status='delivered' AND id IN ($marks)", $this->queue, ...$ids ) );
		} );
	}

	public function counts_by_status(): array {
		// A separate capped index range per state, with one database round trip.
		$queries = array();
		foreach ( self::STATES as $state ) {
			$queries[] = $this->db->prepare(
				'SELECT %s AS state, COUNT(*) AS n FROM (SELECT id FROM %i WHERE status=%s LIMIT %d) AS sample',
				$state, $this->queue, $state, self::COUNT_LIMIT + 1
			);
		}
		$results = $this->rows( implode( ' UNION ALL ', $queries ) );
		$counts = array_fill_keys( self::STATES, 0 );
		foreach ( $results as $result ) {
			$counts[ $result['state'] ] = (int) $result['n'];
		}
		return $counts;
	}

	/** Calculate nearest ranks in MySQL. Only one summary row crosses the connection. */
	public function latency_percentiles_24h(): array {
		$row = $this->rows( $this->db->prepare(
			'SELECT COUNT(*) AS sample_size,
				MAX(CASE WHEN rn=CEIL(total*0.50) THEN latency_ms END) AS p50_ms,
				MAX(CASE WHEN rn=CEIL(total*0.95) THEN latency_ms END) AS p95_ms
			FROM (
				SELECT latency_ms, ROW_NUMBER() OVER (ORDER BY latency_ms) AS rn, COUNT(*) OVER () AS total
				FROM (
					SELECT latency_ms FROM %i WHERE created_at>=UTC_TIMESTAMP(3)-INTERVAL 24 HOUR
					ORDER BY created_at DESC,id DESC LIMIT 2048
				) AS recent
			) AS ranked', $this->history
		) )[0];
		return array(
			'p50_ms'      => null === $row['p50_ms'] ? null : (int) $row['p50_ms'],
			'p95_ms'      => null === $row['p95_ms'] ? null : (int) $row['p95_ms'],
			'sample_size' => (int) $row['sample_size'],
		);
	}

	public function list_items( string $state = '', string $topic = '', string $search = '', int $page = 1, int $limit = 25, int $before = 0 ): array {
		$values = array( $this->queue );
		$where = array( '1=1' );
		foreach ( array( 'status' => $state, 'topic' => $topic ) as $field => $value ) {
			if ( '' !== $value ) {
				$where[] = "$field=%s";
				$values[] = $value;
			}
		}
		if ( '' !== $search ) {
			$where[] = ctype_digit( $search ) ? 'resource_id=%d' : 'event_uuid=%s';
			$values[] = $search;
		}
		if ( $before > 0 ) {
			$where[] = 'id<%d';
			$values[] = $before;
		}
		$limit = max( 1, min( 100, $limit ) );
		$values[] = $limit;
		$values[] = ( max( 1, min( 100, $page ) ) - 1 ) * $limit;
		$rows = $this->rows( $this->db->prepare(
			'SELECT id,event_uuid,topic,resource_id,status,attempts,last_http_status,last_latency_ms,last_error,created_at,next_attempt_at
			FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d OFFSET %d', $values
		) );
		foreach ( $rows as &$row ) {
			foreach ( array( 'id','resource_id','attempts','last_http_status','last_latency_ms' ) as $field ) {
				if ( null !== $row[ $field ] ) {
					$row[ $field ] = (int) $row[ $field ];
				}
			}
		}
		return $rows;
	}

	/** Read only the numeric code via wpdb. Never retry an uncertain rollback. */
	private function rollback_after_error( bool $can_retry ): int {
		$errno = 0;
		try {
			if ( $can_retry && '' !== $this->db->last_error ) {
				$errno = (int) $this->db->get_var( 'SHOW ERRORS LIMIT 1', 1 );
			}
		} finally {
			$rolled_back = $this->db->query( 'ROLLBACK' );
		}
		return false === $rolled_back ? 0 : $errno;
	}
}
