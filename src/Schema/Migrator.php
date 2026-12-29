<?php
/**
 * Database schema manager using dbDelta with explicit composite indexes.
 *
 * @package WcOutboxDispatcher\Schema
 */

declare(strict_types=1);

namespace WcOutboxDispatcher\Schema;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Migrator {

	public static function interval( array $schedules ): array {
		$schedules['wc_outbox_minute'] = array( 'interval' => 60, 'display' => 'WC Outbox (60 s)' );
		return $schedules;
	}

	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide || ! class_exists( 'WooCommerce' ) || ! self::upgrade() ) {
			wp_die( esc_html__( 'Activate WooCommerce and check database permissions on this site before activating WC Outbox.', 'wc-outbox-dispatcher' ) );
		}
	}

	public static function upgrade(): bool {
		global $wpdb;
		$key = 'wc_outbox_' . md5( DB_NAME . $wpdb->prefix );
		if ( '1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', $key ) ) ) {
			return false;
		}
		try {
			if ( version_compare( $wpdb->db_version(), '8.0', '<' ) || ! self::install_tables() ) {
				return false;
			}
			if ( 'wc_outbox_minute' !== wp_get_schedule( 'wc_outbox_cron_tick' ) ) {
				wp_clear_scheduled_hook( 'wc_outbox_cron_tick' );
				if ( ! wp_schedule_event( time() + 60, 'wc_outbox_minute', 'wc_outbox_cron_tick' ) ) {
					return false;
				}
			}
			if ( ! get_option( 'wc_outbox_store_id' ) ) {
				add_option( 'wc_outbox_store_id', wp_generate_uuid4(), '', false );
			}
			if ( ! wp_is_uuid( get_option( 'wc_outbox_store_id' ) ) ) {
				return false;
			}
			update_option( 'wc_outbox_db_version', WC_OUTBOX_DB_VERSION, true );
			return WC_OUTBOX_DB_VERSION === get_option( 'wc_outbox_db_version' );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
		}
	}

	public static function install_tables(): bool {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$outbox_table    = $wpdb->prefix . 'wc_webhook_outbox';
		$attempts_table  = $wpdb->prefix . 'wc_webhook_attempts';

		$sql_outbox = "CREATE TABLE {$outbox_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			event_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			idempotency_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			topic VARCHAR(48) CHARACTER SET ascii NOT NULL,
			resource_id BIGINT UNSIGNED NOT NULL,
			target_url TEXT NOT NULL,
			payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			payload_json TEXT NOT NULL,
			status VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'pending',
			attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
			max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 8,
			next_attempt_at DATETIME(3) NOT NULL,
			claim_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
			claimed_at DATETIME(3) NULL,
			last_http_status SMALLINT NULL,
			last_latency_ms INT UNSIGNED NULL,
			last_error VARCHAR(64) NULL,
			created_at DATETIME(3) NOT NULL,
			delivered_at DATETIME(3) NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uniq_event_uuid (event_uuid),
			UNIQUE KEY uniq_idempotency_key (idempotency_key),
			KEY idx_poll (status, next_attempt_at, id),
			KEY idx_claim_reaper (status, claimed_at),
			KEY idx_topic (topic,id),
			KEY idx_resource (resource_id),
			KEY idx_retention (status,delivered_at,id),
			KEY idx_list (status,id)
		) ENGINE=InnoDB {$charset_collate};";

		$sql_attempts = "CREATE TABLE {$attempts_table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			outbox_id BIGINT UNSIGNED NOT NULL,
			attempt_no SMALLINT UNSIGNED NOT NULL,
			http_status SMALLINT NULL,
			latency_ms INT UNSIGNED NOT NULL,
			error_code VARCHAR(100) NULL,
			created_at DATETIME(3) NOT NULL,
			PRIMARY KEY  (id),
			KEY idx_outbox_attempt (outbox_id, attempt_no),
			KEY idx_latency (created_at,id,latency_ms)
		) ENGINE=InnoDB {$charset_collate};";

		foreach ( array( $outbox_table => $sql_outbox, $attempts_table => $sql_attempts ) as $table => $sql ) {
			dbDelta( $sql );
			if ( '' !== $wpdb->last_error ) {
				return false;
			}
			$engine = $wpdb->get_var( $wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table
			) );
			if ( 'InnoDB' !== $engine ) {
				return false;
			}
			$fields = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
			$indexes = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
			$keys = array_column( $indexes, 'Key_name' );
			if ( $outbox_table === $table ) {
				foreach ( array( 'event_uuid', 'idempotency_key' ) as $column ) {
					$unique = array_values( array_filter( $indexes, static fn( $row ) => 'uniq_' . $column === $row['Key_name'] ) );
					if ( 1 !== count( $unique ) || (int) $unique[0]['Non_unique'] || $unique[0]['Column_name'] !== $column ) {
						return false;
					}
				}
			}
			preg_match_all( '/^\s*(\w+) (?:BIGINT|CHAR|VARCHAR|TEXT|LONGTEXT|SMALLINT|INT|DATETIME)\b/m', $sql, $columns );
			preg_match_all( '/KEY (\w+) \(/', $sql, $indices );
			if ( array_diff( $columns[1], $fields ) || array_diff( $indices[1], $keys ) || ! in_array( 'PRIMARY', $keys, true ) ) {
				return false;
			}
		}
		return true;
	}
}
