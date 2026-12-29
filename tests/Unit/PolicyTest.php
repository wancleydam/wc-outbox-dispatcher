<?php
declare(strict_types=1);

namespace WcOutboxDispatcher\Tests\Unit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use WcOutboxDispatcher\Security\Signer;
use WcOutboxDispatcher\Outbox\Repository;
use WcOutboxDispatcher\Dispatcher\Worker;

final class PolicyTest extends TestCase {
	public static function invalid_urls(): iterable {
		foreach ( array( '', 'http://shop.example.org', 'https://user:pw@example.org', 'https://localhost', 'https://127.0.0.1',
			'https://[::1]', 'https://a.local', 'https://internal.localhost', 'https://example.org:444', 'https://example.org?token=1',
			'https://example.org#x', "https://example.org\n", 'https://example.org/' . str_repeat( 'x', 2048 ) ) as $url ) {
			yield array( $url );
		}
		foreach ( array( '//example.org/path', '/hooks', 'https://example.org?', 'https://example.org#',
			'https://example.org:80', 'https://example.org/a\\b', 'https://example.org:65536' ) as $url ) {
			yield array( $url );
		}
	}

	#[DataProvider('invalid_urls')]
	public function test_invalid_target( string $url ): void {
		self::assertFalse( Signer::is_safe_target_url( $url ) );
	}

	public function test_https(): void {
		self::assertTrue( Signer::is_safe_target_url( 'https://ERP.example.org/hooks/orders' ) );
		self::assertTrue( Signer::is_safe_target_url( 'https://example.org/path%3Fv' ) );
		self::assertTrue( Signer::is_safe_target_url( 'https://erp.example.org:443/hooks/orders' ) );
	}

	public function test_ids(): void {
		foreach ( array( null, false, '1', array(), array( '1', -1 ), array( 0 ), array( 1.5 ), array( '1x' ),
			array( array( 1 ) ), array( true ), array( '01' ), array( '9999999999999999999999' ), range( 1, 101 ) ) as $bad ) {
			self::assertSame( array(), Repository::ids( $bad ) );
		}
		self::assertSame( array( 1, 2 ), Repository::ids( array( 1, '1', '2' ) ) );
	}

	public function test_retry_after(): void {
		self::assertSame( 12, Worker::retry_delay( 3, '12', 0 ) );
		self::assertSame( 60, Worker::retry_delay( 0, gmdate( DATE_RFC7231, 160 ), 100 ) );
		self::assertSame( 3600, Worker::retry_delay( 0, '999999999', 0 ) );
		self::assertSame( 3600, Worker::retry_delay( 9999, '', 0 ) );
		foreach ( array( '0', '-1', 'tomorrow', array(), gmdate( DATE_RFC7231, 30 ) ) as $value ) {
			$n = Worker::retry_delay( 2, $value, 100 );
			self::assertGreaterThanOrEqual( 20, $n );
			self::assertLessThanOrEqual( 25, $n );
		}
	}

	public function test_secret_required(): void {
		self::assertFalse( Signer::verify_signature( '{}', 20, '', '' ) );
		$this->expectException( \InvalidArgumentException::class );
		Signer::sign_payload( '{}', 20, '' );
	}
}
