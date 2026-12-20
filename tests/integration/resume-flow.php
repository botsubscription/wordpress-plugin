<?php

use BotSubscription\Checkout\Storage\Schema;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$resume_original = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $attempt_id ), ARRAY_A );
$resume_reads    = 0;
$resume_mode     = 'payable';
$resume_filter   = static function ( $preempt, array $args, string $url ) use ( &$resume_reads, &$resume_mode, $api_key, $payment_request_id, $assert, $http_response, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( 'GET' === $args['method'] && str_ends_with( $path, '/payment-requests/' . $payment_request_id ) ) {
		++$resume_reads;
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $api_key, 'status-based resume reads use the project credential' );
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

$cancel_calls  = 0;
$cancel_reads  = 0;
$cancel_mode   = 'expired';
$cancel_filter = static function ( $preempt, array $args, string $url ) use ( &$cancel_calls, &$cancel_reads, &$cancel_mode, &$customer_token, $payment_request_id, $assert, $http_response, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( str_ends_with( $path, '/payment-requests/' . $payment_request_id . '/cancel' ) ) {
		++$cancel_calls;
		$assert( 'POST' === $args['method'] && empty( $args['body'] ) && ! wp_parse_url( $url, PHP_URL_QUERY ), 'cancellation sends an empty POST without query parameters' );
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'cancellation uses the customer credential only' );
		if ( 'post_timeout' === $cancel_mode ) {
			return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
		}
		if ( 'unsupported' === $cancel_mode ) {
			return $http_response(
				409,
				array(
					'ok'    => false,
					'error' => array(
						'error_code' => 'CONFLICT',
						'message'    => 'Provider cannot cancel safely.',
					),
				)
			);
		}
		$response         = $http_response( 204, array() );
		$response['body'] = '';
		return $response;
	}
	if ( 'GET' === $args['method'] && str_ends_with( $path, '/payment-requests/' . $payment_request_id ) ) {
		++$cancel_reads;
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'cancellation confirmation uses customer authorization' );
		if ( 'get_timeout' === $cancel_mode ) {
			return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
		}
		$data = array(
			'payment_request_id' => $payment_request_id,
			'status'             => $cancel_mode,
		);
		if ( 'missing_status' === $cancel_mode ) {
			unset( $data['status'] );
		}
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
add_filter( 'pre_http_request', $cancel_filter, 10, 3 );
$cancel_reset   = static function () use ( $wpdb, $attempt_id, $authenticated_session_hash, $protector ): void {
	$wpdb->update(
		Schema::attempts_table(),
		array(
			'status'         => 'action_required',
			'action_type'    => 'redirect',
			'action_payload' => $protector->encrypt(
				wp_json_encode(
					array(
						'type'     => 'redirect',
						'provider' => 'stripe',
						'url'      => 'https://checkout.stripe.com/c/pay/synthetic-cancel',
					)
				)
			),
		),
		array( 'attempt_id' => $attempt_id )
	);
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'cancel|' . $authenticated_session_hash ), 0, 40 ) );
};
$cancel_request = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts/' . $attempt_id . '/cancel' );
$cancel_request->set_header( 'content-type', 'application/json' );
$cancel_request->set_header( 'origin', home_url( '/' ) );
$cancel_request->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
$cancel_request->set_body( '{"confirmed":true}' );
foreach ( array( 'expired', 'completed', 'failed', 'cancelled' ) as $cancel_mode ) {
	$cancel_reset();
	$cancel_response = rest_do_request( $cancel_request );
	$cancel_data     = $cancel_response->get_data()['data'] ?? array();
	$assert( 200 === $cancel_response->get_status() && ( $cancel_data['status'] ?? '' ) === $cancel_mode, 'cancellation uses authoritative final status: ' . $cancel_mode );
	$assert( false === $cancel_data['can_cancel'] && 'none' === $cancel_data['action']['type'], 'terminal cancellation clears provider action and cancellation control' );
	$assert( ! str_contains( wp_json_encode( $cancel_data ), $customer_token ) && ! str_contains( wp_json_encode( $cancel_data ), $api_key ), 'cancellation response contains no credentials' );
	$calls_before = $cancel_calls;
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'cancel|' . $authenticated_session_hash ), 0, 40 ) );
	$assert( 200 === rest_do_request( $cancel_request )->get_status() && $calls_before === $cancel_calls, 'terminal cancellation makes no repeated POST' );
}
foreach ( array( 'unsupported', 'post_timeout', 'get_timeout', 'missing_status', 'unknown_status', 'pending', 'authorized' ) as $cancel_mode ) {
	$cancel_reset();
	$calls_before    = $cancel_calls;
	$cancel_response = rest_do_request( $cancel_request );
	$stored          = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $attempt_id ), ARRAY_A );
	$assert( $cancel_response->get_status() >= 400 && 'action_required' === $stored['status'] && ! empty( $stored['action_payload'] ), 'uncertain cancellation preserves recoverable attempt: ' . $cancel_mode );
	$assert( $calls_before + 1 === $cancel_calls, 'cancellation never automatically retries POST: ' . $cancel_mode );
}
$cancel_reset();
$unconfirmed = clone $cancel_request;
$unconfirmed->set_body( '{}' );
$calls_before = $cancel_calls;
$assert( rest_do_request( $unconfirmed )->get_status() >= 400 && $calls_before === $cancel_calls, 'cancellation requires explicit confirmation before transport' );
$invalid_csrf = clone $cancel_request;
$invalid_csrf->set_header( 'x-botsubscription-csrf', 'invalid' );
$assert( 403 === rest_do_request( $invalid_csrf )->get_status(), 'cancellation requires CSRF proof' );
$wpdb->update( Schema::attempts_table(), $resume_original, array( 'attempt_id' => $attempt_id ) );
remove_filter( 'pre_http_request', $cancel_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
