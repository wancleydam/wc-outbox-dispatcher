<?php
declare(strict_types=1);

namespace WcOutboxDispatcher\Admin;

use WcOutboxDispatcher\Config;
use WcOutboxDispatcher\Outbox\Repository;

/** Server-rendered controls. No assets or queue reads on unrelated screens. */
final class Page {
	private const SLUG = 'wc-outbox-dispatcher';

	public static function register(): void {
		$name = __( 'Outbox Dispatcher', 'wc-outbox-dispatcher' );
		$hook = add_submenu_page( 'woocommerce', $name, $name, 'manage_woocommerce', self::SLUG, array( self::class, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, static function (): void {
				wp_enqueue_style( 'wc-outbox-admin', plugins_url( 'assets/admin.css', WC_OUTBOX_PLUGIN_FILE ), array( 'dashicons' ), WC_OUTBOX_VERSION );
			} );
		}
	}

	private static function authorize(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Access denied.', 'wc-outbox-dispatcher' ), '', array( 'response' => 403 ) );
		}
	}

	private static function url( array $args = array() ): string {
		return add_query_arg( array( 'page' => self::SLUG ) + $args, admin_url( 'admin.php' ) );
	}

	public static function requeue(): void {
		self::authorize();
		check_admin_referer( 'wc_outbox_requeue' );
		$ids = Repository::ids( wp_unslash( $_POST['ids'] ?? array() ) );
		if ( ! $ids ) {
			wp_die( esc_html__( 'Select at least one dead event.', 'wc-outbox-dispatcher' ), '', array( 'response' => 400, 'back_link' => true ) );
		}
		try {
			$total = ( new Repository() )->requeue_items( $ids );
		} catch ( \RuntimeException $error ) {
			wp_die( esc_html__( 'The queue is unavailable. Check the event status before trying again.', 'wc-outbox-dispatcher' ), '', array( 'response' => 503 ) );
		}
		wp_safe_redirect( self::url( array( 'requeued' => $total ) ) );
		exit;
	}

	public static function render(): void {
		self::authorize();
		$labels = array(
			''          => __( 'All events', 'wc-outbox-dispatcher' ),
			'pending'   => __( 'Pending', 'wc-outbox-dispatcher' ),
			'claimed'   => __( 'Claimed', 'wc-outbox-dispatcher' ),
			'delivered' => __( 'Delivered', 'wc-outbox-dispatcher' ),
			'dead'      => __( 'Dead letters', 'wc-outbox-dispatcher' ),
		);
		$icons = array( 'pending' => 'clock', 'claimed' => 'update', 'delivered' => 'yes-alt', 'dead' => 'warning' );
		$status = $_GET['status'] ?? 'dead';
		$status = is_string( $status ) && isset( $labels[ $status ] ) ? $status : 'dead';
		$before = Repository::ids( array( $_GET['before'] ?? 0 ) )[0] ?? 0;
		$search = isset( $_GET['search'] ) && is_string( $_GET['search'] ) ? trim( wp_unslash( $_GET['search'] ) ) : '';
		$invalid = '' !== $search && ! wp_is_uuid( $search ) && ! Repository::ids( array( $search ) );
		$repo = new Repository();
		try {
			$counts = $repo->counts_by_status();
			$latency = $repo->latency_percentiles_24h();
			$rows = $invalid ? array() : $repo->list_items( $status, '', $search, 1, 26, $before );
		} catch ( \RuntimeException $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The queue is unavailable. Check the database connection.', 'wc-outbox-dispatcher' ) . '</p></div>';
			return;
		}
		$more = count( $rows ) > 25;
		if ( $more ) {
			array_pop( $rows );
		}
		$can_replay = in_array( 'dead', array_column( $rows, 'status' ), true );
		$filter = array( 'status' => $status, 'search' => $invalid ? '' : $search );
		$target_ready = '' !== Config::target();
		$secret_ready = '' !== Config::secret();
		$ready = $target_ready && $secret_ready;
		$columns = array(
			'id'              => __( 'Event ID', 'wc-outbox-dispatcher' ),
			'topic'           => __( 'Topic', 'wc-outbox-dispatcher' ),
			'resource_id'     => __( 'Order', 'wc-outbox-dispatcher' ),
			'status'          => __( 'Status', 'wc-outbox-dispatcher' ),
			'attempts'        => __( 'Attempts', 'wc-outbox-dispatcher' ),
			'last_http_status'=> 'HTTP',
			'last_error'      => __( 'Error code', 'wc-outbox-dispatcher' ),
			'created_at'      => __( 'Created (UTC)', 'wc-outbox-dispatcher' ),
		);
		?>
		<div class="wrap" id="wc-outbox">
			<header class="wo-head">
				<div><h1>WC Outbox Dispatcher</h1>
				<p><?php esc_html_e( 'Monitor order webhooks and retry failed deliveries.', 'wc-outbox-dispatcher' ); ?></p></div>
				<a class="wo-btn" href="<?php echo esc_url( self::url( $filter + array( 'before' => $before ) ) ); ?>"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Refresh', 'wc-outbox-dispatcher' ); ?></a>
			</header>
			<hr class="wp-header-end">
			<?php if ( ! $ready ) : ?>
				<section class="wo-info">
					<h2><?php esc_html_e( 'Finish setting up delivery', 'wc-outbox-dispatcher' ); ?></h2>
					<?php if ( ! $target_ready ) : ?>
						<p><?php esc_html_e( 'Capture is off. Set WC_OUTBOX_TARGET_URL to the HTTPS receiver in wp-config.php.', 'wc-outbox-dispatcher' ); ?></p>
					<?php endif; ?>
					<?php if ( ! $secret_ready ) : ?>
						<p><?php esc_html_e( 'Sending is paused. Provide WC_OUTBOX_SIGNING_SECRET from a secure environment variable and configure the same key on the receiver.', 'wc-outbox-dispatcher' ); ?></p>
					<?php endif; ?>
				</section>
			<?php endif; ?>
			<?php if ( isset( $_GET['requeued'] ) && is_string( $_GET['requeued'] ) ) : ?>
				<p class="wo-info" role="status"><?php
				/* translators: %d is the number of requeued events. */
				echo esc_html( sprintf( __( 'Events requeued: %d', 'wc-outbox-dispatcher' ), absint( $_GET['requeued'] ) ) ); ?></p>
			<?php endif; ?>
			<nav class="wo-states" aria-label="<?php esc_attr_e( 'Filter events by status', 'wc-outbox-dispatcher' ); ?>">
			<?php foreach ( $counts as $state => $count ) : ?>
				<a href="<?php echo esc_url( self::url( array( 'status' => $state ) ) ); ?>" <?php if ( $state === $status && '' === $search ) { echo 'aria-current="page"'; } ?>>
					<span><span class="dashicons dashicons-<?php echo esc_attr( $icons[ $state ] ); ?>" aria-hidden="true"></span><?php echo esc_html( $labels[ $state ] ); ?></span>
					<strong><?php echo esc_html( number_format_i18n( min( $count, Repository::COUNT_LIMIT ) ) . ( $count > Repository::COUNT_LIMIT ? '+' : '' ) ); ?></strong>
				</a>
			<?php endforeach; ?>
			</nav>
			<div class="wo-latency">
				<strong><?php esc_html_e( 'Delivery latency', 'wc-outbox-dispatcher' ); ?></strong>
				<span><?php esc_html_e( 'Last 24 hours', 'wc-outbox-dispatcher' ); ?></span>
				<?php if ( $latency['sample_size'] ) : ?>
					<span>P50 <b><?php echo esc_html( number_format_i18n( $latency['p50_ms'] ) ); ?> ms</b></span>
					<span>P95 <b><?php echo esc_html( number_format_i18n( $latency['p95_ms'] ) ); ?> ms</b></span>
					<span><?php
					/* translators: %s is the number of recent worker outcomes. */
					echo esc_html( sprintf( _n( '%s outcome', '%s outcomes', $latency['sample_size'], 'wc-outbox-dispatcher' ), number_format_i18n( $latency['sample_size'] ) ) ); ?></span>
				<?php else : ?>
					<span><?php esc_html_e( 'No samples yet', 'wc-outbox-dispatcher' ); ?></span>
				<?php endif; ?>
			</div>
			<section class="wo-queue">
				<div class="wo-tools">
					<h2><?php esc_html_e( 'Event queue', 'wc-outbox-dispatcher' ); ?></h2>
					<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
						<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
						<label class="screen-reader-text" for="outbox-state"><?php esc_html_e( 'Status', 'wc-outbox-dispatcher' ); ?></label>
						<select id="outbox-state" name="status">
						<?php foreach ( $labels as $state => $label ) : ?>
							<option value="<?php echo esc_attr( $state ); ?>" <?php selected( $state, $status ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
						</select>
						<input name="search" type="search" maxlength="36" value="<?php echo esc_attr( substr( $search, 0, 36 ) ); ?>" aria-label="<?php esc_attr_e( 'Order ID or event UUID', 'wc-outbox-dispatcher' ); ?>" placeholder="<?php esc_attr_e( 'Order ID or event UUID', 'wc-outbox-dispatcher' ); ?>">
						<button class="wo-btn wo-filter"><?php esc_html_e( 'Filter', 'wc-outbox-dispatcher' ); ?></button>
					</form>
				</div>
				<?php if ( ! $rows ) : ?>
					<div class="wo-empty" role="status">
						<span class="dashicons dashicons-list-view" aria-hidden="true"></span>
						<h3><?php echo esc_html( $invalid ? __( 'Enter an order ID or event UUID.', 'wc-outbox-dispatcher' ) : __( 'No matching events', 'wc-outbox-dispatcher' ) ); ?></h3>
						<?php if ( '' !== $status || '' !== $search || $before ) : ?>
							<a href="<?php echo esc_url( self::url( array( 'status' => '' ) ) ); ?>"><?php esc_html_e( 'View all events', 'wc-outbox-dispatcher' ); ?></a>
						<?php endif; ?>
					</div>
				<?php else : ?>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<?php if ( $can_replay ) : ?>
						<?php wp_nonce_field( 'wc_outbox_requeue' ); ?>
						<input type="hidden" name="action" value="wc_outbox_requeue">
					<?php endif; ?>
					<div class="wo-table">
					<table aria-label="<?php esc_attr_e( 'Queue events', 'wc-outbox-dispatcher' ); ?>">
						<thead><tr>
							<?php if ( $can_replay ) : ?><th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Select', 'wc-outbox-dispatcher' ); ?></span></th><?php endif; ?>
							<?php foreach ( $columns as $label ) : ?><th scope="col"><?php echo esc_html( $label ); ?></th><?php endforeach; ?>
						</tr></thead>
						<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
							<?php if ( $can_replay ) : ?>
								<td class="wo-check">
								<?php if ( 'dead' === $row['status'] ) : ?>
									<input type="checkbox" name="ids[]" aria-label="<?php
									/* translators: %d is the queue ID. */
									echo esc_attr( sprintf( __( 'Select event %d', 'wc-outbox-dispatcher' ), $row['id'] ) ); ?>" value="<?php echo esc_attr( $row['id'] ); ?>">
								<?php endif; ?>
								</td>
							<?php endif; ?>
							<?php foreach ( $columns as $key => $label ) : ?>
								<td data-label="<?php echo esc_attr( $label ); ?>">
									<?php if ( 'status' === $key ) : ?>
										<span class="wo-status"><?php echo esc_html( $labels[ $row['status'] ] ?? $row['status'] ); ?></span>
									<?php elseif ( 'id' === $key ) : ?>
										<details><summary>#<?php echo esc_html( $row['id'] ); ?></summary><code><?php echo esc_html( $row['event_uuid'] ); ?></code></details>
									<?php else : ?>
										<?php echo esc_html( $row[ $key ] ?? '—' ); ?>
									<?php endif; ?>
								</td>
							<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
					</div>
					<footer>
						<?php if ( $can_replay ) : ?>
							<button class="wo-btn wo-primary"><?php esc_html_e( 'Requeue selected', 'wc-outbox-dispatcher' ); ?></button>
						<?php endif; ?>
						<?php if ( $before ) : ?><a class="wo-btn" href="<?php echo esc_url( self::url( $filter ) ); ?>"><?php esc_html_e( 'Newest', 'wc-outbox-dispatcher' ); ?></a><?php endif; ?>
						<?php if ( $more ) : ?><a class="wo-btn" href="<?php echo esc_url( self::url( $filter + array( 'before' => end( $rows )['id'] ) ) ); ?>"><?php esc_html_e( 'Older', 'wc-outbox-dispatcher' ); ?></a><?php endif; ?>
					</footer>
				</form>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}
}
