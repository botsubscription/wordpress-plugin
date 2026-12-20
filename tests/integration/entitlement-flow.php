<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$entitlement_mode   = 'active';
$entitlement_calls  = 0;
$entitlement_route  = '/botsubscription-checkout/v1/entitlement';
$entitlement_csrf   = (string) $bootstrap_data['csrf_token'];
$entitlement_filter = static function ( $preempt, array $args, string $url ) use ( &$entitlement_mode, &$entitlement_calls, $customer_user_id, $customer_token, $plan_id, $http_response, $assert, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( ! str_ends_with( $path, '/entitlement' ) ) {
		return $filter( $preempt, $args, $url );
	}
	++$entitlement_calls;
	$assert( str_ends_with( $path, '/users/' . rawurlencode( $customer_user_id ) . '/entitlement' ), 'entitlement binds the upstream path to the validated session user' );
	$assert( 'GET' === $args['method'] && ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'entitlement uses a read-only customer-authenticated request' );
	if ( 'timeout' === $entitlement_mode ) {
		return new WP_Error( 'http_request_failed', 'Synthetic entitlement timeout' );
	}
	if ( 'forbidden' === $entitlement_mode ) {
		return $http_response(
			403,
			array(
				'ok'    => false,
				'error' => array( 'error_code' => 'FORBIDDEN' ),
			)
		);
	}
	$data = array(
		'active'      => 'inactive' !== $entitlement_mode,
		'plans'       => 'inactive' === $entitlement_mode ? array() : array(
			array(
				'plan_id'  => $plan_id,
				'end_date' => null,
			),
		),
		'computed_at' => 'synthetic-private-time',
		'user_id'     => $customer_user_id,
	);
	if ( 'malformed' === $entitlement_mode ) {
		$data['active'] = 'true';
	}
	if ( 'invalid_plan' === $entitlement_mode ) {
		$data['plans'][0]['plan_id'] = 'invalid';
	}
	if ( 'duplicate' === $entitlement_mode ) {
		$data['plans'][] = $data['plans'][0];
	}
	return $http_response(
		200,
		array(
			'ok'   => true,
			'data' => $data,
		)
	);
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $entitlement_filter, 10, 3 );

$response = rest_do_request( $auth_post( $entitlement_route, array(), 'invalid' ) );
$assert( 403 === $response->get_status() && 0 === $entitlement_calls, 'entitlement requires CSRF before upstream access' );
$response = rest_do_request( $auth_post( $entitlement_route, array( 'user_id' => 'another-customer' ), $entitlement_csrf ) );
$assert( 400 === $response->get_status() && 0 === $entitlement_calls, 'entitlement rejects browser-selected customers' );

foreach ( array( 'active', 'duplicate', 'inactive' ) as $entitlement_mode ) {
	$response = rest_do_request( $auth_post( $entitlement_route, array(), $entitlement_csrf ) );
	$expected = array(
		'active'   => 'inactive' !== $entitlement_mode,
		'plan_ids' => 'inactive' === $entitlement_mode ? array() : array( $plan_id ),
	);
	$assert( 200 === $response->get_status() && ( $response->get_data()['data'] ?? null ) === $expected, 'entitlement exposes only authoritative activity and unique plan identifiers' );
	$assert( 'no-store, private, max-age=0' === ( $response->get_headers()['Cache-Control'] ?? '' ), 'entitlement is never browser or shared-cacheable' );
}
foreach ( array( 'malformed', 'invalid_plan', 'timeout', 'forbidden' ) as $entitlement_mode ) {
	$before         = $entitlement_calls;
	$response       = rest_do_request( $auth_post( $entitlement_route, array(), $entitlement_csrf ) );
	$expected_calls = 'timeout' === $entitlement_mode ? \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS : 1;
	$assert( $response->get_status() >= 400 && $entitlement_calls === $before + $expected_calls, 'unverifiable entitlement fails within bounded failover without claiming absent access' );
}
$entitlement_cookie = $_COOKIE[ $cookie_name ];
unset( $_COOKIE[ $cookie_name ] );
$before   = $entitlement_calls;
$response = rest_do_request( $auth_post( $entitlement_route, array(), $entitlement_csrf ) );
$assert( $response->get_status() >= 400 && $before === $entitlement_calls, 'anonymous visitors cannot fetch private entitlement' );
$_COOKIE[ $cookie_name ] = $entitlement_cookie;
$assert( ! str_contains( wp_json_encode( $traces->entries() ), '/entitlement' ), 'entitlement request URLs and bodies are not persisted in diagnostic traces' );
$entitlement_context = new \BotSubscription\Checkout\Auth\CustomerContext( true, $customer_token, str_repeat( 'b', 64 ), array( 'discord' ), 'discord', $customer_user_id );
$assert( ! str_contains( wp_json_encode( $entitlement_context->public_data() ), $customer_user_id ), 'private entitlement identity is absent from public customer context' );
$entitlement_path = new ReflectionMethod( $method_client, 'diagnostic_path' );
$assert( ! str_contains( $entitlement_path->invoke( $method_client, '/v2/projects/' . $project_id . '/users/' . rawurlencode( $customer_user_id ) . '/entitlement' ), $customer_user_id ), 'operational entitlement paths redact non-UUID customer identifiers' );
remove_filter( 'pre_http_request', $entitlement_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
