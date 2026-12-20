<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Checkout\PaymentMethodService;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Redactor;

$method_id         = 'a0000000-0000-4000-8000-000000000001';
$method_fixture    = array(
	'payment_method_id'   => $method_id,
	'merchant_account_id' => $merchant_id,
	'user_id'             => 'synthetic-owner',
	'label'               => 'Synthetic saved card',
	'metadata'            => array(
		'brand'       => 'visa',
		'last4'       => '4242',
		'external_id' => 'must-not-escape',
	),
);
$method_mode       = 'normal';
$method_calls      = array();
$method_setup_keys = array();
$method_filter     = static function ( $preempt, array $args, string $url ) use ( &$counts, &$method_calls, &$method_setup_keys, &$method_mode, $method_fixture, $method_id, $merchant_id, $customer_token, $http_response, $assert, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( str_contains( $path, '/payment-methods' ) ) {
		$method_calls[] = $args['method'];
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'saved methods use customer authorization only' );
		if ( 'POST' === $args['method'] ) {
			$body                = json_decode( $args['body'], true );
			$method_setup_keys[] = (string) ( $args['headers']['Idempotency-Key'] ?? '' );
			$assert( ! isset( $body['provider'] ) && ! isset( $body['source_context'] ) && wp_is_uuid( $args['headers']['Idempotency-Key'] ?? '', 4 ), 'setup sends a UUID idempotency key and no provider or source context' );
			$assert( str_contains( $body['success_url'], 'bs_page=payment-methods&botsubscription_method_return=success' ) && str_contains( $body['cancel_url'], 'bs_page=payment-methods&botsubscription_method_return=cancelled' ), 'both setup returns route to saved methods' );
			$assert( str_starts_with( $body['success_url'], 'https://' ) && str_starts_with( $body['cancel_url'], 'https://' ), 'setup sends HTTPS return destinations' );
			if ( 'setup_timeout' === $method_mode ) {
				return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
			}
			return $http_response(
				201,
				array(
					'ok'   => true,
					'data' => array( 'setup_url' => 'setup_unsafe' === $method_mode ? 'javascript:alert(1)' : 'https://checkout.stripe.com/c/pay/synthetic-setup' ),
				)
			);
		}
		if ( 'DELETE' === $args['method'] ) {
			if ( in_array( $method_mode, array( 'delete_missing', 'delete_conflict' ), true ) ) {
				return $http_response(
					'delete_missing' === $method_mode ? 404 : 409,
					array(
						'ok'    => false,
						'error' => array(
							'error_code' => 'delete_missing' === $method_mode ? 'NOT_FOUND' : 'CONFLICT',
							'message'    => 'Saved method unavailable.',
						),
					)
				);
			}
			$response         = $http_response( 204, array() );
			$response['body'] = '';
			return $response;
		}
		$item = $method_fixture;
		if ( 'inactive' === $method_mode ) {
			$item['metadata']['deactivated_at'] = 1700000000000;
		}
		if ( 'foreign' === $method_mode ) {
			$item['merchant_account_id'] = '60000000-0000-4000-8000-000000000099';
		}
		return $http_response(
			200,
			array(
				'ok'    => true,
				'data'  => 'empty' === $method_mode ? array() : ( 'malformed' === $method_mode ? array( array() ) : array( $item ) ),
				'total' => 'empty' === $method_mode ? 0 : 1,
			)
		);
	}
	if ( 'POST' === $args['method'] && str_ends_with( $path, '/payment-requests' ) ) {
		$body = json_decode( $args['body'], true );
		if ( isset( $body['payment_method_id'] ) ) {
			$assert( $method_id === $body['payment_method_id'] && $merchant_id === $body['merchant_account_id'], 'saved charge preserves method and merchant binding' );
			++$counts['create'];
			$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'saved charge never substitutes project credentials' );
			return $http_response(
				201,
				array(
					'ok'   => true,
					'data' => array(
						'payment_request_id' => '70000000-0000-4000-8000-000000000099',
						'status'             => 'completed',
						'provider'           => 'stripe',
					),
				)
			);
		}
	}
	$result = $filter( $preempt, $args, $url );
	if ( str_ends_with( $path, '/merchant-accounts' ) ) {
		$body = json_decode( $result['body'], true );
		foreach ( $body['data'] as &$provider ) {
			$provider['supports_standalone_setup'] = true;
		}
		unset( $provider );
		$result['body'] = wp_json_encode( $body );
	}
	return $result;
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $method_filter, 10, 3 );
$methods_route = '/botsubscription-checkout/v1/payment-methods';
$method_csrf   = (string) $bootstrap_data['csrf_token'];
$response      = rest_do_request( $auth_post( $methods_route, array( 'operation' => 'list' ), 'invalid' ) );
$assert( 403 === $response->get_status() && array() === $method_calls, 'saved method list requires CSRF before upstream access' );
$response = rest_do_request( $auth_post( $methods_route, array( 'operation' => 'list' ), $method_csrf ) );
$methods  = $response->get_data()['data']['methods'] ?? array();
$assert( 200 === $response->get_status() && ( $methods[0]['id'] ?? '' ) === $method_id, 'saved method list projects the method identifier' );
$assert( 'no-store, private, max-age=0' === ( $response->get_headers()['Cache-Control'] ?? '' ), 'saved method display cannot be cached by browsers or shared intermediaries' );
$assert( ! str_contains( wp_json_encode( $methods ), 'must-not-escape' ) && ! str_contains( wp_json_encode( $methods ), 'synthetic-owner' ), 'saved method display excludes owner and internal metadata' );
$projected = PaymentMethodService::project( array_replace( $method_fixture, array( 'metadata' => array( 'provisional_hold_at' => 1700000000000 ) ) ) );
$assert( false === $projected['usable'], 'provisional saved methods cannot be charged' );
$method_mode = 'malformed';
$response    = rest_do_request( $auth_post( $methods_route, array( 'operation' => 'list' ), $method_csrf ) );
$assert( 502 === $response->get_status(), 'malformed saved methods fail closed rather than appearing empty' );
$method_mode = 'inactive';
$response    = rest_do_request( $auth_post( $methods_route, array( 'operation' => 'list' ), $method_csrf ) );
$assert( false === ( $response->get_data()['data']['methods'][0]['usable'] ?? true ), 'deactivated methods are visibly unavailable' );
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $authenticated_session_hash ), 0, 40 ) );
$before = $counts['create'];
foreach ( array( 'inactive', 'foreign', 'empty' ) as $invalid_mode ) {
	$method_mode = $invalid_mode;
	$response    = rest_do_request( $attempt_request( wp_generate_uuid4(), array( 'payment_method_id' => $method_id ) ) );
	$assert( 422 === $response->get_status() && $before === $counts['create'], 'unusable, cross-merchant, or absent customer-owned method cannot create a charge' );
}
$method_mode   = 'normal';
$previous_mode = $mode;
$mode          = 'synchronous';
$saved_request = $attempt_request( wp_generate_uuid4(), array( 'payment_method_id' => $method_id ) );
$response      = rest_do_request( $saved_request );
$assert( 201 === $response->get_status(), 'customer can deliberately charge a usable saved method' );
$before   = $counts['create'];
$response = rest_do_request( $saved_request );
$assert( 201 === $response->get_status() && $before === $counts['create'], 'saved method replay never creates a second charge' );
$changed_input                      = $saved_request->get_json_params();
$changed_input['payment_method_id'] = 'a0000000-0000-4000-8000-000000000002';
$changed_request                    = clone $saved_request;
$changed_request->set_body( wp_json_encode( $changed_input ) );
$response = rest_do_request( $changed_request );
$assert( 409 === $response->get_status() && $before === $counts['create'], 'changing saved method conflicts with the original attempt fingerprint' );
$mode         = $previous_mode;
$remove_input = array(
	'operation'         => 'remove',
	'payment_method_id' => $method_id,
);
$response     = rest_do_request( $auth_post( $methods_route, $remove_input, $method_csrf ) );
$assert( 400 === $response->get_status() && ! in_array( 'DELETE', $method_calls, true ), 'removal requires explicit confirmation' );
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'methods_remove|' . $authenticated_session_hash ), 0, 40 ) );
$remove_input['confirmed'] = true;
$response                  = rest_do_request( $auth_post( $methods_route, $remove_input, $method_csrf ) );
$assert( 200 === $response->get_status() && true === ( $response->get_data()['data']['removed'] ?? false ), 'empty upstream HTTP 204 confirms removal' );
$before   = count( $method_calls );
$response = rest_do_request( $auth_post( $methods_route, $remove_input, $method_csrf ) );
$assert( 429 === $response->get_status() && count( $method_calls ) === $before, 'repeated removal is rate limited before another upstream mutation' );
$delete_cases = array(
	'delete_missing'  => 404,
	'delete_conflict' => 409,
);
foreach ( $delete_cases as $delete_mode => $delete_status ) {
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'methods_remove|' . $authenticated_session_hash ), 0, 40 ) );
	$method_mode = $delete_mode;
	$response    = rest_do_request( $auth_post( $methods_route, $remove_input, $method_csrf ) );
	$assert( $delete_status === $response->get_status() && ! isset( $response->get_data()['data']['removed'] ), 'missing or concurrent removal never claims successful deletion' );
}
$method_mode   = 'normal';
$list_rate_key = 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'methods_list|' . $authenticated_session_hash ), 0, 40 );
set_transient(
	$list_rate_key,
	array(
		'count'      => 20,
		'expires_at' => time() + 60,
	),
	60
);
$before   = count( $method_calls );
$response = rest_do_request( $auth_post( $methods_route, array( 'operation' => 'list' ), $method_csrf ) );
$assert( 429 === $response->get_status() && count( $method_calls ) === $before, 'saved method listing respects its bounded request budget' );
delete_transient( $list_rate_key );
$saved_method_cookie = $_COOKIE[ $cookie_name ];
unset( $_COOKIE[ $cookie_name ] );
$guest_context = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/auth/context' ) );
$guest_csrf    = $guest_context->get_data()['data']['csrf_token'];
$before        = count( $method_calls );
$guest_inputs  = array(
	array( 'operation' => 'list' ),
	array(
		'operation'           => 'setup',
		'merchant_account_id' => $merchant_id,
		'confirmed'           => true,
	),
	$remove_input,
);
foreach ( $guest_inputs as $guest_input ) {
	$response = rest_do_request( $auth_post( $methods_route, $guest_input, $guest_csrf ) );
	$assert( 401 === $response->get_status() && count( $method_calls ) === $before, 'a separate browser with valid CSRF cannot borrow the signed-in customer saved methods' );
}
$_COOKIE[ $cookie_name ] = $saved_method_cookie;
$traces                  = new ApiTraceRecorder( new Redactor() );
$assert( ! str_contains( wp_json_encode( $traces->entries() ), 'Synthetic saved card' ), 'saved method responses never enter persisted diagnostics' );
$assert( ! str_contains( wp_json_encode( $traces->entries() ), $method_id ), 'saved method identifiers are redacted from payment creation diagnostics' );
$method_options = new \BotSubscription\Checkout\Storage\OptionRepository();
$method_client  = new \BotSubscription\Checkout\Api\Client( $method_options, $protector, new \BotSubscription\Checkout\Support\Logger( $method_options, new Redactor() ), $traces );
$method_service = new PaymentMethodService( $method_client, new \BotSubscription\Checkout\Checkout\StorefrontService( $method_client ), new \BotSubscription\Checkout\Security\UrlPolicy( $method_options ) );
$method_context = new \BotSubscription\Checkout\Auth\CustomerContext( true, $customer_token, str_repeat( 'b', 64 ), array( 'discord' ), 'discord' );
$setup_page_url = static function (): string {
	return 'https://checkout.stripe.com/wordpress-test';
};
add_filter( 'page_link', $setup_page_url, 100 );
$method_mode = 'normal';
$setup_url   = $method_service->setup( $method_context, $merchant_id );
$assert( 'https://checkout.stripe.com/c/pay/synthetic-setup' === $setup_url, 'provider-hosted setup returns a validated URL without claiming a saved method' );
foreach ( array( 'setup_unsafe', 'setup_timeout' ) as $setup_mode ) {
	$method_mode = $setup_mode;
	$before      = count( $method_calls );
	$before_keys = count( $method_setup_keys );
	$rejected    = false;
	try {
		$method_service->setup( $method_context, $merchant_id );
	} catch ( \BotSubscription\Checkout\Api\ApiException | \BotSubscription\Checkout\Checkout\CheckoutException $exception ) {
		$rejected = true;
	}
	$expected_calls = 'setup_timeout' === $setup_mode ? \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS : 1;
	$used_keys      = array_unique( array_slice( $method_setup_keys, $before_keys ) );
	$assert( $rejected && count( $method_calls ) === $before + $expected_calls && 1 === count( $used_keys ), 'unsafe setup stays single-attempt and timeout failover reuses one idempotency key' );
}
$method_mode   = 'setup_timeout';
$setup_input   = array(
	'operation'           => 'setup',
	'merchant_account_id' => $merchant_id,
	'confirmed'           => true,
);
$catalog_cache = new ReflectionMethod( \BotSubscription\Checkout\Checkout\StorefrontService::class, 'cache_key' );
delete_transient( $catalog_cache->invoke( new \BotSubscription\Checkout\Checkout\StorefrontService( $method_client ), $expected_customer_hash ) );
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'methods_setup|' . $authenticated_session_hash ), 0, 40 ) );
$before      = count( $method_calls );
$before_keys = count( $method_setup_keys );
$response    = rest_do_request( $auth_post( $methods_route, $setup_input, $method_csrf ) );
$used_keys   = array_unique( array_slice( $method_setup_keys, $before_keys ) );
$assert( 500 <= $response->get_status() && count( $method_calls ) === $before + \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS && 1 === count( $used_keys ), 'uncertain setup through REST bounds failover retries with one idempotency key' );
$before   = count( $method_calls );
$response = rest_do_request( $auth_post( $methods_route, $setup_input, $method_csrf ) );
$assert( 429 === $response->get_status() && count( $method_calls ) === $before, 'uncertain setup cannot be immediately replayed through REST' );
$method_mode = 'empty';
$before      = count( $method_calls );
$response    = rest_do_request( $auth_post( $methods_route, array( 'operation' => 'list' ), $method_csrf ) );
$assert( 200 === $response->get_status() && array() === ( $response->get_data()['data']['methods'] ?? null ), 'a setup return or timeout may still have no authoritatively saved method' );
$assert( array( 'GET' ) === array_slice( $method_calls, $before ), 'setup uncertainty is resolved by listing, never by replaying setup' );
remove_filter( 'page_link', $setup_page_url, 100 );
$assert( ! str_contains( wp_json_encode( $traces->entries() ), 'synthetic-setup' ), 'provider setup URLs never enter persisted diagnostics' );
remove_filter( 'pre_http_request', $method_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
require __DIR__ . '/payment-method-projection.php';
