<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Http;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Auth\AuthException;
use BotSubscription\Checkout\Auth\CustomerSessionService;
use BotSubscription\Checkout\Auth\LoginReadiness;
use BotSubscription\Checkout\Auth\OriginReadiness;
use BotSubscription\Checkout\Checkout\AccountService;
use BotSubscription\Checkout\Checkout\BillingService;
use BotSubscription\Checkout\Checkout\BillingVisibilityService;
use BotSubscription\Checkout\Checkout\AttemptService;
use BotSubscription\Checkout\Checkout\CheckoutException;
use BotSubscription\Checkout\Checkout\ChatAccessService;
use BotSubscription\Checkout\Checkout\CouponPreviewService;
use BotSubscription\Checkout\Checkout\EntitlementService;
use BotSubscription\Checkout\Checkout\PaymentMethodService;
use BotSubscription\Checkout\Checkout\StorefrontService;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Realtime\PollingPolicy;
use BotSubscription\Checkout\Security\LocalDevelopment;
use BotSubscription\Checkout\Security\PublicSession;
use BotSubscription\Checkout\Security\RateLimiter;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\CheckoutTiming;
use BotSubscription\Checkout\Support\Logger;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PublicController {
	public function __construct(
		private readonly OptionRepository $options,
		private readonly PublicSession $session,
		private readonly RateLimiter $rate_limiter,
		private readonly StorefrontService $storefront,
		private readonly AttemptService $attempts,
		private readonly Logger $logger,
		private readonly CustomerSessionService $auth,
		private readonly PaymentMethodService $payment_methods,
		private readonly CouponPreviewService $coupons,
		private readonly EntitlementService $entitlements,
		private readonly AccountService $account,
		private readonly ChatAccessService $chat,
		private readonly BillingService $billing,
		private readonly BillingVisibilityService $billing_visibility,
		private readonly OriginReadiness $origins
	) {
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/account/(?P<billing_operation>billing|billing-update)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'billing_request' ),
				'permission_callback' => array( $this, 'permit_customer' ),
			)
		);
		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/balance/topup',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_topup' ),
				'permission_callback' => array( $this, 'permit_customer' ),
			)
		);
		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/account/(?P<section>history|documents|memberships|plan-availability|balance|transactions|document-download|targets|join)',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'account_read' ),
				'permission_callback' => array( $this, 'permit_customer' ),
			)
		);
		foreach (
			array(
				'coupon-preview'  => 'coupon_preview',
				'entitlement'     => 'entitlement',
				'attempts/lookup' => 'lookup_attempt',
			) as $path => $callback
		) {
			register_rest_route(
				PluginConfiguration::REST_NAMESPACE,
				'/' . $path,
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, $callback ),
					'permission_callback' => array( $this, 'permit_customer' ),
				)
			);
		}
		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/payment-methods',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'payment_methods' ),
				'permission_callback' => array( $this, 'permit_customer' ),
			)
		);
		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/requirements',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'requirements' ),
				'permission_callback' => array( $this, 'permit_customer' ),
			)
		);

		// Visitors need login options before signing in. The response is private to the checkout origin.
		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/bootstrap',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'bootstrap' ),
				'permission_callback' => array( $this, 'permit_browser_read' ),
			)
		);

		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/attempts',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_attempt' ),
				'permission_callback' => array( $this, 'permit_customer' ),
			)
		);

		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/attempts/(?P<attempt_id>[0-9a-fA-F-]{36})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'attempt_status' ),
				'permission_callback' => array( $this, 'permit_customer_read' ),
				'args'                => array(
					'attempt_id' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		// Login exchange needs a CSRF token before a customer session exists.
		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/auth/context',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'auth_context' ),
				'permission_callback' => array( $this, 'permit_browser_read' ),
			)
		);

		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/auth/login',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'start_login' ),
				'permission_callback' => array( $this, 'permit_session' ),
			)
		);

		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/auth/exchange',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'exchange_login' ),
				'permission_callback' => array( $this, 'permit_session' ),
			)
		);

		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/auth/logout',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'logout' ),
				'permission_callback' => array( $this, 'permit_session' ),
			)
		);
	}

	/**
	 * Same-origin request with a valid browser session and CSRF token.
	 *
	 * WordPress also runs permission callbacks after the response to build the Allow header.
	 * They must not consume rate limits, call the API or write logs.
	 */
	public function permit_session( WP_REST_Request $request ): bool|WP_Error {
		$session = $this->auth_mutation_session( $request );

		return $session instanceof WP_Error ? $session : true;
	}

	/**
	 * Buyers have no WordPress account, so access depends on their BotSubscription login instead of a capability.
	 * Handlers confirm that login with the API before using it.
	 */
	public function permit_customer( WP_REST_Request $request ): bool|WP_Error {
		$permission = $this->permit_session( $request );

		return true === $permission ? $this->permit_customer_read( $request ) : $permission;
	}

	public function permit_browser_read( WP_REST_Request $request ): bool|WP_Error {
		return $this->session->verify_read( $request ) ? true : $this->error( 'ORIGIN_CHECK_FAILED', 403 );
	}

	public function permit_customer_read( WP_REST_Request $request ): bool|WP_Error {
		$permission = $this->permit_browser_read( $request );
		if ( true !== $permission ) {
			return $permission;
		}

		if ( ! $this->configured() ) {
			return $this->error( 'CONFIGURATION_REQUIRED', 503 );
		}

		if ( ! $this->transport_ready() ) {
			return $this->error( 'HTTPS_REQUIRED', 503 );
		}

		$token = $this->session->current();

		return null === $token || null === $this->auth->local_customer_hash( $this->session->hash( $token ) )
			? $this->error( 'AUTHENTICATION_REQUIRED', 401 )
			: true;
	}

	public function bootstrap(): WP_REST_Response|WP_Error {
		if ( ! $this->configured() ) {
			return $this->error( 'CONFIGURATION_REQUIRED', 503 );
		}

		if ( ! $this->transport_ready() ) {
			return $this->error( 'HTTPS_REQUIRED', 503 );
		}

		try {
			$token                           = $this->session->current_or_create();
			$session_hash                    = $this->session->hash( $token );
			$customer                        = $this->auth->context( $session_hash );
			$data                            = $customer->authenticated()
				? $this->storefront->bootstrap( $customer->token(), $customer->customer_hash() )
				: array(
					'plans'                 => array(),
					'merchant_accounts'     => array(),
					'auth_restricted_total' => 0,
				);
			$data['csrf_token']              = $this->session->csrf_token( $token );
			$data['authentication']          = $customer->public_data();
			$data['polling_timeout_seconds'] = PollingPolicy::browser_timeout_seconds();
			$active_attempt                  = $customer->authenticated() ? $this->attempts->latest_active( $session_hash, $customer->customer_hash() ) : null;
			$data['active_attempt_id']       = $active_attempt['attempt_id'] ?? null;
			$data['active_plan_attempt_id']  = null;
			$data['active_topup_attempt_id'] = null;
			if ( null !== $active_attempt ) {
				$is_topup                        = 'balance' === $active_attempt['request_type'];
				$other                           = $this->attempts->latest_active( $session_hash, $customer->customer_hash(), $is_topup ? 'plan' : 'balance' );
				$data['active_plan_attempt_id']  = ( $is_topup ? $other : $active_attempt )['attempt_id'] ?? null;
				$data['active_topup_attempt_id'] = ( $is_topup ? $active_attempt : $other )['attempt_id'] ?? null;
			}
			if ( ! $customer->authenticated() ) {
				$data['login_readiness'] = ( new LoginReadiness( $this->options ) )->status();
			}
			if ( ! $this->origins->checkout_ready() ) {
				$data['website_pending'] = true;
				if ( ! $customer->authenticated() ) {
					$data['login_readiness'] = array(
						'code'                => 'WEBSITE_PENDING',
						'blocked'             => true,
						'message'             => __( 'Checkout is waiting for website verification. Please try again later.', 'botsubscription' ),
						'request_id'          => '',
						'retry_after_seconds' => 0,
					);
				}
			}

			return $this->response( $data );
		} catch ( ApiException $exception ) {
			$this->log_api_error( 'bootstrap_failed', $exception );
			return $this->api_error( $exception );
		} catch ( CheckoutException $exception ) {
			return $this->checkout_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( RuntimeException $exception ) {
			$this->logger->debug( 'bootstrap_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'CHECKOUT_UNAVAILABLE', 503 );
		}
	}

	public function auth_context(): WP_REST_Response|WP_Error {
		if ( ! $this->configured() ) {
			return $this->error( 'CONFIGURATION_REQUIRED', 503 );
		}

		if ( ! $this->transport_ready() ) {
			return $this->error( 'HTTPS_REQUIRED', 503 );
		}

		try {
			$token = $this->session->current_or_create();

			return $this->response( array( 'csrf_token' => $this->session->csrf_token( $token ) ) );
		} catch ( RuntimeException $exception ) {
			$this->logger->debug( 'auth_context_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'CHECKOUT_UNAVAILABLE', 503 );
		}
	}

	public function start_login( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );

		if ( $session instanceof WP_Error ) {
			return $session;
		}

		$retry_after = $this->rate_limiter->consume(
			$this->session->hash( $session ),
			'auth_init',
			PluginConfiguration::AUTH_INIT_LIMIT,
			PluginConfiguration::AUTH_RATE_WINDOW
		);

		if ( null !== $retry_after ) {
			return $this->error( 'RATE_LIMITED', 429, $retry_after );
		}

		if ( strlen( $request->get_body() ) > PluginConfiguration::MAX_AUTH_REQUEST_BYTES ) {
			return $this->error( 'REQUEST_TOO_LARGE', 413 );
		}

		$input = $request->get_json_params();

		if ( ! is_array( $input ) || ! $this->valid_input_keys( $input, array( 'platform' ) ) || ! is_string( $input['platform'] ?? null ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}

		try {
			if ( ! $this->origins->checkout_ready() ) {
				return $this->error( 'WEBSITE_PENDING', 503 );
			}
			return $this->response( array( 'authorization_url' => $this->auth->login_url( $input['platform'] ) ) );
		} catch ( ApiException $exception ) {
			$this->log_api_error( 'customer_login_init_failed', $exception );
			return $this->api_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( RuntimeException $exception ) {
			$this->logger->debug( 'customer_login_init_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'LOGIN_UNAVAILABLE', 503 );
		}
	}

	public function exchange_login( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );

		if ( $session instanceof WP_Error ) {
			return $session;
		}

		$retry_after = $this->rate_limiter->consume(
			$this->session->hash( $session ),
			'auth_exchange',
			PluginConfiguration::AUTH_EXCHANGE_LIMIT,
			PluginConfiguration::AUTH_RATE_WINDOW
		);

		if ( null !== $retry_after ) {
			return $this->error( 'RATE_LIMITED', 429, $retry_after );
		}

		if ( strlen( $request->get_body() ) > PluginConfiguration::MAX_AUTH_REQUEST_BYTES ) {
			return $this->error( 'REQUEST_TOO_LARGE', 413 );
		}

		$input      = $request->get_json_params();
		$user_agent = $request->get_header( 'user-agent' );

		if ( ! is_array( $input )
			|| ! $this->valid_input_keys( $input, array( 'key', 'project_id' ) )
			|| ( array_key_exists( 'project_id', $input ) && ( ! is_string( $input['project_id'] ) || ! wp_is_uuid( $input['project_id'] )
				|| 0 !== strcasecmp( $this->options->project_id(), $input['project_id'] ) ) )
			|| ! is_string( $input['key'] ?? null )
			|| ! is_string( $user_agent )
		) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}

		try {
			$customer  = $this->auth->exchange( $input['key'], $user_agent, $session, isset( $input['project_id'] ) );
			$new_token = $this->session->current();

			return $this->response(
				array(
					'authentication' => $customer->public_data(),
					'csrf_token'     => null === $new_token ? '' : $this->session->csrf_token( $new_token ),
				)
			);
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( RuntimeException $exception ) {
			$this->logger->debug( 'customer_exchange_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'LOGIN_RESTART_REQUIRED', 503 );
		}
	}

	public function logout( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );

		if ( $session instanceof WP_Error ) {
			return $session;
		}

		if ( strlen( $request->get_body() ) > PluginConfiguration::MAX_AUTH_REQUEST_BYTES ) {
			return $this->error( 'REQUEST_TOO_LARGE', 413 );
		}

		$input = $request->get_json_params();

		if ( ! is_array( $input ) || ! $this->valid_input_keys( $input, array() ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}

		try {
			$this->auth->logout( $this->session->hash( $session ) );

			return $this->response( array( 'authenticated' => false ) );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( RuntimeException $exception ) {
			$this->logger->debug( 'customer_logout_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'LOGOUT_RETRY_REQUIRED', 503 );
		}
	}

	public function payment_methods( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );
		if ( $session instanceof WP_Error ) {
			return $session;
		}
		$input = $request->get_json_params();
		if ( strlen( $request->get_body() ) > 1024 || ! is_array( $input ) || ! $this->valid_input_keys( $input, array( 'operation', 'merchant_account_id', 'payment_method_id', 'confirmed' ) ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		$operation = $input['operation'] ?? null;
		if ( ! in_array( $operation, array( 'list', 'setup', 'remove' ), true ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		$hash        = $this->session->hash( $session );
		$retry_after = $this->rate_limiter->consume( $hash, 'methods_' . $operation, 'list' === $operation ? 20 : 1, 'list' === $operation ? 60 : 30 );
		if ( null !== $retry_after ) {
			return $this->error( 'RATE_LIMITED', 429, $retry_after );
		}
		try {
			$customer = $this->auth->require_context( $hash );
			if ( 'list' === $operation ) {
				return $this->response( array( 'methods' => $this->payment_methods->methods( $customer ) ) );
			}
			if ( true !== ( $input['confirmed'] ?? false ) ) {
				return $this->error( 'INVALID_REQUEST', 400 );
			}
			if ( 'setup' === $operation && is_string( $input['merchant_account_id'] ?? null ) ) {
				return $this->response( array( 'setup_url' => $this->payment_methods->setup( $customer, $input['merchant_account_id'] ) ) );
			}
			if ( 'remove' === $operation && is_string( $input['payment_method_id'] ?? null ) ) {
				$this->payment_methods->remove( $customer, $input['payment_method_id'] );
				return $this->response( array( 'removed' => true ) );
			}
			return $this->error( 'INVALID_REQUEST', 400 );
		} catch ( ApiException $exception ) {
			$this->log_api_error( 'payment_method_operation_failed', $exception );
			return $this->api_error( $exception );
		} catch ( CheckoutException $exception ) {
			return $this->checkout_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( Throwable $exception ) {
			$this->logger->debug( 'payment_method_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'CHECKOUT_UNAVAILABLE', 503 );
		}
	}


	public function coupon_preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->customer_read( $request, 'coupon_preview' );
	}

	public function entitlement( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->customer_read( $request, 'entitlement' );
	}

	public function billing_request( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );
		if ( $session instanceof WP_Error ) {
			return $session;
		}
		$mutation = 'billing-update' === $request->get_param( 'billing_operation' );
		$input    = $request->get_json_params();
		$allowed  = $mutation ? array( 'changes' ) : array();
		if ( strlen( $request->get_body() ) > 16384 || ! is_array( $input ) || ! $this->valid_input_keys( $input, $allowed )
			|| ( $mutation && ! is_array( $input['changes'] ?? null ) ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		$hash        = $this->session->hash( $session );
		$retry_after = $mutation
			? $this->rate_limiter->consume( $hash, 'billing_update', 1, 10 )
			: $this->rate_limiter->consume( $hash, 'account_read', 20, 60 );
		if ( null !== $retry_after ) {
			return $this->error( 'RATE_LIMITED', 429, $retry_after );
		}
		$updating        = false;
		$reading_profile = false;
		try {
			$customer = $this->auth->require_context( $hash );
			if ( ! $this->billing_visibility->enabled() ) {
				return $mutation ? $this->error( 'BILLING_NOT_AVAILABLE', 403 ) : $this->response( array( 'enabled' => false ) );
			}
			$updating        = $mutation;
			$reading_profile = true;
			$profile         = $mutation ? $this->billing->update( $customer, $input['changes'] ) : $this->billing->current( $customer );
			return $this->response(
				array(
					'enabled' => true,
					'profile' => $profile,
				)
			);
		} catch ( ApiException $exception ) {
			if ( $reading_profile && 401 === $exception->http_status() ) {
				$this->auth->invalidate( $hash );
				if ( ! $updating ) {
					return $this->error( 'AUTHENTICATION_REQUIRED', 401, $exception->retry_after_seconds(), $exception->request_id() );
				}
			}
			$status = $exception->http_status();
			if ( $status < 400 || $status > 599 ) {
				$status = 502;
			}
			return $updating
				? $this->error( 'BILLING_UPDATE_UNCONFIRMED', $status, $exception->retry_after_seconds(), $exception->request_id() )
				: $this->api_error( $exception );
		} catch ( CheckoutException $exception ) {
			return $updating && 'INVALID_BILLING_INPUT' !== $exception->error_code()
				? $this->error( 'BILLING_UPDATE_UNCONFIRMED', $exception->http_status(), $exception->retry_after_seconds(), $exception->request_id() )
				: $this->checkout_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( Throwable ) {
			return $this->error( $updating ? 'BILLING_UPDATE_UNCONFIRMED' : 'CUSTOMER_READ_UNAVAILABLE', 503 );
		}
	}

	public function account_read( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );
		if ( $session instanceof WP_Error ) {
			return $session;
		}
		$section = (string) $request->get_param( 'section' );
		$input   = $request->get_json_params();
		$allowed = match ( $section ) {
			'balance', 'plan-availability' => array(),
			'document-download' => array( 'document_id' ),
			'targets' => array( 'plan_id' ),
			'join' => array( 'plan_id', 'target_id' ),
			default => array( 'offset' ),
		};
		if ( strlen( $request->get_body() ) > 1024 || ! is_array( $input ) || ! $this->valid_input_keys( $input, $allowed ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		$offset = array_key_exists( 'offset', $input ) ? $input['offset'] : 0;
		if ( in_array( $section, array( 'targets', 'join' ), true ) && ( ! is_string( $input['plan_id'] ?? null ) || ( 'join' === $section && ! is_string( $input['target_id'] ?? null ) ) ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		if ( ! is_int( $offset ) || $offset < 0 || $offset > 1000000 || ( 'document-download' === $section && ! is_string( $input['document_id'] ?? null ) ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		$hash        = $this->session->hash( $session );
		$retry_after = $this->rate_limiter->consume( $hash, 'account_read', 20, 60 );
		if ( null !== $retry_after ) {
			return $this->error( 'RATE_LIMITED', 429, $retry_after );
		}
		try {
			$customer = $this->auth->require_context( $hash );
			$data     = match ( $section ) {
				'history' => $this->account->history( $customer, $offset ),
				'documents' => $this->account->documents( $customer, $offset ),
				'memberships' => $this->account->memberships( $customer, $offset ),
				'plan-availability' => $this->account->plan_restrictions( $customer ),
				'balance' => $this->account->balance( $customer ),
				'transactions' => $this->account->transactions( $customer, $offset ),
				'document-download' => $this->account->document_download( $customer, $input['document_id'] ),
				'targets' => $this->chat->targets( $customer, $input['plan_id'] ),
				'join' => $this->chat->join( $customer, $input['plan_id'], $input['target_id'] ),
				default => throw new CheckoutException( 'Unknown account section.', 'INVALID_REQUEST', 400 ),
			};
			return $this->response( $data );
		} catch ( ApiException $exception ) {
			$this->log_api_error( 'account_read_failed', $exception );
			return $this->api_error( $exception );
		} catch ( CheckoutException $exception ) {
			return $this->checkout_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( Throwable $exception ) {
			$this->logger->debug( 'account_read_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'CUSTOMER_READ_UNAVAILABLE', 503 );
		}
	}

	private function customer_read( WP_REST_Request $request, string $operation ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );
		if ( $session instanceof WP_Error ) {
			return $session;
		}
		$hash        = $this->session->hash( $session );
		$retry_after = $this->rate_limiter->consume( $hash, $operation, 20, 60 );
		if ( null !== $retry_after ) {
			return $this->error( 'RATE_LIMITED', 429, $retry_after );
		}
		$input   = $request->get_json_params();
		$allowed = 'coupon_preview' === $operation ? array( 'plan_id', 'coupon_code' ) : array();
		if ( strlen( $request->get_body() ) > 1024 || ! is_array( $input ) || ! $this->valid_input_keys( $input, $allowed )
			|| ( 'coupon_preview' === $operation && ( ! is_string( $input['plan_id'] ?? null ) || ! is_string( $input['coupon_code'] ?? null ) ) ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		try {
			$customer = $this->auth->require_context( $hash );
			$data     = 'coupon_preview' === $operation
				? $this->coupons->preview( $customer, $input['plan_id'], $input['coupon_code'] )
				: $this->entitlements->current( $customer );
			return $this->response( $data );
		} catch ( ApiException $exception ) {
			$this->log_api_error( $operation . '_failed', $exception );
			return $this->api_error( $exception );
		} catch ( CheckoutException $exception ) {
			return $this->checkout_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( Throwable $exception ) {
			$this->logger->debug( $operation . '_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'CUSTOMER_READ_UNAVAILABLE', 503 );
		}
	}

	public function requirements( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );
		if ( $session instanceof WP_Error ) {
			return $session;
		}
		$hash        = $this->session->hash( $session );
		$retry_after = $this->rate_limiter->consume( $hash, 'requirements', 30, 60 );
		if ( null !== $retry_after ) {
			return $this->error( 'RATE_LIMITED', 429, $retry_after );
		}
		$input = $request->get_json_params();
		if ( strlen( $request->get_body() ) > 1024 || ! is_array( $input ) || ! $this->valid_input_keys( $input, array( 'merchant_account_id' ) ) || ! is_string( $input['merchant_account_id'] ?? null ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		try {
			$customer = $this->auth->require_context( $hash );
			$catalog  = $this->storefront->bootstrap( $customer->token(), $customer->customer_hash() );
			$merchant = $this->storefront->require_merchant_account( $catalog['merchant_accounts'], $input['merchant_account_id'] );
			return $this->response( $this->storefront->requirements( $merchant ) );
		} catch ( ApiException $exception ) {
			$this->log_api_error( 'merchant_requirements_failed', $exception );
			return $this->api_error( $exception );
		} catch ( CheckoutException $exception ) {
			return $this->checkout_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( Throwable $exception ) {
			$this->logger->debug( 'merchant_requirements_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'REQUIREMENTS_UNAVAILABLE', 503 );
		}
	}

	public function create_attempt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->create_payment( $request, false );
	}

	public function create_topup( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->create_payment( $request, true );
	}

	public function lookup_attempt( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$session = $this->auth_mutation_session( $request );
		if ( $session instanceof WP_Error ) {
			return $session;
		}
		$hash  = $this->session->hash( $session );
		$retry = $this->rate_limiter->consume( $hash, 'attempt_lookup', 30, MINUTE_IN_SECONDS );
		if ( null !== $retry ) {
			return $this->error( 'RATE_LIMITED', 429, $retry );
		}
		if ( strlen( $request->get_body() ) > PluginConfiguration::MAX_PUBLIC_REQUEST_BYTES ) {
			return $this->error( 'REQUEST_TOO_LARGE', 413 );
		}
		$input   = $request->get_json_params();
		$balance = is_array( $input ) && array_key_exists( 'amount', $input );
		if ( ! is_array( $input ) || ! $this->valid_payment_keys( $input, $balance ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}
		try {
			$customer = $this->auth->require_context( $hash );
			$result   = $this->attempts->lookup( $input, $hash, $customer, $balance ? 'balance' : 'plan' );
			return null === $result ? $this->response( array( 'waiting' => true ), 202 ) : $this->response( $result );
		} catch ( ApiException $exception ) {
			return $this->api_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( CheckoutException $exception ) {
			return $this->checkout_error( $exception );
		} catch ( Throwable $exception ) {
			$this->logger->debug( 'attempt_lookup_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'CHECKOUT_UNAVAILABLE', 503 );
		}
	}

	/** @param array<array-key,mixed> $input Public JSON object. */
	private function valid_payment_keys( array $input, bool $balance ): bool {
		return $balance
			? $this->valid_input_keys( $input, array( 'idempotency_key', 'replace_attempt_id', 'amount', 'merchant_account_id', 'payment_method_id', 'save_payment_method', 'pay_currency', 'pay_network', 'expected_gross_amount' ) )
			: $this->valid_attempt_input_keys( $input );
	}

	private function create_payment( WP_REST_Request $request, bool $balance ): WP_REST_Response|WP_Error {
		if ( ! $this->configured() ) {
			return $this->error( 'CONFIGURATION_REQUIRED', 503 );
		}

		if ( ! $this->transport_ready() ) {
			return $this->error( 'HTTPS_REQUIRED', 503 );
		}

		if ( ! $this->session->verify_mutation( $request ) ) {
			return $this->error( 'CSRF_CHECK_FAILED', 403 );
		}

		$token = $this->session->current();

		if ( null === $token ) {
			return $this->error( 'SESSION_REQUIRED', 403 );
		}

		$retry_after = $this->rate_limiter->consume( $this->session->hash( $token ) );

		if ( null !== $retry_after ) {
			$error = $this->error( 'RATE_LIMITED', 429, $retry_after );
			$error->add_data( $error->get_error_data() + array( 'rejected_before_submission' => true ) );
			return $error;
		}

		if ( strlen( $request->get_body() ) > PluginConfiguration::MAX_PUBLIC_REQUEST_BYTES ) {
			return $this->error( 'REQUEST_TOO_LARGE', 413 );
		}

		$input = $request->get_json_params();

		if ( ! is_array( $input ) || ! $this->valid_payment_keys( $input, $balance ) ) {
			return $this->error( 'INVALID_REQUEST', 400 );
		}

		$timing = new CheckoutTiming();
		$status = 503;
		try {
			$session_hash = $this->session->hash( $token );
			$customer     = $this->auth->require_context( $session_hash, $timing );
			$timing->start( 'website' );
			if ( ! $this->origins->checkout_ready() ) {
				return $this->error( 'WEBSITE_PENDING', 503 );
			}
			$timing->start( 'lookup' );
			$result = $balance
				? $this->attempts->create_balance( $input, $session_hash, $customer, $timing )
				: $this->attempts->create( $input, $session_hash, $customer, $timing );

			$status = 201;
			return $this->response( $result, $status );
		} catch ( ApiException $exception ) {
			$status = $exception->http_status() >= 400 && $exception->http_status() <= 599 ? $exception->http_status() : 502;
			$this->log_api_error( 'attempt_creation_failed', $exception );
			return $this->api_error( $exception );
		} catch ( CheckoutException $exception ) {
			$status = $exception->http_status();
			$error  = $this->checkout_error( $exception );
			if ( $balance && $exception->method_rejected_before_submission ) {
				$error->add_data( $error->get_error_data() + array( 'method_rejected_before_submission' => true ) );
			} elseif ( $exception->options_rejected_before_submission ) {
				$error->add_data( $error->get_error_data() + array( 'options_rejected_before_submission' => true ) );
			} elseif ( ! $balance && $exception->hosted_plan_rejected ) {
				$error->add_data( $error->get_error_data() + array( 'hosted_plan_rejected' => true ) );
			}
			return $error;
		} catch ( AuthException $exception ) {
			$status = $exception->http_status();
			return $this->auth_error( $exception );
		} catch ( Throwable $exception ) {
			$this->logger->debug( 'attempt_creation_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'CHECKOUT_UNAVAILABLE', 503 );
		} finally {
			$timing->finish( $balance, $status );
		}
	}

	public function attempt_status( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->transport_ready() ) {
			return $this->error( 'HTTPS_REQUIRED', 503 );
		}

		$token = $this->session->current();

		if ( null === $token ) {
			return $this->error( 'ATTEMPT_NOT_FOUND', 404 );
		}

		$session_hash = $this->session->hash( $token );
		$retry_after  = $this->rate_limiter->consume( $session_hash, 'attempt_status', 60, MINUTE_IN_SECONDS );
		$manual       = '1' === $request->get_header( 'X-BotSubscription-Refresh' );
		if ( $manual && null === $retry_after ) {
			$retry_after = $this->rate_limiter->consume( $session_hash, 'manual_status', 1, 5 );
		}
		if ( null !== $retry_after ) {
			return $this->error( 'RATE_LIMITED', 429, $retry_after );
		}

		try {
			$customer = $this->auth->require_context( $session_hash );
			$result   = $this->attempts->status(
				(string) $request->get_param( 'attempt_id' ),
				$session_hash,
				$customer,
				$manual
			);

			return $this->response( $result );
		} catch ( ApiException $exception ) {
			$this->log_api_error( 'attempt_status_failed', $exception );
			return $this->api_error( $exception );
		} catch ( CheckoutException $exception ) {
			return $this->checkout_error( $exception );
		} catch ( AuthException $exception ) {
			return $this->auth_error( $exception );
		} catch ( Throwable $exception ) {
			$this->logger->debug( 'attempt_status_local_failure', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'CHECKOUT_UNAVAILABLE', 503 );
		}
	}

	private function configured(): bool {
		return $this->options->has_api_key() && '' !== $this->options->project_id();
	}

	private function auth_mutation_session( WP_REST_Request $request ): string|WP_Error {
		if ( ! $this->configured() ) {
			return $this->error( 'CONFIGURATION_REQUIRED', 503 );
		}

		if ( ! $this->transport_ready() ) {
			return $this->error( 'HTTPS_REQUIRED', 503 );
		}

		if ( ! $this->session->verify_mutation( $request ) ) {
			return $this->error( 'CSRF_CHECK_FAILED', 403 );
		}

		$session = $this->session->current();

		return null === $session ? $this->error( 'SESSION_REQUIRED', 403 ) : $session;
	}

	/**
	 * @param array<array-key, mixed> $input Public JSON object.
	 */
	private function valid_attempt_input_keys( array $input ): bool {
		$allowed = array(
			'idempotency_key',
			'replace_attempt_id',
			'plan_id',
			'merchant_account_id',
			'email',
			'pay_currency',
			'pay_network',
			'payment_type',
			'coupon_code',
			'payment_method_id',
		);

		return $this->valid_input_keys( $input, $allowed );
	}

	/**
	 * @param array<array-key, mixed> $input Public JSON object.
	 * @param list<string>            $allowed Allowed field names.
	 */
	private function valid_input_keys( array $input, array $allowed ): bool {
		foreach ( array_keys( $input ) as $key ) {
			if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return false;
			}
		}

		return true;
	}

	private function transport_ready(): bool {
		return LocalDevelopment::is_https_or_loopback( home_url( '/' ) );
	}

	/**
	 * @param array<string, mixed> $data Response data.
	 */
	private function response( array $data, int $status = 200 ): WP_REST_Response {
		$response = new WP_REST_Response( array( 'data' => $data ), $status );
		$response->header( 'Cache-Control', 'no-store, private, max-age=0' );
		$response->header( 'Pragma', 'no-cache' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		return $response;
	}

	private function api_error( ApiException $exception ): WP_Error {
		$status = $exception->http_status();

		if ( $status < 400 || $status > 599 ) {
			$status = 502;
		}

		return $this->error(
			$exception->error_code(),
			$status,
			$exception->retry_after_seconds(),
			$exception->request_id()
		);
	}

	private function checkout_error( CheckoutException $exception ): WP_Error {
		// BotSubscription reports a currency or option the provider cannot accept as a generic validation error.
		$code  = 'VALIDATION_ERROR' === $exception->error_code() ? 'PAYMENT_DETAILS_REJECTED' : $exception->error_code();
		$error = $this->error(
			$code,
			$exception->http_status(),
			$exception->retry_after_seconds(),
			$exception->request_id()
		);
		if ( in_array( $exception->error_code(), array( 'IDEMPOTENCY_CONFLICT', 'REPLAY_UNVERIFIABLE', 'PURCHASE_IN_PROGRESS' ), true ) && wp_is_uuid( $exception->attempt_id() ) ) {
			$data               = $error->get_error_data();
			$data['attempt_id'] = $exception->attempt_id();
			$error->add_data( $data );
		}
		return $error;
	}

	private function auth_error( AuthException $exception ): WP_Error {
		return $this->error(
			$exception->error_code(),
			$exception->http_status(),
			$exception->retry_after_seconds(),
			$exception->request_id()
		);
	}

	private function error(
		string $code,
		int $status,
		?int $retry_after = null,
		string $request_id = ''
	): WP_Error {
		if ( $status < 400 || $status > 599 || '' === get_status_header_desc( $status ) ) {
			$status = 502;
		}
		$data = array( 'status' => $status );

		if ( null !== $retry_after ) {
			$data['retry_after_seconds'] = $retry_after;
		}

		if ( '' !== $request_id ) {
			$data['request_id'] = $request_id;
		}

		return new WP_Error(
			'botsubscription_checkout_' . strtolower( $this->bounded_code( $code ) ),
			$this->message( $code ),
			$data
		);
	}

	private function message( string $code ): string {
		return match ( $code ) {
			'DUPLICATE_ACTIVE_MEMBERSHIP', 'DUPLICATE_ACTIVE_SUBSCRIPTION' => __( 'You already have access to this plan. Open your membership to see your chats or choose a different plan.', 'botsubscription' ),
			'PURCHASE_IN_PROGRESS' => __( 'A payment for this plan may already have completed. Check your payment or Memberships before trying again.', 'botsubscription' ),
			'RENEWAL_IN_PROGRESS' => __( 'A renewal payment is being retried. Check your membership before trying to pay again.', 'botsubscription' ),
			'INVALID_CHAT_IDENTIFIER', 'CHAT_TARGET_UNAVAILABLE', 'INVALID_CHAT_RESPONSE' => __( 'Chat access could not be verified. Refresh Memberships and try again.', 'botsubscription' ),
			'BILLING_NOT_AVAILABLE' => __( 'Billing details are not available on this site.', 'botsubscription' ),
			'INVALID_BILLING_INPUT' => __( 'Check the billing fields and enter valid values.', 'botsubscription' ),
			'INVALID_BILLING_RESPONSE' => __( 'Billing details could not be verified. Please refresh them.', 'botsubscription' ),
			'BILLING_UPDATE_UNCONFIRMED' => __( 'Your billing changes could not be confirmed. Refresh billing details before trying to save again.', 'botsubscription' ),
			'INVALID_TOPUP_AMOUNT' => __( 'Enter an amount above 0 and up to 10,000, such as 25.50.', 'botsubscription' ),
			'INVALID_SAVE_CONSENT' => __( 'Choose whether to save this payment method for future payments.', 'botsubscription' ),
			'QUOTE_STALE' => __( 'The amount has changed. Check the new amount before you try again.', 'botsubscription' ),
			'INVALID_ACCOUNT_RESPONSE' => __( 'Your account details could not be verified. Please try again.', 'botsubscription' ),
			'RESUME_UNAVAILABLE', 'RESUME_NOT_AVAILABLE', 'PAYMENT_RESUME_UNAVAILABLE' => __( 'We couldn’t reopen this payment. Check payment status before you start a new payment.', 'botsubscription' ),
			'CUSTOMER_READ_UNAVAILABLE', 'INVALID_ENTITLEMENT_RESPONSE' => __( 'Your account information could not be refreshed. Please try again.', 'botsubscription' ),
			'INVALID_COUPON_RESPONSE' => __( 'We couldn’t check this coupon code right now. It will be checked when you continue to payment.', 'botsubscription' ),
			'PAYMENT_METHOD_RETURN_URL_INVALID' => __( 'Saving a payment method isn’t available on this site right now. Please contact the site owner.', 'botsubscription' ),
			'PAYMENT_METHOD_INVALID' => __( 'This saved payment method can’t be used with the selected payment option. Choose “Use another card or account” instead.', 'botsubscription' ),
			'PAYMENT_METHOD_SAVE_NOT_SUPPORTED', 'MANAGED_PAYMENTS_PROVIDER_OWNED' => __( 'This payment provider can’t save a payment method here. You can still pay with it at checkout.', 'botsubscription' ),
			'INVALID_PAYMENT_METHODS_RESPONSE', 'PAYMENT_METHOD_SETUP_UNCERTAIN', 'PAYMENT_METHOD_REMOVAL_UNCERTAIN' => __( 'We couldn’t confirm this change. Refresh your saved payment methods before you try again.', 'botsubscription' ),
			'IDEMPOTENCY_CONFLICT', 'REPLAY_UNVERIFIABLE' => __( 'A payment was already started from this checkout. Check payment status before you pay again, so you aren’t charged twice.', 'botsubscription' ),
			'REQUIREMENTS_UNAVAILABLE' => __( 'This payment option isn’t loading right now. Choose another one or try again later.', 'botsubscription' ),
			'NO_SETTLEMENT_CURRENCIES' => __( 'The payment provider has no currencies available right now. Please try again later or contact the site owner.', 'botsubscription' ),
			'WEBSITE_PENDING' => __( 'Checkout is waiting for website verification. Please try again later.', 'botsubscription' ),
			'CONFIGURATION_REQUIRED', 'PROJECT_NOT_CONFIGURED' => __( 'Checkout is not configured on this site.', 'botsubscription' ),
			'HTTPS_REQUIRED' => __( 'Checkout requires HTTPS on this site.', 'botsubscription' ),
			'ORIGIN_CHECK_FAILED', 'CSRF_CHECK_FAILED', 'SESSION_REQUIRED' => __( 'Your checkout session could not be verified. Refresh the page and try again.', 'botsubscription' ),
			'AUTHENTICATION_REQUIRED', 'AUTHENTICATION_INVALID' => __( 'Please log in to continue.', 'botsubscription' ),
			'INVALID_LOGIN_PLATFORM', 'LOGIN_PLATFORM_NOT_AVAILABLE' => __( 'The selected login option is not available on this site.', 'botsubscription' ),
			'LOGIN_REDIRECT_NOT_ALLOWED', 'LOGIN_RETURN_URL_UNAVAILABLE' => __( 'Login isn’t set up for this site yet. Please contact the site owner.', 'botsubscription' ),
			'LOGIN_INITIALIZATION_REJECTED' => __( 'Login could not start. Try again when the button becomes available. If this continues, share the support reference with the site owner.', 'botsubscription' ),
			'LOGIN_EXPIRED' => __( 'This login link expired or was already used. Start login again.', 'botsubscription' ),
			'LOGIN_RESTART_REQUIRED', 'LOGIN_UNAVAILABLE', 'LOGIN_CLIENT_INVALID', 'INVALID_LOGIN_RESPONSE', 'INVALID_EXCHANGE_RESPONSE', 'INVALID_SESSION_RESPONSE' => __( 'Customer login could not be completed. Start login again in a moment.', 'botsubscription' ),
			'LOGOUT_RETRY_REQUIRED' => __( 'We couldn’t log you out. Please try again.', 'botsubscription' ),
			'ACCOUNT_UNAVAILABLE', 'ACCOUNT_LINK_REQUIRED' => __( 'Your account needs attention before you can check out. Please contact the site owner.', 'botsubscription' ),
			'INVALID_REQUEST', 'REQUEST_TOO_LARGE' => __( 'The checkout request is invalid. Refresh the page and try again.', 'botsubscription' ),
			'PLAN_NOT_AVAILABLE' => __( 'The selected plan is no longer available.', 'botsubscription' ),
			'MERCHANT_ACCOUNT_NOT_AVAILABLE', 'MERCHANT_ACCOUNT_NOT_ALLOWED' => __( 'The selected payment option is no longer available.', 'botsubscription' ),
			'PAYMENT_DETAILS_REJECTED' => __( 'This payment option can’t accept this order. Choose another payment option or check the details you entered.', 'botsubscription' ),
			'PAYMENT_GATEWAY_UNAVAILABLE' => __( 'This payment option is unavailable. Choose another option or contact the site owner with the support reference.', 'botsubscription' ),
			'ENVIRONMENT_MISMATCH' => __( 'This payment option isn’t available on this site right now. Choose another one or contact the site owner.', 'botsubscription' ),
			'INVALID_PAYMENT_ENVIRONMENT' => __( 'This payment option couldn’t be checked. Please contact the site owner.', 'botsubscription' ),
			'PAYMENT_RETURN_URL_NOT_ALLOWED' => __( 'This payment option isn’t set up for this site yet. Please contact the site owner.', 'botsubscription' ),
			'INVALID_EMAIL' => __( 'Enter a valid email address.', 'botsubscription' ),
			'INVALID_CURRENCY', 'CURRENCY_NOT_AVAILABLE', 'CURRENCY_NOT_SUPPORTED' => __( 'The selected currency is not available.', 'botsubscription' ),
			'NETWORK_NOT_SUPPORTED', 'INVALID_CHECKOUT_OPTION' => __( 'The selected payment network is not available.', 'botsubscription' ),
			'INVALID_PAYMENT_TYPE', 'PAYMENT_TYPE_NOT_SUPPORTED' => __( 'The selected payment type is not available for this payment option.', 'botsubscription' ),
			'INVALID_COUPON_CODE' => __( 'Enter a valid coupon code.', 'botsubscription' ),
			'COUPON_NOT_APPLICABLE' => __( 'This coupon cannot be applied to the selected plan.', 'botsubscription' ),
			'ATTEMPT_NOT_FOUND' => __( 'We can’t show this payment here. Check its status in the browser where you started it before paying again.', 'botsubscription' ),
			'UPSTREAM_UNAVAILABLE', 'MALFORMED_RESPONSE', 'INVALID_RESPONSE_SHAPE', 'INVALID_CHECKOUT_RESPONSE', 'RESPONSE_TOO_LARGE' => __( 'Checkout is temporarily unavailable. Please try again.', 'botsubscription' ),
			'UNAUTHORIZED', 'FORBIDDEN' => __( 'Checkout isn’t available on this site right now. Please contact the site owner.', 'botsubscription' ),
			'RATE_LIMITED', 'UPSTREAM_ERROR' => __( 'Checkout is temporarily busy. Please wait and try again.', 'botsubscription' ),
			default => __( 'Checkout could not complete this request. Please try again.', 'botsubscription' ),
		};
	}

	private function bounded_code( string $code ): string {
		$code = strtoupper( preg_replace( '/[^A-Za-z0-9_.-]/', '', $code ) ?? '' );

		return '' !== $code ? substr( $code, 0, 64 ) : 'UNKNOWN_ERROR';
	}

	private function log_api_error( string $category, ApiException $exception ): void {
		$this->logger->debug(
			$category,
			array(
				'error_code'  => $exception->error_code(),
				'http_status' => $exception->http_status(),
				'request_id'  => $exception->request_id(),
			)
		);
	}
}
