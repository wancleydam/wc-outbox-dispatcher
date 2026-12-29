<?php
declare(strict_types=1);

require __DIR__ . '/sandbox.php';

// Count transaction boundaries without logging payloads or replacing wpdb.
function observe_transaction( callable $work, ?callable $inject = null ): array {
	global $wpdb;
	$trace = array();
	$watch = static function ( string $sql ) use ( &$trace, $inject ): string {
		if ( in_array( $sql, array( 'START TRANSACTION', 'SHOW ERRORS LIMIT 1', 'ROLLBACK', 'COMMIT' ), true ) ) {
			$trace[] = $sql;
		}
		return $inject ? $inject( $sql ) : $sql;
	};
	$before = $wpdb->suppress_errors;
	add_filter( 'query', $watch );
	try {
		$result = $work();
	} catch ( RuntimeException $failure ) {
		$result = $failure->getMessage();
	} finally {
		remove_filter( 'query', $watch );
	}
	check( $before === $wpdb->suppress_errors, 'database error reporting restored' );
	return array( $result, $trace );
}

reset_queue();
check( fixture( 901 ), 'saved a single pending event' );
$start = 'START TRANSACTION';
$show = 'SHOW ERRORS LIMIT 1';
$rollback = 'ROLLBACK';
$commit = 'COMMIT';
list( $job, $trace ) = observe_transaction( array( $repo, 'claim' ) );
check( is_array( $job ) && array( $start, $commit ) === $trace, 'claim has no diagnostic query on success' );

// Hold a real InnoDB row lock until the first attempt has timed out.
$locker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$previous_timeout = (int) $wpdb->get_var( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
try {
	$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
	$locker->query( $start );
	$id = $locker->get_var( $locker->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $q, $job['id'] ) );
	check( $id === $job['id'], 'second session locked the claimed row' );
	list( $result, $trace ) = observe_transaction(
		static fn() => $repo->finish( $job, 204, 7, 0 ),
		static function ( string $sql ) use ( $locker, $rollback ): string {
			if ( $rollback === $sql ) {
				$locker->query( 'COMMIT' );
			}
			return $sql;
		}
	);
	check( 'delivered' === $result && array( $start, $show, $rollback, $commit, $start, $commit ) === $trace, 'real lock timeout retries once after rollback' );
	check( '1' === $wpdb->get_var( "SELECT COUNT(*) FROM $h" ), 'one attempt recorded after contention' );
} finally {
	$locker->query( $rollback );
	$locker->close();
	$wpdb->query( $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', $previous_timeout ) );
}

// Have MySQL emit a numeric error with neutral text, without timing a deadlock race.
$conflict = "SIGNAL SQLSTATE '40001' SET MYSQL_ERRNO = 1213, MESSAGE_TEXT = 'fixture'";
$claim = array( $repo, 'claim' );
$match = static fn( string $sql ): bool => str_contains( $sql, 'FOR UPDATE SKIP LOCKED' );
list( $result, $trace ) = observe_transaction( $claim, static fn( $sql ) => $match( $sql ) ? $conflict : $sql );
check( 'Outbox read failed.' === $result && array( $start, $show, $rollback, $start, $show, $rollback, $start, $rollback ) === $trace, '1213 stops after three attempts and two diagnostics' );

$other = "SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 1644, MESSAGE_TEXT = 'Deadlock 1213'";
list( $result, $trace ) = observe_transaction( $claim, static fn( $sql ) => $match( $sql ) ? $other : $sql );
check( 'Outbox read failed.' === $result && array( $start, $show, $rollback ) === $trace, 'unrelated error with misleading text is never retried' );

list( $result, $trace ) = observe_transaction( $claim, static fn( $sql ) => $match( $sql ) ? $conflict : ( $show === $sql ? 'SELECT 0' : $sql ) );
check( 'Outbox read failed.' === $result && array( $start, $show, $rollback ) === $trace, 'missing diagnostic stops retry' );

list( $result, $trace ) = observe_transaction( $claim, static fn( $sql ) => $match( $sql ) ? $conflict : ( $rollback === $sql ? $other : $sql ) );
$wpdb->query( $rollback );
check( 'Outbox read failed.' === $result && array( $start, $show, $rollback ) === $trace, 'failed rollback stops retry' );

list( $result, $trace ) = observe_transaction( $claim, static fn( $sql ) => $commit === $sql ? $conflict : $sql );
$wpdb->query( $rollback );
check( 'Outbox write failed.' === $result && array( $start, $commit ) === $trace, 'uncertain commit is never retried' );
echo "SUCCESS $checks checks\n";
