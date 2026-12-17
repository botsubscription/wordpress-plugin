<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$razorpay_provider = 'razorpay';
$razorpay_bodies   = array();
$razorpay_filter   = static function ( $preempt, array $args, string $url ) use ( $filter, &$razorpay_provider, &$razorpay_bodies ) {
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	$result = $filter( $preempt, $args, $url );
	if ( ! is_array( $result ) ) {
		return $result;
	}
	$body = json_decode( $result['body'], true );
	if ( str_ends_with( $path, '/merchant-accounts' ) ) {
		$provider = $body['data']['stripe'];
		foreach ( $provider['installed_merchant_accounts'] as &$account ) {
			$account['provider'] = $razorpay_provider;
		}
		unset( $account );
		$body['data'] = array( $razorpay_provider => $provider );
	} elseif ( str_contains( $path, '/merchant-accounts/' ) ) {
		$body['data']['provider'] = $razorpay_provider;
	} elseif ( 'POST' === $args['method'] && str_ends_with( $path, '/payment-requests' ) ) {
		$razorpay_bodies[]                  = json_decode( $args['body'], true );
		$body['data']['payment_request_id'] = wp_generate_uuid4();
		$body['data']['provider']           = $razorpay_provider;
	}
	$result['body'] = wp_json_encode( $body );
	return $result;
};
$razorpay_cache    = new ReflectionMethod( \BotSubscription\Checkout\Checkout\StorefrontService::class, 'cache_key' );
$razorpay_store    = new \BotSubscription\Checkout\Checkout\StorefrontService( $method_client );
$razorpay_clear    = static function () use ( $razorpay_cache, $razorpay_store, $expected_customer_hash ): void {
	delete_transient( $razorpay_cache->invoke( $razorpay_store, $expected_customer_hash ) );
};
$razorpay_post     = static function ( array $input ) use ( $auth_post, $bootstrap_data, $authenticated_session_hash ) {
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $authenticated_session_hash ), 0, 40 ) );
	return rest_do_request( $auth_post( '/botsubscription-checkout/v1/attempts', $input, $bootstrap_data['csrf_token'] ) );
};
$razorpay_mode     = $mode;
$mode              = 'hosted';
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $razorpay_filter, 10, 3 );
$razorpay_clear();
$razorpay_input = array(
	'idempotency_key'     => wp_generate_uuid4(),
	'plan_id'             => $plan_id,
	'merchant_account_id' => $merchant_id,
	'email'               => 'buyer@example.invalid',
);
foreach ( array( 'standard', 'upi' ) as $razorpay_type ) {
	$razorpay_input['idempotency_key'] = wp_generate_uuid4();
	$razorpay_input['payment_type']    = $razorpay_type;
	$response                          = $razorpay_post( $razorpay_input );
	$assert( 201 === $response->get_status(), 'Razorpay accepts each documented payment link mode' );
	$assert( end( $razorpay_bodies )['payment_type'] === $razorpay_type, 'payment link mode reaches the project payment request unchanged' );
	$razorpay_before = count( $razorpay_bodies );
	$response        = $razorpay_post( $razorpay_input );
	$assert( 201 === $response->get_status() && count( $razorpay_bodies ) === $razorpay_before, 'Razorpay mode replay creates no duplicate payment' );
	$razorpay_changed                 = $razorpay_input;
	$razorpay_changed['payment_type'] = 'standard' === $razorpay_type ? 'upi' : 'standard';
	$response                         = $razorpay_post( $razorpay_changed );
	$assert( 409 === $response->get_status() && count( $razorpay_bodies ) === $razorpay_before, 'changing payment link mode conflicts without another payment' );
	unset( $razorpay_changed['payment_type'] );
	$response = $razorpay_post( $razorpay_changed );
	$assert( 409 === $response->get_status(), 'removing an explicit payment mode cannot replay the old attempt' );
}
foreach ( array( 'UPI', 'other', array( 'upi' ), true ) as $razorpay_invalid ) {
	$razorpay_input['idempotency_key'] = wp_generate_uuid4();
	$razorpay_input['payment_type']    = $razorpay_invalid;
	$razorpay_before                   = count( $razorpay_bodies );
	$response                          = $razorpay_post( $razorpay_input );
	$assert( 422 === $response->get_status() && count( $razorpay_bodies ) === $razorpay_before, 'invalid payment link modes fail before upstream creation' );
}
unset( $razorpay_input['payment_type'] );
$razorpay_input['idempotency_key'] = wp_generate_uuid4();
$response                          = $razorpay_post( $razorpay_input );
$assert( 201 === $response->get_status() && ! isset( end( $razorpay_bodies )['payment_type'] ), 'omitted mode preserves the backend default' );
$razorpay_input['payment_type'] = '';
$razorpay_before                = count( $razorpay_bodies );
$response                       = $razorpay_post( $razorpay_input );
$assert( 201 === $response->get_status() && count( $razorpay_bodies ) === $razorpay_before, 'empty mode preserves fingerprints for requests without an override' );
$razorpay_provider = 'stripe';
$razorpay_clear();
$razorpay_input['idempotency_key'] = wp_generate_uuid4();
$razorpay_input['payment_type']    = 'upi';
$response                          = $razorpay_post( $razorpay_input );
$assert( 422 === $response->get_status() && count( $razorpay_bodies ) === $razorpay_before, 'another provider cannot receive a Razorpay override' );
$razorpay_clear();
remove_filter( 'pre_http_request', $razorpay_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
$mode = $razorpay_mode;
