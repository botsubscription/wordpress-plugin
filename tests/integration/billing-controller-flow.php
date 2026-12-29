<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$billing_gate_mode    = 'enabled';
$billing_gate_calls   = array();
$billing_gate_keys    = array();
$billing_gate_profile = array_fill_keys( array( 'name', 'email', 'address', 'city', 'region', 'postal', 'country', 'state_code', 'vat_number' ), null );
$billing_gate_filter  = static function ( $preempt, array $args, string $url ) use ( &$billing_gate_mode, &$billing_gate_calls, &$billing_gate_keys, &$billing_gate_profile, $project_id, $api_key, $customer_token, $http_response, $assert, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( '/v2/projects/' . $project_id . '/aliases' === $path ) {
		$billing_gate_calls[] = 'aliases';
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $api_key, 'billing alias discovery uses project authorization' );
		$checkout_link = 'empty' === $billing_gate_mode ? '' : ( 'unsafe' === $billing_gate_mode ? 'https://username:password@checkout.stripe.com/private' : 'https://checkout.stripe.com/synthetic-project' );
		if ( 'loopback' === $billing_gate_mode ) {
			$checkout_link = 'http://localhost:8080/synthetic-project';
		}
		if ( 'malformed_host' === $billing_gate_mode ) {
			$checkout_link = 'https://./synthetic-project';
		}
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => array( 'checkout_link' => $checkout_link ),
			)
		);
	}
	if ( '/v2/projects/resolve-alias' === $path ) {
		$billing_gate_calls[] = 'resolve';
		$assert( 'POST' === $args['method'] && ! isset( $args['headers']['Authorization'] ), 'public billing alias resolution sends no customer or project credential' );
		$body          = json_decode( $args['body'], true );
		$expected_host = 'loopback' === $billing_gate_mode ? 'http://localhost:8080' : 'checkout.stripe.com';
		$assert( array_keys( $body ) === array( 'hostname', 'path' ) && $expected_host === $body['hostname'] && '/synthetic-project' === $body['path'], 'alias resolution preserves the HTTP test origin and the canonical path' );
		$data = array( 'project_id' => 'mismatch' === $billing_gate_mode ? '40000000-0000-4000-8000-000000000099' : $project_id );
		if ( 'missing' !== $billing_gate_mode ) {
			$data['invoice_details_allowed'] = 'malformed' === $billing_gate_mode ? 'true' : 'disabled' !== $billing_gate_mode;
		}
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => $data,
			)
		);
	}
	if ( '/v2/projects/' . $project_id . '/users/invoicing' === $path ) {
		$billing_gate_calls[] = $args['method'];
		if ( 'expired' === $billing_gate_mode ) {
			return $http_response( 401, array( 'error' => array( 'error_code' => 'UNAUTHORIZED' ) ) );
		}
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'billing controller retains buyer authorization for private profile data' );
		if ( 'PATCH' === $args['method'] ) {
			$patch_key = (string) ( $args['headers']['Idempotency-Key'] ?? '' );
			$assert( wp_is_uuid( $patch_key, 4 ), 'billing controller PATCH sends a UUID idempotency key' );
			$billing_gate_keys[] = $patch_key;
			if ( 'patch_validation' === $billing_gate_mode ) {
				return $http_response(
					422,
					array(
						'ok'    => false,
						'error' => array( 'error_code' => 'VALIDATION_ERROR' ),
					)
				);
			}
			if ( 'timeout' === $billing_gate_mode ) {
				return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
			}
			$billing_gate_profile = array_replace( $billing_gate_profile, json_decode( $args['body'], true ) );
			$response             = $http_response( 204, array() );
			$response['body']     = '';
			return $response;
		}
		if ( 'read_validation' === $billing_gate_mode ) {
			return $http_response(
				422,
				array(
					'ok'    => false,
					'error' => array( 'error_code' => 'VALIDATION_ERROR' ),
				)
			);
		}
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => $billing_gate_profile,
			)
		);
	}
	$assert( 'checkout.stripe.com' !== wp_parse_url( $url, PHP_URL_HOST ), 'billing visibility never fetches alias destination bytes' );
	return $filter( $preempt, $args, $url );
};
$billing_gate_post    = static function ( string $section, array $body = array(), ?string $csrf = null ) use ( $auth_post, $bootstrap_data, $authenticated_session_hash ) {
	foreach ( array( 'account_read', 'billing_read', 'billing_update' ) as $bucket ) {
		delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', $bucket . '|' . $authenticated_session_hash ), 0, 40 ) );
	}
	return rest_do_request( $auth_post( '/botsubscription-checkout/v1/account/' . $section, $body, $csrf ?? $bootstrap_data['csrf_token'] ) );
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $billing_gate_filter, 10, 3 );
$before   = count( $billing_gate_calls );
$response = $billing_gate_post( 'billing', array(), 'invalid' );
$assert( 403 === $response->get_status() && count( $billing_gate_calls ) === $before, 'billing visibility enforces CSRF before transport' );
$response = $billing_gate_post( 'billing', array( 'user_id' => 'another-customer' ) );
$assert( 400 === $response->get_status() && count( $billing_gate_calls ) === $before, 'billing visibility rejects browser ownership selectors' );
$response = $billing_gate_post( 'billing' );
$assert( 200 === $response->get_status() && true === ( $response->get_data()['data']['enabled'] ?? null ), 'confirmed project visibility enables billing profile' );
$assert( 9 === count( $response->get_data()['data']['profile'] ?? array() ), 'billing controller projects the confirmed nullable profile' );
$assert( 'no-store, private, max-age=0' === ( $response->get_headers()['Cache-Control'] ?? '' ), 'billing controller responses prohibit shared and browser caching' );
$billing_gate_mode = 'loopback';
$response          = $billing_gate_post( 'billing' );
$assert( 200 === $response->get_status() && true === $response->get_data()['data']['enabled'], 'HTTP test origins support the same project visibility checks' );
foreach ( array( 'disabled', 'missing', 'empty' ) as $billing_gate_mode ) {
	$before   = count( $billing_gate_calls );
	$response = $billing_gate_post( 'billing' );
	$assert( 200 === $response->get_status() && false === ( $response->get_data()['data']['enabled'] ?? null ) && ! in_array( 'GET', array_slice( $billing_gate_calls, $before ), true ), 'disabled visibility never fetches private profile: ' . $billing_gate_mode );
}
foreach ( array( 'unsafe', 'mismatch', 'malformed', 'malformed_host' ) as $billing_gate_mode ) {
	$before   = count( $billing_gate_calls );
	$response = $billing_gate_post( 'billing' );
	$assert( 502 === $response->get_status(), 'unsafe or contradictory billing visibility fails closed: ' . $billing_gate_mode );
	if ( 'malformed_host' === $billing_gate_mode ) {
		$assert( ! in_array( 'resolve', array_slice( $billing_gate_calls, $before ), true ), 'malformed canonical hostname is rejected before public resolution' );
	}
}
$billing_gate_mode = 'enabled';
$response          = $billing_gate_post( 'billing-update', array( 'changes' => array( 'city' => 'Synthetic Controller City' ) ) );
$assert( 200 === $response->get_status(), 'billing controller accepts a partial update and authoritative re-read' );
$billing_gate_mode = 'disabled';
$before            = count( $billing_gate_calls );
$response          = $billing_gate_post( 'billing-update', array( 'changes' => array( 'city' => 'Not Applied' ) ) );
$assert( 403 === $response->get_status() && ! in_array( 'PATCH', array_slice( $billing_gate_calls, $before ), true ), 'billing updates recheck toggled visibility before mutation' );
$billing_gate_mode = 'timeout';
$before            = count( $billing_gate_calls );
$before_keys       = count( $billing_gate_keys );
$response          = $billing_gate_post( 'billing-update', array( 'changes' => array( 'city' => 'Uncertain City' ) ) );
$assert( $response->get_status() >= 400 && 'botsubscription_checkout_billing_update_unconfirmed' === ( $response->get_data()['code'] ?? '' ), 'uncertain billing update is distinguished from confirmed failure' );
$patch_keys = array_unique( array_slice( $billing_gate_keys, $before_keys ) );
$assert( \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS === count( array_filter( array_slice( $billing_gate_calls, $before ), static fn( $call ): bool => 'PATCH' === $call ) ) && 1 === count( $patch_keys ), 'billing controller bounds PATCH failover with one stable idempotency key' );
foreach ( array( 'patch_validation', 'read_validation' ) as $billing_gate_mode ) {
	$before   = count( $billing_gate_calls );
	$response = $billing_gate_post( 'billing-update', array( 'changes' => array( 'city' => 'Validation City' ) ) );
	$calls    = array_slice( $billing_gate_calls, $before );
	$expected = 'patch_validation' === $billing_gate_mode ? 'botsubscription_checkout_invalid_billing_input' : 'botsubscription_checkout_billing_update_unconfirmed';
	$assert( $response->get_status() >= 400 && ( $response->get_data()['code'] ?? '' ) === $expected, 'billing validation classification preserves mutation certainty: ' . $billing_gate_mode );
	$assert( 1 === count( array_filter( $calls, static fn( $call ): bool => 'PATCH' === $call ) ), 'billing validation failure never repeats PATCH' );
	if ( 'patch_validation' === $billing_gate_mode ) {
		$assert( 422 === $response->get_status() && ! in_array( 'GET', $calls, true ), 'rejected PATCH does not perform a follow-up profile read' );
	}
}
$billing_gate_mode = 'enabled';
$response          = $billing_gate_post( 'billing-update', array( 'changes' => array( 'country' => 'ZZ' ) ) );
$assert( 422 === $response->get_status(), 'billing controller preserves actionable input validation' );
$billing_saved_cookie    = $_COOKIE[ $cookie_name ];
$_COOKIE[ $cookie_name ] = str_repeat( 'G', 43 );
$billing_guest           = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$billing_guest_csrf      = $billing_guest->get_data()['data']['csrf_token'] ?? '';
$before                  = count( $billing_gate_calls );
$response                = $billing_gate_post( 'billing', array(), $billing_guest_csrf );
$assert( 401 === $response->get_status() && count( $billing_gate_calls ) === $before, 'anonymous browser cannot discover another customer billing profile' );
$_COOKIE[ $cookie_name ] = $billing_saved_cookie;
$billing_gate_mode       = 'expired';
$billing_sessions        = new \BotSubscription\Checkout\Storage\CustomerSessionRepository();
$billing_session         = $billing_sessions->find( $authenticated_session_hash );
$expiry_cases            = array(
	'billing'        => 'authentication_required',
	'billing-update' => 'billing_update_unconfirmed',
);
foreach ( $expiry_cases as $section => $expected ) {
	$response = $billing_gate_post( $section, 'billing' === $section ? array() : array( 'changes' => array( 'city' => 'Test City' ) ) );
	$assert( 401 === $response->get_status() && 'botsubscription_checkout_' . $expected === $response->get_data()['code'] && null === $billing_sessions->find( $authenticated_session_hash ), 'a billing 401 clears access and preserves update uncertainty' );
	$wpdb->insert( \BotSubscription\Checkout\Storage\Schema::customer_sessions_table(), $billing_session );
}
$billing_trace_data = wp_json_encode( ( new \BotSubscription\Checkout\Support\ApiTraceRecorder( new \BotSubscription\Checkout\Support\Redactor() ) )->entries() );
$assert( ! str_contains( $billing_trace_data, 'Synthetic Controller City' ) && ! str_contains( $billing_trace_data, 'Uncertain City' ), 'billing controller profile payloads stay out of diagnostic traces' );
remove_filter( 'pre_http_request', $billing_gate_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
