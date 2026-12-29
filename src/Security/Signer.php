<?php
declare(strict_types=1);

namespace WcOutboxDispatcher\Security;

final class Signer {
	public static function build_idempotency_key( string $identity, string $url, string $version = 'v1' ): string {
		return hash( 'sha256', "$identity|$url|$version" );
	}

	public static function sign_payload( string $payload, int $timestamp, #[\SensitiveParameter] string $secret ): string {
		if ( '' === trim( $secret ) ) {
			throw new \InvalidArgumentException( 'Missing signing key.' );
		}
		return 'v1=' . hash_hmac( 'sha256', $timestamp . '.' . $payload, $secret );
	}

	public static function verify_signature( string $payload, int $timestamp, #[\SensitiveParameter] string $secret, string $signature ): bool {
		return '' !== trim( $secret ) && hash_equals( self::sign_payload( $payload, $timestamp, $secret ), $signature );
	}

	/** Syntax only on checkout. WordPress performs network validation at dispatch. */
	public static function is_safe_target_url( string $url ): bool {
		if ( strlen( $url ) > 2048 || ! filter_var( $url, FILTER_VALIDATE_URL ) || str_contains( $url, '\\' ) ) {
			return false;
		}
		$p = wp_parse_url( $url );
		$host = strtolower( $p['host'] ?? '' );
		return 'https' === ( $p['scheme'] ?? '' ) && 443 === ( $p['port'] ?? 443 )
			&& ! array_intersect( array( 'user', 'pass', 'fragment', 'query' ), array_keys( $p ) )
			&& (bool) preg_match( '/\.[a-z]{2,63}$/D', $host )
			&& ! str_ends_with( $host, '.localhost' ) && ! str_ends_with( $host, '.local' );
	}
}
