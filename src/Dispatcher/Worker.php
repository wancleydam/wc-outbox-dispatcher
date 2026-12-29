<?php
declare(strict_types=1);

namespace WcOutboxDispatcher\Dispatcher;

use WcOutboxDispatcher\Config;
use WcOutboxDispatcher\Outbox\Repository;
use WcOutboxDispatcher\Security\Signer;

final class Worker {
	public function __construct( private Repository $repo ) {}

	public function process_batch( int $size = 50, int $seconds = 60 ): array {
		$stats = array_fill_keys( array( 'reclaimed', 'claimed', 'delivered', 'retried', 'dead', 'lost', 'paused' ), 0 );
		$secret = Config::secret();
		$url = Config::target();
		if ( '' === $secret || '' === $url ) {
			$stats['paused'] = 1;
			return $stats;
		}
		$end = hrtime( true ) + max( 1, $seconds ) * 1000000000;
		$stats['reclaimed'] = $this->repo->reap_stale_claims();
		for ( $i = 0; $i < min( 500, $size ) && hrtime( true ) < $end; ++$i ) {
			$job = $this->repo->claim();
			if ( null === $job ) {
				break;
			}
			++$stats['claimed'];
			$result = $this->dispatch( $job, $url, $secret );
			++$stats[ 'pending' === $result ? 'retried' : $result ];
		}
		return $stats;
	}

	private function dispatch( array $job, string $url, #[\SensitiveParameter] string $secret ): string {
		$body = $job['payload_json'];
		if ( $job['target_url'] !== $url || ! hash_equals( $job['payload_hash'], hash( 'sha256', $body ) ) ) {
			return $this->repo->finish( $job, 0, 0, 0, 'invalid_snapshot', true );
		}
		$time = time();
		$start = hrtime( true );
		$response = wp_safe_remote_post( $url, array(
			'timeout'             => 8,
			'redirection'         => 0,
			'limit_response_size' => 1024,
			'sslverify'           => true,
			'headers'             => array(
				'Content-Type'                => 'application/json; charset=utf-8',
				'X-WC-Outbox-Event-ID'        => $job['event_uuid'],
				'X-WC-Outbox-Topic'           => $job['topic'],
				'X-WC-Outbox-Idempotency-Key' => $job['idempotency_key'],
				'X-WC-Outbox-Timestamp'       => (string) $time,
				'X-WC-Outbox-Signature'       => Signer::sign_payload( $body, $time, $secret ),
			),
			'body' => $body,
		) );
		$ms = (int) round( ( hrtime( true ) - $start ) / 1000000 );
		$code = (int) wp_remote_retrieve_response_code( $response );
		$ok = 200 <= $code && $code < 300;
		$retry = 0 === $code || $code >= 500 || in_array( $code, array( 408, 425, 429 ), true );
		$error = $ok ? '' : ( 0 === $code ? 'transport_error' : 'http_' . $code );
		$delay = $retry ? self::retry_delay( (int) $job['attempts'], wp_remote_retrieve_header( $response, 'retry-after' ), time() ) : 0;
		return $this->repo->finish( $job, $code, $ms, $delay, $error, ! $retry );
	}

	public static function retry_delay( int $attempts, mixed $header, int $now ): int {
		if ( is_string( $header ) && ctype_digit( $header ) && (int) $header > 0 ) {
			return min( 3600, (int) $header );
		}
		if ( is_string( $header ) && strlen( $header ) <= 40 && str_ends_with( $header, ' GMT' ) ) {
			$date = \DateTimeImmutable::createFromFormat( DATE_RFC7231, $header, new \DateTimeZone( 'UTC' ) );
			if ( $date && $date->getTimestamp() > $now ) {
				return min( 3600, $date->getTimestamp() - $now );
			}
		}
		$base = min( 3600, 5 * ( 2 ** min( 10, max( 0, $attempts ) ) ) );
		return min( 3600, $base + random_int( 0, intdiv( $base, 4 ) ) );
	}
}
