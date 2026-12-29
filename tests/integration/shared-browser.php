<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Storage\AttemptRepository;
use BotSubscription\Checkout\Storage\CustomerSessionRepository;
use BotSubscription\Checkout\Storage\Schema;
use BotSubscription\Checkout\Storage\WebhookEventRepository;

// Continues after the first customer logged out with an unpaid top-up still open.
$shared_attempts = new AttemptRepository();
$shared_status   = new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $topup_attempt );
$shared_fields   = array( 'active_attempt_id', 'active_plan_attempt_id', 'active_topup_attempt_id' );
$shared_customer = $customer_user_id;
$shared_filter   = static function ( $preempt, array $args, string $url ) use ( $filter, $project_id, &$shared_customer ) {
	$result = $filter( $preempt, $args, $url );
	if ( is_array( $result ) && str_ends_with( (string) wp_parse_url( $url, PHP_URL_PATH ), '/projects/' . $project_id . '/oauth/session' ) ) {
		$body = json_decode( $result['body'], true );
		if ( isset( $body['data']['user'] ) ) {
			$body['data']['user']['user_id'] = $shared_customer;
			$result['body']                  = wp_json_encode( $body );
		}
	}
	return $result;
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $shared_filter, 10, 3 );

// Keep the open top-up away from its next provider check, which these scenarios do not simulate.
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ), array( 'attempt_id' => $topup_attempt ) );

$shared_bootstrap = static fn (): array => rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) )->get_data()['data'];
$shared_login     = static function ( string $user ) use ( &$shared_customer, &$customer_token, $auth_post, $assert, $project_id, $shared_bootstrap ): array {
	$shared_customer = $user;
	$customer_token  = 'synthetic.' . $user . '.signature';
	$context         = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/auth/context' ) )->get_data()['data'];
	$request         = $auth_post(
		'/botsubscription-checkout/v1/auth/exchange',
		array(
			'key'        => str_repeat( 'K', 43 ),
			'project_id' => $project_id,
		),
		$context['csrf_token']
	);
	$response        = apply_filters( 'rest_post_dispatch', rest_do_request( $request ), rest_get_server(), $request );
	$assert( 200 === $response->get_status() && true === $response->get_data()['data']['authentication']['authenticated'], 'login succeeds while WordPress rechecks permissions for the Allow header' );
	return $shared_bootstrap();
};
$shared_hidden    = static function ( array $data, int $status, string $scenario ) use ( $assert, $shared_status, $shared_fields, &$counts ): void {
	foreach ( $shared_fields as $field ) {
		$assert( array_key_exists( $field, $data ) && null === $data[ $field ], $scenario . ' does not reveal ' . $field );
	}
	$before   = $counts;
	$response = rest_do_request( $shared_status );
	if ( 404 === $status ) {
		++$before['customer_session'];
	}
	$assert( $status === $response->get_status() && $counts === $before, $scenario . ' cannot read the payment status or trigger a provider check' );
	$assert( ! str_contains( wp_json_encode( $response->get_data() ), 'checkout.stripe.com' ), $scenario . ' never receives the payment link' );
};

$shared_hidden( $shared_bootstrap(), 401, 'a signed-out browser' );

$shared_data = $shared_login( 'second-customer' );
$assert( true === $shared_data['authentication']['authenticated'], 'another customer can log in on the same browser' );
$shared_hidden( $shared_data, 404, 'the next customer after a logout' );
$assert( $authenticated_session_hash === $shared_attempts->find( $topup_attempt )['session_hash'], 'another login leaves earlier payments behind' );

// A separate scenario: the first customer logs in again before anyone else used the browser.
$_COOKIE[ $cookie_name ] = $authenticated_public_token;
$shared_data             = $shared_login( $customer_user_id );
$shared_own_token        = (string) $_COOKIE[ $cookie_name ];
$shared_own_hash         = $browser_session->hash( $shared_own_token );
$assert( $shared_own_hash !== $authenticated_session_hash && $shared_own_hash === $shared_attempts->find( $topup_attempt )['session_hash'], 'the same customer keeps their payments after logging in again' );
$assert( is_string( $shared_data['active_topup_attempt_id'] ), 'the same customer can still find an open top-up' );
$shared_view = rest_do_request( $shared_status );
$assert( 200 === $shared_view->get_status() && 'redirect' === $shared_view->get_data()['data']['action']['type'], 'the same customer can reopen the payment link' );

$wpdb->update( Schema::customer_sessions_table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'session_hash' => $shared_own_hash ) );
$shared_hidden( $shared_bootstrap(), 401, 'a browser with an expired login' );
$shared_hidden( $shared_login( 'second-customer' ), 404, 'the next customer after an expired login' );
$assert( $shared_own_hash === $shared_attempts->find( $topup_attempt )['session_hash'], 'an expired login does not hand payments to the next customer' );

// Reconnecting the site to another project keeps the earlier records until they expire.
$_COOKIE[ $cookie_name ] = $shared_own_token;
$shared_login( $customer_user_id );
$other_project = 'e0000000-0000-4000-8000-000000000001';
$wpdb->update( Schema::attempts_table(), array( 'project_id' => $other_project ), array( 'attempt_id' => $topup_attempt ) );
$assert( 404 === rest_do_request( $shared_status )->get_status(), 'payments of a previously connected project stay hidden' );
$wpdb->update(
	Schema::attempts_table(),
	array(
		'project_id'   => $project_id,
		'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ),
	),
	array( 'attempt_id' => $topup_attempt )
);

$shared_seed = $shared_attempts->find( $topup_attempt );
for ( $index = 0; $index < 50; ++$index ) {
	$shared_attempts->create(
		array_merge(
			$shared_seed,
			array(
				'attempt_id'      => wp_generate_uuid4(),
				'idempotency_key' => wp_generate_uuid4(),
				'upstream_id'     => wp_generate_uuid4(),
				'project_id'      => $other_project,
				'updated_at'      => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
			)
		)
	);
}
$shared_due = $shared_attempts->due_for_reconciliation( $project_id, 50 );
$assert( in_array( $topup_attempt, array_column( $shared_due, 'attempt_id' ), true ), 'an earlier project cannot crowd out current payment checks' );
$assert( array( $project_id ) === array_values( array_unique( array_column( $shared_due, 'project_id' ) ) ), 'scheduled checks read only the connected project' );
$assert( array() === $shared_attempts->due_for_reconciliation( '', 50 ), 'a disconnected site checks no payments' );
$wpdb->update( Schema::attempts_table(), array( 'project_id' => $project_id ), array( 'project_id' => $other_project ) );
$oldest = $shared_attempts->due_for_reconciliation( $project_id, 50 );
$assert( 50 === count( $oldest ) && ! in_array( $topup_attempt, array_column( $oldest, 'attempt_id' ), true ), 'the first batch is full' );
foreach ( $oldest as $failed ) {
	$shared_attempts->defer_failed_check( $failed, 900 );
}
$assert( in_array( $topup_attempt, array_column( $shared_attempts->due_for_reconciliation( $project_id ), 'attempt_id' ), true ), 'failed checks yield to the next due payment' );
$retry_row = $shared_attempts->find( $failed['attempt_id'] );
$assert( strtotime( $retry_row['next_poll_at'] . ' UTC' ) > time() + 890 && $retry_row['status'] === $failed['status'], 'failed checks preserve status and honor the service delay' );
$shared_attempts->defer_failed_check( $failed, 60 );
$assert( $retry_row === $shared_attempts->find( $failed['attempt_id'] ), 'a stale check cannot overwrite a newer deadline' );
foreach ( $oldest as $failed ) {
	$wpdb->delete( Schema::attempts_table(), array( 'attempt_id' => $failed['attempt_id'] ) );
}
$wpdb->delete( Schema::attempts_table(), array( 'project_id' => $other_project ) );

$overdue_id = wp_generate_uuid4();
$shared_attempts->create(
	array_merge(
		$shared_seed,
		array(
			'attempt_id'      => $overdue_id,
			'idempotency_key' => wp_generate_uuid4(),
			'upstream_id'     => null,
			'project_id'      => $other_project,
			'status'          => 'pending',
			'request_payload' => 'synthetic-encrypted-request',
			'created_at'      => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
		)
	)
);
// Without a connected project the hourly job makes no provider checks, which leaves only the local cleanup.
$connected_settings = get_option( PluginConfiguration::SETTINGS_OPTION );
update_option( PluginConfiguration::SETTINGS_OPTION, array_merge( $connected_settings, array( 'project_id' => '' ) ), false );
do_action( PluginConfiguration::RECONCILIATION_HOOK );
update_option( PluginConfiguration::SETTINGS_OPTION, $connected_settings, false );
$assert( null === $shared_attempts->find( $overdue_id )['request_payload'], 'the hourly job deletes an overdue encrypted request that lost its own expiry job' );
$assert( ! in_array( $overdue_id, $shared_attempts->overdue_request_payloads( PluginConfiguration::REQUEST_PAYLOAD_TTL_SECONDS ), true ), 'a deleted request is not processed again' );
$wpdb->delete( Schema::attempts_table(), array( 'project_id' => $other_project ) );
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ), array( 'attempt_id' => $topup_attempt ) );

$shared_events = new WebhookEventRepository();
$shared_event  = array(
	'id'    => 'e0000000-0000-4000-8000-000000000002',
	'event' => 'payment-request.completed',
	'data'  => array(),
);
$shared_events->claim( $shared_event, hash( 'sha256', 'synthetic-event' ), 14, $other_project );
$assert( ! in_array( $shared_event['id'], array_column( $shared_events->due( $project_id ), 'event_id' ), true ), 'webhook retries skip events of an earlier project' );
$assert( in_array( $shared_event['id'], array_column( $shared_events->due( $other_project ), 'event_id' ), true ), 'webhook retries follow the project that received the event' );
$wpdb->delete( Schema::events_table(), array( 'event_id' => $shared_event['id'] ) );

// Another tab logs out after this page load read the login but before the API answered.
$shared_sessions  = new CustomerSessionRepository();
$shared_last_hash = $browser_session->hash( (string) $_COOKIE[ $cookie_name ] );
$shared_overlap   = static function ( $preempt, array $args, string $url ) use ( $shared_sessions, $shared_last_hash ) {
	unset( $args );
	if ( str_ends_with( (string) wp_parse_url( $url, PHP_URL_PATH ), '/oauth/session' ) ) {
		$shared_sessions->delete( $shared_last_hash );
	}
	return $preempt;
};
$assert( is_string( $shared_bootstrap()['active_topup_attempt_id'] ), 'the customer is logged in before the overlapping logout' );
add_filter( 'pre_http_request', $shared_overlap, 5, 3 );
$shared_data = $shared_bootstrap();
remove_filter( 'pre_http_request', $shared_overlap, 5 );
$assert( false === $shared_data['authentication']['authenticated'], 'a page load that overlaps a logout ends signed out' );
$assert( null === $shared_sessions->find( $shared_last_hash ), 'a page load that overlaps a logout does not restore the login' );
$shared_hidden( $shared_data, 401, 'a page load that overlaps a logout' );

remove_filter( 'pre_http_request', $shared_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
