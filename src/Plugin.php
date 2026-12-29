<?php
declare(strict_types=1);

namespace WcOutboxDispatcher;

use WcOutboxDispatcher\Admin\Page;
use WcOutboxDispatcher\Cli\OutboxCommand;
use WcOutboxDispatcher\Dispatcher\Worker;
use WcOutboxDispatcher\Outbox\Repository;
use WcOutboxDispatcher\Rest\MetricsController;
use WcOutboxDispatcher\Schema\Migrator;

final class Plugin {
	public function boot(): void {
		add_action( 'init', static function (): void {
			load_plugin_textdomain( 'wc-outbox-dispatcher', false, dirname( plugin_basename( WC_OUTBOX_PLUGIN_FILE ) ) . '/languages' );
		} );
		if ( WC_OUTBOX_DB_VERSION !== get_option( 'wc_outbox_db_version' ) && ! Migrator::upgrade() ) {
			add_action( 'admin_notices', static function (): void {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'Outbox database upgrade failed. Dispatch is paused.', 'wc-outbox-dispatcher' ) . '</p></div>';
			} );
			return;
		}
		add_action( 'woocommerce_new_order', array( $this, 'on_order_created' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_order_status_changed' ), 20, 4 );
		add_action( 'wc_outbox_cron_tick', static function (): void {
			try {
				( new Worker( new Repository() ) )->process_batch( 50, 15 );
			} catch ( \RuntimeException $error ) {
				wc_get_logger()->error( 'Scheduled queue processing failed.', array( 'source' => 'wc-outbox' ) );
			}
		} );
		add_action( 'rest_api_init', static function (): void {
			( new MetricsController( new Repository() ) )->register_routes();
		} );
		add_action( 'admin_menu', array( Page::class, 'register' ) );
		add_action( 'admin_post_wc_outbox_requeue', array( Page::class, 'requeue' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			$repo = new Repository();
			\WP_CLI::add_command( 'wc-outbox', new OutboxCommand( $repo, new Worker( $repo ) ) );
		}
	}

	public function on_order_created( int $order_id, ?\WC_Order $order = null ): void {
		$order ??= wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$this->capture( $order, 'order.created', array(
				'status'     => $order->get_status(),
				'created_at' => $order->get_date_created()?->format( DATE_ATOM ),
			) );
		}
	}

	public function on_order_status_changed( int $order_id, string $old_status, string $new_status, \WC_Order $order ): void {
		if ( $old_status !== $new_status ) {
			$this->capture( $order, 'order.status_changed', array( 'old_status' => $old_status, 'new_status' => $new_status ) );
		}
	}

	private function capture( \WC_Order $order, string $topic, array $fields ): void {
		$url = Config::target();
		if ( '' === $url ) {
			return;
		}
		$id = $order->get_id();
		$data = array( 'event' => $topic, 'order_id' => $id ) + $fields + array(
			'total'    => $order->get_total(),
			'currency' => $order->get_currency(),
		);
		if ( ! ( new Repository() )->enqueue( $topic, $id, $url, $data ) ) {
			wc_get_logger()->error( 'Failed to enqueue order event.', array( 'source' => 'wc-outbox', 'order_id' => $id, 'topic' => $topic ) );
			do_action( 'wc_outbox_enqueue_failed', $topic, $id );
		}
	}
}
