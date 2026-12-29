<?php
declare(strict_types=1);

namespace WcOutboxDispatcher;

use WcOutboxDispatcher\Security\Signer;

final class Config {
	public static function target(): string {
		$value = defined( 'WC_OUTBOX_TARGET_URL' ) ? WC_OUTBOX_TARGET_URL : get_option( 'wc_outbox_target_url', '' );
		return is_string( $value ) && Signer::is_safe_target_url( $value ) ? $value : '';
	}

	public static function secret(): string {
		$value = defined( 'WC_OUTBOX_SIGNING_SECRET' ) ? WC_OUTBOX_SIGNING_SECRET : get_option( 'wc_outbox_signing_secret', '' );
		return is_string( $value ) && strlen( trim( $value ) ) >= 32 ? $value : '';
	}
}
