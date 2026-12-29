<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Api;

use BotSubscription\Checkout\Auth\WebsiteProof;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Logger;
use JsonException;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Client {
	public const PREFERRED_ORIGIN_TRANSIENT         = 'botsubscription_checkout_api_origin';
	public const MAX_SAFE_ATTEMPTS                  = 4;
	private const PREFERRED_ORIGIN_TTL_SECONDS      = 300;
	private const CONNECT_TIMEOUT_SECONDS           = 4;
	private const RETRYABLE_ATTEMPT_TIMEOUT_SECONDS = 8;
	private const MUTATION_ATTEMPT_TIMEOUT_SECONDS  = 12;
	private const RETRY_BUDGET_SECONDS              = 22;
	private const MUTATION_RETRY_BUDGET_SECONDS     = 25;
	private const ROUND_BACKOFF_MICROSECONDS        = 150000;
	private const RETRYABLE_HTTP_STATUSES           = array( 502, 503, 504, 520, 521, 522, 523, 524, 525, 526 );

	public function __construct(
		private readonly OptionRepository $options,
		private readonly SecretProtector $protector,
		private readonly Logger $logger,
		private readonly ApiTraceRecorder $traces
	) {
	}

	public function ping(): ApiResponse {
		return $this->request( 'GET', ApiConfiguration::health_path(), null, false );
	}

	public function plans( int $limit = 100, int $offset = 0 ): ApiResponse {
		return $this->plans_request( $this->options->project_id(), null, $limit, $offset );
	}

	public function plans_for_connection( string $project_id, string $api_key, int $limit = 100, int $offset = 0 ): ApiResponse {
		return $this->plans_request( $project_id, $api_key, $limit, $offset );
	}

	public function plans_for_customer( string $customer_token, int $limit = 100, int $offset = 0 ): ApiResponse {
		return $this->plans_request( $this->options->project_id(), $customer_token, $limit, $offset );
	}

	private function plans_request( string $project_id, ?string $bearer_override, int $limit, int $offset ): ApiResponse {
		$path = add_query_arg(
			array(
				'limit'  => max( 1, min( 100, $limit ) ),
				'offset' => max( 0, $offset ),
			),
			$this->project_path_for( $project_id, '/plans' )
		);

		return $this->request( 'GET', $path, null, true, '', false, $bearer_override );
	}

	public function merchant_accounts(): ApiResponse {
		return $this->merchant_accounts_request( $this->options->project_id(), null );
	}

	public function payment_environment( ?string $project_id = null, ?string $api_key = null ): ApiResponse {
		$path = $this->project_path_for( $project_id ?? $this->options->project_id(), '/settings/environment' );
		return $this->request( 'GET', $path, null, true, '', false, $api_key );
	}

	public function saved_payment_methods( string $customer_token, int $offset = 0 ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/payment-methods' ) . '?limit=100&offset=' . max( 0, $offset ), null, true, '', false, $customer_token );
	}

	public function account_history( string $user_token, int $offset ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/payment-history?limit=10&offset=' . $offset ), null, true, '', false, $user_token );
	}

	public function customer_plan( string $user_token, string $plan_id ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/plans/' . rawurlencode( $plan_id ) ), null, true, '', false, $user_token );
	}

	public function join_target( string $user_token, string $target_id ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/targets/' . rawurlencode( $target_id ) . '/join' ), null, true, '', false, $user_token );
	}

	public function billing_profile( string $user_token ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/users/invoicing' ), null, true, '', false, $user_token );
	}

	public function project_aliases(): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/aliases' ), null, true );
	}

	public function resolve_billing_alias( string $hostname, string $path ): ApiResponse {
		return $this->request(
			'POST',
			'/v2/projects/resolve-alias',
			array(
				'hostname' => $hostname,
				'path'     => $path,
			),
			false,
			retryable: true
		);
	}

	/** @param array<string, string|null> $body Validated billing changes. */
	public function update_billing_profile( string $user_token, array $body ): ApiResponse {
		return $this->request( 'PATCH', $this->project_path( '/users/invoicing' ), $body, true, wp_generate_uuid4(), true, $user_token, retryable: true );
	}

	public function account_documents( string $user_token, int $offset ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/documents?limit=10&offset=' . $offset ), null, true, '', false, $user_token );
	}

	public function account_document_download( string $user_token, string $document_id ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/documents/' . rawurlencode( $document_id ) . '/download' ), null, true, '', false, $user_token );
	}

	public function account_memberships( string $user_token, int $offset, int $limit = 10 ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/memberships?limit=' . $limit . '&offset=' . $offset ), null, true, '', false, $user_token );
	}

	public function account_balance( string $user_token ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/balance' ), null, true, '', false, $user_token );
	}

	public function account_transactions( string $user_token, int $offset ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/balance/transactions?limit=10&offset=' . $offset ), null, true, '', false, $user_token );
	}

	public function customer_entitlement( string $customer_token, string $user_id ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/users/' . rawurlencode( $user_id ) . '/entitlement' ), null, true, '', false, $customer_token );
	}

	/**
	 * @param array<string, string> $body Validated setup parameters.
	 */
	public function setup_payment_method( string $customer_token, array $body ): ApiResponse {
		return $this->request( 'POST', $this->project_path( '/payment-methods' ), $body, true, wp_generate_uuid4(), false, $customer_token, retryable: true );
	}

	public function delete_payment_method( string $customer_token, string $method_id ): ApiResponse {
		return $this->request( 'DELETE', $this->project_path( '/payment-methods/' . rawurlencode( $method_id ) ), null, true, wp_generate_uuid4(), true, $customer_token, retryable: true );
	}

	public function merchant_requirements( string $merchant_id ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/merchant-accounts/' . rawurlencode( $merchant_id ) ) . '?expand=requirements&expand=requirements.enabled', null, true );
	}

	public function merchant_accounts_for_connection( string $project_id, string $api_key ): ApiResponse {
		return $this->merchant_accounts_request( $project_id, $api_key );
	}

	private function merchant_accounts_request( string $project_id, ?string $api_key ): ApiResponse {
		$path = add_query_arg(
			array(
				'installed' => 'true',
				'active'    => 'true',
			),
			$this->project_path_for( $project_id, '/merchant-accounts' )
		);

		return $this->request( 'GET', $path, null, true, '', false, $api_key );
	}

	/**
	 * @param array<string, mixed> $body Validated checkout request body.
	 */
	public function create_payment_request( array $body, string $idempotency_key, string $customer_token, ?int $replay_deadline = null ): ApiResponse {
		return $this->request(
			'POST',
			$this->project_path( '/payment-requests' ),
			$body,
			true,
			$idempotency_key,
			false,
			$customer_token,
			retryable: true,
			replay_deadline: $replay_deadline
		);
	}

	/**
	 * @param array<string, mixed> $body Validated balance funding request.
	 */
	public function create_balance_topup( array $body, string $idempotency_key, string $user_token, ?int $replay_deadline = null ): ApiResponse {
		return $this->request( 'POST', $this->project_path( '/balance/topup' ), $body, true, $idempotency_key, false, $user_token, retryable: true, replay_deadline: $replay_deadline );
	}

	public function payment_request( string $payment_request_id, ?string $customer_token = null ): ApiResponse {
		return $this->request(
			'GET',
			$this->project_path( '/payment-requests/' . rawurlencode( $payment_request_id ) ),
			null,
			true,
			'',
			false,
			$customer_token
		);
	}

	public function cancel_payment_request( string $payment_request_id, string $customer_token, string $idempotency_key ): ApiResponse {
		return $this->request( 'POST', $this->project_path( '/payment-requests/' . rawurlencode( $payment_request_id ) . '/cancel' ), null, true, $idempotency_key, false, $customer_token, retryable: false );
	}

	public function verify_reconciliation_key_for_connection( string $project_id, string $api_key ): void {
		try {
			$this->request(
				'GET',
				$this->project_path_for( $project_id, '/payment-requests/' . wp_generate_uuid4() ),
				null,
				true,
				'',
				false,
				$api_key,
				reconciliation_probe: true
			);
		} catch ( ApiException $exception ) {
			if ( 404 === $exception->http_status() ) {
				return;
			}

			throw $exception;
		}
	}

	public function redirect_origin( string $project, ?string $key ): ApiResponse {
		return $this->request( 'GET', $this->project_path_for( $project, '/oauth/redirect-origin' ), null, true, '', false, $key );
	}

	public function propose_origin( string $project, ?string $key, string $host, string $operation, bool $replace_existing = false ): ApiResponse {
		$body = array( 'hostname' => $host );
		if ( $replace_existing ) {
			$body['replace_existing'] = true;
		}

		return $this->request( 'PUT', $this->project_path_for( $project, '/oauth/redirect-origin' ), $body, true, $operation, false, $key );
	}

	public function verify_origin( string $project, ?string $key, string $pending, string $operation ): ApiResponse {
		return $this->request( 'POST', $this->project_path_for( $project, '/oauth/redirect-origin/verify' ), array( 'pending_id' => $pending ), true, $operation, false, $key, timeout_seconds: 25, retryable: true );
	}

	public function public_customer_session(): ApiResponse {
		return $this->public_customer_session_for_connection( $this->options->project_id() );
	}

	public function public_customer_session_for_connection( string $project_id ): ApiResponse {
		return $this->request( 'GET', $this->project_path_for( $project_id, '/oauth/session' ), null, false );
	}

	public function customer_session( string $customer_token ): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/oauth/session' ), null, true, '', false, $customer_token );
	}

	public function logout_customer_session( string $customer_token ): ApiResponse {
		return $this->request( 'DELETE', $this->project_path( '/oauth/session' ), null, true, '', false, $customer_token );
	}

	public function oauth_init( string $platform, string $redirect_url ): ApiResponse {
		if ( ! in_array( $platform, array( 'discord', 'telegram' ), true ) ) {
			throw new ApiException( 'The login platform is invalid.', 'INVALID_LOGIN_PLATFORM' );
		}

		$path = add_query_arg(
			array( 'redirect_url' => rawurlencode( $redirect_url ) ),
			$this->project_path( '/oauth/' . $platform . '/init' )
		);

		return $this->request( 'GET', $path, null, false );
	}

	public function exchange_customer_token( string $exchange_key, string $origin, string $user_agent, bool $scoped ): ApiResponse {
		return $this->request(
			'POST',
			$scoped ? $this->project_path( '/oauth/exchange' ) : '/v2/oauth/exchange',
			array( 'key' => $exchange_key ),
			false,
			'',
			false,
			null,
			array(
				'Origin'     => $origin,
				'User-Agent' => $user_agent,
			),
			array( 'exchange_key' => '[redacted]' ),
			20
		);
	}

	/**
	 * @param array<string, mixed> $body Coupon validation body.
	 */
	public function validate_coupon( array $body, string $user_token ): ApiResponse {
		return $this->request( 'POST', $this->project_path( '/coupons/validate' ), $body, true, '', false, $user_token, retryable: true );
	}

	public function create_webhook( string $url ): ApiResponse {
		return $this->request(
			'POST',
			$this->project_path( '/integrations/webhooks' ),
			array( 'url' => $url ),
			true,
			wp_generate_uuid4()
		);
	}

	public function webhooks(): ApiResponse {
		return $this->request( 'GET', $this->project_path( '/integrations/webhooks' ), null, true );
	}

	public function delete_webhook( string $webhook_id ): ApiResponse {
		return $this->request(
			'DELETE',
			$this->project_path( '/integrations/webhooks/' . rawurlencode( $webhook_id ) ),
			null,
			true,
			wp_generate_uuid4(),
			true,
			retryable: true
		);
	}

	public function test_webhook( string $webhook_id ): ApiResponse {
		return $this->request(
			'POST',
			$this->project_path( '/integrations/webhooks/' . rawurlencode( $webhook_id ) . '/test' ),
			array( 'event' => 'webhook.test' ),
			true,
			wp_generate_uuid4(),
			retryable: true
		);
	}

	/**
	 * @param array<string, mixed> $body Redacted administrator support report.
	 */
	public function create_report( array $body ): ApiResponse {
		return $this->request( 'POST', $this->project_path( '/reports' ), $body, true, wp_generate_uuid4(), retryable: true );
	}

	/**
	 * @param array<string, mixed>|null $body Request body.
	 */
	private function request(
		string $method,
		string $path,
		?array $body,
		bool $authenticated,
		string $idempotency_key = '',
		bool $allow_empty_response = false,
		?string $bearer_override = null,
		array $header_overrides = array(),
		?array $diagnostic_body_override = null,
		?int $timeout_seconds = null,
		bool $reconciliation_probe = false,
		?bool $retryable = null,
		?int $replay_deadline = null
	): ApiResponse {
		$origins        = ApiConfiguration::origins();
		$origin_count   = count( $origins );
		$local_override = ApiConfiguration::has_local_override();
		$is_mutation    = '' !== $idempotency_key && 'GET' !== strtoupper( $method );
		$retry_budget   = $is_mutation ? self::MUTATION_RETRY_BUDGET_SECONDS : self::RETRY_BUDGET_SECONDS;
		$safe_to_retry  = $retryable ?? ( 'GET' === strtoupper( $method ) );
		$start_index    = $origin_count > 1 ? $this->preferred_origin_index( $origin_count ) : 0;
		$max_attempts   = ( $safe_to_retry && $origin_count > 1 ) ? self::MAX_SAFE_ATTEMPTS : 1;
		$base_headers   = array(
			'Accept'          => 'application/json',
			'Accept-Language' => $this->language(),
			'User-Agent'      => $this->user_agent(),
		);

		foreach ( array( 'Origin', 'User-Agent' ) as $header_name ) {
			if ( isset( $header_overrides[ $header_name ] ) && is_string( $header_overrides[ $header_name ] ) ) {
				$base_headers[ $header_name ] = $header_overrides[ $header_name ];
			}
		}

		$bearer = '';
		if ( $authenticated ) {
			$bearer = $bearer_override ?? $this->options->api_key( $this->protector );

			if ( '' === $bearer ) {
				throw new ApiException( 'The BotSubscription credential is not configured.', 'CREDENTIAL_NOT_CONFIGURED' );
			}
		}

		if ( '' !== $idempotency_key ) {
			if ( ! $this->is_uuid( $idempotency_key ) ) {
				throw new ApiException( 'The idempotency key is malformed.', 'INVALID_IDEMPOTENCY_KEY' );
			}

			$base_headers['Idempotency-Key'] = $idempotency_key;
		}

		$encoded_body = null;
		if ( null !== $body ) {
			$base_headers['Content-Type'] = 'application/json';
			$encoded_body                 = wp_json_encode( $body, JSON_UNESCAPED_SLASHES );

			if ( ! is_string( $encoded_body ) ) {
				throw new ApiException( 'The request could not be encoded.', 'REQUEST_ENCODING_FAILED' );
			}
		}

		$diagnostic_body = null === $diagnostic_body_override ? $body : $diagnostic_body_override;
		$overall_started = microtime( true );
		$last_exception  = null;
		$delayed_origins = array();

		try {
			for ( $attempt = 0; $attempt < $max_attempts; ++$attempt ) {
				$origin_index = ( $start_index + $attempt ) % $origin_count;
				if ( isset( $delayed_origins[ $origin_index ] ) ) {
					continue;
				}
				$url                     = ApiConfiguration::url_for_origin( $origins[ $origin_index ], $path );
				$request_id              = wp_generate_uuid4();
				$headers                 = $base_headers;
				$headers['X-Request-ID'] = $request_id;
				if ( $authenticated ) {
					$headers['Authorization'] = 'Bearer ' . $bearer;
				}

				$attempt_timeout = $this->attempt_timeout( $timeout_seconds, $max_attempts, $attempt, $overall_started, $is_mutation, $retry_budget );
				if ( null === $attempt_timeout && null !== $last_exception ) {
					if ( $origin_count > 1 ) {
						$this->remember_preferred_origin( ( $start_index + 1 ) % $origin_count );
					}
					throw $last_exception;
				}

				$args = array(
					'method'              => $method,
					'headers'             => $headers,
					'timeout'             => $attempt_timeout ?? PluginConfiguration::API_TIMEOUT_SECONDS,
					'redirection'         => 0,
					'reject_unsafe_urls'  => ! $local_override,
					'sslverify'           => true,
					'limit_response_size' => PluginConfiguration::MAX_RESPONSE_BYTES + 1,
				);

				if ( null !== $encoded_body ) {
					$args['body'] = $encoded_body;
				}

				$diagnostic_headers = $headers;
				if ( isset( $diagnostic_headers['Authorization'] ) ) {
					$diagnostic_headers['Authorization'] = '[redacted]';
				}

				// Session verification or an earlier gateway attempt can exhaust the recovery window.
				if ( null !== $replay_deadline ) {
					$remaining = $replay_deadline - time();
					if ( $remaining <= 0 ) {
						throw new ApiException( 'The payment recovery window has closed.', 'REPLAY_EXPIRED' );
					}
					$args['timeout'] = min( $args['timeout'], $remaining );
				}
				$request_started = microtime( true );
				add_action( 'http_api_curl', array( $this, 'configure_curl' ), 10, 3 );

				try {
					$response = $local_override ? wp_remote_request( $url, $args ) : wp_safe_remote_request( $url, $args );
				} finally {
					remove_action( 'http_api_curl', array( $this, 'configure_curl' ), 10 );
					unset( $headers['Authorization'], $args['headers']['Authorization'] );
				}

				if ( $response instanceof WP_Error ) {
					$diagnostic_code = $this->transport_diagnostic_code( $response );
					$this->traces->record(
						$method,
						$url,
						$request_id,
						$diagnostic_headers,
						$diagnostic_body,
						0,
						'',
						array(),
						$diagnostic_code,
						$this->elapsed_ms( $request_started ),
						$response->get_error_message()
					);
					$this->logger->debug(
						'api_transport_error',
						array(
							'method'          => $method,
							'path'            => $this->diagnostic_path( $path ),
							'request_id'      => $request_id,
							'error_code'      => sanitize_key( $response->get_error_code() ),
							'diagnostic_code' => $diagnostic_code,
						)
					);

					$last_exception = new ApiException( 'BotSubscription could not be reached.', 'UPSTREAM_UNAVAILABLE', 0, $request_id, null, $diagnostic_code );
					if ( $this->should_continue_failover( $attempt, $max_attempts, $origin_count, $overall_started, $retry_budget ) ) {
						continue;
					}
					if ( $origin_count > 1 ) {
						$this->remember_preferred_origin( ( $origin_index + 1 ) % $origin_count );
					}
					throw $last_exception;
				}

				$status           = wp_remote_retrieve_response_code( $response );
				$response_body    = wp_remote_retrieve_body( $response );
				$response_headers = array(
					'content-type' => wp_remote_retrieve_header( $response, 'content-type' ),
					'retry-after'  => wp_remote_retrieve_header( $response, 'retry-after' ),
				);
				$elapsed_ms       = $this->elapsed_ms( $request_started );

				if ( in_array( $status, self::RETRYABLE_HTTP_STATUSES, true ) ) {
					$decoded_retry       = json_decode( $response_body, true, 64 );
					$retry_payload       = is_array( $decoded_retry ) ? $decoded_retry : array();
					$upstream_request_id = $this->request_id( $retry_payload, $request_id );
					$result_code         = $this->error_code( $retry_payload );
					$this->traces->record( $method, $url, $upstream_request_id, $diagnostic_headers, $diagnostic_body, $status, $response_body, $response_headers, $result_code, $elapsed_ms );
					$this->logger->debug(
						'api_response',
						array(
							'method'     => $method,
							'path'       => $this->diagnostic_path( $path ),
							'status'     => $status,
							'request_id' => $upstream_request_id,
						)
					);

					$last_exception = new ApiException(
						$this->safe_error_message( $status ),
						$result_code,
						$status,
						$upstream_request_id,
						$this->retry_after( $response, $retry_payload )
					);
					// A gateway cooldown applies to this route. Other origins can still serve the request.
					if ( $last_exception->retry_after_seconds() > 0 ) {
						$delayed_origins[ $origin_index ] = true;
					}
					if ( count( $delayed_origins ) < $origin_count && $this->should_continue_failover( $attempt, $max_attempts, $origin_count, $overall_started, $retry_budget ) ) {
						continue;
					}
					if ( $origin_count > 1 ) {
						$this->remember_preferred_origin( ( $origin_index + 1 ) % $origin_count );
					}
					throw $last_exception;
				}

				if ( $origin_count > 1 && $origin_index !== $start_index ) {
					$this->remember_preferred_origin( $origin_index );
				}

				$header_delay = $status >= 400 ? $this->retry_after( $response, array() ) : null;
				if ( strlen( $response_body ) > PluginConfiguration::MAX_RESPONSE_BYTES ) {
					$this->traces->record( $method, $url, $request_id, $diagnostic_headers, $diagnostic_body, $status, $response_body, $response_headers, 'RESPONSE_TOO_LARGE', $elapsed_ms );
					throw new ApiException( 'BotSubscription returned an oversized response.', 'RESPONSE_TOO_LARGE', $status, $request_id, $header_delay );
				}

				if ( '' === $response_body && $allow_empty_response && $status >= 200 && $status < 300 ) {
					$this->traces->record( $method, $url, $request_id, $diagnostic_headers, $diagnostic_body, $status, '', $response_headers, 'OK', $elapsed_ms );
					return new ApiResponse( $status, $request_id, array() );
				}

				try {
					$decoded = json_decode( $response_body, true, 64, JSON_THROW_ON_ERROR );
				} catch ( JsonException ) {
					$this->traces->record( $method, $url, $request_id, $diagnostic_headers, $diagnostic_body, $status, $response_body, $response_headers, 'MALFORMED_RESPONSE', $elapsed_ms );
					throw new ApiException( 'BotSubscription returned malformed JSON.', 'MALFORMED_RESPONSE', $status, $request_id, $header_delay );
				}

				if ( ! is_array( $decoded ) ) {
					$this->traces->record( $method, $url, $request_id, $diagnostic_headers, $diagnostic_body, $status, $response_body, $response_headers, 'INVALID_RESPONSE_SHAPE', $elapsed_ms );
					throw new ApiException( 'BotSubscription returned an unexpected response.', 'INVALID_RESPONSE_SHAPE', $status, $request_id, $header_delay );
				}

				$upstream_request_id = $this->request_id( $decoded, $request_id );
				$upstream_failed     = $status < 200 || $status >= 300 || ( isset( $decoded['ok'] ) && false === $decoded['ok'] );
				$inconsistent        = isset( $decoded['code'] ) && is_numeric( $decoded['code'] ) && (int) $decoded['code'] !== $status;
				$result_code         = $upstream_failed ? $this->error_code( $decoded ) : ( $inconsistent ? 'INCONSISTENT_RESPONSE' : 'OK' );
				$trace_code          = $reconciliation_probe && 404 === $status ? 'PROBE_NOT_FOUND' : $result_code;
				$this->traces->record( $method, $url, $upstream_request_id, $diagnostic_headers, $diagnostic_body, $status, $response_body, $response_headers, $trace_code, $elapsed_ms );

				$this->logger->debug(
					'api_response',
					array(
						'method'     => $method,
						'path'       => $this->diagnostic_path( $path ),
						'status'     => $status,
						'request_id' => $upstream_request_id,
					)
				);

				if ( $upstream_failed ) {
					// Only these gateway startup failures are known to precede payment creation.
					if ( 400 === $status && 'BAD_REQUEST' === $result_code && 'POST' === $method
						&& ( str_ends_with( $path, '/payment-requests' ) || str_ends_with( $path, '/balance/topup' ) )
						&& in_array( $decoded['error']['message'] ?? null, array( 'Paystack secret key not found', 'fastspring_username is required' ), true ) ) {
						$result_code = 'PAYMENT_GATEWAY_UNAVAILABLE';
					}

					$reason           = $decoded['error']['reason'] ?? null;
					$current_hostname = '';
					if ( ! str_contains( $path, '/oauth/redirect-origin' ) || ! is_string( $reason ) || ! preg_match( '/^[a-z0-9_]{1,64}$/iD', $reason ) ) {
						$reason = '';
					} else {
						$reason = strtoupper( $reason );
						if ( 409 === $status && 'HOSTNAME_REPLACEMENT_REQUIRES_CONFIRMATION' === $reason ) {
							$candidate = $decoded['error']['details'][0]['current_hostname'] ?? null;
							if ( is_string( $candidate ) ) {
								$validated = WebsiteProof::hostname( 'https://' . $candidate );
								if ( '' !== $validated && strtolower( $candidate ) === $validated ) {
									$current_hostname = $validated;
								}
							}
						}
					}
					throw new ApiException(
						$this->safe_error_message( $status ),
						$result_code,
						$status,
						$upstream_request_id,
						$this->retry_after( $response, $decoded ),
						$reason,
						$current_hostname
					);
				}

				if ( $inconsistent ) {
					throw new ApiException( 'BotSubscription returned inconsistent response metadata.', 'INCONSISTENT_RESPONSE', $status, $upstream_request_id );
				}

				return new ApiResponse( $status, $upstream_request_id, $decoded );
			}
		} finally {
			$bearer          = '';
			$bearer_override = null;
		}

		throw $last_exception ?? new ApiException( 'BotSubscription could not be reached.', 'UPSTREAM_UNAVAILABLE' );
	}

	private function preferred_origin_index( int $origin_count ): int {
		$stored = get_transient( self::PREFERRED_ORIGIN_TRANSIENT );
		if ( is_numeric( $stored ) ) {
			$index = (int) $stored;
			if ( $index >= 0 && $index < $origin_count ) {
				return $index;
			}
		}

		return 0;
	}

	private function remember_preferred_origin( int $origin_index ): void {
		set_transient( self::PREFERRED_ORIGIN_TRANSIENT, $origin_index, self::PREFERRED_ORIGIN_TTL_SECONDS );
	}

	private function attempt_timeout( ?int $timeout_seconds, int $max_attempts, int $attempt, float $overall_started, bool $is_mutation, int $retry_budget ): ?int {
		if ( 1 === $max_attempts ) {
			return null === $timeout_seconds
				? PluginConfiguration::API_TIMEOUT_SECONDS
				: max( 1, min( 30, $timeout_seconds ) );
		}

		$default = $is_mutation ? self::MUTATION_ATTEMPT_TIMEOUT_SECONDS : self::RETRYABLE_ATTEMPT_TIMEOUT_SECONDS;
		$base    = null === $timeout_seconds
			? $default
			: max( 1, min( 30, $timeout_seconds ) );

		if ( 0 === $attempt ) {
			return $base;
		}

		$remaining = (int) floor( $retry_budget - ( microtime( true ) - $overall_started ) );
		if ( $remaining < 2 ) {
			return null;
		}

		return max( 2, min( $base, $remaining ) );
	}

	private function should_continue_failover( int $attempt, int $max_attempts, int $origin_count, float $overall_started, int $retry_budget ): bool {
		if ( $attempt + 1 >= $max_attempts ) {
			return false;
		}

		if ( ( microtime( true ) - $overall_started ) >= ( $retry_budget - 2 ) ) {
			return false;
		}

		// Pause briefly only after trying every configured route once; channel failover itself is immediate.
		if ( $attempt > 0 && 0 === ( ( $attempt + 1 ) % $origin_count ) ) {
			usleep( self::ROUND_BACKOFF_MICROSECONDS );
		}

		return true;
	}

	/**
	 * Set an explicit connection timeout for the WordPress cURL transport.
	 *
	 * @param resource|\CurlHandle $handle cURL handle.
	 * @param array<string, mixed>  $parsed_args WordPress HTTP arguments.
	 */
	public function configure_curl( mixed $handle, array $parsed_args, string $url ): void {
		if ( ApiConfiguration::is_allowed_url( $url ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The HTTP API exposes a separate connect timeout only on its transport handle.
			curl_setopt( $handle, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS );
		}
	}

	private function project_path( string $suffix ): string {
		return $this->project_path_for( $this->options->project_id(), $suffix );
	}

	private function project_path_for( string $project_id, string $suffix ): string {
		if ( ! $this->is_uuid( $project_id ) ) {
			throw new ApiException( 'The BotSubscription project is not configured.', 'PROJECT_NOT_CONFIGURED' );
		}

		return '/v2/projects/' . rawurlencode( $project_id ) . $suffix;
	}

	private function diagnostic_path( string $path ): string {
		$path = preg_replace(
			'/[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}/i',
			'{id}',
			$path
		) ?? '';
		$path = preg_replace( '#(/payment-requests/)[^/?]+#', '$1{id}', $path ) ?? '';
		$path = preg_replace( '#(/users/)[^/?]+(/entitlement)(?:\\?.*)?$#', '$1{id}$2', $path ) ?? '';
		$path = preg_replace( '#(/integrations/webhooks/)[^/?]+#', '$1{id}', $path ) ?? '';

		return substr( $path, 0, 256 );
	}

	private function transport_diagnostic_code( WP_Error $error ): string {
		$message = strtolower( $error->get_error_message() );

		if ( str_contains( $message, 'timed out' ) || str_contains( $message, 'timeout' ) ) {
			return 'UPSTREAM_TIMEOUT';
		}

		if ( str_contains( $message, 'resolve host' ) || str_contains( $message, 'name or service not known' ) || str_contains( $message, 'dns' ) ) {
			return 'UPSTREAM_DNS_FAILURE';
		}

		if ( str_contains( $message, 'certificate' ) || str_contains( $message, 'ssl' ) || str_contains( $message, 'tls' ) ) {
			return 'UPSTREAM_TLS_FAILURE';
		}

		if ( str_contains( $message, 'connection refused' ) || str_contains( $message, 'failed to connect' ) || str_contains( $message, "couldn't connect" ) ) {
			return 'UPSTREAM_CONNECTION_FAILED';
		}

		return 'UPSTREAM_UNAVAILABLE';
	}

	private function is_uuid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value );
	}

	private function language(): string {
		$locale = determine_locale();
		$parts  = preg_split( '/[_-]/', $locale );

		return strtolower( sanitize_key( (string) ( $parts[0] ?? 'en' ) ) );
	}

	private function user_agent(): string {
		return sprintf(
			'BotSubscription-Checkout/%s WordPress/%s',
			BOTSUBSCRIPTION_CHECKOUT_VERSION,
			get_bloginfo( 'version' )
		);
	}

	private function elapsed_ms( float $started_at ): int {
		return (int) round( max( 0, microtime( true ) - $started_at ) * 1000 );
	}

	/**
	 * @param array<string, mixed> $payload Decoded upstream payload.
	 */
	private function request_id( array $payload, string $fallback ): string {
		$value = $payload['request_id'] ?? $fallback;

		return is_string( $value ) && $this->is_uuid( $value ) ? $value : $fallback;
	}

	/**
	 * @param array<string, mixed> $payload Decoded upstream payload.
	 */
	private function error_code( array $payload ): string {
		$candidates = array(
			$payload['error']['error_code'] ?? null,
			$payload['errors'][0]['error_code'] ?? null,
			$payload['error_code'] ?? null,
		);

		foreach ( $candidates as $candidate ) {
			if ( is_string( $candidate ) && 1 === preg_match( '/^[A-Za-z0-9_.-]{1,64}$/', $candidate ) ) {
				return strtoupper( $candidate );
			}
		}

		return 'UPSTREAM_ERROR';
	}

	private function safe_error_message( int $status ): string {
		return match ( $status ) {
			401, 403 => 'The BotSubscription connection is not authorized.',
			404      => 'The requested BotSubscription resource was not found.',
			409      => 'BotSubscription is still processing this request.',
			422      => 'BotSubscription rejected the checkout details.',
			429      => 'BotSubscription is temporarily rate limited.',
			default  => $status >= 500
				? 'BotSubscription is temporarily unavailable.'
				: 'BotSubscription could not process the request.',
		};
	}

	/**
	 * @param array<string, mixed> $payload Decoded upstream payload.
	 */
	private function retry_after( array $response, array $payload ): ?int {
		$nested = $payload['error']['retry_after_seconds'] ?? null;

		if ( is_numeric( $nested ) ) {
			return max( 1, min( 3600, (int) $nested ) );
		}

		$header = wp_remote_retrieve_header( $response, 'retry-after' );

		if ( is_numeric( $header ) ) {
			return max( 1, min( 3600, (int) $header ) );
		}

		if ( is_string( $header ) && '' !== $header ) {
			$timestamp = strtotime( $header );

			if ( false !== $timestamp ) {
				return max( 1, min( 3600, $timestamp - time() ) );
			}
		}

		return null;
	}
}
