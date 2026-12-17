<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Storage\Schema;

global $wpdb;

$checks = array();
$assert = static function ( bool $condition, string $name ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'Failed: ' . $name . PHP_EOL );
		exit( 1 );
	}

	$checks[] = $name;
};

$expired_attempt = 'b0000000-0000-4000-8000-000000000001';
$future_attempt  = 'b0000000-0000-4000-8000-000000000002';
$now             = gmdate( 'Y-m-d H:i:s' );
$base_attempt    = array(
	'session_hash'        => hash( 'sha256', 'synthetic-session' ),
	'project_id'          => '40000000-0000-4000-8000-000000000001',
	'plan_id'             => '50000000-0000-4000-8000-000000000001',
	'merchant_account_id' => '60000000-0000-4000-8000-000000000001',
	'upstream_id'         => null,
	'status'              => 'pending',
	'action_type'         => 'none',
	'action_payload'      => null,
	'request_payload'     => null,
	'last_error_code'     => null,
	'poll_count'          => 0,
	'next_poll_at'        => null,
	'created_at'          => $now,
	'updated_at'          => $now,
);

foreach (
	array(
		array( $expired_attempt, 'b1000000-0000-4000-8000-000000000001', gmdate( 'Y-m-d H:i:s', time() - 60 ) ),
		array( $future_attempt, 'b1000000-0000-4000-8000-000000000002', gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ),
	) as $entry
) {
	$wpdb->insert(
		Schema::attempts_table(),
		array_merge(
			$base_attempt,
			array(
				'attempt_id'      => $entry[0],
				'idempotency_key' => $entry[1],
				'expires_at'      => $entry[2],
			)
		)
	);
}

$expired_event = 'b2000000-0000-4000-8000-000000000001';
$future_event  = 'b2000000-0000-4000-8000-000000000002';

foreach (
	array(
		array( $expired_event, gmdate( 'Y-m-d H:i:s', time() - 60 ) ),
		array( $future_event, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ),
	) as $entry
) {
	$wpdb->insert(
		Schema::events_table(),
		array(
			'event_id'           => $entry[0],
			'event_type'         => 'webhook.test',
			'project_id'         => '40000000-0000-4000-8000-000000000001',
			'payment_request_id' => null,
			'payload_hash'       => hash( 'sha256', $entry[0] ),
			'status'             => 'processed',
			'attempt_count'      => 0,
			'last_error_code'    => null,
			'received_at'        => $now,
			'processed_at'       => $now,
			'next_attempt_at'    => null,
			'expires_at'         => $entry[1],
		)
	);
}

$expired_session = hash( 'sha256', 'expired-customer-session' );
$future_session  = hash( 'sha256', 'future-customer-session' );

foreach (
	array(
		array( $expired_session, gmdate( 'Y-m-d H:i:s', time() - 60 ) ),
		array( $future_session, gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ),
	) as $entry
) {
	$wpdb->insert(
		Schema::customer_sessions_table(),
		array(
			'session_hash'  => $entry[0],
			'project_id'    => '40000000-0000-4000-8000-000000000001',
			'customer_hash' => hash( 'sha256', $entry[0] ),
			'platform'      => 'discord',
			'token_payload' => 'synthetic-encrypted-token',
			'created_at'    => $now,
			'updated_at'    => $now,
			'expires_at'    => $entry[1],
		)
	);
}

do_action( PluginConfiguration::CLEANUP_HOOK );

$attempt_exists = static fn ( string $id ): bool => (bool) $wpdb->get_var(
	$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $id )
);
$event_exists   = static fn ( string $id ): bool => (bool) $wpdb->get_var(
	$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %s', Schema::events_table(), $id )
);
$session_exists = static fn ( string $id ): bool => (bool) $wpdb->get_var(
	$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE session_hash = %s', Schema::customer_sessions_table(), $id )
);

$assert( ! $attempt_exists( $expired_attempt ), 'expired checkout attempt is deleted' );
$assert( $attempt_exists( $future_attempt ), 'unexpired checkout attempt is retained' );
$assert( ! $event_exists( $expired_event ), 'expired webhook event is deleted' );
$assert( $event_exists( $future_event ), 'unexpired webhook event is retained' );
$assert( ! $session_exists( $expired_session ), 'expired customer session is deleted' );
$assert( $session_exists( $future_session ), 'unexpired customer session is retained' );

fwrite(
	STDOUT,
	wp_json_encode(
		array(
			'status' => 'ok',
			'checks' => $checks,
		),
		JSON_PRETTY_PRINT
	) . PHP_EOL
);
