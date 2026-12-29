<?php
/**
 * Unit tests for deterministic idempotency keys, HMAC-SHA256 signatures, and URL validation.
 *
 * @package WcOutboxDispatcher\Tests\Unit
 */

declare(strict_types=1);

namespace WcOutboxDispatcher\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WcOutboxDispatcher\Security\Signer;

final class SignerTest extends TestCase {

	public function test_idempotency_key_is_deterministic_and_scoped_by_target(): void {
		$uuid = '550e8400-e29b-41d4-a716-446655440000';
		$k1   = Signer::build_idempotency_key( $uuid, 'https://erp.example.com/webhooks', 'v1' );
		$k2   = Signer::build_idempotency_key( $uuid, 'https://erp.example.com/webhooks', 'v1' );
		$k3   = Signer::build_idempotency_key( $uuid, 'https://crm.example.com/webhooks', 'v1' );

		$this->assertSame( $k1, $k2 );
		$this->assertNotSame( $k1, $k3 );
		$this->assertSame( 64, strlen( $k1 ) );
	}

	public function test_signature_roundtrip_and_tamper_detection(): void {
		$payload   = '{"event":"order.created","order_id":1042}';
		$timestamp = 1766990400;
		$secret    = 'test-secret-key-rotating-daily';

		$signature = Signer::sign_payload( $payload, $timestamp, $secret );

		$this->assertStringStartsWith( 'v1=', $signature );
		$this->assertTrue( Signer::verify_signature( $payload, $timestamp, $secret, $signature ) );
		$this->assertFalse( Signer::verify_signature( $payload . ' ', $timestamp, $secret, $signature ) );
		$this->assertFalse( Signer::verify_signature( $payload, $timestamp + 1, $secret, $signature ) );
	}
}