<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\Schema;

global $wpdb;

$checks       = array();
$status_calls = 0;

$assert = static function ( bool $condition, string $name ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'Failed: ' . $name . PHP_EOL );
		exit( 1 );
	}

	$checks[] = $name;
};

$project_id                  = '40000000-0000-4000-8000-000000000001';
$payment_request_id          = '70000000-0000-4000-8000-000000000001';
$secret                      = str_repeat( 'ab', 32 );
$protector                   = new SecretProtector();
$settings                    = get_option( PluginConfiguration::SETTINGS_OPTION, array() );
$settings['webhook_secret']  = $protector->encrypt( $secret );
$settings['last_webhook_at'] = '';
update_option( PluginConfiguration::SETTINGS_OPTION, $settings, false );

$filter = static function ( $preempt, array $args, string $url ) use ( &$status_calls, $assert, $payment_request_id ) {
	if ( 'GET' !== strtoupper( (string) ( $args['method'] ?? '' ) ) || ! str_contains( $url, '/payment-requests/' . $payment_request_id ) ) {
		return $preempt;
	}

	++$status_calls;
	if ( 1 === $status_calls ) {
		return array(
			'headers'  => array( 'retry-after' => '900' ),
			'body'     => '<html>Rate limited</html>',
			'response' => array( 'code' => 429 ),
		);
	}
	$assert( 'Bearer synthetic-project-api-key-for-integration-tests' === ( $args['headers']['Authorization'] ?? '' ), 'webhook reconciliation uses project authorization' );

	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => wp_json_encode(
			array(
				'ok'         => true,
				'request_id' => wp_generate_uuid4(),
				'code'       => 200,
				'data'       => array(
					'payment_request_id' => $payment_request_id,
					'status'             => 'completed',
					'provider'           => 'stripe',
				),
			),
			JSON_UNESCAPED_SLASHES
		),
		'response' => array(
			'code'    => 200,
			'message' => 'Synthetic response',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};

add_filter( 'pre_http_request', $filter, 10, 3 );

$dispatch = static function ( array $event, ?int $timestamp = null, ?string $project_header = null, ?string $override_signature = null ) use ( $secret, $project_id ) {
	$raw       = wp_json_encode( $event, JSON_UNESCAPED_SLASHES );
	$timestamp = $timestamp ?? time();
	$signature = $override_signature ?? hash_hmac( 'sha256', $timestamp . '.' . $raw, $secret );
	$request   = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/webhooks' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'x-project-id', $project_header ?? $project_id );
	$request->set_header( 'x-webhook-signature', 'v1=' . $signature . ',t=' . $timestamp );
	$request->set_body( $raw );

	return rest_do_request( $request );
};

$completed_event = array(
	'id'             => '90000000-0000-4000-8000-000000000001',
	'event'          => 'payment-request.completed',
	'created_at'     => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
	'schema_version' => 'v1',
	'data'           => array(
		'project_id'         => $project_id,
		'payment_request_id' => $payment_request_id,
		'amount'             => '19.99',
		'currency'           => 'USD',
		'settled_at'         => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
		'is_test'            => true,
	),
);

$accepted = $dispatch( $completed_event );
$assert( 202 === $accepted->get_status(), 'verified webhook is accepted quickly' );
$assert( '' !== get_option( PluginConfiguration::SETTINGS_OPTION )['last_webhook_at'], 'verified receipt records delivery for the current webhook' );
$assert( 'accepted' === ( $accepted->get_data()['status'] ?? '' ), 'accepted response is minimal' );

$duplicate = $dispatch( $completed_event );
$assert( 200 === $duplicate->get_status(), 'duplicate webhook is acknowledged' );
$assert( 'duplicate' === ( $duplicate->get_data()['status'] ?? '' ), 'duplicate is identified without side effects' );

$event_count = (int) $wpdb->get_var(
	$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_id = %s', Schema::events_table(), $completed_event['id'] )
);
$assert( 1 === $event_count, 'duplicate event ID has one ledger row' );

$events   = new \BotSubscription\Checkout\Storage\WebhookEventRepository();
$event_id = $completed_event['id'];
$settings = get_option( PluginConfiguration::SETTINGS_OPTION );
update_option( PluginConfiguration::SETTINGS_OPTION, array_merge( $settings, array( 'project_id' => wp_generate_uuid4() ) ), false );
do_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, $event_id );
$assert( 0 === $status_calls && 'accepted' === $events->find( $event_id )['status'], 'a different project leaves queued events untouched' );
update_option( PluginConfiguration::SETTINGS_OPTION, $settings, false );
$wpdb->update(
	Schema::attempts_table(),
	array(
		'status'       => 'pending',
		'updated_at'   => '2020-01-01 00:00:00',
		'next_poll_at' => null,
	),
	array( 'upstream_id' => $payment_request_id )
);
do_action( PluginConfiguration::RECONCILIATION_HOOK );
$assert( 1 === $status_calls && 'accepted' === $events->find( $event_id )['status'], 'a rate-limited project stops the batch before reading the same payment for an event' );
$status_calls = 0;
$fail_lookup  = static function ( string $sql ): string {
	return str_contains( $sql, 'WHERE upstream_id =' ) ? 'SELECT * FROM botsubscription_missing_test_table' : $sql;
};
$suppress     = $wpdb->suppress_errors();
add_filter( 'query', $fail_lookup );
do_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, $event_id );
remove_filter( 'query', $fail_lookup );
$wpdb->suppress_errors( $suppress );
$failed = $events->find( $event_id );
$assert( 'retry' === $failed['status'] && 0 === $status_calls, 'failed lookup does not discard an accepted event' );
$assert( strtotime( $failed['next_attempt_at'] . ' UTC' ) === wp_next_scheduled( PluginConfiguration::PROCESS_WEBHOOK_HOOK, array( $event_id ) ), 'a short retry replaces the original queued callback' );
$events->update( $event_id, array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
$second       = $completed_event;
$second['id'] = wp_generate_uuid4();
$assert( 202 === $dispatch( $second )->get_status(), 'a second event is due in the same batch' );
// Only the event queue should be due for this pass, including when several fixtures share an upstream ID.
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + 900 ) ), array( 'project_id' => $project_id ) );
$wpdb->update( Schema::events_table(), array( 'received_at' => '2020-01-01 00:00:00' ), array( 'event_id' => $event_id ) );
$before = time();
do_action( PluginConfiguration::RECONCILIATION_HOOK );
$assert( 1 === $status_calls && 'accepted' === $events->find( $second['id'] )['status'] && 'retry' === $events->find( $event_id )['status'], 'a rate-limited event leaves the rest of the batch untouched' );
$retry = $events->find( $event_id );
$next  = strtotime( $retry['next_attempt_at'] . ' UTC' );
$assert( $next >= $before + 900 && wp_next_scheduled( PluginConfiguration::PROCESS_WEBHOOK_HOOK, array( $event_id ) ) === $next, 'webhook retry respects the upstream delay' );
do_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, $event_id );
$assert( 1 === $status_calls && $retry === $events->find( $event_id ), 'early callback leaves the retry budget intact' );
$overlap       = $completed_event;
$overlap['id'] = wp_generate_uuid4();
$assert( 202 === $dispatch( $overlap )->get_status(), 'overlapping event accepted' );
$late_limit = static function () use ( $events, $overlap ): array {
	$events->update( $overlap['id'], array( 'status' => 'processed' ) );
	wp_clear_scheduled_hook( PluginConfiguration::PROCESS_WEBHOOK_HOOK, array( $overlap['id'] ) );
	return array(
		'headers'  => array( 'retry-after' => '900' ),
		'body'     => '{}',
		'response' => array( 'code' => 429 ),
	);
};
add_filter( 'pre_http_request', $late_limit, 20 );
do_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, $overlap['id'] );
remove_filter( 'pre_http_request', $late_limit, 20 );
$assert( 'processed' === $events->find( $overlap['id'] )['status'] && false === wp_next_scheduled( PluginConfiguration::PROCESS_WEBHOOK_HOOK, array( $overlap['id'] ) ), 'a late rate limit cannot reopen an event processed by another worker' );
$assert( ! $events->update( $event_id, array( 'status' => 'failed' ), $failed ) && $retry === $events->find( $event_id ), 'an obsolete worker cannot override a newer retry deadline' );
$fail_status_read = static function ( string $sql ): string {
	static $failed_once = false;
	if ( ! $failed_once && str_contains( $sql, 'SELECT * FROM' ) && str_contains( $sql, 'WHERE attempt_id =' ) ) {
		$failed_once = true;
		return 'SELECT * FROM botsubscription_missing_test_table';
	}
	return $sql;
};
$suppress         = $wpdb->suppress_errors();
add_filter( 'query', $fail_status_read );
do_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, $second['id'] );
remove_filter( 'query', $fail_status_read );
$wpdb->suppress_errors( $suppress );
$assert( 'retry' === $events->find( $second['id'] )['status'], 'a transient status read failure retries the event' );
$events->update( $event_id, array( 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ) );
do_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, $completed_event['id'] );
$processed = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE event_id = %s', Schema::events_table(), $completed_event['id'] ),
	ARRAY_A
);
$assert( 'processed' === ( $processed['status'] ?? '' ), 'accepted payment webhook is processed asynchronously' );
$assert( hash( 'sha256', wp_json_encode( $completed_event, JSON_UNESCAPED_SLASHES ) ) === ( $processed['payload_hash'] ?? '' ), 'ledger retains only the payload hash' );

$attempt_status = $wpdb->get_var(
	$wpdb->prepare( 'SELECT status FROM %i WHERE upstream_id = %s', Schema::attempts_table(), $payment_request_id )
);
$assert( 'completed' === $attempt_status, 'verified event reconciles authoritative completed status' );

$failed_event          = $completed_event;
$failed_event['id']    = '90000000-0000-4000-8000-000000000002';
$failed_event['event'] = 'payment-request.failed';
unset( $failed_event['data']['settled_at'] );

$failed_response = $dispatch( $failed_event );
$assert( 202 === $failed_response->get_status(), 'out-of-order terminal event is accepted' );
do_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, $failed_event['id'] );
$attempt_status = $wpdb->get_var(
	$wpdb->prepare( 'SELECT status FROM %i WHERE upstream_id = %s', Schema::attempts_table(), $payment_request_id )
);
$assert( 'completed' === $attempt_status, 'out-of-order event cannot reopen authoritative terminal state' );

$raw_completed              = wp_json_encode( $completed_event, JSON_UNESCAPED_SLASHES );
$tamper_timestamp           = time();
$valid_signature            = hash_hmac( 'sha256', $tamper_timestamp . '.' . $raw_completed, $secret );
$tampered                   = $completed_event;
$tampered['id']             = '90000000-0000-4000-8000-000000000003';
$tampered['data']['amount'] = '999.99';
$tampered_response          = $dispatch( $tampered, $tamper_timestamp, $project_id, $valid_signature );
$assert( 401 === $tampered_response->get_status(), 'modified body with old signature is rejected' );

$stale          = $completed_event;
$stale['id']    = '90000000-0000-4000-8000-000000000004';
$stale_response = $dispatch( $stale, time() - 345601 );
$assert( 400 === $stale_response->get_status(), 'stale signed webhook is rejected' );

$wrong_project          = $completed_event;
$wrong_project['id']    = '90000000-0000-4000-8000-000000000005';
$wrong_project_response = $dispatch( $wrong_project, null, '50000000-0000-4000-8000-000000000001' );
$assert( 403 === $wrong_project_response->get_status(), 'signed webhook with wrong project header is rejected' );

$unknown_event    = array(
	'id'             => '90000000-0000-4000-8000-000000000006',
	'event'          => 'project.updated',
	'created_at'     => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
	'schema_version' => 'v1',
	'data'           => array( 'project_id' => $project_id ),
);
$unknown_response = $dispatch( $unknown_event );
$assert( 202 === $unknown_response->get_status(), 'forward-compatible event is acknowledged' );
do_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, $unknown_event['id'] );
$unknown_status = $wpdb->get_var(
	$wpdb->prepare( 'SELECT status FROM %i WHERE event_id = %s', Schema::events_table(), $unknown_event['id'] )
);
$assert( 'ignored' === $unknown_status, 'unsupported event is retained as ignored' );

$event_columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', Schema::events_table() ) );
$assert( ! in_array( 'raw_body', $event_columns, true ), 'event ledger has no raw body column' );
$assert( $status_calls >= 2, 'payment events trigger authoritative status reads' );

remove_filter( 'pre_http_request', $filter, 10 );

fwrite(
	STDOUT,
	wp_json_encode(
		array(
			'status'       => 'ok',
			'checks'       => $checks,
			'status_calls' => $status_calls,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . PHP_EOL
);
