<?php

use BotSubscription\Checkout\Storage\Schema;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$resume_original = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $attempt_id ), ARRAY_A );
$resume_calls    = 0;
$resume_reads    = 0;
$resume_mode     = 'payable';
$resume_filter   = static function ( $preempt, array $args, string $url ) use ( &$resume_calls, &$resume_reads, &$resume_mode, &$customer_token, $payment_request_id, $assert, $http_response, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( str_ends_with( $path, '/payment-requests/' . $payment_request_id . '/resume' ) ) {
		++$resume_calls;
		$assert( 'POST' === $args['method'] && empty( $args['body'] ) && ! wp_parse_url( $url, PHP_URL_QUERY ), 'resume sends an empty POST without query parameters' );
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'resume uses only the customer credential' );
		if ( 'timeout' === $resume_mode ) {
			return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
		}
		$data = array(
			'payment_request_id' => 'mismatch' === $resume_mode ? '70000000-0000-4000-8000-000000000098' : $payment_request_id,
			'reused'             => true,
			'payment_url'        => 'unsafe' === $resume_mode ? 'javascript:alert(1)' : 'https://checkout.stripe.com/c/pay/synthetic-resume',
		);
		if ( 'terminal' === $resume_mode ) {
			$data = array(
				'payment_request_id' => $payment_request_id,
				'status'             => 'completed',
			);
		}
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => $data,
			)
		);
	}
	if ( 'GET' === $args['method'] && str_ends_with( $path, '/payment-requests/' . $payment_request_id ) ) {
		++$resume_reads;
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'resume status confirmation retains customer authorization' );
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => array(
					'payment_request_id' => $payment_request_id,
					'status'             => 'pending',
					'provider'           => 'stripe',
				),
			)
		);
	}
	return $filter( $preempt, $args, $url );
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $resume_filter, 10, 3 );
$resume_reset   = static function () use ( $wpdb, $attempt_id, $authenticated_session_hash ): void {
	$wpdb->update(
		Schema::attempts_table(),
		array(
			'status'         => 'pending',
			'action_type'    => 'none',
			'action_payload' => null,
		),
		array( 'attempt_id' => $attempt_id )
	);
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'resume|' . $authenticated_session_hash ), 0, 40 ) );
};
$resume_request = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts/' . $attempt_id . '/resume' );
$resume_request->set_header( 'content-type', 'application/json' );
$resume_request->set_header( 'origin', home_url( '/' ) );
$resume_request->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
$resume_request->set_body( '{}' );

$resume_reset();
$resume_response = rest_do_request( $resume_request );
$resume_data     = $resume_response->get_data()['data'] ?? array();
$assert( 200 === $resume_response->get_status() && ( $resume_data['attempt_id'] ?? '' ) === $attempt_id, 'resume preserves the owned local attempt' );
$assert( 'action_required' === ( $resume_data['status'] ?? '' ) && 'redirect' === ( $resume_data['action']['type'] ?? '' ), 'resume restores the validated hosted action' );
$assert( 1 === $resume_calls && 1 === $resume_reads && false === $resume_data['can_resume'], 'payable response without status uses one authoritative read and hides redundant resume control' );
$assert( 429 === rest_do_request( $resume_request )->get_status() && 1 === $resume_calls, 'immediate repeated resume is throttled before another POST' );
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'resume|' . $authenticated_session_hash ), 0, 40 ) );
$assert( 409 === rest_do_request( $resume_request )->get_status() && 1 === $resume_calls, 'usable hosted action rejects redundant resume before another POST' );

foreach ( array( 'mismatch', 'unsafe', 'timeout' ) as $resume_mode ) {
	$resume_reset();
	$calls_before = $resume_calls;
	$response     = rest_do_request( $resume_request );
	$stored       = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $attempt_id ), ARRAY_A );
	$assert( $response->get_status() >= 400 && 'pending' === $stored['status'] && empty( $stored['action_payload'] ), 'resume failure preserves recoverable pending state: ' . $resume_mode );
	$assert( $calls_before + 1 === $resume_calls, 'resume never retries its POST automatically: ' . $resume_mode );
}
$resume_mode = 'terminal';
$resume_reset();
$terminal_resume = rest_do_request( $resume_request );
$assert( 'completed' === ( $terminal_resume->get_data()['data']['status'] ?? '' ), 'resume accepts reconciled authoritative completion' );
$assert( false === ( $terminal_resume->get_data()['data']['can_resume'] ?? null ), 'completed payment does not offer resume' );
$calls_before = $resume_calls;
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'resume|' . $authenticated_session_hash ), 0, 40 ) );
$assert( 200 === rest_do_request( $resume_request )->get_status() && $calls_before === $resume_calls, 'terminal attempt does not make another resume POST' );

$resume_reset();
$invalid_csrf = clone $resume_request;
$invalid_csrf->set_header( 'x-botsubscription-csrf', 'invalid' );
$assert( 403 === rest_do_request( $invalid_csrf )->get_status(), 'resume requires valid CSRF proof' );
foreach ( array(
	'customer_hash' => str_repeat( 'd', 64 ),
	'session_hash'  => str_repeat( 'e', 64 ),
	'project_id'    => '40000000-0000-4000-8000-000000000099',
) as $field => $value ) {
	$resume_reset();
	$wpdb->update( Schema::attempts_table(), array( $field => $value ), array( 'attempt_id' => $attempt_id ) );
	$calls_before = $resume_calls;
	$assert( 404 === rest_do_request( $resume_request )->get_status() && $calls_before === $resume_calls, 'resume rejects mismatched ownership before transport: ' . $field );
	$wpdb->update( Schema::attempts_table(), array( $field => $resume_original[ $field ] ), array( 'attempt_id' => $attempt_id ) );
}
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
	$assert( false === $cancel_data['can_resume'], 'terminal cancellation does not offer resume' );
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
