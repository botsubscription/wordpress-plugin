<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$concurrency_repository = new \BotSubscription\Checkout\Storage\AttemptRepository();
$concurrency_seed       = $concurrency_repository->find( $attempt_id );
$assert( is_array( $concurrency_seed ), 'concurrency fixture starts from a valid stored attempt' );
$concurrency_create = static function ( string $status ) use ( $concurrency_repository, $concurrency_seed ): string {
	$record                    = $concurrency_seed;
	$record['attempt_id']      = wp_generate_uuid4();
	$record['idempotency_key'] = wp_generate_uuid4();
	$record['status']          = $status;
	$record['action_type']     = 'redirect';
	$record['action_payload']  = 'synthetic-encrypted-action';
	$record['request_payload'] = 'synthetic-encrypted-request';
	$record['last_error_code'] = null;
	$record['next_poll_at']    = gmdate( 'Y-m-d H:i:s', time() + 60 );
	$concurrency_repository->create( $record );
	return $record['attempt_id'];
};

$concurrency_id = $concurrency_create( 'pending' );
$concurrency_repository->update( $concurrency_id, array( 'status' => 'completed' ) );
$concurrency_repository->update(
	$concurrency_id,
	array(
		'status'          => 'action_required',
		'action_type'     => 'redirect',
		'action_payload'  => 'stale-action',
		'request_payload' => 'stale-request',
		'last_error_code' => 'STALE_RESPONSE',
	)
);
$concurrency_row = $concurrency_repository->find( $concurrency_id );
$assert( 'completed' === $concurrency_row['status'] && 'none' === $concurrency_row['action_type'], 'completed attempts reject stale pending state and action resurrection' );
$assert( null === $concurrency_row['action_payload'] && null === $concurrency_row['request_payload'] && null === $concurrency_row['last_error_code'], 'rejected stale transitions discard all associated stale fields' );
$assert( null === $concurrency_row['next_poll_at'], 'terminal updates stop polling even when callers omit cleanup fields' );
$concurrency_repository->update( $concurrency_id, array( 'poll_count' => 42 ) );
$assert( 42 === (int) $concurrency_repository->find( $concurrency_id )['poll_count'], 'metadata-only updates retain their existing behavior' );

foreach ( array( 'failed', 'expired', 'cancelled' ) as $concurrency_terminal ) {
	$concurrency_id = $concurrency_create( $concurrency_terminal );
	$concurrency_repository->update( $concurrency_id, array( 'status' => 'pending' ) );
	$assert( $concurrency_terminal === $concurrency_repository->find( $concurrency_id )['status'], 'terminal attempts cannot be reopened by delayed pending responses' );
	$concurrency_repository->update( $concurrency_id, array( 'status' => 'completed' ) );
	$assert( 'completed' === $concurrency_repository->find( $concurrency_id )['status'], 'authoritative late completion supersedes failed expired or cancelled state' );
}

foreach ( array( 'completed', 'failed' ) as $concurrency_winner ) {
	$concurrency_id      = $concurrency_create( 'pending' );
	$concurrency_trigger = false;
	$concurrency_filter  = static function ( string $query ) use ( &$concurrency_filter, &$concurrency_trigger, $concurrency_id, $concurrency_winner, $concurrency_repository ): string {
		if ( ! $concurrency_trigger && str_starts_with( $query, 'UPDATE ' ) && str_contains( $query, $concurrency_id ) ) {
			$concurrency_trigger = true;
			remove_filter( 'query', $concurrency_filter );
			$concurrency_repository->update( $concurrency_id, array( 'status' => $concurrency_winner ) );
		}
		return $query;
	};
	add_filter( 'query', $concurrency_filter );
	$concurrency_repository->update(
		$concurrency_id,
		array(
			'status'         => 'completed' === $concurrency_winner ? 'action_required' : 'completed',
			'action_type'    => 'redirect',
			'action_payload' => 'stale-action',
		)
	);
	remove_filter( 'query', $concurrency_filter );
	$concurrency_row = $concurrency_repository->find( $concurrency_id );
	$assert( $concurrency_trigger, 'competing state write occurs between status read and conditional update' );
	$assert( 'completed' === $concurrency_row['status'] && 'none' === $concurrency_row['action_type'] && null === $concurrency_row['action_payload'], 'compare-and-swap preserves completion regardless of competing update order' );
}
