<?php

use BotSubscription\Checkout\Storage\Schema;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$resume_original = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $attempt_id ), ARRAY_A );
$resume_reads    = 0;
$resume_mode     = 'payable';
$resume_filter   = static function ( $preempt, array $args, string $url ) use ( &$resume_reads, &$resume_mode, $customer_token, $payment_request_id, $assert, $http_response, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( 'GET' === $args['method'] && str_ends_with( $path, '/payment-requests/' . $payment_request_id ) ) {
		++$resume_reads;
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'status-based resume reads use the owning customer credential' );
		$data = array(
			'payment_request_id' => $payment_request_id,
			'status'             => 'terminal' === $resume_mode ? 'completed' : 'pending',
			'provider'           => 'stripe',
			'payment_url'        => 'payable' === $resume_mode ? 'https://checkout.stripe.com/c/pay/synthetic-resume' : null,
		);
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => $data,
			)
		);
	}
	return $filter( $preempt, $args, $url );
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $resume_filter, 10, 3 );
$wpdb->update(
	Schema::attempts_table(),
	array(
		'status'         => 'pending',
		'action_type'    => 'none',
		'action_payload' => null,
		'next_poll_at'   => gmdate( 'Y-m-d H:i:s', time() - 1 ),
	),
	array( 'attempt_id' => $attempt_id )
);
$resume_response = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $attempt_id ) );
$resume_data     = $resume_response->get_data()['data'] ?? array();
$assert( 200 === $resume_response->get_status() && ( $resume_data['attempt_id'] ?? '' ) === $attempt_id, 'status-based resume preserves the owned local attempt' );
$assert( 'action_required' === ( $resume_data['status'] ?? '' ) && 'redirect' === ( $resume_data['action']['type'] ?? '' ) && 'https://checkout.stripe.com/c/pay/synthetic-resume' === ( $resume_data['action']['url'] ?? '' ), 'unpaid GET payment_url restores the validated hosted checkout link' );
$assert( 1 === $resume_reads && ! array_key_exists( 'can_resume', $resume_data ), 'resuming uses GET payment status without exposing a POST resume action' );

$resume_mode = 'terminal';
$wpdb->update(
	Schema::attempts_table(),
	array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ),
	array( 'attempt_id' => $attempt_id )
);
$terminal_resume = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $attempt_id ) );
$assert( 'completed' === ( $terminal_resume->get_data()['data']['status'] ?? '' ) && 'none' === ( $terminal_resume->get_data()['data']['action']['type'] ?? '' ), 'terminal GET with null payment_url clears hosted checkout actions' );

$legacy_resume = rest_do_request( new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts/' . $attempt_id . '/resume' ) );
$assert( 404 === $legacy_resume->get_status(), 'removed POST resume route is not registered' );
$wpdb->update( Schema::attempts_table(), $resume_original, array( 'attempt_id' => $attempt_id ) );
remove_filter( 'pre_http_request', $resume_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );

$cancel_request = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts/' . $attempt_id . '/cancel' );
$cancel_request->set_header( 'content-type', 'application/json' );
$cancel_request->set_header( 'origin', home_url( '/' ) );
$cancel_request->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
$cancel_request->set_body( '{"confirmed":true}' );
$assert( 404 === rest_do_request( $cancel_request )->get_status(), 'the browser cannot request payment cancellation directly' );
