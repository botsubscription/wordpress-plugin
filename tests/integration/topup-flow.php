<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Storage\Schema;

$topup_mode        = 'valid';
$topup_calls       = array();
$topup_id          = 'd0000000-0000-4000-8000-000000000001';
$topup_method_mode = 'empty';
$topup_method_id   = 'd0000000-0000-4000-8000-000000000087';
$topup_filter      = static function ( $preempt, array $args, string $url ) use ( &$topup_mode, &$topup_calls, &$topup_id, &$topup_method_mode, $topup_method_id, $project_id, $merchant_id, $customer_token, $http_response, $assert, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( 'hosted_paypal' === $topup_mode && str_contains( $path, '/payment-requests/' ) ) {
		return $preempt;
	}
	if ( '/v2/projects/' . $project_id . '/payment-methods' === $path ) {
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'top-up saved-method ownership is checked with the customer token' );
		$methods = 'empty' === $topup_method_mode ? array() : array(
			array(
				'payment_method_id'   => $topup_method_id,
				'merchant_account_id' => 'foreign' === $topup_method_mode ? 'd0000000-0000-4000-8000-000000000086' : $merchant_id,
				'label'               => 'Synthetic saved card',
				'metadata'            => array( 'last4' => '4242' ),
			),
		);
		return $http_response(
			200,
			array(
				'ok'    => true,
				'data'  => $methods,
				'total' => count( $methods ),
			)
		);
	}
	if ( 'empty' !== $topup_method_mode && '/v2/projects/' . $project_id . '/merchant-accounts/' . $merchant_id === $path ) {
		$assert( false, 'saved-method top-up must not fetch hosted customer requirements' );
	}
	if ( '/v2/projects/' . $project_id . '/balance/topup' !== $path ) {
		return $filter( $preempt, $args, $url );
	}
	$body          = json_decode( (string) $args['body'], true );
	$topup_calls[] = array(
		'body' => $body,
		'key'  => $args['headers']['Idempotency-Key'] ?? '',
	);
	$assert( 'POST' === $args['method'], 'project top-up uses the confirmed mutation method' );
	$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'top-up never substitutes the project credential for customer identity' );
	$assert( 1 === preg_match( '/^[a-f0-9-]{36}$/', $args['headers']['Idempotency-Key'] ?? '' ), 'top-up forwards a stable UUID idempotency header' );
	$assert( ( $body['merchant_account_id'] ?? '' ) === $merchant_id, 'top-up retains the selected project merchant' );
	foreach ( array( 'plan_id', 'currency', 'coupon_code', 'email', 'payment_type', 'user_id', 'idempotency_key', 'replace_attempt_id' ) as $forbidden ) {
		$assert( ! array_key_exists( $forbidden, $body ), 'top-up excludes unsupported body field: ' . $forbidden );
	}
	$assert( is_bool( $body['save_payment_method'] ?? null ), 'top-up always sends an explicit saving decision' );
	if ( 'timeout' === $topup_mode ) {
		return new WP_Error( 'http_request_failed', 'Synthetic top-up timeout' );
	}
	$data = array(
		'payment_request_id'  => $topup_id,
		'request_type'        => 'balance',
		'project_id'          => $project_id,
		'merchant_account_id' => $merchant_id,
		'amount'              => $body['amount'],
		'currency'            => 'USD',
		'status'              => 'pending',
		'provider'            => 'stripe',
		'payment_url'         => 'https://checkout.stripe.com/c/pay/synthetic-topup',
	);
	if ( 'hosted_paypal' === $topup_mode ) {
		$data['provider']    = 'paypal';
		$data['payment_url'] = 'https://www.sandbox.paypal.com/checkoutnow';
	}
	if ( 'saved' === $topup_mode ) {
		$assert( ( $body['payment_method_id'] ?? '' ) === $topup_method_id, 'saved top-up forwards only the validated customer-owned method' );
		$data['status']      = 'completed';
		$data['payment_url'] = null;
	}
	if ( 'wrong_type' === $topup_mode ) {
		$data['request_type'] = 'plan';
	}
	if ( 'wrong_project' === $topup_mode ) {
		$data['project_id'] = 'd0000000-0000-4000-8000-000000000099';
	}
	if ( 'wrong_merchant' === $topup_mode ) {
		$data['merchant_account_id'] = 'd0000000-0000-4000-8000-000000000099';
	}
	if ( 'missing_id' === $topup_mode ) {
		unset( $data['payment_request_id'] );
	}
	return $http_response(
		201,
		array(
			'ok'   => true,
			'data' => $data,
		)
	);
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $topup_filter, 10, 3 );
$topup_csrf    = (string) $bootstrap_data['csrf_token'];
$topup_request = static function ( string $key, array $extra = array(), ?string $csrf = null ) use ( $auth_post, $topup_csrf, $merchant_id, $authenticated_session_hash ): WP_REST_Request {
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $authenticated_session_hash ), 0, 40 ) );
	return $auth_post(
		'/botsubscription-checkout/v1/balance/topup',
		array_merge(
			array(
				'idempotency_key'     => $key,
				'amount'              => '12.50',
				'merchant_account_id' => $merchant_id,
				'save_payment_method' => false,
			),
			$extra
		),
		$csrf ?? $topup_csrf
	);
};
$topup_key     = wp_generate_uuid4();
$response      = rest_do_request( $topup_request( $topup_key, array(), 'invalid' ) );
$assert( 403 === $response->get_status() && array() === $topup_calls, 'top-up requires CSRF before upstream side effects' );
$topup_cookie = $_COOKIE[ $cookie_name ];
unset( $_COOKIE[ $cookie_name ] );
$response = rest_do_request( $topup_request( $topup_key ) );
$assert( $response->get_status() >= 400 && array() === $topup_calls, 'anonymous visitors cannot top up a customer balance' );
$_COOKIE[ $cookie_name ] = $topup_cookie;

$response   = rest_do_request( $topup_request( $topup_key ) );
$topup_view = $response->get_data()['data'] ?? array();
$assert( 201 === $response->get_status() && 'balance' === ( $topup_view['request_type'] ?? '' ), 'top-up creates a distinct balance checkout attempt' );
$assert( 'redirect' === ( $topup_view['action']['type'] ?? '' ) && 1 === count( $topup_calls ), 'top-up exposes a hosted action after exactly one upstream creation' );
$assert( '12.5' === $topup_calls[0]['body']['amount'] && false === $topup_calls[0]['body']['save_payment_method'], 'top-up canonicalizes decimal amount without silently enabling saving' );
$topup_attempt = $topup_view['attempt_id'];
$topup_row     = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $topup_attempt ), ARRAY_A );
$assert( 'balance' === $topup_row['request_type'] && null === $topup_row['plan_id'], 'balance attempts persist their operation without a fabricated plan' );
$assert( null === $topup_row['request_payload'], 'accepted top-up clears the temporary request payload' );
unset( $_COOKIE[ $cookie_name ] );
$response = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $topup_attempt ) );
$assert( $response->get_status() >= 400 && ! str_contains( wp_json_encode( $response->get_data() ), 'synthetic-topup' ), 'another browser session cannot recover a customer top-up action' );
$_COOKIE[ $cookie_name ] = $topup_cookie;
$response                = rest_do_request( $topup_request( $topup_key, array( 'amount' => '12.500' ) ) );
$assert( 201 === $response->get_status() && 1 === count( $topup_calls ) && ( $response->get_data()['data']['attempt_id'] ?? '' ) === $topup_attempt, 'equivalent top-up replay retains one local and upstream attempt' );
foreach ( array( array( 'amount' => '13' ), array( 'save_payment_method' => true ) ) as $changed ) {
	$response = rest_do_request( $topup_request( $topup_key, $changed ) );
	$assert( 409 === $response->get_status() && 1 === count( $topup_calls ), 'changed top-up amount or saving consent conflicts before another payment' );
}
$response = rest_do_request( $attempt_request( $topup_key ) );
$assert( 409 === $response->get_status() && 1 === count( $topup_calls ), 'a balance idempotency key cannot be reused for a plan purchase' );
$response = rest_do_request( $topup_request( wp_generate_uuid4(), array( 'payment_method_id' => 'd0000000-0000-4000-8000-000000000088' ) ) );
$assert( 422 === $response->get_status() && 1 === count( $topup_calls ), 'a saved method absent from the customer list cannot fund a top-up' );
foreach ( array( 1.5, '-1', '0', '10000.000000000000000001', '1.1234567890123456789', '1e2', array() ) as $invalid_amount ) {
	$response = rest_do_request( $topup_request( wp_generate_uuid4(), array( 'amount' => $invalid_amount ) ) );
	$assert( 422 === $response->get_status() && 1 === count( $topup_calls ), 'invalid top-up decimal amounts cannot reach payment creation' );
}
foreach ( array(
	'currency'     => 'EUR',
	'coupon_code'  => 'CODE',
	'user_id'      => 'someone-else',
	'email'        => 'buyer@example.invalid',
	'payment_type' => 'upi',
) as $field => $value ) {
	$response = rest_do_request( $topup_request( wp_generate_uuid4(), array( $field => $value ) ) );
	$assert( $response->get_status() >= 400 && 1 === count( $topup_calls ), 'unsupported customer top-up fields fail before side effects: ' . $field );
}
foreach ( array( 'wrong_type', 'wrong_project', 'wrong_merchant', 'missing_id' ) as $topup_mode ) {
	$topup_id = wp_generate_uuid4();
	$response = rest_do_request( $topup_request( wp_generate_uuid4() ) );
	$assert( 502 === $response->get_status(), 'unverifiable top-up response identity fails closed: ' . $topup_mode );
}

$topup_mode         = 'timeout';
$topup_id           = wp_generate_uuid4();
$topup_retry_key    = wp_generate_uuid4();
$before_topup_retry = count( $topup_calls );
$response           = rest_do_request( $topup_request( $topup_retry_key, array( 'amount' => '7.123456789012345678' ) ) );
$retry_view         = $response->get_data()['data'] ?? array();
$assert( 201 === $response->get_status() && 'pending' === ( $retry_view['status'] ?? '' ), 'uncertain top-up remains recoverable rather than assuming failure' );
$assert( count( $topup_calls ) === $before_topup_retry + 1, 'uncertain mutation is not immediately retried' );
$retry_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $retry_view['attempt_id'] ), ARRAY_A );
$assert( is_string( $retry_row['request_payload'] ) && ! str_contains( $retry_row['request_payload'], '7.123456789012345678' ), 'uncertain top-up keeps only an encrypted replay body' );
$topup_mode = 'valid';
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'attempt_id' => $retry_view['attempt_id'] ) );
$response = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $retry_view['attempt_id'] ) );
$assert( 200 === $response->get_status() && count( $topup_calls ) === $before_topup_retry + 2, 'status recovery replays the balance endpoint, never plan creation' );
$last_topup_call = end( $topup_calls );
$assert( $topup_retry_key === $last_topup_call['key'] && '7.123456789012345678' === $last_topup_call['body']['amount'], 'top-up recovery preserves its exact decimal and idempotency key' );
$retry_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $retry_view['attempt_id'] ), ARRAY_A );
$assert( null === $retry_row['request_payload'], 'successful recovery clears encrypted top-up input' );
remove_filter( 'pre_http_request', $topup_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );


$balance_recovery_mode   = 'pending';
$balance_recovery_calls  = array();
$balance_recovery_action = 'resume';
$balance_recovery_id     = $topup_row['upstream_id'];
$balance_recovery_filter = static function ( $preempt, array $args, string $url ) use ( $filter, $http_response, $assert, $project_id, $merchant_id, $customer_token, $api_key, $balance_recovery_id, &$balance_recovery_mode, &$balance_recovery_calls, &$balance_recovery_action ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$base = '/v2/projects/' . $project_id . '/payment-requests/' . $balance_recovery_id;
	if ( ! in_array( $path, array( $base, $base . '/resume', $base . '/cancel' ), true ) ) {
		return $filter( $preempt, $args, $url );
	}
	$balance_recovery_calls[] = $args['method'] . ' ' . $path;
	$token                    = 'status' === $balance_recovery_action ? $api_key : $customer_token;
	$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $token, 'balance recovery uses the established read or customer mutation credential boundary' );
	$assert( empty( $args['body'] ) && ! wp_parse_url( $url, PHP_URL_QUERY ), 'balance recovery cannot supply new payment amounts or ownership selectors' );
	if ( 'POST' === $args['method'] ) {
		if ( 'post_timeout' === $balance_recovery_mode ) {
			return new WP_Error( 'http_request_failed', 'Synthetic balance recovery timeout' );
		}
		if ( str_ends_with( $path, '/cancel' ) ) {
			$result         = $http_response( 204, array() );
			$result['body'] = '';
			return $result;
		}
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => array(
					'payment_request_id' => $balance_recovery_id,
					'reused'             => true,
					'payment_url'        => 'https://checkout.stripe.com/c/pay/synthetic-balance-resume',
				),
			)
		);
	}
	if ( 'get_timeout' === $balance_recovery_mode ) {
		return new WP_Error( 'http_request_failed', 'Synthetic balance status timeout' );
	}
	$data = array(
		'payment_request_id'  => 'mismatch' === $balance_recovery_mode ? wp_generate_uuid4() : $balance_recovery_id,
		'project_id'          => $project_id,
		'merchant_account_id' => $merchant_id,
		'request_type'        => 'wrong_type' === $balance_recovery_mode ? 'plan' : 'balance',
		'amount'              => '12.5',
		'currency'            => 'USD',
		'status'              => in_array( $balance_recovery_mode, array( 'completed', 'cancelled', 'expired' ), true ) ? $balance_recovery_mode : 'pending',
		'provider'            => 'stripe',
		'payment_url'         => 'https://checkout.stripe.com/c/pay/synthetic-stale-balance-link',
	);
	if ( 'missing_amount' === $balance_recovery_mode ) {
		unset( $data['amount'] );
	}
	return $http_response(
		200,
		array(
			'ok'   => true,
			'data' => $data,
		)
	);
};
$balance_reset           = static function ( bool $with_action = false ) use ( $wpdb, $topup_row, $topup_attempt, $authenticated_session_hash ): void {
	$record                   = $topup_row;
	$record['status']         = $with_action ? 'action_required' : 'pending';
	$record['action_type']    = $with_action ? $topup_row['action_type'] : 'none';
	$record['action_payload'] = $with_action ? $topup_row['action_payload'] : null;
	$record['next_poll_at']   = gmdate( 'Y-m-d H:i:s', time() - 1 );
	$wpdb->update( Schema::attempts_table(), $record, array( 'attempt_id' => $topup_attempt ) );
	foreach ( array( 'resume', 'cancel' ) as $bucket ) {
		delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', $bucket . '|' . $authenticated_session_hash ), 0, 40 ) );
	}
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $balance_recovery_filter, 10, 3 );
$balance_resume_request = $auth_post( '/botsubscription-checkout/v1/attempts/' . $topup_attempt . '/resume', array(), $topup_csrf );
$balance_cancel_request = $auth_post( '/botsubscription-checkout/v1/attempts/' . $topup_attempt . '/cancel', array( 'confirmed' => true ), $topup_csrf );
$balance_creates_before = count( $topup_calls );
$balance_reset();
$response = rest_do_request( $balance_resume_request );
$view     = $response->get_data()['data'] ?? array();
$assert( 200 === $response->get_status() && 'balance' === ( $view['request_type'] ?? '' ) && 'action_required' === ( $view['status'] ?? '' ), 'minimal balance resume is confirmed with a complete authoritative balance response' );
$assert( 'https://checkout.stripe.com/c/pay/synthetic-balance-resume' === ( $view['action']['url'] ?? '' ), 'validated resumed balance action replaces the old link' );
$assert( 2 === count( $balance_recovery_calls ) && str_starts_with( $balance_recovery_calls[0], 'POST ' ) && str_starts_with( $balance_recovery_calls[1], 'GET ' ), 'balance resume makes one POST and one authoritative GET' );
foreach ( array( 'mismatch', 'wrong_type', 'missing_amount', 'get_timeout', 'post_timeout' ) as $balance_recovery_mode ) {
	$balance_reset();
	$before   = count( $balance_recovery_calls );
	$response = rest_do_request( $balance_resume_request );
	$stored   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $topup_attempt ), ARRAY_A );
	$assert( $response->get_status() >= 400 && 'pending' === $stored['status'] && null === $stored['action_payload'], 'unverifiable balance resume retains recoverable state: ' . $balance_recovery_mode );
	$assert( count( $balance_recovery_calls ) === $before + ( 'post_timeout' === $balance_recovery_mode ? 1 : 2 ), 'balance resume failures do not replay the mutation automatically' );
}
$balance_recovery_mode = 'completed';
$balance_reset();
$response = rest_do_request( $balance_resume_request );
$assert( 200 === $response->get_status() && 'completed' === $response->get_data()['data']['status'] && 'none' === $response->get_data()['data']['action']['type'], 'completed balance resume discards all hosted checkout artifacts' );
$balance_recovery_action = 'status';
$balance_reset( true );
$response = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $topup_attempt ) );
$assert( 200 === $response->get_status() && 'completed' === $response->get_data()['data']['status'] && 'none' === $response->get_data()['data']['action']['type'], 'ordinary balance status recovery confirms completion without another top-up' );
$balance_recovery_action = 'cancel';
foreach ( array( 'cancelled', 'expired', 'completed' ) as $balance_recovery_mode ) {
	$balance_reset( true );
	$response = rest_do_request( $balance_cancel_request );
	$assert( 200 === $response->get_status() && $balance_recovery_mode === $response->get_data()['data']['status'] && 'none' === $response->get_data()['data']['action']['type'], 'balance cancellation reconciles the authoritative terminal result including completion races' );
}
foreach ( array( 'pending', 'mismatch', 'wrong_type', 'missing_amount', 'get_timeout', 'post_timeout' ) as $balance_recovery_mode ) {
	$balance_reset( true );
	$before   = count( $balance_recovery_calls );
	$response = rest_do_request( $balance_cancel_request );
	$stored   = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $topup_attempt ), ARRAY_A );
	$assert( $response->get_status() >= 400 && 'action_required' === $stored['status'] && ! empty( $stored['action_payload'] ), 'uncertain balance cancellation preserves the existing recoverable action' );
	$assert( count( $balance_recovery_calls ) === $before + ( 'post_timeout' === $balance_recovery_mode ? 1 : 2 ), 'balance cancellation never retries its POST automatically' );
}
$assert( count( $topup_calls ) === $balance_creates_before, 'resume status and cancellation never create another balance top-up' );
$wpdb->update( Schema::attempts_table(), $topup_row, array( 'attempt_id' => $topup_attempt ) );
remove_filter( 'pre_http_request', $balance_recovery_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );

$topup_mode        = 'saved';
$topup_method_mode = 'owned';
$topup_id          = wp_generate_uuid4();
$saved_topup_key   = wp_generate_uuid4();
$saved_topup_input = array(
	'payment_method_id'   => $topup_method_id,
	'amount'              => '9.123456789012345678',
	'save_payment_method' => false,
);
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $topup_filter, 10, 3 );
$saved_topup_before = count( $topup_calls );
$response           = rest_do_request( $topup_request( $saved_topup_key, $saved_topup_input ) );
$saved_topup_view   = $response->get_data()['data'] ?? array();
$assert( 201 === $response->get_status() && 'completed' === ( $saved_topup_view['status'] ?? '' ) && 'none' === ( $saved_topup_view['action']['type'] ?? '' ), 'an owned saved method can complete balance funding without hosted checkout' );
$assert( count( $topup_calls ) === $saved_topup_before + 1, 'saved-method top-up makes one charge request' );
$saved_topup_call = end( $topup_calls );
$assert( $saved_topup_call['key'] === $saved_topup_key && '9.123456789012345678' === $saved_topup_call['body']['amount'] && false === $saved_topup_call['body']['save_payment_method'], 'saved-method funding preserves the exact decimal, idempotency key and explicit saving choice' );
$response = rest_do_request( $topup_request( $saved_topup_key, $saved_topup_input ) );
$assert( 201 === $response->get_status() && count( $topup_calls ) === $saved_topup_before + 1 && ( $response->get_data()['data']['attempt_id'] ?? '' ) === $saved_topup_view['attempt_id'], 'saved-method top-up replay returns the completed attempt without a second charge' );
$changed_topup_input                      = $saved_topup_input;
$changed_topup_input['payment_method_id'] = 'd0000000-0000-4000-8000-000000000085';
$response                                 = rest_do_request( $topup_request( $saved_topup_key, $changed_topup_input ) );
$assert( 409 === $response->get_status() && count( $topup_calls ) === $saved_topup_before + 1, 'changing the saved method under an existing top-up key conflicts before charging' );
$topup_method_mode = 'foreign';
$response          = rest_do_request( $topup_request( wp_generate_uuid4(), $saved_topup_input ) );
$assert( 422 === $response->get_status() && count( $topup_calls ) === $saved_topup_before + 1, 'saved top-up rejects cross-merchant funding without a charge' );
remove_filter( 'botsubscription_checkout_hosted_actions', '__return_true' );
$topup_method_mode = 'empty';
$topup_mode        = 'hosted_paypal';
$topup_id          = wp_generate_uuid4();
$original_id       = $topup_id;
$original          = rest_do_request( $topup_request( wp_generate_uuid4() ) )->get_data()['data'];
$assert( ! empty( $original['can_restart_topup'] ) && ! isset( $original['replacement'] ), 'PayPal top-ups offer separate funding review without a plan replacement' );
$prior_status = 'pending';
$prior_filter = static function ( $preempt, array $args, string $url ) use ( $original_id, $assert, $customer_token, &$prior_status, $http_response ) {
	if ( ! str_ends_with( (string) wp_parse_url( $url, PHP_URL_PATH ), '/payment-requests/' . $original_id ) ) {
		return $preempt;
	}
	$assert( 'GET' === $args['method'] && ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'top-up review verifies the earlier order as the customer' );
	return $http_response(
		200,
		array(
			'data' => array(
				'payment_request_id' => $original_id,
				'request_type'       => 'balance',
				'provider'           => 'paypal',
				'status'             => $prior_status,
				'amount'             => '12.50',
				'currency'           => 'USD',
			),
		)
	);
};
add_filter( 'pre_http_request', $prior_filter, 11, 3 );
$topup_id    = wp_generate_uuid4();
$before      = count( $topup_calls );
$prior_input = array( 'replace_attempt_id' => $original['attempt_id'] );
$fresh       = $topup_request( wp_generate_uuid4(), $prior_input );
$started     = rest_do_request( $fresh )->get_data()['data'];
$assert( $started['attempt_id'] !== $original['attempt_id'] && 'action_required' === $started['status'], 'explicit review can open a different unpaid top-up' );
$replay = rest_do_request( $fresh )->get_data()['data'];
$assert( $replay['attempt_id'] === $started['attempt_id'] && count( $topup_calls ) === $before + 1, 'replaying the second top-up cannot submit twice' );
$prior_status = 'completed';
$resolved     = rest_do_request( $topup_request( wp_generate_uuid4(), $prior_input ) )->get_data()['data'];
$assert( 'completed' === $resolved['status'] && count( $topup_calls ) === $before + 1, 'a previous top-up completed during review prevents a second submission' );
remove_filter( 'pre_http_request', $prior_filter, 11 );
add_filter( 'botsubscription_checkout_hosted_actions', '__return_true' );
remove_filter( 'pre_http_request', $topup_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
