<?php
/**
 * Plugin Name: WC Outbox Dispatcher
 * Plugin URI: https://github.com/wancleydambrovski/wc-outbox-dispatcher
 * Description: Queue signed WooCommerce order webhooks with retries and manual replay.
 * Version: 1.0.0
 * Requires at least: 7.2
 * Requires PHP: 8.4
 * WC requires at least: 11.4.1
 * WC tested up to: 11.4.1
 * Requires Plugins: woocommerce
 * Author: Wancley Dambrovski
 * License: GPL-2.0-or-later
 * Text Domain: wc-outbox-dispatcher
 * Domain Path: /languages
 */
declare(strict_types=1);

namespace WcOutboxDispatcher;

defined( 'ABSPATH' ) || exit;

define( 'WC_OUTBOX_VERSION', '1.0.0' );
define( 'WC_OUTBOX_DB_VERSION', '1.0.0' );
define( 'WC_OUTBOX_PLUGIN_FILE', __FILE__ );

spl_autoload_register( static function ( string $name ): void {
	$prefix = __NAMESPACE__ . '\\';
	if ( str_starts_with( $name, $prefix ) && preg_match( '/^[a-zA-Z0-9_\\\\]+$/D', $name ) ) {
		$path = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require_once $path;
		}
	}
} );

register_activation_hook( __FILE__, array( Schema\Migrator::class, 'activate' ) );
register_deactivation_hook( __FILE__, static function (): void {
	wp_clear_scheduled_hook( 'wc_outbox_cron_tick' );
} );
add_filter( 'cron_schedules', array( Schema\Migrator::class, 'interval' ) );
add_action( 'before_woocommerce_init', static function (): void {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );
add_action( 'plugins_loaded', static function (): void {
	if ( class_exists( 'WooCommerce' ) ) {
		( new Plugin() )->boot();
	}
}, 20 );
