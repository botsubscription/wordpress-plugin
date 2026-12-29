<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$preview_calls  = 0;
$preview_mode   = 'eligible';
$preview_filter = static function ( $preempt, array $args, string $url ) use ( &$preview_calls, &$preview_mode, $http_response, $assert, $filter, $plan_id, $customer_token ) {
	$assert( ! str_contains( $url, '/settings/environment' ), 'coupon preview does not require the merchant environment' );
	if ( str_ends_with( (string) wp_parse_url( $url, PHP_URL_PATH ), '/coupons/validate' ) ) {
		++$preview_calls;
		$body = json_decode( $args['body'], true );
		$assert( 'POST' === $args['method'] && ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'coupon preview authenticates with the customer token, not the project key' );
		$assert( $plan_id === $body['plan_id'] && '19.99' === $body['amount'] && 'SAVE20' === $body['code'], 'preview context uses authoritative plan data and normalized code' );
		$assert( is_string( $body['user_id'] ?? null ) && '' !== $body['user_id'], 'preview customer context is server-derived' );
		if ( 'timeout' === $preview_mode ) {
			return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
		}
		if ( 'unauthorized' === $preview_mode ) {
			return $http_response(
				401,
				array(
					'ok'         => false,
					'error_code' => 'UNAUTHORIZED',
				)
			);
		}
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => array(
					'eligible'        => 'ineligible' !== $preview_mode,
					'original_amount' => '19.99',
					'applied_amount'  => 'ineligible' === $preview_mode ? null : '4.00',
					'final_amount'    => 'malformed' === $preview_mode ? '<script>unsafe</script>' : '15.99',
					'currency'        => 'mismatch' === $preview_mode ? 'BTC' : 'USD',
					'reasons'         => array( 'private upstream reason' ),
				),
			)
		);
	}
	return $filter( $preempt, $args, $url );
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $preview_filter, 10, 3 );
$preview_route = '/botsubscription-checkout/v1/coupon-preview';
$preview_input = array(
	'plan_id'     => $plan_id,
	'coupon_code' => 'save20',
);
$preview_csrf  = (string) $bootstrap_data['csrf_token'];
$response      = rest_do_request( $auth_post( $preview_route, $preview_input, $preview_csrf ) );
$data          = $response->get_data()['data'] ?? array();
$assert( 200 === $response->get_status() && true === ( $data['eligible'] ?? null ) && '15.99' === $data['final_amount'], 'coupon preview displays upstream amounts without creating a payment' );
$assert( ! isset( $data['reasons'], $data['user_id'] ) && str_contains( $response->get_headers()['Cache-Control'] ?? '', 'no-store' ), 'coupon preview excludes private context and is not cacheable' );
foreach (
	array(
		'ineligible'   => 200,
		'malformed'    => 502,
		'mismatch'     => 502,
		'timeout'      => 502,
		'unauthorized' => 401,
	) as $preview_mode => $expected_status
) {
	$before   = $preview_calls;
	$response = rest_do_request( $auth_post( $preview_route, $preview_input, $preview_csrf ) );
	$assert( $expected_status === $response->get_status(), 'coupon preview handles ' . $preview_mode . ' safely' );
	$expected_calls = 'timeout' === $preview_mode ? \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS : 1;
	$assert( $preview_calls === $before + $expected_calls, 'coupon rejection never retries anonymously or with a project key' );
}
$before   = $preview_calls;
$response = rest_do_request( $auth_post( $preview_route, $preview_input + array( 'amount' => '0.01' ), $preview_csrf ) );
$assert( 400 === $response->get_status() && $before === $preview_calls, 'browser cannot supply preview prices' );
$response = rest_do_request( $auth_post( $preview_route, $preview_input + array( 'user_id' => 'another-customer' ), $preview_csrf ) );
$assert( 400 === $response->get_status() && $before === $preview_calls, 'browser cannot select another preview customer' );
$response = rest_do_request( $auth_post( $preview_route, $preview_input, 'invalid' ) );
$assert( 403 === $response->get_status() && $before === $preview_calls, 'coupon preview requires CSRF proof' );
$assert( ! str_contains( wp_json_encode( $traces->entries() ), '/coupons/validate' ), 'coupon codes and customer eligibility do not enter persisted traces' );
remove_filter( 'pre_http_request', $preview_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
