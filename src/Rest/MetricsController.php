<?php
declare(strict_types=1);

namespace WcOutboxDispatcher\Rest;

use WcOutboxDispatcher\Outbox\Repository;

final class MetricsController {
	public function __construct( private Repository $repo ) {}

	public function register_routes(): void {
		foreach ( array( 'metrics', 'items', 'requeue' ) as $name ) {
			register_rest_route( 'wc-outbox/v1', '/' . $name, array(
				'methods' => 'requeue' === $name ? 'POST' : 'GET',
				'permission_callback' => static fn() => current_user_can( 'manage_woocommerce' ),
				'callback' => function ( \WP_REST_Request $request ) use ( $name ) {
					try {
						return $this->$name( $request );
					} catch ( \RuntimeException $error ) {
						return new \WP_Error( 'outbox_unavailable', __( 'The queue is unavailable.', 'wc-outbox-dispatcher' ), array( 'status' => 503 ) );
					}
				},
			) );
		}
	}

	private function metrics( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( array(
			'counts' => $this->repo->counts_by_status(),
			'count_limit' => Repository::COUNT_LIMIT,
			'latency_24h' => $this->repo->latency_percentiles_24h(),
			'generated_at' => gmdate( DATE_ATOM ),
		) );
	}

	private function items( \WP_REST_Request $request ): \WP_REST_Response {
		$state = $request['status'] ?? '';
		$topic = $request['topic'] ?? '';
		$search = $request['search'] ?? '';
		$page = $request['page'] ?? 1;
		$limit = $request['per_page'] ?? 25;
		$before = $request['before'] ?? 0;
		if ( ! in_array( $state, array_merge( array( '' ), Repository::STATES ), true )
			|| ! in_array( $topic, array( '', 'order.created', 'order.status_changed' ), true )
			|| ! is_string( $search ) || ( '' !== $search && ! wp_is_uuid( $search ) && ! Repository::ids( array( $search ) ) )
			|| ! Repository::ids( array( $page, $limit ) ) || $page > 100 || $limit > 100
			|| ( 0 !== $before && ! Repository::ids( array( $before ) ) ) ) {
			return $this->invalid();
		}
		return new \WP_REST_Response( array( 'items' => $this->repo->list_items(
			$state, $topic, $search, (int) $page, (int) $limit, (int) $before
		) ) );
	}

	private function requeue( \WP_REST_Request $request ): \WP_REST_Response {
		$ids = Repository::ids( $request['ids'] );
		return $ids ? new \WP_REST_Response( array( 'requeued' => $this->repo->requeue_items( $ids ) ) ) : $this->invalid();
	}

	private function invalid(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'error' => __( 'Invalid outbox parameters.', 'wc-outbox-dispatcher' ) ), 400 );
	}
}
