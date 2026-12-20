<?php

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\CustomerContext;
use BotSubscription\Checkout\Checkout\BillingService;
use BotSubscription\Checkout\Checkout\CheckoutException;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Support\Redactor;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$billing_profile                   = array_fill_keys( array( 'name', 'email', 'address', 'city', 'region', 'postal', 'country', 'state_code', 'vat_number' ), null );
$billing_profile['legal_consents'] = array( 'private' => true );
$billing_profile['internal_data']  = 'must-not-escape';
$billing_mode                      = 'normal';
$billing_calls                     = array();
$billing_keys                      = array();
$billing_bodies                    = array();
$billing_filter                    = static function ( $preempt, array $args, string $url ) use ( &$billing_profile, &$billing_mode, &$billing_calls, &$billing_keys, &$billing_bodies, $customer_token, $project_id, $http_response, $assert, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( '/v2/projects/' . $project_id . '/users/invoicing' !== $path ) {
		return $filter( $preempt, $args, $url );
	}
	$billing_calls[] = $args['method'];
	$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'billing reads and changes use customer authorization only' );
	if ( 'PATCH' === $args['method'] ) {
		$body = json_decode( $args['body'], true );
		$key  = (string) ( $args['headers']['Idempotency-Key'] ?? '' );
		$assert( wp_is_uuid( $key, 4 ), 'billing updates send a UUID idempotency key' );
		$billing_keys[]   = $key;
		$billing_bodies[] = $body;
		if ( 'patch_timeout' === $billing_mode ) {
			return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
		}
		$billing_profile  = array_replace( $billing_profile, $body );
		$response         = $http_response( 204, array() );
		$response['body'] = '';
		return $response;
	}
	if ( 'get_timeout' === $billing_mode ) {
		return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
	}
	$data = $billing_profile;
	if ( 'missing_field' === $billing_mode ) {
		unset( $data['name'] );
	}
	if ( 'malformed' === $billing_mode ) {
		$data['email'] = array();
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
add_filter( 'pre_http_request', $billing_filter, 10, 3 );
$billing_options = new OptionRepository();
$billing_traces  = new ApiTraceRecorder( new Redactor() );
$billing_client  = new Client( $billing_options, $protector, new Logger( $billing_options, new Redactor() ), $billing_traces );
$billing_service = new BillingService( $billing_client );
$billing_context = new CustomerContext( true, $customer_token, str_repeat( 'b', 64 ), array( 'discord' ), 'discord' );
$billing_data    = $billing_service->current( $billing_context );
$assert( 9 === count( $billing_data ) && 9 === count( array_filter( $billing_data, static fn( $value ): bool => null === $value ) ), 'unset billing profile projects exactly nine nullable fields' );
$assert( ! isset( $billing_data['legal_consents'], $billing_data['internal_data'] ), 'billing excludes legal consent and internal metadata' );
$billing_profile['state_code'] = 'CA';
$billing_data                  = $billing_service->current( $billing_context );
$assert( null === $billing_data['country'] && 'CA' === $billing_data['state_code'], 'billing projection does not invent cross-field state restrictions' );
$billing_data = $billing_service->update( $billing_context, array( 'address' => "First line\nSecond line" ) );
$assert( "First line\nSecond line" === $billing_data['address'], 'billing preserves a valid multiline address' );

$before       = count( $billing_calls );
$billing_data = $billing_service->update(
	$billing_context,
	array(
		'name'       => '  Synthetic Billing Name  ',
		'country'    => 'US',
		'state_code' => 'CA',
		'email'      => 'billing@example.invalid',
	)
);
$assert( array( 'PATCH', 'GET' ) === array_slice( $billing_calls, $before ), 'billing update accepts empty 204 then re-reads authoritative profile' );
$assert( 'Synthetic Billing Name' === $billing_data['name'], 'billing normalizes trim-enabled fields' );
$billing_data = $billing_service->update( $billing_context, array( 'city' => 'Synthetic City' ) );
$assert( 'Synthetic Billing Name' === $billing_data['name'] && 'CA' === $billing_data['state_code'], 'omitted billing fields remain unchanged' );
$billing_data = $billing_service->update( $billing_context, array( 'country' => 'BG' ) );
$last_body    = end( $billing_bodies );
$assert( null === $billing_data['state_code'] && array_key_exists( 'state_code', $last_body ) && null === $last_body['state_code'], 'non-US country explicitly clears state code' );
$billing_data = $billing_service->update( $billing_context, array( 'state_code' => 'CA' ) );
$last_body    = end( $billing_bodies );
$assert( 'BG' === $billing_data['country'] && 'CA' === $billing_data['state_code'] && ! array_key_exists( 'country', $last_body ), 'state-only billing update preserves omitted country without inventing a cross-field restriction' );
$billing_data = $billing_service->update( $billing_context, array( 'name' => null ) );
$assert( null === $billing_data['name'] && 'Synthetic City' === $billing_data['city'], 'explicit null clears only supplied billing field' );
$unicode_name = str_repeat( 'é', 255 );
$billing_data = $billing_service->update( $billing_context, array( 'name' => $unicode_name ) );
$assert( $billing_data['name'] === $unicode_name, 'billing length is measured in Unicode characters rather than UTF-8 bytes' );

$invalid_updates = array(
	array(),
	array( 'unknown' => 'value' ),
	array( 'legal_consents' => array() ),
	array( 'name' => str_repeat( 'é', 256 ) ),
	array( 'name' => '   ' ),
	array( 'email' => ' billing@example.invalid' ),
	array( 'email' => 'not-an-email' ),
	array( 'country' => 'us' ),
	array( 'country' => 'ZZ' ),
	array( 'state_code' => 'ZZ' ),
	array( 'postal' => str_repeat( '1', 21 ) ),
	array( 'address' => str_repeat( 'a', 250 ) . "\n" . str_repeat( 'b', 250 ) ),
);
foreach ( $invalid_updates as $invalid_update ) {
	$before   = count( $billing_calls );
	$rejected = false;
	try {
		$billing_service->update( $billing_context, $invalid_update );
	} catch ( CheckoutException $exception ) {
		$rejected = 'INVALID_BILLING_INPUT' === $exception->error_code();
	}
	$assert( $rejected && count( $billing_calls ) === $before, 'invalid billing update fails before transport' );
}
foreach ( array( 'missing_field', 'malformed' ) as $billing_mode ) {
	$rejected = false;
	try {
		$billing_service->current( $billing_context );
	} catch ( CheckoutException $exception ) {
		$rejected = 'INVALID_BILLING_RESPONSE' === $exception->error_code();
	}
	$assert( $rejected, 'malformed billing profile is rejected: ' . $billing_mode );
}
foreach ( array( 'patch_timeout', 'get_timeout' ) as $billing_mode ) {
	$before      = count( $billing_calls );
	$before_keys = count( $billing_keys );
	$rejected    = false;
	try {
		$billing_service->update( $billing_context, array( 'city' => 'Synthetic Pending City' ) );
	} catch ( ApiException $exception ) {
		$rejected = true;
	}
	$expected_patches = 'patch_timeout' === $billing_mode ? Client::MAX_SAFE_ATTEMPTS : 1;
	$patch_count      = count( array_filter( array_slice( $billing_calls, $before ), static fn( $method ): bool => 'PATCH' === $method ) );
	$patch_keys       = array_unique( array_slice( $billing_keys, $before_keys ) );
	$assert( $rejected && $patch_count === $expected_patches && 1 === count( $patch_keys ), 'billing PATCH failover reuses one idempotency key and never repeats after accepted PATCH: ' . $billing_mode );
}
$trace_data = wp_json_encode( $billing_traces->entries() );
$assert( ! str_contains( $trace_data, 'Synthetic Billing Name' ) && ! str_contains( $trace_data, 'Synthetic Pending City' ) && ! str_contains( $trace_data, 'billing@example.invalid' ), 'billing profile data never enters diagnostic traces' );
remove_filter( 'pre_http_request', $billing_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
