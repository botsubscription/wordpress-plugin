<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\CustomerSessionRepository;
use BotSubscription\Checkout\Storage\Schema;

global $wpdb;

$checks       = array();
$mode         = 'unauthorized';
$create_calls = 0;
$first_body   = null;
$first_key    = null;

$assert = static function ( bool $condition, string $name ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'Failed: ' . $name . PHP_EOL );
		exit( 1 );
	}
	$checks[] = $name;
};

$plan_id                                     = '51000000-0000-4000-8000-000000000001';
$merchant_id                                 = '61000000-0000-4000-8000-000000000001';
$payment_id                                  = '71000000-0000-4000-8000-000000000001';
$customer_token                              = 'synthetic.failure.signature';
$customer_user_id                            = 'synthetic-failure-user';
$public_token                                = str_repeat( 'F', 43 );
$session_hash                                = hash_hmac( 'sha256', 'session|' . $public_token, wp_salt( 'auth' ) );
$settings                                    = get_option( PluginConfiguration::SETTINGS_OPTION, array() );
$project_id                                  = is_array( $settings ) ? (string) ( $settings['project_id'] ?? '' ) : '';
$_COOKIE['botsubscription_checkout_session'] = $public_token;
( new CustomerSessionRepository() )->save(
	$session_hash,
	$project_id,
	hash_hmac( 'sha256', 'customer|discord|' . $customer_user_id, wp_salt( 'auth' ) ),
	'discord',
	( new SecretProtector() )->encrypt( $customer_token ),
	gmdate( 'Y-m-d H:i:s', time() + ( 2 * DAY_IN_SECONDS ) )
);

$response = static function ( int $status, array $body, array $headers = array() ): array {
	return array(
		'headers'  => array_merge( array( 'content-type' => 'application/json' ), $headers ),
		'body'     => wp_json_encode( $body, JSON_UNESCAPED_SLASHES ),
		'response' => array(
			'code'    => $status,
			'message' => 'Synthetic response',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};

$filter = static function (
	$preempt,
	array $args,
	string $url
) use (
	&$mode,
	&$create_calls,
	&$first_body,
	&$first_key,
	$assert,
	$response,
	$plan_id,
	$merchant_id,
	$payment_id,
	$project_id,
	$customer_token,
	$customer_user_id
) {
	$method     = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$path       = (string) wp_parse_url( $url, PHP_URL_PATH );
	$request_id = wp_generate_uuid4();

	if ( 'GET' === $method && '/v2/projects/' . $project_id . '/oauth/session' === $path ) {
		if ( 'customer_limited' === $mode ) {
			return $response( 429, array( 'code' => 429 ), array( 'retry-after' => '120' ) );
		}
		if ( 'nonstandard_status' === $mode ) {
			return $response( 530, array( 'code' => 530 ), array( 'retry-after' => '120' ) );
		}
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'failure scenarios validate the customer session with the customer token' );

		return $response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'data'       => array(
					'authenticated'     => true,
					'token'             => null,
					'expires_at'        => gmdate( 'c', time() + ( 2 * DAY_IN_SECONDS ) ),
					'allowed_platforms' => array( 'discord' ),
					'user'              => array(
						'user_id'   => $customer_user_id,
						'platform'  => 'discord',
						'is_banned' => false,
					),
				),
			)
		);
	}

	if ( 'GET' === $method && '/v2/projects/' . $project_id . '/settings/environment' === $path ) {
		return $response( 200, array( 'data' => array( 'environment' => 'sandbox' ) ) );
	}

	if ( 'GET' === $method && str_contains( $url, '/plans' ) ) {
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'failure catalog requests use the customer token' );
		if ( 'unauthorized' === $mode ) {
			return $response(
				401,
				array(
					'ok'         => false,
					'request_id' => $request_id,
					'code'       => 401,
					'error'      => array(
						'error_code' => 'UNAUTHORIZED',
						'message'    => 'Synthetic unauthorized',
					),
				)
			);
		}

		if ( 'rate_limited' === $mode ) {
			return $response(
				429,
				array(
					'ok'         => false,
					'request_id' => $request_id,
					'code'       => 429,
					'error'      => array(
						'error_code' => 'RATE_LIMITED',
						'message'    => 'Synthetic rate limit',
					),
				),
				array( 'retry-after' => '7' )
			);
		}

		if ( 'malformed_catalog' === $mode ) {
			return $response(
				200,
				array(
					'ok'         => true,
					'request_id' => $request_id,
					'code'       => 200,
					'data'       => array( array( 'plan_id' => $plan_id ) ),
				)
			);
		}

		return $response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'total'      => 1,
				'data'       => array(
					array(
						'plan_id'              => $plan_id,
						'plan_name'            => 'Recovery plan',
						'plan_price'           => '12.00',
						'plan_currency'        => 'USD',
						'plan_price_formatted' => '$12.00',
						'plan_duration'        => '1 month',
						'plan_data'            => array( 'plan_merchant_accounts' => array( $merchant_id ) ),
					),
				),
			)
		);
	}

	if ( 'GET' === $method && str_contains( $url, '/merchant-accounts/' ) ) {
		$account_data = array(
			'merchant_account_id' => $merchant_id,
			'provider'            => 'paypal',
			'has_requirements'    => false,
		);
		return $response( 200, array( 'data' => $account_data ) );
	}

	if ( 'GET' === $method && str_contains( $url, '/merchant-accounts' ) ) {
		if ( 'malformed_merchants' === $mode ) {
			return $response(
				200,
				array(
					'ok'         => true,
					'request_id' => $request_id,
					'code'       => 200,
					'total'      => 1,
					'data'       => array(
						'stripe' => array( 'installed_merchant_accounts' => array() ),
					),
				)
			);
		}

		return $response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'total'      => 1,
				'data'       => array(
					'paypal' => array(
						'installed_merchant_accounts' => array(
							array(
								'merchant_account_id'  => $merchant_id,
								'provider'             => 'paypal',
								'label'                => 'Card',
								'environment'          => 'sandbox',
								'active'               => true,
								'supported_currencies' => array( 'USD' ),
							),
						),
					),
				),
			)
		);
	}

	if ( 'GET' === $method && str_ends_with( $path, '/payment-requests/' . $payment_id ) ) {
		if ( 'project_limited' === $mode ) {
			return $response( 429, array( 'code' => 429 ), array( 'retry-after' => '120' ) );
		}
		if ( 'customer_limited' === $mode ) {
			return $response(
				200,
				array(
					'data' => array(
						'payment_request_id' => $payment_id,
						'status'             => 'completed',
					),
				)
			);
		}
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'replacement rechecks status with the owner credential' );
		return $response(
			200,
			array(
				'data' => array(
					'payment_request_id' => $payment_id,
					'provider'           => 'paypal',
					'status'             => 'open_order' === $mode ? 'pending' : $mode,
				),
			)
		);
	}

	if ( 'POST' === $method && preg_match( '#/payment-requests$#', wp_parse_url( $url, PHP_URL_PATH ) ) ) {
		if ( 'denied_replay' === $mode ) {
			$assert( $first_key === $args['headers']['Idempotency-Key'] && $first_body === $args['body'], 'a denied replay uses the original request and key' );
			return $response( 401, array( 'error' => array( 'error_code' => 'UNAUTHORIZED' ) ) );
		}
		++$create_calls;
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'failure payment requests use the customer token' );
		$key  = (string) ( $args['headers']['Idempotency-Key'] ?? '' );
		$body = (string) ( $args['body'] ?? '' );

		if ( 'unreadable' === $mode ) {
			$first_body     = $body;
			$first_key      = $key;
			$broken         = $response( 201, array() );
			$broken['body'] = '{"data":';
			return $broken;
		}
		if ( 'recovered' === $mode ) {
			$assert( $key === $first_key && $body === $first_body, 'recovery after unreadable success keeps the key and body' );
			return $response(
				201,
				array(
					'data' => array(
						'payment_request_id' => wp_generate_uuid4(),
						'provider'           => 'paypal',
						'status'             => 'pending',
						'payment_url'        => 'https://www.sandbox.paypal.com/checkoutnow',
					),
				)
			);
		}
		if ( str_starts_with( $mode, 'invalid_body_' ) ) {
			$broken         = $response( (int) substr( $mode, -3 ), array() );
			$broken['body'] = match ( explode( '_', $mode )[2] ) {
				'large'  => str_repeat( 'x', PluginConfiguration::MAX_RESPONSE_BYTES + 1 ),
				'scalar' => 'false',
				default  => '{',
			};
			return $broken;
		}
		if ( in_array( $mode, array( 'late_error', 'late_redirect', 'late_completion' ), true ) ) {
			global $wpdb;
			$upstream = wp_generate_uuid4();
			$wpdb->update(
				Schema::attempts_table(),
				array(
					'upstream_id'     => $upstream,
					'status'          => 'pending',
					'request_payload' => null,
				),
				array( 'idempotency_key' => $key )
			);
			if ( 'late_error' !== $mode ) {
				return $response(
					201,
					array(
						'data' => array(
							'payment_request_id' => $upstream,
							'status'             => 'late_completion' === $mode ? 'completed' : 'pending',
							'provider'           => 'stripe',
							'payment_url'        => 'https://checkout.stripe.com/c/pay/synthetic-order',
						),
					)
				);
			}
			return $response( 422, array( 'error' => array( 'error_code' => 'BAD_REQUEST' ) ) );
		}

		if ( 'active_membership' === $mode ) {
			return $response(
				409,
				array(
					'request_id' => $request_id,
					'code'       => 409,
					'error'      => array( 'error_code' => 'DUPLICATE_ACTIVE_MEMBERSHIP' ),
				)
			);
		}

		if ( 'open_order' === $mode ) {
			return $response(
				409,
				array(
					'code'  => 409,
					'error' => array( 'error_code' => 'PURCHASE_IN_PROGRESS' ),
				)
			);
		}

		if ( 'pending' === $mode ) {
			$assert( $key !== $first_key && ! str_contains( $body, 'replace_attempt_id' ), 'deliberate replacement uses a new key and keeps local identifiers out of the API fields' );
			return $response(
				201,
				array(
					'data' => array(
						'payment_request_id' => wp_generate_uuid4(),
						'provider'           => 'paypal',
						'status'             => 'pending',
						'payment_url'        => 'https://www.sandbox.paypal.com/checkoutnow',
					),
				)
			);
		}

		if ( 'uncertain' === $mode && $create_calls <= \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS ) {
			if ( 1 === $create_calls ) {
				$first_key  = $key;
				$first_body = $body;
			} else {
				$assert( $first_key === $key, 'failover retry reuses idempotency key' );
				$assert( $first_body === $body, 'failover retry reuses identical request body' );
			}
			return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
		}

		if ( 'project_limited' === $mode ) {
			$assert( $first_key === $key && $first_body === $body, 'customer recovery preserves the original creation' );
			return $response(
				201,
				array(
					'data' => array(
						'payment_request_id' => wp_generate_uuid4(),
						'status'             => 'pending',
					),
				)
			);
		}
		if ( 'uncertain' === $mode ) {
			$assert( $first_key === $key, 'uncertain retry reuses idempotency key' );
			$assert( $first_body === $body, 'uncertain retry reuses identical request body' );
			return $response(
				201,
				array(
					'ok'         => true,
					'request_id' => $request_id,
					'code'       => 201,
					'data'       => array(
						'payment_request_id' => $payment_id,
						'status'             => 'pending',
						'provider'           => 'paypal',
						'reused'             => true,
					),
				)
			);
		}

		if ( 'creating' === $mode ) {
			return $response( 409, array( 'error' => array( 'error_code' => 'IDEMPOTENCY_KEY_IN_PROGRESS' ) ) );
		}

		if ( 'request_timeout' === $mode ) {
			return $response(
				408,
				array(
					'code'  => 408,
					'error' => array( 'error_code' => 'REQUEST_TIMEOUT' ),
				)
			);
		}

		if ( 'option_rejected' === $mode ) {
			return $response(
				422,
				array(
					'request_id' => $request_id,
					'error'      => array(
						'error_code' => 'VALIDATION_ERROR',
						'message'    => 'Currency GBP is not supported by this payment provider.',
					),
				)
			);
		}

		if ( 'gateway_unavailable' === $mode || 'other_bad_request' === $mode ) {
			return $response(
				400,
				array(
					'request_id' => $request_id,
					'code'       => 400,
					'error'      => array(
						'error_code' => 'BAD_REQUEST',
						'message'    => 'gateway_unavailable' === $mode ? 'Paystack secret key not found' : 'Customer input is required',
					),
				)
			);
		}

		if ( 'hard_failure' === $mode ) {
			return $response(
				422,
				array(
					'ok'         => false,
					'request_id' => $request_id,
					'code'       => 422,
					'errors'     => array(
						array(
							'error_code' => 'ENVIRONMENT_MISMATCH',
							'message'    => 'Synthetic rejection',
						),
					),
				)
			);
		}

		if ( 'resource_mismatch' === $mode ) {
			return $response(
				201,
				array(
					'ok'         => true,
					'request_id' => $request_id,
					'code'       => 201,
					'data'       => array(
						'payment_request_id' => '71000000-0000-4000-8000-000000000002',
						'project_id'         => '41000000-0000-4000-8000-000000000099',
						'status'             => 'pending',
						'provider'           => 'stripe',
					),
				)
			);
		}

		if ( 'unsafe_url' === $mode ) {
			return $response(
				201,
				array(
					'ok'         => true,
					'request_id' => $request_id,
					'code'       => 201,
					'data'       => array(
						'payment_request_id' => '71000000-0000-4000-8000-000000000003',
						'status'             => 'pending',
						'provider'           => 'stripe',
						'payment_url'        => 'http://127.0.0.1/synthetic-checkout',
					),
				)
			);
		}
	}

	fwrite( STDERR, 'Unexpected failure-test request: ' . $method . ' ' . $url . PHP_EOL );
	exit( 1 );
};

add_filter( 'pre_http_request', $filter, 10, 3 );

$mode        = 'nonstandard_status';
$nonstandard = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( 502 === $nonstandard->get_status(), 'nonstandard upstream status maps to a WordPress-supported HTTP error' );
$assert( 502 === $nonstandard->get_data()['data']['status'], 'error envelope agrees with the normalized HTTP status' );
$assert( 120 === $nonstandard->get_data()['data']['retry_after_seconds'], 'nonstandard upstream failure retains retry guidance' );
$mode = 'unauthorized';

delete_transient( 'botsubscription_checkout_storefront' );
$unauthorized = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( 401 === $unauthorized->get_status(), 'unauthorized catalog response is preserved safely' );
$assert( ! str_contains( wp_json_encode( $unauthorized->get_data() ), 'Synthetic unauthorized' ), 'upstream error text is not exposed' );

$mode = 'malformed_catalog';
delete_transient( 'botsubscription_checkout_storefront' );
$malformed = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( 502 === $malformed->get_status(), 'malformed catalog fails closed' );

$mode = 'malformed_merchants';
delete_transient( 'botsubscription_checkout_storefront' );
$malformed_merchants = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( 502 === $malformed_merchants->get_status(), 'malformed provider-keyed merchant accounts fail closed' );

$mode = 'rate_limited';
delete_transient( 'botsubscription_checkout_storefront' );
$limited = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( 429 === $limited->get_status(), 'rate limit status is preserved' );
$assert( 7 === ( $limited->get_data()['data']['retry_after_seconds'] ?? null ), 'rate limit retry hint is bounded and exposed' );

$mode = 'uncertain';
delete_transient( 'botsubscription_checkout_storefront' );
$bootstrap = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( 200 === $bootstrap->get_status(), 'recovery scenario bootstrap succeeds' );
$bootstrap_data = $bootstrap->get_data()['data'];

$unknown_input = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' );
$unknown_input->set_header( 'content-type', 'application/json' );
$unknown_input->set_header( 'origin', home_url( '/' ) );
$unknown_input->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
$unknown_input->set_body( wp_json_encode( array( 'unexpected_field' => true ) ) );
$unknown_input_response = rest_do_request( $unknown_input );
$assert( 400 === $unknown_input_response->get_status(), 'unknown public checkout fields are rejected' );

$oversized_input = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' );
$oversized_input->set_header( 'content-type', 'application/json' );
$oversized_input->set_header( 'origin', home_url( '/' ) );
$oversized_input->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
$oversized_input->set_body( wp_json_encode( array( 'padding' => str_repeat( 'x', PluginConfiguration::MAX_PUBLIC_REQUEST_BYTES ) ) ) );
$oversized_input_response = rest_do_request( $oversized_input );
$assert( 413 === $oversized_input_response->get_status(), 'oversized public checkout request is rejected' );

$idempotency_key = '81000000-0000-4000-8000-000000000001';
$create          = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' );
$create->set_header( 'content-type', 'application/json' );
$create->set_header( 'origin', home_url( '/' ) );
$create->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
$create->set_body(
	wp_json_encode(
		array(
			'idempotency_key'     => $idempotency_key,
			'plan_id'             => $plan_id,
			'merchant_account_id' => $merchant_id,
			'pay_currency'        => 'USD',
			'email'               => 'recovery@example.invalid',
		)
	)
);
$uncertain = rest_do_request( $create );
$assert( 201 === $uncertain->get_status(), 'transport timeout returns recoverable local attempt' );
$uncertain_data = $uncertain->get_data()['data'];
$assert( 'pending' === ( $uncertain_data['status'] ?? '' ), 'transport timeout remains pending' );
$assert( true === ( $uncertain_data['stale'] ?? false ), 'transport timeout is marked stale' );

$uncertain_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s', Schema::attempts_table(), $idempotency_key ),
	ARRAY_A
);
$assert( is_array( $uncertain_row ) && null === $uncertain_row['upstream_id'], 'unknown result has no invented upstream ID' );
$assert( ! empty( $uncertain_row['request_payload'] ), 'uncertain request projection is encrypted for replay' );
$assert( ! str_contains( (string) $uncertain_row['request_payload'], 'recovery@example.invalid' ), 'recovery projection contains no plaintext email' );
$assert(
	false !== wp_next_scheduled( PluginConfiguration::EXPIRE_REQUEST_HOOK, array( $uncertain_data['attempt_id'] ) ),
	'uncertain request projection has a bounded expiry schedule'
);

$wpdb->update(
	Schema::attempts_table(),
	array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ),
	array( 'attempt_id' => $uncertain_data['attempt_id'] ),
	array( '%s' ),
	array( '%s' )
);
$mode                     = 'customer_limited';
$scheduled                = new \BotSubscription\Checkout\Storage\AttemptRepository();
$other                    = $uncertain_row;
$other['attempt_id']      = wp_generate_uuid4();
$other['idempotency_key'] = wp_generate_uuid4();
$other['upstream_id']     = $payment_id;
$other['next_poll_at']    = null;
$other['request_payload'] = null;
$other['updated_at']      = '2020-01-02 00:00:00';
$scheduled->create( $other );
$wpdb->update( Schema::attempts_table(), array( 'updated_at' => '2020-01-01 00:00:00' ), array( 'attempt_id' => $uncertain_row['attempt_id'] ) );
do_action( PluginConfiguration::RECONCILIATION_HOOK );
$assert( $scheduled->find( $uncertain_row['attempt_id'] )['next_poll_at'] > gmdate( 'Y-m-d H:i:s', time() + 100 ), 'the limited customer receives a retry delay' );
$assert( 'completed' === $scheduled->find( $other['attempt_id'] )['status'], 'a customer rate limit does not stop project reconciliation' );
$mode                  = 'project_limited';
$other['updated_at']   = '2020-01-01 00:00:00';
$other['status']       = 'pending';
$other['next_poll_at'] = null;
$wpdb->update( Schema::attempts_table(), $other, array( 'attempt_id' => $other['attempt_id'] ) );
$skipped                    = $other;
$skipped['attempt_id']      = wp_generate_uuid4();
$skipped['idempotency_key'] = wp_generate_uuid4();
$skipped['upstream_id']     = wp_generate_uuid4();
$skipped['updated_at']      = '2020-01-02 00:00:00';
$scheduled->create( $skipped );
$wpdb->update(
	Schema::attempts_table(),
	array(
		'next_poll_at' => null,
		'updated_at'   => '2020-01-03 00:00:00',
	),
	array( 'attempt_id' => $uncertain_row['attempt_id'] )
);
$before = $create_calls;
$assert( \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS === $before, 'uncertain creation performs bounded failover' );
do_action( PluginConfiguration::RECONCILIATION_HOOK );
$assert( $scheduled->find( $other['attempt_id'] )['next_poll_at'] > gmdate( 'Y-m-d H:i:s', time() + 100 ), 'the limited project read is deferred' );
$assert( $skipped['updated_at'] === $scheduled->find( $skipped['attempt_id'] )['updated_at'], 'the next project read is skipped' );
$assert( $before + 1 === $create_calls && ! empty( $scheduled->find( $uncertain_row['attempt_id'] )['upstream_id'] ), 'a limited project does not block customer recovery' );
$wpdb->delete( Schema::attempts_table(), array( 'attempt_id' => $skipped['attempt_id'] ) );
$wpdb->update( Schema::attempts_table(), $uncertain_row, array( 'attempt_id' => $uncertain_row['attempt_id'] ) );
$wpdb->delete( Schema::attempts_table(), array( 'attempt_id' => $other['attempt_id'] ) );
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => null ), array( 'attempt_id' => $uncertain_row['attempt_id'] ) );
$mode         = 'denied_replay';
$sessions     = new CustomerSessionRepository();
$login        = $sessions->find( $session_hash );
$read_attempt = new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $uncertain_data['attempt_id'] );
$denied       = rest_do_request( $read_attempt );
$assert( 401 === $denied->get_status() && null === $sessions->find( $session_hash ), 'a denied creation replay requires a fresh login' );
$pending = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $uncertain_data['attempt_id'] ),
	ARRAY_A
);
$assert( 'pending' === $pending['status'] && $uncertain_row['request_payload'] === $pending['request_payload'], 'a denied replay preserves the pending payment for recovery' );
$wpdb->replace( Schema::customer_sessions_table(), $login );
$mode    = 'uncertain';
$recover = rest_do_request( $read_attempt );
$assert( 200 === $recover->get_status(), 'uncertain attempt can be recovered' );
$recovered_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $uncertain_data['attempt_id'] ),
	ARRAY_A
);
$assert( ( $recovered_row['upstream_id'] ?? '' ) === $payment_id, 'idempotent replay captures upstream ID' );
$assert( null === $recovered_row['request_payload'], 'recovery projection is cleared after replay succeeds' );
$assert(
	false === wp_next_scheduled( PluginConfiguration::EXPIRE_REQUEST_HOOK, array( $uncertain_data['attempt_id'] ) ),
	'recovery clears the request projection expiry schedule'
);
$assert( $before + 2 === $create_calls, 'each eligible recovery performs one replay' );

$mode             = 'hard_failure';
$hard_idempotency = '81000000-0000-4000-8000-000000000002';
$hard             = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' );
$hard->set_header( 'content-type', 'application/json' );
$hard->set_header( 'origin', home_url( '/' ) );
$hard->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
$hard->set_body(
	wp_json_encode(
		array(
			'idempotency_key'     => $hard_idempotency,
			'plan_id'             => $plan_id,
			'merchant_account_id' => $merchant_id,
		)
	)
);
$hard_response = rest_do_request( $hard );
$assert( 422 === $hard_response->get_status(), 'hard validation failure is returned without retry' );
$assert( true === ( $hard_response->get_data()['data']['hosted_plan_rejected'] ?? null ), 'a recorded terminal hosted rejection releases the form for a new plan payment' );
$assert( 'botsubscription_checkout_environment_mismatch' === $hard_response->get_data()['code'], 'payment environment rejection retains its code' );
$assert( str_contains( $hard_response->get_data()['message'], 'isn’t available on this site' ) && wp_is_uuid( $hard_response->get_data()['data']['request_id'] ), 'payment configuration errors provide localized guidance and a support reference' );
$hard_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s', Schema::attempts_table(), $hard_idempotency ),
	ARRAY_A
);
$assert( 'failed' === ( $hard_row['status'] ?? '' ), 'hard validation failure is terminal locally' );
$assert( null === ( $hard_row['request_payload'] ?? null ), 'hard failure clears encrypted request projection' );

$invalid_upstream_request = static function ( string $idempotency_key ) use ( $bootstrap_data, $plan_id, $merchant_id ): WP_REST_Request {
	$request = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'origin', home_url( '/' ) );
	$request->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
	$request->set_body(
		wp_json_encode(
			array(
				'idempotency_key'     => $idempotency_key,
				'plan_id'             => $plan_id,
				'merchant_account_id' => $merchant_id,
			)
		)
	);

	return $request;
};

$mode        = 'gateway_unavailable';
$unavailable = rest_do_request( $invalid_upstream_request( wp_generate_uuid4() ) );
$assert( 400 === $unavailable->get_status() && 'botsubscription_checkout_payment_gateway_unavailable' === $unavailable->get_data()['code'], 'gateway startup failure allows choosing another payment option' );
$assert( ! str_contains( wp_json_encode( $unavailable->get_data() ), 'secret key' ) && wp_is_uuid( $unavailable->get_data()['data']['request_id'] ), 'gateway setup details stay private while retaining the support reference' );

$mode     = 'option_rejected';
$rejected = rest_do_request( $invalid_upstream_request( wp_generate_uuid4() ) );
$assert( 422 === $rejected->get_status() && 'botsubscription_checkout_payment_details_rejected' === $rejected->get_data()['code'], 'a rejected payment option asks the customer to choose another one' );

$mode    = 'other_bad_request';
$unknown = rest_do_request( $invalid_upstream_request( wp_generate_uuid4() ) );
$assert( 'botsubscription_checkout_bad_request' === $unknown->get_data()['code'], 'unrelated bad requests are not classified as gateway failures' );

$mode        = 'request_timeout';
$timeout_key = wp_generate_uuid4();
$timeout     = rest_do_request( $invalid_upstream_request( $timeout_key ) );
$assert( 201 === $timeout->get_status() && 'pending' === $timeout->get_data()['data']['status'] && $timeout->get_data()['data']['stale'], 'HTTP timeout leaves a recoverable attempt' );
$timeout_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s', Schema::attempts_table(), $timeout_key ),
	ARRAY_A
);
$assert( ! empty( $timeout_row['request_payload'] ) && ! empty( $timeout_row['next_poll_at'] ), 'HTTP timeout keeps the original request for scheduled recovery' );
$mode         = 'creating';
$before       = $create_calls;
$check_create = new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $timeout_row['attempt_id'] );
$check_create->set_header( 'X-BotSubscription-Refresh', '1' );
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + 30 ) ), array( 'attempt_id' => $timeout_row['attempt_id'] ) );
$assert( 200 === rest_do_request( $check_create )->get_status() && $before === $create_calls, 'manual checks cannot accelerate unresolved creation' );
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'attempt_id' => $timeout_row['attempt_id'] ) );
$check_create->remove_header( 'X-BotSubscription-Refresh' );
$busy = rest_do_request( $check_create )->get_data()['data'];
$assert( 'pending' === $busy['status'] && $busy['stale'] && $busy['poll_after'] >= 4, 'repeated in-progress creation increases the recovery delay' );

$mode              = 'resource_mismatch';
$mismatch_response = rest_do_request( $invalid_upstream_request( '81000000-0000-4000-8000-000000000003' ) );
$assert( 502 === $mismatch_response->get_status(), 'cross-project checkout response fails closed' );
$assert( ! str_contains( wp_json_encode( $mismatch_response->get_data() ), '41000000-0000-4000-8000-000000000099' ), 'mismatched project identifier is not exposed' );

$mismatch_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s', Schema::attempts_table(), '81000000-0000-4000-8000-000000000003' ),
	ARRAY_A
);
$assert( is_array( $mismatch_row ) && ! empty( $mismatch_row['request_payload'] ), 'unresolved response retains only an encrypted recovery projection' );
$wpdb->update(
	Schema::attempts_table(),
	array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - PluginConfiguration::REQUEST_PAYLOAD_TTL_SECONDS - 1 ) ),
	array( 'attempt_id' => $mismatch_row['attempt_id'] ),
	array( '%s' ),
	array( '%s' )
);
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ), array( 'attempt_id' => $mismatch_row['attempt_id'] ) );
$before         = $create_calls;
$expired_status = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $mismatch_row['attempt_id'] ) );
$assert( 200 === $expired_status->get_status() && $before === $create_calls && 'MANUAL_RECONCILIATION_REQUIRED' === $expired_status->get_data()['data']['last_error_code'], 'local expiry precedes upstream backoff without another payment request' );
do_action( PluginConfiguration::EXPIRE_REQUEST_HOOK, $mismatch_row['attempt_id'] );
$expired_recovery_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $mismatch_row['attempt_id'] ),
	ARRAY_A
);
$assert( null === ( $expired_recovery_row['request_payload'] ?? null ), 'expired recovery projection is deleted' );
$assert( 'pending' === ( $expired_recovery_row['status'] ?? '' ), 'expired uncertain creation remains visibly pending' );
$assert( 'MANUAL_RECONCILIATION_REQUIRED' === ( $expired_recovery_row['last_error_code'] ?? '' ), 'expired uncertain creation requires manual reconciliation' );
$assert( null === ( $expired_recovery_row['next_poll_at'] ?? null ), 'expired uncertain creation stops automated replay' );
$assert(
	false === wp_next_scheduled( PluginConfiguration::EXPIRE_REQUEST_HOOK, array( $mismatch_row['attempt_id'] ) ),
	'expired recovery projection clears its schedule'
);

$mode                = 'unsafe_url';
$unsafe_url_response = rest_do_request( $invalid_upstream_request( '81000000-0000-4000-8000-000000000004' ) );
$assert( 502 === $unsafe_url_response->get_status(), 'unsafe provider URL fails closed' );
$assert( ! str_contains( wp_json_encode( $unsafe_url_response->get_data() ), '127.0.0.1' ), 'unsafe provider URL is not exposed' );

delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $session_hash ), 0, 40 ) );
$replacement_request = static function ( string $original_id ) use ( $invalid_upstream_request ): WP_REST_Request {
	$request = $invalid_upstream_request( wp_generate_uuid4() );
	$input   = json_decode( $request->get_body(), true );
	$request->set_body( wp_json_encode( $input + array( 'replace_attempt_id' => $original_id ) ) );
	return $request;
};

$before = $create_calls;
$mode   = 'pending';
$assert( 404 === rest_do_request( $replacement_request( wp_generate_uuid4() ) )->get_status(), 'unknown replacement attempts cannot create payments' );
$wpdb->update(
	Schema::attempts_table(),
	array(
		'status'         => 'action_required',
		'action_type'    => 'redirect',
		'action_payload' => ( new SecretProtector() )->encrypt( '{"type":"redirect","provider":"paypal","url":"https://www.sandbox.paypal.com/checkoutnow"}' ),
	),
	array( 'attempt_id' => $uncertain_data['attempt_id'] )
);
$mode   = 'open_order';
$reopen = $invalid_upstream_request( wp_generate_uuid4() );
foreach ( array( 1, 2 ) as $run ) {
	$conflict = rest_do_request( $reopen );
	$assert( 409 === $conflict->get_status() && 'botsubscription_checkout_purchase_in_progress' === $conflict->get_data()['code'], 'an open order conflict is stable across retries' );
	$assert( ( $conflict->get_data()['data']['attempt_id'] ?? null ) === $uncertain_data['attempt_id'], 'a fresh submission with different details links to the open order' );
}
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $session_hash ), 0, 40 ) );
$same_details = $invalid_upstream_request( wp_generate_uuid4() );
$same_details->set_body(
	wp_json_encode(
		json_decode( $same_details->get_body(), true ) + array(
			'pay_currency' => 'USD',
			'email'        => 'recovery@example.invalid',
		)
	)
);
foreach ( array( 1, 2 ) as $run ) {
	$reused      = rest_do_request( $same_details );
	$reused_data = $reused->get_data()['data'] ?? array();
	$assert( 201 === $reused->get_status() && ( $reused_data['attempt_id'] ?? null ) === $uncertain_data['attempt_id'], 'a repeated purchase with the same details reopens the open order' );
	$assert( 'action_required' === $reused_data['status'] && 'https://www.sandbox.paypal.com/checkoutnow' === ( $reused_data['action']['url'] ?? null ), 'the reopened order keeps its provider link' );
}
$existing = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $uncertain_data['attempt_id'] ) )->get_data()['data'];
$assert( 'redirect' === $existing['action']['type'] && isset( $existing['replacement'] ), 'the original checkout and review option survive a refused replacement' );
$assert( $before + 2 === $create_calls, 'reopening an order never resubmits the refused request' );
require __DIR__ . '/purchase-recovery.php';
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $session_hash ), 0, 40 ) );
$mode = 'authorized';
$held = rest_do_request( $replacement_request( $uncertain_data['attempt_id'] ) )->get_data()['data'];
$assert( 'pending' === $held['status'] && ! isset( $held['replacement'] ) && $before + 2 === $create_calls, 'an authorization blocks another create' );
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $session_hash ), 0, 40 ) );
$mode        = 'pending';
$replacement = $replacement_request( $uncertain_data['attempt_id'] );
$result      = rest_do_request( $replacement )->get_data()['data'];
$assert( 'action_required' === $result['status'] && $uncertain_data['attempt_id'] !== $result['attempt_id'], 'unpaid PayPal checkout can be replaced deliberately' );
$repeated = rest_do_request( $replacement )->get_data()['data'];
$assert( $result['attempt_id'] === $repeated['attempt_id'], 'repeating the replacement returns the same checkout' );
$mode   = 'completed';
$result = rest_do_request( $replacement_request( $uncertain_data['attempt_id'] ) )->get_data()['data'];
$assert( 'completed' === $result['status'] && $uncertain_data['attempt_id'] === $result['attempt_id'], 'payment completed during review is returned without creating another request' );
$assert( $before + 3 === $create_calls, 'only a fresh unpaid replacement creates a payment' );

delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $session_hash ), 0, 40 ) );
$limit_key = 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $session_hash ), 0, 40 );
set_transient(
	$limit_key,
	array(
		'count'      => \BotSubscription\Checkout\Config\PluginConfiguration::PUBLIC_ATTEMPT_LIMIT,
		'expires_at' => time() + 300,
	),
	300
);
$limited = rest_do_request( $invalid_upstream_request( wp_generate_uuid4() ) );
$assert( 429 === $limited->get_status() && true === ( $limited->get_data()['data']['rejected_before_submission'] ?? null ) && $limited->get_data()['data']['retry_after_seconds'] > 290, 'a locally limited payment reports that nothing was submitted' );
$assert( $before + 3 === $create_calls, 'a locally limited payment never reaches the payment service' );
delete_transient( $limit_key );
$mode      = 'active_membership';
$duplicate = $invalid_upstream_request( wp_generate_uuid4() );
$before    = $create_calls;
foreach ( array( 1, 2 ) as $run ) {
	$conflict = rest_do_request( $duplicate );
	$payload  = $conflict->get_data();
	$assert( 409 === $conflict->get_status() && 'botsubscription_checkout_duplicate_active_membership' === $payload['code'], 'one-time membership conflicts stay actionable on replay' );
	$assert( str_contains( $payload['message'], 'already have access' ), 'an active membership has specific checkout guidance' );
	if ( 1 === $run ) {
		$assert( wp_is_uuid( $payload['data']['request_id'] ?? '' ), 'the checkout conflict carries its API support reference' );
	}
}
$assert( $before + 1 === $create_calls, 'replaying the active membership result never resubmits the purchase' );

$mode   = 'unreadable';
$broken = rest_do_request( $invalid_upstream_request( wp_generate_uuid4() ) )->get_data()['data'];
$assert( 'pending' === $broken['status'] && $broken['stale'], 'a truncated success retains payment recovery' );
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'attempt_id' => $broken['attempt_id'] ) );
$mode     = 'recovered';
$resolved = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $broken['attempt_id'] ) )->get_data()['data'];
$assert( 'action_required' === $resolved['status'] && 'redirect' === $resolved['action']['type'], 'same-key recovery restores the hosted action' );
$mode = 'late_error';
$late = rest_do_request( $invalid_upstream_request( wp_generate_uuid4() ) );
$assert( 201 === $late->get_status() && 'pending' === $late->get_data()['data']['status'], 'a late refusal cannot override a recovered payment' );
$late_responses = array(
	'late_redirect'   => 'pending',
	'late_completion' => 'completed',
);
foreach ( $late_responses as $mode => $expected ) {
	$late = rest_do_request( $invalid_upstream_request( wp_generate_uuid4() ) )->get_data()['data'];
	$assert( $expected === $late['status'] && 'none' === $late['action']['type'], 'a delayed creation preserves authorization and accepts completion' );
}
foreach ( array( 400, 422 ) as $status ) {
	foreach ( array( 'json', 'large', 'scalar' ) as $shape ) {
		delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $session_hash ), 0, 40 ) );
		$mode    = 'invalid_body_' . $shape . '_' . $status;
		$request = $invalid_upstream_request( wp_generate_uuid4() );
		$before  = $create_calls;
		$invalid = rest_do_request( $request );
		$assert( $status === $invalid->get_status() && ! isset( $invalid->get_data()['data']['hosted_plan_rejected'] ), 'unreadable validation responses do not release the key' );
		$assert( 'failed' === rest_do_request( $request )->get_data()['data']['status'] && $before + 1 === $create_calls, 'unreadable refusals do not trigger creation retries' );
	}
}

remove_filter( 'pre_http_request', $filter, 10 );

fwrite(
	STDOUT,
	wp_json_encode(
		array(
			'status' => 'ok',
			'checks' => $checks,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . PHP_EOL
);
