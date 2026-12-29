<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\PublicSession;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\CustomerSessionRepository;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\Schema;

global $wpdb;

$checks           = array();
$counts           = array(
	'public_session'   => 0,
	'customer_session' => 0,
	'login_init'       => 0,
	'exchange'         => 0,
	'logout'           => 0,
	'plans'            => 0,
	'merchants'        => 0,
	'create'           => 0,
	'status'           => 0,
	'coupon'           => 0,
);
$mode             = 'hosted';
$exchange_timeout = false;
$roll_session     = false;
$logout_failure   = false;
$login_rejected   = false;

$assert = static function ( bool $condition, string $name ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'Failed: ' . $name . PHP_EOL );
		exit( 1 );
	}

	$checks[] = $name;
};

$project_id             = '40000000-0000-4000-8000-000000000001';
$plan_id                = '50000000-0000-4000-8000-000000000001';
$merchant_id            = '60000000-0000-4000-8000-000000000001';
$payment_request_id     = '70000000-0000-4000-8000-000000000001';
$coupon_id              = '90000000-0000-4000-8000-000000000001';
$api_key                = 'synthetic-project-api-key-for-integration-tests';
$customer_token         = 'synthetic.customer.signature';
$rolled_customer_token  = 'synthetic.renewed.signature';
$customer_user_id       = 'synthetic-discord-user';
$user_agent             = 'BotSubscription Checkout Integration Browser/1.0';
$protector              = new SecretProtector();
$settings               = get_option( PluginConfiguration::SETTINGS_OPTION, array() );
$settings['project_id'] = $project_id;
$settings['api_key']    = $protector->encrypt( $api_key );
update_option( PluginConfiguration::SETTINGS_OPTION, $settings, false );
delete_transient( 'botsubscription_checkout_storefront' );

$checkout_page_id = (int) ( $settings['checkout_page_id'] ?? 0 );
$page_link_filter = static function ( string $url, int $page_id ) use ( $checkout_page_id ): string {
	return $checkout_page_id === $page_id ? add_query_arg( 'lang', 'en', set_url_scheme( $url, 'http' ) ) : $url;
};
add_filter( 'page_link', $page_link_filter, 10, 2 );

$login_return_url = (string) get_permalink( $checkout_page_id );
$login_parts      = wp_parse_url( $login_return_url );
$login_origin     = is_array( $login_parts )
	? (string) $login_parts['scheme'] . '://' . (string) $login_parts['host'] . ( isset( $login_parts['port'] ) ? ':' . (int) $login_parts['port'] : '' )
	: '';

$http_response = static function ( int $status, array $body ): array {
	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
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
	&$counts,
	&$mode,
	&$exchange_timeout,
	&$roll_session,
	&$logout_failure,
	&$login_rejected,
	&$customer_token,
	$assert,
	$http_response,
	$api_key,
	$rolled_customer_token,
	$customer_user_id,
	$user_agent,
	$login_return_url,
	$login_origin,
	$project_id,
	$plan_id,
	$merchant_id,
	$payment_request_id,
	$coupon_id
) {
	$method = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$path   = (string) wp_parse_url( $url, PHP_URL_PATH );
	$assert( ApiConfiguration::is_allowed_url( $url ) && str_starts_with( $path, '/v2/' ), 'upstream request uses configured origin' );
	$request_id = wp_generate_uuid4();

	if ( 'GET' === $method && '/v2/projects/' . $project_id . '/settings/environment' === $path ) {
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $api_key, 'environment lookup uses the project key' );
		$environment = match ( $mode ) {
			'production' => 'production',
			'invalid_environment' => 'unknown',
			default => 'sandbox',
		};
		return $http_response( 200, array( 'data' => array( 'environment' => $environment ) ) );
	}

	$exchange_path = $exchange_timeout ? '/v2/oauth/exchange' : '/v2/projects/' . $project_id . '/oauth/exchange';
	if ( 'POST' === $method && $exchange_path === $path ) {
		++$counts['exchange'];
		$body = json_decode( (string) ( $args['body'] ?? '' ), true );
		$assert( ! isset( $args['headers']['Authorization'] ), 'one-time login exchange omits project authorization' );
		$assert( ( $args['headers']['Origin'] ?? '' ) === $login_origin, 'one-time login exchange preserves the exact return origin' );
		$assert( ( $args['headers']['User-Agent'] ?? '' ) === $user_agent, 'one-time login exchange preserves the browser user agent' );
		$assert( is_array( $body ) && 1 === count( $body ) && 43 === strlen( (string) ( $body['key'] ?? '' ) ), 'one-time login exchange sends only the exchange key' );

		if ( $exchange_timeout ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		}

		return $http_response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'data'       => array(
					'token'      => $customer_token,
					'expires_at' => gmdate( 'c', time() + ( 2 * DAY_IN_SECONDS ) ),
				),
			)
		);
	}

	if ( '/v2/projects/' . $project_id . '/oauth/session' === $path ) {
		$authorization = (string) ( $args['headers']['Authorization'] ?? '' );

		if ( 'GET' === $method && '' === $authorization ) {
			++$counts['public_session'];
			return $http_response(
				200,
				array(
					'ok'         => true,
					'request_id' => $request_id,
					'code'       => 200,
					'data'       => array(
						'authenticated'     => false,
						'token'             => null,
						'expires_at'        => null,
						'allowed_platforms' => array( 'discord' ),
						'web_portal'        => array( 'project_id' => $project_id ),
					),
				)
			);
		}

		$assert( 'Bearer ' . $customer_token === $authorization, 'customer session operation uses the current customer token' );

		if ( 'DELETE' === $method ) {
			++$counts['logout'];

			if ( $logout_failure ) {
				return $http_response(
					503,
					array(
						'ok'         => false,
						'request_id' => $request_id,
						'code'       => 503,
						'error'      => array(
							'error_code' => 'UPSTREAM_ERROR',
							'message'    => 'Synthetic logout failure',
						),
					)
				);
			}

			return $http_response(
				200,
				array(
					'ok'         => true,
					'request_id' => $request_id,
					'code'       => 200,
					'data'       => array( 'revoked' => true ),
				)
			);
		}

		$assert( 'GET' === $method, 'customer session validation uses GET' );
		++$counts['customer_session'];
		$replacement = null;

		if ( $roll_session ) {
			$replacement    = $rolled_customer_token;
			$customer_token = $rolled_customer_token;
			$roll_session   = false;
		}

		return $http_response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'data'       => array(
					'authenticated'     => true,
					'token'             => $replacement,
					'expires_at'        => gmdate( 'c', time() + ( 2 * DAY_IN_SECONDS ) ),
					'allowed_platforms' => array( 'discord' ),
					'user'              => array(
						'user_id'      => $customer_user_id,
						'platform'     => 'discord',
						'is_banned'    => false,
						'display_name' => '<b>Example buyer</b>',
						'username'     => 'example_handle',
					),
				),
			)
		);
	}

	if ( 'GET' === $method && '/v2/projects/' . $project_id . '/oauth/discord/init' === $path ) {
		++$counts['login_init'];
		$query = array();
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$assert( ! isset( $args['headers']['Authorization'] ), 'login initialization omits project authorization' );
		$assert( ( $query['redirect_url'] ?? '' ) === $login_return_url, 'login initialization uses the selected local checkout page as its exact loopback return URL' );
		if ( $login_rejected ) {
			return $http_response(
				400,
				array(
					'code'       => 400,
					'request_id' => $request_id,
					'error'      => array( 'error_code' => 'BAD_REQUEST' ),
				)
			);
		}

		return $http_response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'data'       => array( 'authorization_url' => 'https://discord.com/oauth2/authorize?client_id=synthetic&state=synthetic' ),
			)
		);
	}

	if ( 'POST' === $method && str_contains( $url, '/coupons/validate' ) ) {
		++$counts['coupon'];
		$body = json_decode( (string) $args['body'], true );
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'purchase-time coupon validation uses the customer token' );
		$assert( 'SAVE20' === ( $body['code'] ?? '' ), 'coupon code is normalized before validation' );
		$assert( '19.99' === ( $body['amount'] ?? '' ), 'coupon preview uses authoritative plan price' );

		return $http_response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'data'       => array(
					'eligible'  => true,
					'coupon_id' => $coupon_id,
				),
			)
		);
	}

	if ( 'GET' === $method && str_contains( $url, '/plans' ) ) {
		++$counts['plans'];
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'customer-specific plan catalog uses the customer token' );
		return $http_response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'total'      => 1,
				'data'       => array(
					array(
						'plan_id'              => $plan_id,
						'plan_name'            => 'Synthetic monthly plan',
						'plan_price'           => '19.99',
						'plan_currency'        => 'USD',
						'plan_price_formatted' => '$19.99',
						'plan_duration'        => '1 months',
						'plan_data'            => array(
							'plan_recurring'         => true,
							'plan_one_time'          => false,
							'plan_description'       => 'Synthetic access plan.',
							'plan_merchant_accounts' => array( $merchant_id ),
						),
					),
				),
			)
		);
	}

	if ( 'GET' === $method && str_contains( $url, '/merchant-accounts/' ) ) {
		$assert( str_contains( $url, 'expand=requirements&expand=requirements.enabled' ), 'selected account requests metadata and runtime options' );
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $api_key, 'expanded account uses server-held project credentials' );
		$account_data = array(
			'merchant_account_id' => $merchant_id,
			'provider'            => 'stripe',
			'has_requirements'    => false,
		);
		if ( 'null_active' === $mode ) {
			$account_data['active'] = null;
		}
		if ( 'required_email' === $mode ) {
			$account_data['has_requirements'] = true;
			$field                            = array(
				'id'          => 'email',
				'type'        => 'email',
				'required'    => true,
				'is_editable' => true,
			);
			$account_data['requirements']     = array( 'fields' => array( $field ) );
		}
		if ( 'crypto' === $mode ) {
			$account_data['has_requirements'] = true;
			$field                            = array(
				'id'          => 'pay_currency',
				'type'        => 'enum',
				'required'    => true,
				'is_editable' => false,
				'selection'   => array( 'mode' => 'single' ),
				'options'     => array(
					'allow_custom' => false,
					'enabled'      => array( array( 'value' => 'USDTARBITRUM' ) ),
				),
			);
			$account_data['requirements']     = array( 'fields' => array( $field ) );
		}
		return $http_response( 200, array( 'data' => $account_data ) );
	}

	if ( 'GET' === $method && str_contains( $url, '/merchant-accounts' ) ) {
		++$counts['merchants'];
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $api_key, 'merchant discovery keeps the project key server-side' );
		return $http_response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'total'      => 1,
				'data'       => array(
					'stripe' => array(
						'installed_merchant_accounts' => array(
							array(
								'merchant_account_id'  => $merchant_id,
								'provider'             => 'stripe',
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

	if ( 'POST' === $method && preg_match( '#/payment-requests$#', wp_parse_url( $url, PHP_URL_PATH ) ) ) {
		++$counts['create'];
		$body = json_decode( (string) $args['body'], true );
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'payment creation uses the customer token instead of the project key' );
		$assert( is_array( $body ), 'checkout request is JSON' );
		$assert( ! array_key_exists( 'amount', $body ), 'checkout omits caller-controlled amount' );
		$assert( ( $body['plan_id'] ?? '' ) === $plan_id, 'checkout uses validated plan' );
		$assert( ( $body['merchant_account_id'] ?? '' ) === $merchant_id, 'checkout uses validated merchant account' );
		$assert( isset( $args['headers']['Idempotency-Key'] ), 'checkout sends idempotency key' );
		$assert( str_contains( (string) ( $body['success_url'] ?? '' ), 'botsubscription_attempt=' ), 'checkout return URL carries only opaque attempt ID' );
		$assert( ! array_key_exists( 'botsubscription_result', $body ), 'checkout does not accept caller-controlled return state' );

		if ( 'coupon' === $mode ) {
			$assert( ( $body['coupon_id'] ?? '' ) === $coupon_id, 'checkout uses the coupon identifier validated upstream' );
		}
		if ( 'crypto' === $mode ) {
			$assert( 'USDTARBITRUM' === ( $body['pay_currency'] ?? null ), 'a network-specific settlement currency is sent independently of the USD plan price' );
		}

		$data = match ( $mode ) {
			'crypto' => array(
				'payment_request_id'   => '70000000-0000-4000-8000-000000000002',
				'status'               => 'pending',
				'provider'             => 'nowpayments',
				'payment_request_data' => array(
					'pay_address'     => 'synthetic-wallet-address',
					'crypto_amount'   => '0.0025',
					'crypto_currency' => 'USDTARBITRUM',
					'network'         => 'bitcoin',
					'expire_at'       => gmdate( 'c', time() + 900 ),
					'qr_code'         => array(
						'image_url' => 'https://example.org/synthetic-qr.png',
						'data'      => 'bitcoin:synthetic-wallet-address?amount=0.0025',
						'type'      => 'payment_uri',
					),
				),
			),
			'paddle' => array(
				'payment_request_id'  => '70000000-0000-4000-8000-000000000003',
				'status'              => 'pending',
				'provider'            => 'paddle',
				'provider_payment_id' => 'synthetic-paddle-transaction',
			),
			'synchronous', 'coupon' => array(
				'payment_request_id' => 'synchronous' === $mode
					? '70000000-0000-4000-8000-000000000004'
					: '70000000-0000-4000-8000-000000000005',
				'status'             => 'completed',
				'provider'           => 'internal',
			),
			'failed', 'cancelled', 'expired' => array(
				'payment_request_id' => match ( $mode ) {
					'failed' => '70000000-0000-4000-8000-000000000006',
					'cancelled' => '70000000-0000-4000-8000-000000000007',
					default => '70000000-0000-4000-8000-000000000008',
				},
				'status'             => $mode,
				'provider'           => 'internal',
			),
			default => array(
				'payment_request_id' => $payment_request_id,
				'status'             => 'pending',
				'provider'           => 'stripe',
				'payment_url'        => 'https://checkout.stripe.com/c/pay/synthetic-session',
			),
		};

		return $http_response(
			201,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 201,
				'data'       => $data,
			)
		);
	}

	if ( 'GET' === $method && str_contains( $url, '/payment-requests/' . $payment_request_id ) ) {
		++$counts['status'];
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'interactive status reads use the customer token' );
		return $http_response(
			200,
			array(
				'ok'         => true,
				'request_id' => $request_id,
				'code'       => 200,
				'data'       => array(
					'payment_request_id' => $payment_request_id,
					'status'             => in_array( $mode, array( 'pending', 'authorized' ), true ) ? $mode : 'completed',
					'provider'           => 'stripe',
				),
			)
		);
	}

	fwrite( STDERR, 'Unexpected upstream request: ' . $method . ' ' . $url . PHP_EOL );
	exit( 1 );
};

add_filter( 'pre_http_request', $filter, 10, 3 );

$cookie_name = 'botsubscription_checkout_session';
unset( $_COOKIE[ $cookie_name ] );

$auth_context_response = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/auth/context' ) );
$auth_context_data     = $auth_context_response->get_data()['data'] ?? null;
$assert( 200 === $auth_context_response->get_status(), 'same-origin authentication context succeeds' );
$assert( is_array( $auth_context_data ) && 43 === strlen( (string) ( $auth_context_data['csrf_token'] ?? '' ) ), 'authentication context returns a bounded CSRF token' );
$assert( isset( $_COOKIE[ $cookie_name ] ), 'authentication context creates an HttpOnly browser-session cookie' );
$initial_public_token = (string) $_COOKIE[ $cookie_name ];
$initial_csrf         = (string) $auth_context_data['csrf_token'];
$browser_session      = new PublicSession( new OptionRepository() );
foreach ( array( array( $initial_public_token ), $initial_public_token . "\n" ) as $invalid_cookie ) {
	$_COOKIE[ $cookie_name ] = $invalid_cookie;
	$assert( null === $browser_session->current(), 'malformed cookies cannot identify a session' );
}
$_COOKIE[ $cookie_name ] = $initial_public_token;
$assert( $initial_public_token === $browser_session->current(), 'valid cookies retain their exact value' );

$unauthenticated_bootstrap = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$unauthenticated_data      = $unauthenticated_bootstrap->get_data()['data'] ?? null;
$assert( 200 === $unauthenticated_bootstrap->get_status(), 'unauthenticated bootstrap returns the login gate' );
$assert( is_array( $unauthenticated_data ) && false === ( $unauthenticated_data['authentication']['authenticated'] ?? null ), 'checkout starts unauthenticated' );
$assert( array() === ( $unauthenticated_data['plans'] ?? null ), 'unauthenticated checkout does not expose a plan catalog' );
$assert( array( 'discord' ) === ( $unauthenticated_data['authentication']['allowed_platforms'] ?? null ), 'checkout exposes only the project login platform' );

$auth_post = static function ( string $route, array $body, string $csrf ) use ( $user_agent ): WP_REST_Request {
	$request = new WP_REST_Request( 'POST', $route );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'origin', home_url( '/' ) );
	$request->set_header( 'user-agent', $user_agent );
	$request->set_header( 'x-botsubscription-csrf', $csrf );
	$request->set_body( wp_json_encode( $body, JSON_UNESCAPED_SLASHES ) );

	return $request;
};

$blocked_create   = $auth_post(
	'/botsubscription-checkout/v1/attempts',
	array(
		'idempotency_key'     => '80000000-0000-4000-8000-000000000010',
		'plan_id'             => $plan_id,
		'merchant_account_id' => $merchant_id,
	),
	$initial_csrf
);
$blocked_response = rest_do_request( $blocked_create );
$assert( 401 === $blocked_response->get_status(), 'payment creation is blocked before customer login' );
$assert( 'botsubscription_checkout_authentication_required' === ( $blocked_response->get_data()['code'] ?? '' ), 'pre-login payment failure is actionable' );
$assert( 0 === $counts['create'], 'pre-login payment never reaches the upstream payment operation' );

$oversized_login = $auth_post(
	'/botsubscription-checkout/v1/auth/login',
	array( 'platform' => 'discord' ),
	$initial_csrf
);
$oversized_login->set_body(
	wp_json_encode(
		array(
			'platform' => 'discord',
			'padding'  => str_repeat( 'x', PluginConfiguration::MAX_AUTH_REQUEST_BYTES ),
		),
		JSON_UNESCAPED_SLASHES
	)
);
$oversized_login_response = rest_do_request( $oversized_login );
$assert( 413 === $oversized_login_response->get_status(), 'oversized login initialization is rejected locally' );
$assert( 0 === $counts['login_init'], 'oversized login initialization never reaches the upstream operation' );

$login_response = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/login',
		array( 'platform' => 'discord' ),
		$initial_csrf
	)
);
$login_data     = $login_response->get_data()['data'] ?? null;
$assert( 200 === $login_response->get_status(), 'Discord login initialization succeeds' );
$assert( 'https://discord.com/oauth2/authorize?client_id=synthetic&state=synthetic' === ( $login_data['authorization_url'] ?? '' ), 'login initialization returns only the upstream authorization URL' );
$assert( 1 === $counts['login_init'], 'login initialization is performed exactly once' );

$login_rejected = true;
$rejected_login = rest_do_request(
	$auth_post( '/botsubscription-checkout/v1/auth/login', array( 'platform' => 'discord' ), $initial_csrf )
);
$assert( 503 === $rejected_login->get_status(), 'rejected login initialization reports an unavailable login flow' );
$assert( 'botsubscription_checkout_login_initialization_rejected' === $rejected_login->get_data()['code'], 'arbitrary HTTP 400 is not mislabeled as a return URL rejection' );
$assert( ! empty( $rejected_login->get_data()['data']['request_id'] ), 'rejected login initialization retains its support reference' );
$assert( ( $rejected_login->get_data()['data']['retry_after_seconds'] ?? 0 ) > 0, 'initial rejection supplies the cooldown to the browser' );
$login_rejected = false;

$readiness = new \BotSubscription\Checkout\Auth\LoginReadiness( new \BotSubscription\Checkout\Storage\OptionRepository() );
$assert( $readiness->status()['blocked'], 'confirmed login rejection is retained across requests' );
$readiness_bootstrap = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( true === ( $readiness_bootstrap->get_data()['data']['login_readiness']['blocked'] ?? null ), 'bootstrap tells visitors about a known login failure before clicking' );
$assert( ! empty( $readiness->status()['request_id'] ), 'login readiness includes only the safe support reference' );
$init_count_before = $counts['login_init'];
$blocked_login     = rest_do_request( $auth_post( '/botsubscription-checkout/v1/auth/login', array( 'platform' => 'discord' ), $initial_csrf ) );
$assert( 503 === $blocked_login->get_status() && $init_count_before === $counts['login_init'], 'active rejection prevents another upstream initialization' );
$changed_return = static fn ( string $url ): string => add_query_arg( 'checkout_test', 'changed', $url );
add_filter( 'page_link', $changed_return, 20 );
$assert( ! $readiness->status()['blocked'], 'changing the return URL bypasses the old configuration rejection immediately' );
remove_filter( 'page_link', $changed_return, 20 );
$assert( $readiness->status()['blocked'], 'restoring the rejected configuration retains its active cooldown' );
$rejection          = get_transient( 'botsubscription_checkout_login_rejection' );
$rejection['until'] = time() - 1;
set_transient( 'botsubscription_checkout_login_rejection', $rejection, 120 );
$assert( ! $readiness->status()['blocked'], 'expired rejection allows recovery without reinstalling or replacing credentials' );
delete_transient( 'botsubscription_checkout_login_rejection' );
$assert( 'LOCAL_HTTP_UNVERIFIED' === $readiness->status()['code'], 'local HTTP without rejection warns without assuming backend denial' );
$readiness->record_rejection( 'not-a-safe-request-reference' );
$assert( '' === $readiness->status()['request_id'], 'malformed request references are never exposed in readiness' );
delete_transient( 'botsubscription_checkout_login_rejection' );
wp_update_post(
	array(
		'ID'          => $checkout_page_id,
		'post_status' => 'draft',
	)
);
$assert( 'LOGIN_RETURN_URL_UNAVAILABLE' === $readiness->status()['code'], 'draft checkout return pages are blocked before login' );
wp_update_post(
	array(
		'ID'          => $checkout_page_id,
		'post_status' => 'publish',
	)
);
$assert( ! $readiness->status()['blocked'], 'publishing the checkout page immediately restores local URL readiness' );

$invalid_exchange = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/exchange',
		array( 'key' => 'invalid' ),
		$initial_csrf
	)
);
$assert( 400 === $invalid_exchange->get_status(), 'malformed exchange key is rejected locally' );
$assert( 0 === $counts['exchange'], 'malformed exchange key never reaches the upstream exchange' );

foreach ( array( null, '', wp_generate_uuid4(), array( $project_id ) ) as $invalid_project ) {
	$invalid_scope = rest_do_request(
		$auth_post(
			'/botsubscription-checkout/v1/auth/exchange',
			array(
				'key'        => str_repeat( 'X', 43 ),
				'project_id' => $invalid_project,
			),
			$initial_csrf
		)
	);
	$assert( 400 === $invalid_scope->get_status() && 0 === $counts['exchange'], 'invalid scope cannot consume a key' );
}

$exchange_timeout      = true;
$exchange_count_before = $counts['exchange'];
$timeout_exchange      = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/exchange',
		array( 'key' => str_repeat( 'T', 43 ) ),
		$initial_csrf
	)
);
$exchange_timeout      = false;
$assert( 503 === $timeout_exchange->get_status(), 'uncertain one-time exchange failure requires a fresh login' );
$assert( 'botsubscription_checkout_login_restart_required' === ( $timeout_exchange->get_data()['code'] ?? '' ), 'one-time exchange timeout is categorized without retrying' );
$assert( $exchange_count_before + 1 === $counts['exchange'], 'one-time exchange timeout is never retried' );
$assert( ( $_COOKIE[ $cookie_name ] ?? '' ) === $initial_public_token, 'failed exchange does not rotate the local session' );

$exchange_key      = str_repeat( 'S', 43 );
$exchange_response = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/exchange',
		array(
			'key'        => $exchange_key,
			'project_id' => $project_id,
		),
		$initial_csrf
	)
);
$exchange_data     = $exchange_response->get_data()['data'] ?? null;
$assert( 200 === $exchange_response->get_status(), 'one-time login exchange succeeds' );
$assert( is_array( $exchange_data ) && true === ( $exchange_data['authentication']['authenticated'] ?? null ), 'login exchange returns an authenticated public projection' );
$assert( 'discord' === ( $exchange_data['authentication']['platform'] ?? null ), 'login exchange preserves the authenticated platform' );
$assert( 'Example buyer' === ( $exchange_data['authentication']['display_name'] ?? null ), 'the account label uses the sanitized display name' );
$assert( ! str_contains( wp_json_encode( $exchange_data ), 'example_handle' ) && ! str_contains( wp_json_encode( $exchange_data ), $customer_user_id ), 'the account label omits redundant identity fields' );
$assert( ! str_contains( wp_json_encode( $exchange_data ), $customer_token ), 'customer token is never returned to browser JavaScript' );
$assert( ( $_COOKIE[ $cookie_name ] ?? '' ) !== $initial_public_token, 'successful login rotates the opaque browser session' );
$authenticated_public_token = (string) $_COOKIE[ $cookie_name ];
$authenticated_session_hash = hash_hmac( 'sha256', 'session|' . $authenticated_public_token, wp_salt( 'auth' ) );
$customer_row               = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE session_hash = %s', Schema::customer_sessions_table(), $authenticated_session_hash ),
	ARRAY_A
);
$expected_customer_hash     = hash_hmac( 'sha256', 'customer|discord|' . $customer_user_id, wp_salt( 'auth' ) );
$assert( is_array( $customer_row ), 'authenticated customer session is stored server-side' );
$assert( ! str_contains( wp_json_encode( $customer_row ), 'Example buyer' ), 'the account label stays out of session storage' );
$assert( ( $customer_row['customer_hash'] ?? '' ) === $expected_customer_hash, 'customer session stores only a one-way customer ownership value' );
$assert( ! str_contains( wp_json_encode( $customer_row ), $customer_token ), 'customer token is encrypted at rest' );
$stored_customer_token = $protector->decrypt( (string) $customer_row['token_payload'] );
$assert( $customer_token === $stored_customer_token, 'encrypted customer session can be recovered server-side' );
$stored_customer_token = str_repeat( "\0", strlen( $stored_customer_token ) );

$diagnostic_json = wp_json_encode( get_option( PluginConfiguration::API_DIAGNOSTICS_OPTION, array() ), JSON_UNESCAPED_SLASHES );
$assert( is_string( $diagnostic_json ) && ! str_contains( $diagnostic_json, $exchange_key ), 'diagnostics redact the one-time exchange key' );
$assert( ! str_contains( $diagnostic_json, $customer_token ), 'diagnostics redact the customer token' );
$assert( ! str_contains( $diagnostic_json, $customer_user_id ), 'diagnostics redact the upstream customer identifier' );
$assert( ! str_contains( $diagnostic_json, $user_agent ), 'login diagnostics omit the buyer browser header' );

$bootstrap_request  = new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' );
$bootstrap_response = rest_do_request( $bootstrap_request );
if ( 200 !== $bootstrap_response->get_status() ) {
	fwrite( STDERR, wp_json_encode( $bootstrap_response->get_data(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL );
}
$assert( 200 === $bootstrap_response->get_status(), 'configured bootstrap succeeds' );
$bootstrap_payload = $bootstrap_response->get_data();
$bootstrap_data    = $bootstrap_payload['data'] ?? null;
$assert( is_array( $bootstrap_data ), 'bootstrap returns data' );
$assert( 1 === count( $bootstrap_data['plans'] ?? array() ), 'bootstrap returns one plan' );
$assert( '1 month' === $bootstrap_data['plans'][0]['duration'], 'a single billing period uses a singular unit' );
$assert( 1 === count( $bootstrap_data['merchant_accounts'] ?? array() ), 'bootstrap returns one merchant account' );
$assert( isset( $bootstrap_data['csrf_token'] ), 'bootstrap returns session-bound CSRF token' );
$assert( true === ( $bootstrap_data['authentication']['authenticated'] ?? null ), 'catalog is exposed only after customer login' );

$requirements_response = rest_do_request( $auth_post( '/botsubscription-checkout/v1/requirements', array( 'merchant_account_id' => $merchant_id ), (string) $bootstrap_data['csrf_token'] ) );
$assert( 200 === $requirements_response->get_status(), 'authenticated selected-account requirements succeed' );
$requirements_data = $requirements_response->get_data()['data'] ?? array();
$assert( array( 'email_required', 'settlement_currencies' ) === array_keys( $requirements_data ), 'requirements expose only customer-safe projected fields' );
$invalid_requirements = rest_do_request( $auth_post( '/botsubscription-checkout/v1/requirements', array( 'merchant_account_id' => $merchant_id ), 'invalid-csrf' ) );
$assert( 403 === $invalid_requirements->get_status(), 'requirements enforce the session CSRF boundary' );
$unknown_requirements = rest_do_request( $auth_post( '/botsubscription-checkout/v1/requirements', array( 'merchant_account_id' => 'unknown' ), (string) $bootstrap_data['csrf_token'] ) );
$assert( 409 === $unknown_requirements->get_status(), 'requirements reject accounts outside the current catalog' );
$requirements_mode = $mode;
$mode              = 'production';
$other_environment = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( array() === $other_environment->get_data()['data']['merchant_accounts'], 'a project mode change filters the cached merchant list immediately' );
$ineligible = rest_do_request( $auth_post( '/botsubscription-checkout/v1/requirements', array( 'merchant_account_id' => $merchant_id ), (string) $bootstrap_data['csrf_token'] ) );
$assert( 409 === $ineligible->get_status(), 'an explicitly selected account in another environment cannot load checkout fields' );
$mode     = 'invalid_environment';
$bad_mode = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( 502 === $bad_mode->get_status(), 'unrecognized project mode never enables a payment option' );
$mode        = 'null_active';
$null_active = rest_do_request( $auth_post( '/botsubscription-checkout/v1/requirements', array( 'merchant_account_id' => $merchant_id ), (string) $bootstrap_data['csrf_token'] ) );
$assert( 503 === $null_active->get_status(), 'explicit null merchant activity cannot enable checkout requirements' );
$mode = $requirements_mode;

$roll_session   = true;
$roll_bootstrap = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( 200 === $roll_bootstrap->get_status(), 'rolling customer-session validation succeeds' );
$rolled_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE session_hash = %s', Schema::customer_sessions_table(), $authenticated_session_hash ),
	ARRAY_A
);
$assert( is_array( $rolled_row ) && ! str_contains( wp_json_encode( $rolled_row ), $rolled_customer_token ), 'replacement customer token remains encrypted at rest' );
$stored_customer_token = $protector->decrypt( (string) $rolled_row['token_payload'] );
$assert( $rolled_customer_token === $stored_customer_token, 'replacement customer token is persisted after rolling validation' );
$stored_customer_token = str_repeat( "\0", strlen( $stored_customer_token ) );

$original_cookie = $_COOKIE[ $cookie_name ] ?? null;
$idempotency_key = '80000000-0000-4000-8000-000000000001';
$create_request  = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' );
$create_request->set_header( 'content-type', 'application/json' );
$create_request->set_header( 'origin', home_url( '/' ) );
$create_request->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
$create_request->set_body(
	wp_json_encode(
		array(
			'idempotency_key'     => $idempotency_key,
			'plan_id'             => $plan_id,
			'merchant_account_id' => $merchant_id,
			'pay_currency'        => 'USD',
			'email'               => 'buyer@example.invalid',
		)
	)
);
$lookup_input = $create_request->get_json_params();
$lookup       = static function ( array $input, ?string $csrf = null ) use ( $auth_post, $bootstrap_data ) {
	return rest_do_request( $auth_post( '/botsubscription-checkout/v1/attempts/lookup', $input, $csrf ?? $bootstrap_data['csrf_token'] ) );
};
$assert( 403 === $lookup( $lookup_input, 'bad' )->get_status(), 'lookup requires the session CSRF proof' );
$assert( 400 === $lookup( $lookup_input + array( 'customer_id' => 'ignored' ) )->get_status(), 'lookup rejects ownership selectors' );
$before_lookup = $counts;
$waiting       = $lookup( $lookup_input );
++$before_lookup['customer_session'];
$assert( 202 === $waiting->get_status() && true === $waiting->get_data()['data']['waiting'] && $counts === $before_lookup, 'lookup checks only the customer session before the attempt exists' );

$create_response = rest_do_request( $create_request );
$assert( 201 === $create_response->get_status(), 'attempt creation succeeds' );
$create_data = $create_response->get_data()['data'] ?? null;
$assert( is_array( $create_data ), 'attempt response is structured' );
$assert( 'action_required' === ( $create_data['status'] ?? '' ), 'hosted payment requires external action' );
$assert( 'redirect' === ( $create_data['action']['type'] ?? '' ), 'hosted payment returns redirect action' );
$assert( ! str_contains( wp_json_encode( $create_data ), $api_key ), 'public attempt response contains no API key' );
$attempt_id = (string) $create_data['attempt_id'];

$before_lookup = $counts;
$recovered     = $lookup( $lookup_input );
$lookup_data   = $recovered->get_data()['data'];
$assert( $lookup_data['poll_after'] <= $create_data['poll_after'], 'lookup reports the remaining wait' );
++$before_lookup['customer_session'];
$assert( array_replace( $lookup_data, array( 'poll_after' => $create_data['poll_after'] ) ) === $create_data && $counts === $before_lookup, 'lookup verifies the customer without repeating the payment' );
$assert( 409 === $lookup( array_merge( $lookup_input, array( 'pay_currency' => 'EUR' ) ) )->get_status(), 'lookup rejects changed checkout details' );
$timing = \BotSubscription\Checkout\Support\CheckoutTiming::recent()[0];
$assert( 201 === $timing['status'] && isset( $timing['steps']['startup'], $timing['steps']['session'], $timing['steps']['identity'], $timing['steps']['website'], $timing['steps']['catalog'], $timing['steps']['payment'], $timing['steps']['result'] ), 'timing separates local checks from payment creation' );
foreach ( array( $idempotency_key, $merchant_id, $plan_id, $attempt_id, 'buyer@example.invalid', $customer_token ) as $private_value ) {
	$assert( ! str_contains( wp_json_encode( $timing ), $private_value ), 'timings exclude payment and customer data' );
}

$row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $attempt_id ),
	ARRAY_A
);
$assert( is_array( $row ), 'attempt record exists' );
foreach ( array( 'customer_hash', 'session_hash' ) as $owner_field ) {
	$wpdb->update( Schema::attempts_table(), array( $owner_field => str_repeat( '0', 64 ) ), array( 'attempt_id' => $attempt_id ) );
	$assert( 404 === $lookup( $lookup_input )->get_status(), 'lookup requires the original customer and browser session' );
	$wpdb->update( Schema::attempts_table(), array( $owner_field => $row[ $owner_field ] ), array( 'attempt_id' => $attempt_id ) );
}
$assert( ( $row['customer_hash'] ?? '' ) === $expected_customer_hash, 'attempt ownership is bound to the authenticated customer' );
$assert( null === $row['request_payload'], 'request projection is cleared after upstream ID is known' );
$assert( ! str_contains( wp_json_encode( $row ), 'buyer@example.invalid' ), 'attempt record contains no plaintext email' );

$status_request = new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/attempts/' . $attempt_id );
require __DIR__ . '/payment-access.php';
$manual_request = clone $status_request;
$manual_request->set_header( 'X-BotSubscription-Refresh', '1' );
$mode         = 'pending';
$before_reads = $counts['status'];
$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + 55 ) ), array( 'attempt_id' => $attempt_id ) );
$remaining = rest_do_request( $status_request )->get_data()['data']['poll_after'];
$assert( $remaining > 50 && $remaining <= 55 && $before_reads === $counts['status'], 'automatic checks respect the stored next read time' );
$manual_key       = 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'manual_status|' . $authenticated_session_hash ), 0, 40 );
$cooldown         = array();
$capture_cooldown = static function ( array $state, int $ttl ) use ( &$cooldown, $assert ): void {
	$assert( 5 === $ttl && 1 === $state['count'], 'manual status allows one check every five seconds' );
	$cooldown = $state;
};
add_action( 'set_transient_' . $manual_key, $capture_cooldown, 10, 2 );
$started = time();
try {
	$assert( 200 === rest_do_request( $manual_request )->get_status() && $before_reads + 1 === $counts['status'], 'a manual check reads the known upstream payment early' );
} finally {
	remove_action( 'set_transient_' . $manual_key, $capture_cooldown );
}
$assert( isset( $cooldown['expires_at'] ) && $cooldown['expires_at'] >= $started + 5 && $cooldown['expires_at'] <= time() + 5, 'manual cooldown expiry matches its five-second window' );

// The first upstream read may take longer than the cooldown. Exercise a second request inside that window.
$active_cooldown = static fn (): array => array_merge( $cooldown, array( 'expires_at' => time() + 5 ) );
add_filter( 'pre_transient_' . $manual_key, $active_cooldown );
try {
	$assert( 429 === rest_do_request( $manual_request )->get_status() && $before_reads + 1 === $counts['status'], 'manual checks have a separate cooldown' );
} finally {
	remove_filter( 'pre_transient_' . $manual_key, $active_cooldown );
}
$wpdb->update(
	Schema::attempts_table(),
	array(
		'last_error_code' => 'RATE_LIMITED',
		'next_poll_at'    => gmdate( 'Y-m-d H:i:s', time() + 50 ),
	),
	array( 'attempt_id' => $attempt_id )
);
delete_transient( $manual_key );
$backoff = rest_do_request( $manual_request )->get_data()['data'];
$assert( $backoff['stale'] && $backoff['poll_after'] > 45 && $before_reads + 1 === $counts['status'], 'cached status remains stale during upstream backoff' );
foreach ( array( 'pending', 'authorized' ) as $mode ) {
	$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'attempt_id' => $attempt_id ) );
	$observed = rest_do_request( $status_request )->get_data()['data'];
	if ( 'pending' === $mode ) {
		$assert( 'action_required' === $observed['status'] && $create_data['action'] === $observed['action'], 'pending status without a URL retains the encrypted hosted checkout action' );
		$assert( ! array_key_exists( 'can_cancel', $observed ) && ! array_key_exists( 'can_resume', $observed ), 'pending Stripe checkout exposes no manual cancellation or resume operation' );
		$reload = rest_do_request( $status_request )->get_data()['data'];
		$assert( $create_data['action'] === $reload['action'], 'an immediate reload keeps the hosted link' );
	} else {
		$assert( 'pending' === $observed['status'] && 'none' === $observed['action']['type'] && ! isset( $observed['replacement'] ), 'authorization removes the previous payment link and prevents replacement' );
		$assert( ! array_key_exists( 'can_cancel', $observed ), 'a Stripe hold has no cancellation control' );
	}
}
$mode = 'hosted';

$wpdb->update(
	Schema::attempts_table(),
	array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ),
	array( 'attempt_id' => $attempt_id ),
	array( '%s' ),
	array( '%s' )
);

$status_response = rest_do_request( $status_request );
$assert( 200 === $status_response->get_status(), 'owned status read succeeds' );
$status_data = $status_response->get_data()['data'] ?? null;
$assert( 'completed' === ( $status_data['status'] ?? '' ), 'authoritative status reaches completed' );
$assert( 'none' === ( $status_data['action']['type'] ?? '' ), 'terminal status clears provider action' );

$duplicate_response = rest_do_request( $create_request );
$assert( 201 === $duplicate_response->get_status(), 'idempotent duplicate returns existing attempt' );
$assert( ( $duplicate_response->get_data()['data']['attempt_id'] ?? '' ) === $attempt_id, 'duplicate keeps local attempt ID' );
$assert( 1 === $counts['create'], 'duplicate does not create another upstream payment' );

$normalized_request = clone $create_request;
$normalized_input   = $create_request->get_json_params();

$normalized_input['pay_currency'] = 'usd';
$normalized_input['pay_network']  = '';
$normalized_input['coupon_code']  = '';
$normalized_request->set_body( wp_json_encode( $normalized_input ) );
$normalized_replay = rest_do_request( $normalized_request );
$assert( 201 === $normalized_replay->get_status(), 'equivalent normalized input preserves exact replay' );
$assert( ! str_contains( wp_json_encode( $normalized_replay->get_data() ), 'request_fingerprint' ), 'public replay never exposes the input fingerprint' );

$assert( 1 === preg_match( '/^[a-f0-9]{64}$/', (string) $row['request_fingerprint'] ), 'attempt stores a bounded keyed request fingerprint after payload cleanup' );
foreach ( array(
	'plan_id'             => '50000000-0000-4000-8000-000000000002',
	'merchant_account_id' => '60000000-0000-4000-8000-000000000002',
	'email'               => 'different@example.invalid',
	'pay_currency'        => 'EUR',
	'pay_network'         => 'trc20',
	'coupon_code'         => 'SAVE20',
) as $changed_field => $changed_value ) {
	$changed_request                 = clone $create_request;
	$changed_input                   = $create_request->get_json_params();
	$changed_input[ $changed_field ] = $changed_value;
	$changed_request->set_body( wp_json_encode( $changed_input ) );
	$conflict = rest_do_request( $changed_request );
	$assert( 409 === $conflict->get_status(), 'changed retry input conflicts: ' . $changed_field );
	$assert( 'botsubscription_checkout_idempotency_conflict' === ( $conflict->get_data()['code'] ?? '' ), 'changed retry has actionable conflict code' );
	$assert( ( $conflict->get_data()['data']['attempt_id'] ?? '' ) === $attempt_id, 'owned conflict exposes only an opaque recovery identifier' );
}
$assert( 1 === $counts['create'], 'conflicting retries create no upstream payments' );
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $authenticated_session_hash ), 0, 40 ) );
$wpdb->update( Schema::attempts_table(), array( 'request_fingerprint' => null ), array( 'attempt_id' => $attempt_id ) );
$legacy_replay = rest_do_request( $create_request );
$assert( 409 === $legacy_replay->get_status(), 'legacy attempt without fingerprint rejects unprovable replay' );
$assert( 200 === rest_do_request( $status_request )->get_status(), 'legacy attempt remains recoverable through owned status reads' );
$wpdb->update( Schema::attempts_table(), array( 'request_fingerprint' => $row['request_fingerprint'] ), array( 'attempt_id' => $attempt_id ) );
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $authenticated_session_hash ), 0, 40 ) );

$attempt_request = static function ( string $idempotency_key, array $extra = array() ) use ( $bootstrap_data, $plan_id, $merchant_id ): WP_REST_Request {
	$request = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_header( 'origin', home_url( '/' ) );
	$request->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
	$request->set_body(
		wp_json_encode(
			array_merge(
				array(
					'idempotency_key'     => $idempotency_key,
					'plan_id'             => $plan_id,
					'merchant_account_id' => $merchant_id,
					'pay_currency'        => 'USD',
				),
				$extra
			)
		)
	);

	return $request;
};

$card_network_response = rest_do_request(
	$attempt_request(
		'80000000-0000-4000-8000-000000000009',
		array( 'pay_network' => 'trc20' )
	)
);
$assert( 422 === $card_network_response->get_status(), 'card checkout rejects a blockchain network' );
$assert( 1 === $counts['create'], 'unsupported card network never reaches the upstream checkout operation' );

$mode          = 'required_email';
$missing_email = rest_do_request( $attempt_request( '80000000-0000-4000-8000-000000000011' ) );
$assert( 422 === $missing_email->get_status(), 'missing required email is rejected before payment creation' );
$assert( 1 === $counts['create'], 'missing required email never reaches payment creation' );
delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $authenticated_session_hash ), 0, 40 ) );

$mode           = 'crypto';
$invalid_crypto = rest_do_request( $attempt_request( '80000000-0000-4000-8000-000000000012' ) );
$assert( 422 === $invalid_crypto->get_status(), 'plan currency cannot bypass enabled settlement choices' );
$assert( true === ( $invalid_crypto->get_data()['data']['options_rejected_before_submission'] ?? false ), 'a locally withdrawn plan currency permits refreshing the options' );
$crypto_response = rest_do_request( $attempt_request( '80000000-0000-4000-8000-000000000002', array( 'pay_currency' => 'USDTARBITRUM' ) ) );
$crypto_data     = $crypto_response->get_data()['data'] ?? array();
$assert( 201 === $crypto_response->get_status(), 'crypto checkout creation succeeds' );
$assert( 'crypto' === ( $crypto_data['action']['type'] ?? '' ), 'crypto response exposes a bounded payment action' );
$assert( 'synthetic-wallet-address' === ( $crypto_data['action']['pay_address'] ?? '' ), 'crypto payment address is preserved for recovery' );
$assert( 'https://example.org/synthetic-qr.png' === ( $crypto_data['action']['qr_code']['image_url'] ?? '' ), 'HTTPS crypto QR image is accepted' );

$crypto_row = $wpdb->get_row(
	$wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), (string) $crypto_data['attempt_id'] ),
	ARRAY_A
);
$assert( is_array( $crypto_row ) && ! str_contains( wp_json_encode( $crypto_row ), 'synthetic-wallet-address' ), 'crypto recovery action is encrypted at rest' );

$mode            = 'paddle';
$paddle_response = rest_do_request( $attempt_request( '80000000-0000-4000-8000-000000000003' ) );
$paddle_data     = $paddle_response->get_data()['data'] ?? array();
$paddle_url      = (string) ( $paddle_data['action']['url'] ?? '' );
$assert( 201 === $paddle_response->get_status(), 'Paddle checkout creation succeeds' );
$assert( 'redirect' === ( $paddle_data['action']['type'] ?? '' ), 'Paddle response maps to a redirect action' );
$assert( str_starts_with( $paddle_url, ApiConfiguration::base_url() . '/v2/paddle-checkout/' ), 'Paddle relay stays on the configured API origin' );
parse_str( (string) wp_parse_url( $paddle_url, PHP_URL_QUERY ), $relay_query );
$expected_return = ( new \BotSubscription\Checkout\Security\UrlPolicy( new OptionRepository() ) )->return_url( $paddle_data['attempt_id'], 'success' );
$assert( 2 === count( $relay_query ) && 'synthetic-paddle-transaction' === $relay_query['_ptxn'] && $expected_return === $relay_query['successUrl'], 'Paddle receives the complete nested checkout URL after decoding once' );

$mode                 = 'synchronous';
$synchronous_response = rest_do_request( $attempt_request( '80000000-0000-4000-8000-000000000004' ) );
$synchronous_data     = $synchronous_response->get_data()['data'] ?? array();
$assert( 201 === $synchronous_response->get_status(), 'synchronous checkout creation succeeds' );
$assert( 'completed' === ( $synchronous_data['status'] ?? '' ), 'synchronous terminal result is authoritative' );
$assert( 'none' === ( $synchronous_data['action']['type'] ?? '' ), 'synchronous terminal result has no provider action' );

$mode            = 'coupon';
$coupon_response = rest_do_request(
	$attempt_request(
		'80000000-0000-4000-8000-000000000005',
		array( 'coupon_code' => 'save20' )
	)
);
$coupon_data     = $coupon_response->get_data()['data'] ?? array();
$assert( 201 === $coupon_response->get_status(), 'coupon checkout creation succeeds' );
$assert( 'completed' === ( $coupon_data['status'] ?? '' ), 'eligible coupon reaches the upstream checkout operation' );
$assert( 1 === $counts['coupon'], 'coupon is validated exactly once' );

foreach (
	array(
		'failed'    => '80000000-0000-4000-8000-000000000006',
		'cancelled' => '80000000-0000-4000-8000-000000000007',
		'expired'   => '80000000-0000-4000-8000-000000000008',
	) as $terminal_status => $terminal_key
) {
	$mode              = $terminal_status;
	$terminal_response = rest_do_request( $attempt_request( $terminal_key ) );
	$terminal_data     = $terminal_response->get_data()['data'] ?? array();
	$assert( 201 === $terminal_response->get_status(), $terminal_status . ' checkout result is accepted' );
	$assert( ( $terminal_data['status'] ?? '' ) === $terminal_status, $terminal_status . ' checkout result is preserved' );
	$assert( 'none' === ( $terminal_data['action']['type'] ?? '' ), $terminal_status . ' checkout result has no provider action' );
}

$recovery_bootstrap   = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$recovered_attempt_id = $recovery_bootstrap->get_data()['data']['active_attempt_id'] ?? null;
$assert(
	in_array( $recovered_attempt_id, array( $crypto_data['attempt_id'], $paddle_data['attempt_id'] ), true ),
	'bootstrap discovers an active attempt without JavaScript storage'
);

require __DIR__ . '/payment-method-flow.php';
require __DIR__ . '/razorpay-flow.php';
require __DIR__ . '/resume-flow.php';
require __DIR__ . '/coupon-preview-flow.php';
require __DIR__ . '/entitlement-flow.php';
require __DIR__ . '/account-flow.php';
require __DIR__ . '/chat-access-flow.php';
require __DIR__ . '/billing-service-flow.php';
require __DIR__ . '/billing-controller-flow.php';
require __DIR__ . '/topup-flow.php';
require __DIR__ . '/attempt-concurrency.php';

$_COOKIE[ $cookie_name ] = str_repeat( 'A', 43 );
$assert( 401 === rest_do_request( $status_request )->get_status(), 'payment status requires a customer login' );
$foreign_sessions = new CustomerSessionRepository();
$foreign_hash     = $browser_session->hash( $_COOKIE[ $cookie_name ] );
$foreign_sessions->save( $foreign_hash, $project_id, $expected_customer_hash, 'discord', $protector->encrypt( $customer_token ), gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) );
$signed_in_elsewhere = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) )->get_data()['data'];
$assert( $signed_in_elsewhere['authentication']['authenticated'] && null === $signed_in_elsewhere['active_attempt_id'], 'another signed-in browser cannot discover the original browser’s attempts' );
for ( $read = 0; $read < 60; ++$read ) {
	$assert( 404 === rest_do_request( $status_request )->get_status(), 'another browser session cannot read the attempt' );
}
$limited_status = rest_do_request( $status_request );
$assert( 429 === $limited_status->get_status() && ( $limited_status->get_data()['data']['retry_after_seconds'] ?? 0 ) > 0, 'excess status reads return a bounded retry delay' );
$foreign_sessions->delete( $foreign_hash );
$foreign_bootstrap = rest_do_request( new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' ) );
$assert( null === ( $foreign_bootstrap->get_data()['data']['active_attempt_id'] ?? null ), 'another browser session cannot discover the attempt' );
$assert( false === ( $foreign_bootstrap->get_data()['data']['authentication']['authenticated'] ?? null ), 'another browser session must authenticate independently' );

if ( null === $original_cookie ) {
	unset( $_COOKIE[ $cookie_name ] );
} else {
	$_COOKIE[ $cookie_name ] = $original_cookie;
}

$csrf_request = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' );
$csrf_request->set_header( 'content-type', 'application/json' );
$csrf_request->set_header( 'origin', home_url( '/' ) );
$csrf_request->set_header( 'x-botsubscription-csrf', 'invalid' );
$csrf_request->set_body( '{}' );
$csrf_response = rest_do_request( $csrf_request );
$assert( 403 === $csrf_response->get_status(), 'invalid CSRF proof blocks checkout mutation' );

$invalid_logout = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/logout',
		array( 'unexpected' => true ),
		(string) $bootstrap_data['csrf_token']
	)
);
$assert( 400 === $invalid_logout->get_status(), 'logout rejects unexpected public fields' );
$assert( 0 === $counts['logout'], 'invalid logout does not revoke the customer session' );

$logout_failure = true;
$failed_logout  = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/logout',
		array(),
		(string) $bootstrap_data['csrf_token']
	)
);
$assert( 503 === $failed_logout->get_status(), 'transient upstream logout failure is retryable' );
$assert( 'botsubscription_checkout_logout_retry_required' === ( $failed_logout->get_data()['code'] ?? '' ), 'logout failure returns a safe retry error' );
$assert(
	1 === (int) $wpdb->get_var(
		$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE session_hash = %s', Schema::customer_sessions_table(), $authenticated_session_hash )
	),
	'failed upstream logout retains the encrypted session for a revocation retry'
);

$logout_failure = false;
$refuse_delete  = static fn ( string $query ): string => str_starts_with( $query, 'DELETE FROM `' . Schema::customer_sessions_table() . '`' ) ? 'DELETE FROM botsubscription_missing_table' : $query;
$suppressed     = $wpdb->suppress_errors();
add_filter( 'query', $refuse_delete );
$unconfirmed_logout = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/logout',
		array(),
		(string) $bootstrap_data['csrf_token']
	)
);
$assert( 503 === $unconfirmed_logout->get_status(), 'logout does not report success while the local session remains' );
$assert( 'botsubscription_checkout_logout_retry_required' === ( $unconfirmed_logout->get_data()['code'] ?? '' ), 'a refused local deletion asks the customer to log out again' );

$refuse_read       = static fn ( string $query ): string => str_starts_with( $query, 'SELECT * FROM `' . Schema::customer_sessions_table() . '`' ) ? 'SELECT * FROM botsubscription_missing_table' : $query;
add_filter( 'query', $refuse_read );
$unreadable_logout = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/logout',
		array(),
		(string) $bootstrap_data['csrf_token']
	)
);
remove_filter( 'query', $refuse_read );
remove_filter( 'query', $refuse_delete );
$wpdb->suppress_errors( $suppressed );
$assert( 503 === $unreadable_logout->get_status(), 'logout does not mistake an unreadable session for a finished logout' );
$assert( 2 === $counts['logout'], 'an unreadable session reaches no upstream logout' );

$logout_response = rest_do_request(
	$auth_post(
		'/botsubscription-checkout/v1/auth/logout',
		array(),
		(string) $bootstrap_data['csrf_token']
	)
);
$assert( 200 === $logout_response->get_status(), 'customer logout succeeds' );
$assert( false === ( $logout_response->get_data()['data']['authenticated'] ?? null ), 'logout returns only an unauthenticated public projection' );
$assert( 3 === $counts['logout'], 'logout retries upstream revocation after each failure' );
$assert(
	0 === (int) $wpdb->get_var(
		$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE session_hash = %s', Schema::customer_sessions_table(), $authenticated_session_hash )
	),
	'logout deletes the encrypted local customer session'
);

$attempt_rate_key = 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $authenticated_session_hash ), 0, 40 );
delete_transient( $attempt_rate_key );
$post_logout_create = rest_do_request( $create_request );
$assert( 401 === $post_logout_create->get_status(), 'payment creation is blocked after logout' );
$assert( 'botsubscription_checkout_authentication_required' === ( $post_logout_create->get_data()['code'] ?? '' ), 'post-logout payment failure requires a fresh login' );

require __DIR__ . '/shared-browser.php';

remove_filter( 'pre_http_request', $filter, 10 );
remove_filter( 'page_link', $page_link_filter, 10 );

fwrite(
	STDOUT,
	wp_json_encode(
		array(
			'status'         => 'ok',
			'checks'         => $checks,
			'upstream_calls' => $counts,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . PHP_EOL
);
