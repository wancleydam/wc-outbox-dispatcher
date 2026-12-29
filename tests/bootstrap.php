<?php
declare(strict_types=1);

$core = getenv( 'OUTBOX_TEST_ROOT' );
if ( ! $core || ! is_file( $core . '/wp-includes/http.php' ) ) {
	throw new RuntimeException( 'Set OUTBOX_TEST_ROOT to the WordPress source directory.' );
}
require_once $core . '/wp-includes/http.php';
require_once dirname( __DIR__ ) . '/src/Security/Signer.php';
require_once dirname( __DIR__ ) . '/src/Dispatcher/Worker.php';
require_once dirname( __DIR__ ) . '/src/Outbox/Repository.php';
