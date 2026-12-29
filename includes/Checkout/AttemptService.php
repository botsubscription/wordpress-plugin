<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\ApiResponse;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\CustomerContext;
use BotSubscription\Checkout\Auth\CustomerSessionService;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Realtime\PollingPolicy;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Security\UrlPolicy;
use BotSubscription\Checkout\Storage\AttemptRepository;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\CheckoutTiming;
use BotSubscription\Checkout\Support\Logger;
use JsonException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AttemptService {
	public function __construct(
		private readonly AttemptRepository $attempts,
		private readonly StorefrontService $storefront,
		private readonly Client $client,
		private readonly OptionRepository $options,
		private readonly SecretProtector $protector,
		private readonly UrlPolicy $urls,
		private readonly Logger $logger,
		private readonly CustomerSessionService $auth,
		private readonly PaymentMethodService $payment_methods
	) {
	}

	/**
	 * @param array<string, mixed> $input Validated public input.
	 * @return array<string, mixed>|null
	 */
	public function lookup( array $input, string $session_hash, CustomerContext $customer, string $type ): ?array {
		$key    = $this->uuid( $input['idempotency_key'] ?? null, 'INVALID_IDEMPOTENCY_KEY' );
		$record = $this->attempts->find_by_idempotency_key( $key );
		if ( null === $record ) {
			return null;
		}
		$this->assert_owner( $record, $session_hash, $customer->customer_hash() );
		$this->assert_replay( $record, $input, $type );

		$completed = $this->recover_completed_purchase( $record );
		if ( null !== $completed ) {
			return $completed;
		}
		if ( Status::FAILED === $record['status'] && 'PURCHASE_IN_PROGRESS' === $record['last_error_code'] ) {
			throw new CheckoutException(
				'The earlier payment could not be verified. Check your payment or Memberships before trying again.',
				'PURCHASE_IN_PROGRESS',
				409
			);
		}

		// Status polling may replay an unresolved creation. Wait for the original writer instead.
		if ( empty( $record['upstream_id'] ) && ! Status::is_terminal( $record['status'] ) ) {
			return null;
		}
		return $this->public_view( $record );
	}

	/**
	 * @param array<string,mixed> $input Validated public input.
	 * @return array<string,mixed>
	 */
	public function create( array $input, string $session_hash, CustomerContext $customer, CheckoutTiming $timing ): array {
		$idempotency_key = $this->uuid( $input['idempotency_key'] ?? null, 'INVALID_IDEMPOTENCY_KEY' );
		$existing        = $this->attempts->find_by_idempotency_key( $idempotency_key );

		if ( null !== $existing ) {
			$this->assert_owner( $existing, $session_hash, $customer->customer_hash() );
			$this->assert_replay( $existing, $input );
			$completed = $this->recover_completed_purchase( $existing );
			if ( null !== $completed ) {
				return $completed;
			}
			if ( Status::FAILED === $existing['status'] && in_array( $existing['last_error_code'], array( 'DUPLICATE_ACTIVE_SUBSCRIPTION', 'DUPLICATE_ACTIVE_MEMBERSHIP', 'PURCHASE_IN_PROGRESS', 'RENEWAL_IN_PROGRESS' ), true ) ) {
				$conflict = new CheckoutException(
					'The existing plan or payment needs attention.',
					$existing['last_error_code'],
					409,
					attempt_id: $this->conflict_attempt_id( $existing, $existing['last_error_code'] )
				);
				return $this->open_purchase( $existing, $conflict->attempt_id(), $customer ) ?? throw $conflict;
			}
			return $this->public_view( $existing );
		}

		$catalog      = $this->storefront->bootstrap( $customer->token(), $customer->customer_hash(), $timing );
		$plan_id      = $this->uuid( $input['plan_id'] ?? null, 'INVALID_PLAN_ID' );
		$plan         = $this->storefront->require_plan( $catalog['plans'], $plan_id );
		$merchant_id  = $this->uuid( $input['merchant_account_id'] ?? null, 'INVALID_MERCHANT_ACCOUNT_ID' );
		$merchant     = $this->storefront->require_merchant_account( $catalog['merchant_accounts'], $merchant_id );
		$payment_type = $this->payment_type( $input['payment_type'] ?? null );
		if ( null !== $payment_type && 'razorpay' !== $merchant['provider'] ) {
			throw new CheckoutException( 'Payment link mode is only available for Razorpay.', 'PAYMENT_TYPE_NOT_SUPPORTED', 422 );
		}
		$method_id = isset( $input['payment_method_id'] ) && '' !== $input['payment_method_id'] ? $this->uuid( $input['payment_method_id'], 'PAYMENT_METHOD_INVALID' ) : null;
		if ( null !== $method_id ) {
			$this->payment_methods->require_usable( $customer, $method_id, $merchant_id );
		}

		if ( array() !== $plan['merchant_account_ids'] && ! in_array( $merchant_id, $plan['merchant_account_ids'], true ) ) {
			throw new CheckoutException( 'The selected payment option is not available for this plan.', 'MERCHANT_ACCOUNT_NOT_ALLOWED', 409 );
		}

		$attempt_id = wp_generate_uuid4();
		$body       = array(
			'plan_id'             => $plan_id,
			'merchant_account_id' => $merchant_id,
			'success_url'         => $this->urls->return_url( $attempt_id, 'success' ),
			'cancel_url'          => $this->urls->return_url( $attempt_id, 'cancelled' ),
		);
		if ( null !== $method_id ) {
			$body['payment_method_id'] = $method_id;
		}
		if ( null !== $payment_type ) {
			$body['payment_type'] = $payment_type;
		}

		$email        = $this->email( $input['email'] ?? null );
		$requirements = null === $method_id ? $this->storefront->requirements( $merchant ) : array(
			'email_required'        => false,
			'settlement_currencies' => null,
		);
		if ( $requirements['email_required'] && null === $email ) {
			throw new CheckoutException( 'Billing email is required.', 'INVALID_EMAIL', 422 );
		}

		if ( null !== $email ) {
			$body['email'] = $email;
		}

		$currency = $this->currency( $input['pay_currency'] ?? null );
		if ( null !== $requirements['settlement_currencies'] && ! in_array( $currency, $requirements['settlement_currencies'], true ) ) {
			throw new CheckoutException( 'Choose an enabled settlement currency.', 'CURRENCY_NOT_SUPPORTED', 422, options_rejected_before_submission: true );
		}

		if ( null !== $currency ) {
			$additional_currencies = in_array( $merchant['provider'], array( 'stripe', 'paypal' ), true ) ? $plan['additional_currencies'] : array();
			$allowed_currencies    = array_unique( array_merge( array( $plan['currency'] ), $additional_currencies ) );

			if ( null === $requirements['settlement_currencies'] && ! in_array( $currency, $allowed_currencies, true ) ) {
				throw new CheckoutException( 'The selected currency is not available for this plan.', 'CURRENCY_NOT_AVAILABLE', 422 );
			}

			if ( null === $requirements['settlement_currencies'] && array() !== $merchant['supported_currencies'] && ! in_array( $currency, $merchant['supported_currencies'], true ) ) {
				throw new CheckoutException( 'The selected payment option does not support this currency.', 'CURRENCY_NOT_SUPPORTED', 422 );
			}

			$body['pay_currency'] = $currency;
		}

		$network = $this->key( $input['pay_network'] ?? null );

		if ( null !== $network ) {
			if ( ! in_array( $network, $merchant['supported_networks'], true ) ) {
				throw new CheckoutException( 'The selected network is not available.', 'NETWORK_NOT_SUPPORTED', 422 );
			}

			$body['pay_network'] = $network;
		}

		$coupon_code = $this->coupon_code( $input['coupon_code'] ?? null );

		if ( null !== $coupon_code ) {
			$timing->start( 'coupon' );
			$body['coupon_id'] = $this->coupon_id( $coupon_code, $plan, $customer );
		}

		if ( array_key_exists( 'replace_attempt_id', $input ) ) {
			$timing->start( 'previous' );
			$prior = $this->check_previous_payment( $input, $session_hash, $customer, 'plan', $method_id );
			if ( null !== $prior ) {
				return $prior;
			}
		}

		return $this->persist_attempt( $body, $input, $session_hash, $customer, $attempt_id, $plan_id, $merchant, 'plan', $timing );
	}

	/**
	 * Recheck an earlier payment only after a rejected purchase. A replay may
	 * recover an identical order but cannot close a newer checkout.
	 *
	 * @param array<string, mixed> $record Rejected plan purchase.
	 * @return array<string, mixed>|null
	 */
	private function open_purchase( array $record, string $prior_id, CustomerContext $customer, bool $fresh = false ): ?array {
		if ( '' === $prior_id || ! empty( $record['replaces_attempt_id'] ) ) {
			return null;
		}
		$prior = $this->attempts->find( $prior_id );
		if ( null === $prior || 'plan' !== $prior['request_type'] || empty( $prior['upstream_id'] )
			|| $record['project_id'] !== $prior['project_id'] || $record['plan_id'] !== $prior['plan_id']
			|| $record['session_hash'] !== $prior['session_hash'] || $customer->customer_hash() !== $prior['customer_hash'] ) {
			return null;
		}

		if ( Status::COMPLETED === $prior['status'] ) {
			$this->remember_completed_purchase( $record, $prior_id );
			return $this->public_view( $prior );
		}
		if ( Status::is_terminal( $prior['status'] ) || 'MANUAL_RECONCILIATION_REQUIRED' === $prior['last_error_code']
			|| $prior_id !== $this->conflict_attempt_id( $record, 'PURCHASE_IN_PROGRESS' ) ) {
			return null;
		}

		try {
			$upstream_id = $this->uuid( $prior['upstream_id'], 'INVALID_PAYMENT_REQUEST_ID' );
			$response    = $this->client->payment_request( $upstream_id, $customer->token() );
			$resource    = $response->data();
			if ( ( $resource['payment_request_id'] ?? null ) !== $upstream_id || ! is_string( $resource['status'] ?? null )
				|| ( 'pending' !== $resource['status'] && 'authorized' !== $resource['status'] && ! Status::is_terminal( $resource['status'] ) ) ) {
				return null;
			}
			$view = $this->apply_response( $prior, $response, array( 'provider' => '' ) );
			if ( Status::COMPLETED === $view['status'] ) {
				$this->remember_completed_purchase( $record, $prior_id );
				return $view;
			}
			if ( 'pending' !== $resource['status'] || Status::ACTION_REQUIRED !== $view['status'] ) {
				return null;
			}
			// A concurrent poll can leave a stored redirect after this read withdrew it.
			if ( 'redirect' === $view['action']['type'] && 'paddle' !== ( $resource['provider'] ?? null )
				&& array_key_exists( 'payment_url', $resource ) && null === $resource['payment_url'] ) {
				return null;
			}
			if ( $fresh && 'stripe' === ( $resource['provider'] ?? null ) && 'redirect' === $view['action']['type']
				&& 'stripe' === ( $this->public_view( $prior )['action']['provider'] ?? null )
				&& Status::ACTION_REQUIRED === $prior['status'] && 'redirect' === $prior['action_type']
				&& true === apply_filters( 'botsubscription_checkout_hosted_actions', true ) ) {
				$closed = $this->close_pending_checkout( $prior, $customer );
				if ( Status::COMPLETED === ( $closed['status'] ?? null ) ) {
					$this->remember_completed_purchase( $record, $prior_id );
				}
				return $closed;
			}
		} catch ( ApiException | CheckoutException ) {
			return null;
		}

		// Never redirect to an older price, currency, coupon or payment method.
		$fingerprint = $prior['request_fingerprint'] ?? null;
		return is_string( $fingerprint ) && hash_equals( $fingerprint, (string) $record['request_fingerprint'] ) ? $view : null;
	}

	/**
	 * @param array<string, mixed> $input Validated public input.
	 * @return array<string, mixed>
	 */
	public function create_balance( array $input, string $session_hash, CustomerContext $customer, CheckoutTiming $timing ): array {
		$key      = $this->uuid( $input['idempotency_key'] ?? null, 'INVALID_IDEMPOTENCY_KEY' );
		$existing = $this->attempts->find_by_idempotency_key( $key );
		if ( null !== $existing ) {
			$this->assert_owner( $existing, $session_hash, $customer->customer_hash() );
			$this->assert_replay( $existing, $input, 'balance' );
			return $this->public_view( $existing );
		}
		$amount      = DecimalAmount::normalize( $input['amount'] ?? null );
		$save        = array_key_exists( 'save_payment_method', $input ) ? $input['save_payment_method'] : false;
		$merchant_id = $this->uuid( $input['merchant_account_id'] ?? null, 'INVALID_MERCHANT_ACCOUNT_ID' );
		if ( ! is_bool( $save ) ) {
			throw new CheckoutException( 'Choose whether to save the payment method.', 'INVALID_SAVE_CONSENT', 422 );
		}
		$catalog   = $this->storefront->bootstrap( $customer->token(), $customer->customer_hash(), $timing );
		$merchant  = $this->storefront->require_merchant_account( $catalog['merchant_accounts'], $merchant_id );
		$method_id = isset( $input['payment_method_id'] ) && '' !== $input['payment_method_id'] ? $this->uuid( $input['payment_method_id'], 'PAYMENT_METHOD_INVALID' ) : null;
		if ( null !== $method_id ) {
			$this->payment_methods->require_usable( $customer, $method_id, $merchant_id );
		}
		$requirements = null === $method_id ? $this->storefront->requirements( $merchant ) : array( 'settlement_currencies' => null );
		$currency     = $this->currency( $input['pay_currency'] ?? null );
		$network      = $this->key( $input['pay_network'] ?? null );
		if ( null !== $requirements['settlement_currencies'] && ! in_array( $currency, $requirements['settlement_currencies'], true ) ) {
			throw new CheckoutException( 'Choose an enabled settlement currency.', 'CURRENCY_NOT_SUPPORTED', 422, options_rejected_before_submission: true );
		}
		if ( null !== $currency && null === $requirements['settlement_currencies'] && array() !== $merchant['supported_currencies'] && ! in_array( $currency, $merchant['supported_currencies'], true ) ) {
			throw new CheckoutException( 'The selected payment option does not support this currency.', 'CURRENCY_NOT_SUPPORTED', 422, options_rejected_before_submission: true );
		}
		if ( null !== $network && ! in_array( $network, $merchant['supported_networks'], true ) ) {
			throw new CheckoutException( 'The selected network is not available.', 'NETWORK_NOT_SUPPORTED', 422, options_rejected_before_submission: true );
		}
		$attempt_id = wp_generate_uuid4();
		$body       = array(
			'amount'              => $amount,
			'merchant_account_id' => $merchant_id,
			'save_payment_method' => $save,
			'success_url'         => $this->urls->return_url( $attempt_id, 'success' ),
			'cancel_url'          => $this->urls->return_url( $attempt_id, 'cancelled' ),
		);
		foreach ( array(
			'payment_method_id' => $method_id,
			'pay_currency'      => $currency,
			'pay_network'       => $network,
		) as $field => $value ) {
			if ( null !== $value ) {
				$body[ $field ] = $value;
			}
		}
		if ( array_key_exists( 'expected_gross_amount', $input ) ) {
			$body['expected_gross_amount'] = DecimalAmount::normalize( $input['expected_gross_amount'], false );
		}
		if ( array_key_exists( 'replace_attempt_id', $input ) ) {
			$timing->start( 'previous' );
			$prior = $this->check_previous_payment( $input, $session_hash, $customer, 'balance', $method_id );
			if ( null !== $prior ) {
				return $prior;
			}
		}

		return $this->persist_attempt( $body, $input, $session_hash, $customer, $attempt_id, null, $merchant, 'balance', $timing );
	}

	/**
	 * @param array<string, mixed> $input Public checkout input.
	 * @return array<string, mixed>|null Existing result, or null if a new hosted request is safe to submit.
	 */
	private function check_previous_payment( array $input, string $session_hash, CustomerContext $customer, string $type, ?string $method_id ): ?array {
		$previous = $this->attempts->find( $this->uuid( $input['replace_attempt_id'], 'INVALID_ATTEMPT_ID' ) );
		if ( null === $previous ) {
			throw new CheckoutException( 'The checkout attempt was not found.', 'ATTEMPT_NOT_FOUND', 404 );
		}
		$this->assert_owner( $previous, $session_hash, $customer->customer_hash() );
		if ( null !== $method_id || $type !== $previous['request_type'] || empty( $previous['upstream_id'] ) ) {
			throw new CheckoutException( 'The checkout details do not match.', 'PAYMENT_RESUME_UNAVAILABLE', 409 );
		}
		if ( Status::is_terminal( (string) $previous['status'] ) ) {
			return $this->public_view( $previous );
		}
		$response  = $this->client->payment_request( $previous['upstream_id'], $customer->token() );
		$confirmed = $this->apply_response( $previous, $response, array( 'provider' => '' ) );
		if ( 'pending' !== ( $response->data()['status'] ?? null ) || 'paypal' !== ( $response->data()['provider'] ?? null )
			|| ( 'plan' === $type ? ! isset( $confirmed['replacement'] ) : empty( $confirmed['can_restart_topup'] ) ) ) {
			return $confirmed;
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $body Validated upstream request.
	 * @param array<string, mixed> $input Public input for replay comparison.
	 * @param array<string, mixed> $merchant Validated merchant account.
	 * @return array<string, mixed>
	 */
	private function persist_attempt( array $body, array $input, string $session_hash, CustomerContext $customer, string $attempt_id, ?string $plan_id, array $merchant, string $request_type, CheckoutTiming $timing ): array {
		$timing->start( 'save' );
		$idempotency_key = $this->uuid( $input['idempotency_key'] ?? null, 'INVALID_IDEMPOTENCY_KEY' );
		$merchant_id     = (string) $body['merchant_account_id'];
		$now             = gmdate( 'Y-m-d H:i:s' );
		$expires         = gmdate( 'Y-m-d H:i:s', time() + ( $this->attempt_retention_days() * DAY_IN_SECONDS ) );
		$encoded_body    = wp_json_encode( $body, JSON_UNESCAPED_SLASHES );

		if ( ! is_string( $encoded_body ) ) {
			throw new CheckoutException( 'The checkout attempt could not be encoded.', 'ATTEMPT_ENCODING_FAILED', 500 );
		}

		$request_payload = $this->protector->encrypt( $encoded_body );
		$record          = array(
			'attempt_id'          => $attempt_id,
			'session_hash'        => $session_hash,
			'customer_hash'       => $customer->customer_hash(),
			'idempotency_key'     => $idempotency_key,
			'project_id'          => $this->options->project_id(),
			'plan_id'             => $plan_id,
			'request_type'        => $request_type,
			'merchant_account_id' => $merchant_id,
			'upstream_id'         => null,
			'status'              => Status::SUBMITTING,
			'action_type'         => 'none',
			'action_payload'      => null,
			'request_payload'     => $request_payload,
			'last_error_code'     => null,
			'poll_count'          => 0,
			'next_poll_at'        => null,
			'created_at'          => $now,
			'updated_at'          => $now,
			'expires_at'          => $expires,
			'request_fingerprint' => $this->request_fingerprint( $input, $request_type ),
			'replaces_attempt_id' => $input['replace_attempt_id'] ?? null,
		);

		try {
			$this->attempts->create( $record );
		} catch ( RuntimeException $exception ) {
			$existing = $this->attempts->find_by_idempotency_key( $idempotency_key );

			if ( null === $existing ) {
				throw new CheckoutException( 'The checkout attempt could not be started.', 'ATTEMPT_STORAGE_FAILED', 500 );
			}

			$this->assert_owner( $existing, $session_hash, $customer->customer_hash() );
			$this->assert_replay( $existing, $input, $request_type );
			return $this->public_view( $existing );
		}

		$scheduled = wp_schedule_single_event(
			time() + PluginConfiguration::REQUEST_PAYLOAD_TTL_SECONDS,
			PluginConfiguration::EXPIRE_REQUEST_HOOK,
			array( $attempt_id ),
			true
		);

		if ( false === $scheduled || is_wp_error( $scheduled ) ) {
			$this->logger->debug( 'request_payload_expiry_schedule_failed', array( 'attempt_id' => $attempt_id ) );
		}

		// A checkout opened in another tab during creation must never become a cancellation target.
		$prior_id = 'plan' === $request_type && ! isset( $input['replace_attempt_id'] )
			? $this->conflict_attempt_id( $record, 'PURCHASE_IN_PROGRESS' )
			: '';
		$timing->start( 'payment' );
		try {
			$response = 'balance' === $request_type
				? $this->client->create_balance_topup( $body, $idempotency_key, $customer->token() )
				: $this->client->create_payment_request( $body, $idempotency_key, $customer->token() );
			$timing->start( 'result' );
			return $this->apply_response( $record, $response, $merchant );
		} catch ( ApiException $exception ) {
			if ( '' === $prior_id || 409 !== $exception->http_status() || 'PURCHASE_IN_PROGRESS' !== $exception->error_code() ) {
				$hosted_plan = 'plan' === $request_type && ! isset( $body['payment_method_id'] ) && ! isset( $input['replace_attempt_id'] );
				return $this->handle_creation_error( $record, $exception, initial_hosted_plan: $hosted_plan );
			}
			$prior = $this->open_purchase( $record, $prior_id, $customer, true );
			if ( Status::CANCELLED !== ( $prior['status'] ?? null ) ) {
				return $this->handle_creation_error( $record, $exception, $prior );
			}
		}

		// Retry the same submission once. Polling, replay and a second refusal cannot start another cancellation.
		try {
			$response = $this->client->create_payment_request( $body, $idempotency_key, $customer->token() );
			$timing->start( 'result' );
			return $this->apply_response( $record, $response, $merchant );
		} catch ( ApiException $exception ) {
			return $this->handle_creation_error( $record, $exception );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function status( string $attempt_id, string $session_hash, CustomerContext $customer, bool $manual = false ): array {
		$attempt_id = $this->uuid( $attempt_id, 'INVALID_ATTEMPT_ID' );
		$record     = $this->attempts->find( $attempt_id );

		if ( null === $record ) {
			throw new CheckoutException( 'The checkout attempt was not found.', 'ATTEMPT_NOT_FOUND', 404 );
		}

		$this->assert_owner( $record, $session_hash, $customer->customer_hash() );

		if ( Status::is_terminal( (string) $record['status'] ) ) {
			return $this->public_view( $record );
		}

		if ( '' === (string) ( $record['upstream_id'] ?? '' ) ) {
			return $this->replay_creation( $record, $customer );
		}

		$early_read = $manual && empty( $record['last_error_code'] );
		if ( ! $early_read && $this->poll_wait( $record ) > 0 ) {
			return $this->public_view( $record );
		}

		try {
			$response = $this->client->payment_request( (string) $record['upstream_id'], $customer->token() );
			$merchant = array( 'provider' => '' );

			return $this->apply_response( $record, $response, $merchant );
		} catch ( ApiException $exception ) {
			// A payment 401 can also mean the customer does not own it. Only a session check can distinguish revocation.
			$status = $exception->http_status();
			if ( 401 === $status ) {
				$this->auth->require_context( $session_hash );
			}
			if ( in_array( $status, array( 401, 403, 404 ), true ) ) {
				throw new CheckoutException( 'The checkout attempt was not found.', 'ATTEMPT_NOT_FOUND', 404 );
			}
			if ( ! $this->is_retryable_payment_error( $exception ) ) {
				throw $exception;
			}

			$poll_count = (int) $record['poll_count'] + 1;
			$this->attempts->update(
				$attempt_id,
				array(
					'poll_count'      => $poll_count,
					'next_poll_at'    => $this->next_poll_at( $poll_count, $exception->retry_after_seconds() ),
					'last_error_code' => $this->bounded_code( $exception->error_code() ),
					'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
				),
				expected: $record
			);

			$latest = $this->attempts->find( $attempt_id );
			if ( null !== $latest ) {
				return $this->public_view( $latest );
			}
			$view          = $this->public_view( $record );
			$view['stale'] = true;

			return $view;
		}
	}

	/**
	 * @param array<string, mixed> $prior Customer-owned unpaid Stripe checkout.
	 * @return array<string, mixed>|null
	 */
	private function close_pending_checkout( array $prior, CustomerContext $customer ): ?array {
		$upstream_id = $prior['upstream_id'];
		try {
			$response = $this->client->cancel_payment_request( $upstream_id, $customer->token(), $prior['attempt_id'] );
		} catch ( ApiException $exception ) {
			if ( 409 !== $exception->http_status() || 'CONFLICT' !== $exception->error_code() ) {
				throw $exception;
			}
			// A refused cancellation may be a concurrent capture. It never authorizes another purchase.
			$response = $this->client->payment_request( $upstream_id, $customer->token() );
			$view     = $this->apply_response( $prior, $response, array( 'provider' => '' ) );
			return Status::COMPLETED === $view['status'] ? $view : null;
		}

		$resource = $response->data();
		if ( 200 !== $response->status() || ( $resource['payment_request_id'] ?? null ) !== $upstream_id
			|| ! in_array( $resource['status'] ?? null, array( 'cancelled', 'completed' ), true ) ) {
			return null;
		}
		return $this->apply_response( $prior, $response, array( 'provider' => '' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	public function reconcile_upstream_id( string $upstream_id ): array {
		$record = $this->attempts->find_by_upstream_id( $upstream_id );

		if ( null === $record || $this->options->project_id() !== $record['project_id'] ) {
			throw new CheckoutException( 'No local checkout attempt matches this payment request.', 'ATTEMPT_NOT_FOUND', 404 );
		}

		$response = $this->client->payment_request( $upstream_id );

		return $this->apply_response( $record, $response, array( 'provider' => '' ) );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function latest_active( string $session_hash, string $customer_hash, ?string $type = null ): ?array {
		$record = $this->attempts->find_latest_active( $session_hash, $customer_hash, $this->options->project_id(), $type );

		return null === $record ? null : $this->public_view( $record );
	}

	public function expire_request_payload( string $attempt_id ): void {
		try {
			$attempt_id = $this->uuid( $attempt_id, 'INVALID_ATTEMPT_ID' );
		} catch ( CheckoutException ) {
			return;
		}

		$record = $this->attempts->find( $attempt_id );

		if ( null === $record || empty( $record['request_payload'] ) ) {
			return;
		}

		if ( ! empty( $record['upstream_id'] ) || Status::is_terminal( (string) $record['status'] ) ) {
			try {
				$this->attempts->update(
					$attempt_id,
					array(
						'request_payload' => null,
						'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
					)
				);
			} catch ( RuntimeException ) {
				$this->logger->debug( 'request_payload_expiry_failed', array( 'attempt_id' => $attempt_id ) );
			}

			return;
		}

		$created_at = strtotime( (string) $record['created_at'] . ' UTC' );
		$remaining  = false === $created_at
			? 0
			: PluginConfiguration::REQUEST_PAYLOAD_TTL_SECONDS - ( time() - $created_at );

		if ( $remaining > 0 ) {
			$scheduled = wp_schedule_single_event(
				time() + $remaining,
				PluginConfiguration::EXPIRE_REQUEST_HOOK,
				array( $attempt_id ),
				true
			);

			if ( false === $scheduled || is_wp_error( $scheduled ) ) {
				$this->logger->debug( 'request_payload_expiry_schedule_failed', array( 'attempt_id' => $attempt_id ) );
			}

			return;
		}

		try {
			$this->mark_manual_reconciliation( $record );
		} catch ( RuntimeException ) {
			$this->logger->debug( 'request_payload_expiry_failed', array( 'attempt_id' => $attempt_id ) );
		}
	}

	/**
	 * @param array<string, mixed> $record Local record.
	 * @return array<string, mixed>
	 */
	public function reconcile_record( array $record ): array {
		if ( Status::is_terminal( (string) $record['status'] ) ) {
			return $this->public_view( $record );
		}

		$upstream_id = (string) ( $record['upstream_id'] ?? '' );

		if ( '' !== $upstream_id ) {
			return $this->apply_response(
				$record,
				$this->client->payment_request( $upstream_id ),
				array( 'provider' => '' )
			);
		}

		return $this->replay_creation( $record, null );
	}

	/**
	 * @param array<string, mixed> $record Unresolved creation with no upstream ID.
	 * @return array<string, mixed>
	 */
	private function replay_creation( array $record, ?CustomerContext $customer ): array {
		$created_at = strtotime( (string) $record['created_at'] . ' UTC' );
		$deadline   = false === $created_at ? 0 : $created_at + PluginConfiguration::REQUEST_PAYLOAD_TTL_SECONDS;
		if ( time() >= $deadline ) {
			return $this->public_view( $this->mark_manual_reconciliation( $record ) );
		}
		if ( $this->poll_wait( $record ) > 0 ) {
			return $this->public_view( $record );
		}

		if ( empty( $record['request_payload'] ) || ! is_string( $record['request_payload'] ) ) {
			throw new CheckoutException( 'The checkout attempt cannot be replayed safely.', 'ATTEMPT_RECOVERY_UNAVAILABLE', 503 );
		}

		try {
			$body = json_decode( $this->protector->decrypt( $record['request_payload'] ), true, 32, JSON_THROW_ON_ERROR );
		} catch ( JsonException | RuntimeException ) {
			throw new CheckoutException( 'The checkout attempt cannot be replayed safely.', 'ATTEMPT_RECOVERY_UNAVAILABLE', 503 );
		}

		if ( ! is_array( $body ) ) {
			throw new CheckoutException( 'The checkout attempt cannot be replayed safely.', 'ATTEMPT_RECOVERY_UNAVAILABLE', 503 );
		}

		$customer ??= $this->auth->require_context( (string) $record['session_hash'] );
		$this->assert_customer( $record, $customer->customer_hash() );

		try {
			$response = 'balance' === ( $record['request_type'] ?? 'plan' )
				? $this->client->create_balance_topup( $body, (string) $record['idempotency_key'], $customer->token(), $deadline )
				: $this->client->create_payment_request( $body, (string) $record['idempotency_key'], $customer->token(), $deadline );
			return $this->apply_response( $record, $response, array( 'provider' => '' ) );
		} catch ( ApiException $exception ) {
			if ( 0 === $exception->http_status() && 'REPLAY_EXPIRED' === $exception->error_code() ) {
				return $this->public_view( $this->mark_manual_reconciliation( $record ) );
			}
			// A denied replay says nothing about the outcome of the original request.
			if ( 401 === $exception->http_status() ) {
				$this->auth->invalidate( (string) $record['session_hash'] );
				throw new CheckoutException( 'Sign in again.', 'AUTHENTICATION_REQUIRED', 401 );
			}
			if ( 403 === $exception->http_status() ) {
				throw $exception;
			}
			return $this->handle_creation_error( $record, $exception );
		}
	}

	/**
	 * @param array<string, mixed> $record Local record.
	 * @param array<string, mixed> $merchant Normalized merchant account.
	 * @return array<string, mixed>
	 */
	private function apply_response( array $record, ApiResponse $response, array $merchant ): array {
		$resource = $response->data();

		if ( ! is_array( $resource ) ) {
			throw new CheckoutException( 'BotSubscription returned an invalid checkout response.', 'INVALID_CHECKOUT_RESPONSE', 502 );
		}

		$upstream_id = $this->identifier( $resource['payment_request_id'] ?? ( $resource['id'] ?? null ) );

		if ( null === $upstream_id ) {
			throw new CheckoutException( 'BotSubscription omitted the payment request identifier.', 'MISSING_PAYMENT_REQUEST_ID', 502 );
		}

		$existing_upstream_id = $this->identifier( $record['upstream_id'] ?? null );

		if ( null !== $existing_upstream_id && ! hash_equals( $existing_upstream_id, $upstream_id ) ) {
			throw new CheckoutException( 'BotSubscription returned a different payment request.', 'PAYMENT_REQUEST_MISMATCH', 502 );
		}

		$this->assert_response_identifier( $resource, 'project_id', (string) $record['project_id'] );
		$this->assert_response_plan( $resource, $record );
		$this->assert_response_identifier( $resource, 'merchant_account_id', (string) $record['merchant_account_id'] );
		if ( 'balance' === ( $record['request_type'] ?? 'plan' ) ) {
			if ( 'balance' !== ( $resource['request_type'] ?? null )
				|| ! is_string( $resource['amount'] ?? null )
				|| strlen( $resource['amount'] ) > 128
				|| 1 !== preg_match( '/^[0-9]+(?:\.[0-9]{1,18})?$/', $resource['amount'] )
				|| ! is_string( $resource['currency'] ?? null )
				|| 1 !== preg_match( '/^[A-Z0-9]{3,9}$/', $resource['currency'] )
				|| ! in_array( $resource['status'] ?? null, array( 'pending', 'authorized', 'completed', 'failed', 'cancelled', 'expired' ), true ) ) {
				throw new CheckoutException( 'BotSubscription returned an invalid top-up response.', 'INVALID_CHECKOUT_RESPONSE', 502 );
			}
		} elseif ( 'balance' === ( $resource['request_type'] ?? null ) ) {
			throw new CheckoutException( 'BotSubscription returned a different checkout type.', 'CHECKOUT_RESOURCE_MISMATCH', 502 );
		}

		$collision = $this->attempts->find_by_upstream_id( $upstream_id );

		if ( null !== $collision && ! hash_equals( (string) $collision['attempt_id'], (string) $record['attempt_id'] ) ) {
			throw new CheckoutException( 'BotSubscription returned a payment request already owned by another attempt.', 'PAYMENT_REQUEST_CONFLICT', 502 );
		}

		$upstream = is_string( $resource['status'] ?? null ) ? strtolower( $resource['status'] ) : '';
		if ( null !== $existing_upstream_id && ! in_array( $upstream, array( 'pending', 'authorized', 'completed', 'failed', 'cancelled', 'expired' ), true ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The HTTP status and request ID are exception metadata, outside the message.
			throw new ApiException( 'BotSubscription returned an invalid payment status.', 'INVALID_RESPONSE_SHAPE', $response->status(), $response->request_id() );
		}
		$pending_read = null !== $existing_upstream_id && 'pending' === $upstream;
		$action       = $this->action( $resource, $merchant, (string) $record['merchant_account_id'], (string) $record['attempt_id'] );
		// Pending status reads omit the hosted URL supplied at creation.
		if ( $pending_read
			&& 'none' === $action['type'] && ! array_key_exists( 'payment_url', $resource )
			&& 'redirect' === ( $record['action_type'] ?? null ) && Status::ACTION_REQUIRED === $record['status'] ) {
			$stored = $this->public_view( $record )['action'];
			if ( 'redirect' === $stored['type'] && ! empty( $stored['provider'] )
				&& ( $resource['provider'] ?? null ) === $stored['provider']
				&& is_string( $stored['url'] ?? null ) && null !== $this->urls->external_https( $stored['url'] ) ) {
				$action = $stored;
			}
		}

		$new_status = Status::from_upstream( $upstream, 'none' !== $action['type'] );
		$old_status = (string) $record['status'];

		if ( ! Status::can_transition( $old_status, $new_status ) ) {
			$new_status = $old_status;
		}

		$poll_count     = (int) $record['poll_count'] + 1;
		$encoded_action = wp_json_encode( $action, JSON_UNESCAPED_SLASHES );

		if ( ! is_string( $encoded_action ) ) {
			throw new CheckoutException( 'The checkout action could not be encoded.', 'ACTION_ENCODING_FAILED', 500 );
		}

		$payload = 'none' === $action['type'] || Status::is_terminal( $new_status )
			? null
			: $this->protector->encrypt( $encoded_action );

		// Neither a pending read nor a cached creation may restore a link cleared by authorization.
		$applied = $this->attempts->update(
			(string) $record['attempt_id'],
			array(
				'upstream_id'     => $upstream_id,
				'status'          => $new_status,
				'action_type'     => Status::is_terminal( $new_status ) ? 'none' : $action['type'],
				'action_payload'  => $payload,
				'request_payload' => null,
				'last_error_code' => null,
				'poll_count'      => $poll_count,
				'next_poll_at'    => Status::is_terminal( $new_status ) ? null : $this->next_poll_at( $poll_count ),
				'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			unresolved_only: null === $existing_upstream_id && ! Status::is_terminal( $new_status ),
			expected: $pending_read ? $record : null
		);
		$this->clear_request_expiry( (string) $record['attempt_id'] );

		$updated = $this->attempts->find( (string) $record['attempt_id'] );

		if ( null === $updated ) {
			throw new CheckoutException( 'The checkout attempt could not be recovered.', 'ATTEMPT_STORAGE_FAILED', 500 );
		}

		$view = $this->public_view( $updated );
		if ( $pending_read && ! $applied ) {
			unset( $view['replacement'], $view['can_restart_topup'] );
			return $view;
		}
		if ( $pending_read
			&& 'paypal' === ( $resource['provider'] ?? null ) && 'plan' === $view['request_type']
			&& Status::PENDING === $view['status'] && 'none' === $view['action']['type'] ) {
			$view['replacement'] = array(
				'plan_id'             => $updated['plan_id'],
				'merchant_account_id' => $updated['merchant_account_id'],
			);
		}
		return $view;
	}

	private function is_retryable_payment_error( ApiException $exception ): bool {
		$status = $exception->http_status();
		return in_array( $status, array( 0, 408, 429 ), true ) || $status >= 500
			|| ( $status >= 200 && $status < 300
				&& in_array( $exception->error_code(), array( 'MALFORMED_RESPONSE', 'RESPONSE_TOO_LARGE', 'INVALID_RESPONSE_SHAPE', 'INCONSISTENT_RESPONSE' ), true ) );
	}

	/**
	 * @param array<string, mixed>      $record Local record.
	 * @param array<string, mixed>|null $existing_purchase Earlier payment confirmed by the service.
	 * @return array<string, mixed>
	 */
	private function handle_creation_error( array $record, ApiException $exception, ?array $existing_purchase = null, bool $initial_hosted_plan = false ): array {
		$error_code = 401 === $exception->http_status() ? 'AUTHENTICATION_REQUIRED' : $exception->error_code();
		$retryable  = $this->is_retryable_payment_error( $exception )
			|| ( in_array( $exception->error_code(), array( 'SUBSCRIPTION_IN_PROGRESS', 'IDEMPOTENCY_KEY_IN_PROGRESS' ), true ) && 409 === $exception->http_status() );

		$status     = $retryable ? Status::PENDING : Status::FAILED;
		$poll_count = (int) $record['poll_count'] + ( $retryable ? 1 : 0 );

		$this->attempts->update(
			(string) $record['attempt_id'],
			array(
				'status'          => $status,
				'last_error_code' => $this->bounded_code( $error_code ),
				'poll_count'      => $poll_count,
				'next_poll_at'    => $retryable ? $this->next_poll_at( $poll_count, $exception->retry_after_seconds() ) : null,
				'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			unresolved_only: true
		);

		if ( ! $retryable ) {
			$this->clear_request_expiry( (string) $record['attempt_id'] );
		}

		if ( null !== $existing_purchase ) {
			return $existing_purchase;
		}

		if ( 'AUTHENTICATION_REQUIRED' === $error_code ) {
			$this->auth->invalidate( (string) $record['session_hash'] );
		}

		$updated = $this->attempts->find( (string) $record['attempt_id'] ) ?? $record;

		if ( ! empty( $updated['upstream_id'] ) && ! in_array( $exception->http_status(), array( 401, 403 ), true ) && 'AUTHENTICATION_REQUIRED' !== $error_code ) {
			return $this->public_view( $updated );
		}

		if ( $retryable ) {
			$view          = $this->public_view( $updated );
			$view['stale'] = true;
			return $view;
		}

		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The REST controller maps the exception to a customer-safe message and typed response fields.
		throw new CheckoutException(
			$exception->getMessage(),
			$error_code,
			$this->public_status( $exception->http_status() ),
			$exception->retry_after_seconds(),
			$exception->request_id(),
			$this->conflict_attempt_id( $record, $error_code ),
			hosted_plan_rejected: $initial_hosted_plan
				&& in_array( $exception->http_status(), array( 400, 422 ), true )
				&& ! in_array( $error_code, array( 'MALFORMED_RESPONSE', 'RESPONSE_TOO_LARGE', 'INVALID_RESPONSE_SHAPE' ), true )
				&& ! in_array( $error_code, array( 'IDEMPOTENCY_CONFLICT', 'REPLAY_UNVERIFIABLE', 'PURCHASE_IN_PROGRESS' ), true )
				&& Status::FAILED === $updated['status']
				&& empty( $updated['upstream_id'] )
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * @param array<string, mixed> $record Rejected payment request.
	 */
	private function conflict_attempt_id( array $record, string $code ): string {
		if ( 'PURCHASE_IN_PROGRESS' !== $code || 'plan' !== $record['request_type'] || empty( $record['plan_id'] ) ) {
			return '';
		}
		$prior = $this->attempts->find_latest_active( $record['session_hash'], $record['customer_hash'], $this->options->project_id(), 'plan', $record['plan_id'] );
		return null === $prior ? '' : $prior['attempt_id'];
	}

	/**
	 * @param array<string, mixed> $record Rejected or submitting checkout.
	 */
	private function remember_completed_purchase( array $record, string $prior_id ): void {
		$prior = $this->attempts->find( $prior_id );
		if ( null === $prior || ! $this->completed_purchase_matches( $record, $prior ) ) {
			return;
		}

		set_transient(
			PluginConfiguration::COMPLETED_RECOVERY_TRANSIENT_PREFIX . (string) $record['attempt_id'],
			array(
				'attempt_id'           => (string) $record['attempt_id'],
				'completed_attempt_id' => (string) $prior['attempt_id'],
			),
			PluginConfiguration::COMPLETED_RECOVERY_TTL_SECONDS
		);
	}

	/** @param array<string, mixed> $record Rejected checkout. */
	private function recover_completed_purchase( array $record ): ?array {
		$link = get_transient( PluginConfiguration::COMPLETED_RECOVERY_TRANSIENT_PREFIX . (string) $record['attempt_id'] );
		if ( ! is_array( $link )
			|| (string) ( $link['attempt_id'] ?? '' ) !== (string) $record['attempt_id']
			|| ! wp_is_uuid( (string) ( $link['completed_attempt_id'] ?? '' ) ) ) {
			return null;
		}

		$prior = $this->attempts->find( (string) $link['completed_attempt_id'] );
		if ( null === $prior || ! $this->completed_purchase_matches( $record, $prior ) ) {
			return null;
		}

		return $this->public_view( $prior );
	}

	/**
	 * @param array<string, mixed> $record Rejected checkout.
	 * @param array<string, mixed> $prior  Confirmed checkout.
	 */
	private function completed_purchase_matches( array $record, array $prior ): bool {
		return 'plan' === (string) ( $record['request_type'] ?? '' )
			&& empty( $record['replaces_attempt_id'] )
			&& empty( $record['upstream_id'] )
			&& Status::COMPLETED === (string) ( $prior['status'] ?? '' )
			&& ! empty( $prior['upstream_id'] )
			&& (string) $record['project_id'] === (string) $prior['project_id']
			&& (string) $record['plan_id'] === (string) $prior['plan_id']
			&& (string) $record['session_hash'] === (string) $prior['session_hash']
			&& (string) $record['customer_hash'] === (string) $prior['customer_hash']
			&& $this->attempt_is_unexpired( $record )
			&& $this->attempt_is_unexpired( $prior );
	}

	/** @param array<string, mixed> $record Checkout record. */
	private function attempt_is_unexpired( array $record ): bool {
		$expires_at = strtotime( (string) ( $record['expires_at'] ?? '' ) . ' UTC' );

		return false !== $expires_at && $expires_at > time();
	}

	/**
	 * @param array<string, mixed> $payment_request Upstream payment request.
	 * @param array<string, mixed> $merchant Normalized merchant account.
	 * @return array<string, mixed>
	 */
	private function action( array $payment_request, array $merchant, string $merchant_id, string $attempt_id ): array {
		$status = isset( $payment_request['status'] ) && is_string( $payment_request['status'] ) ? strtolower( $payment_request['status'] ) : 'pending';

		if ( in_array( $status, array( 'completed', 'failed', 'cancelled', 'expired' ), true ) ) {
			return array( 'type' => 'none' );
		}

		$provider = $this->key( $payment_request['provider'] ?? ( $merchant['provider'] ?? null ) );

		if ( 'authorized' === $status ) {
			return array( 'type' => 'none' );
		}

		if ( 'paddle' === $provider ) {
			$transaction = $this->identifier( $payment_request['provider_payment_id'] ?? ( $payment_request['_ptxn'] ?? null ) );

			if ( null !== $transaction ) {
				$url = add_query_arg(
					array(
						'_ptxn'      => rawurlencode( $transaction ),
						'successUrl' => rawurlencode( $this->urls->return_url( $attempt_id, 'success' ) ),
					),
					ApiConfiguration::url( '/v2/paddle-checkout/' . rawurlencode( $this->options->project_id() ) . '/' . rawurlencode( $merchant_id ) )
				);

				return array(
					'type'     => 'redirect',
					'url'      => $url,
					'provider' => 'paddle',
				);
			}
		}

		if ( isset( $payment_request['payment_url'] ) && is_string( $payment_request['payment_url'] ) ) {
			$url = $this->urls->external_https( $payment_request['payment_url'] );

			if ( null === $url ) {
				throw new CheckoutException( 'BotSubscription returned an unsafe payment URL.', 'UNSAFE_PAYMENT_URL', 502 );
			}

			return array(
				'type'     => 'redirect',
				'url'      => $url,
				'provider' => $provider,
			);
		}

		$payment_data = isset( $payment_request['payment_request_data'] ) && is_array( $payment_request['payment_request_data'] )
			? $payment_request['payment_request_data']
			: $payment_request;
		$address      = $this->printable( $payment_data['pay_address'] ?? null, 256 );
		$qr           = $this->qr( $payment_data['qr_code'] ?? null );

		if ( null !== $address || null !== $qr ) {
			return array(
				'type'          => 'crypto',
				'pay_address'   => $address,
				'qr_code'       => $qr,
				'crypto_amount' => $this->printable( $payment_data['crypto_amount'] ?? null, 80 ),
				'currency'      => $this->key( $payment_data['crypto_currency'] ?? null ),
				'network'       => $this->key( $payment_data['network'] ?? null ),
				'expires_at'    => $this->iso_time( $payment_data['expire_at'] ?? null ),
				'display_hint'  => $this->key( $payment_data['display_hint'] ?? null ),
			);
		}

		return array( 'type' => 'none' );
	}

	private function coupon_id( string $code, array $plan, CustomerContext $customer ): string {
		$response = $this->client->validate_coupon(
			array(
				'code'     => $code,
				'amount'   => $plan['price'],
				'currency' => $plan['currency'],
				'plan_id'  => $plan['id'],
			),
			$customer->token()
		);
		$data     = $response->data();

		if ( ! is_array( $data ) || true !== ( $data['eligible'] ?? false ) ) {
			throw new CheckoutException( 'This coupon cannot be applied to the selected plan.', 'COUPON_NOT_APPLICABLE', 422 );
		}

		return $this->uuid( $data['coupon_id'] ?? null, 'INVALID_COUPON_RESPONSE' );
	}

	/**
	 * @param array<string, mixed> $record Local record.
	 * @return array<string, mixed>
	 */
	private function public_view( array $record ): array {
		$action                = array( 'type' => 'none' );
		$manual_reconciliation = 'MANUAL_RECONCILIATION_REQUIRED' === (string) ( $record['last_error_code'] ?? '' );

		if ( ! empty( $record['action_payload'] ) && ! Status::is_terminal( (string) $record['status'] ) ) {
			try {
				$decoded = json_decode( $this->protector->decrypt( (string) $record['action_payload'] ), true, 32, JSON_THROW_ON_ERROR );

				if ( is_array( $decoded ) && isset( $decoded['type'] ) && is_string( $decoded['type'] ) ) {
					$action = $decoded;
				}
			} catch ( JsonException | RuntimeException ) {
				$action = array( 'type' => 'none' );
			}
		}

		$view = array(
			'attempt_id'      => (string) $record['attempt_id'],
			'request_type'    => (string) ( $record['request_type'] ?? 'plan' ),
			'plan_id'         => empty( $record['plan_id'] ) ? null : (string) $record['plan_id'],
			'status'          => (string) $record['status'],
			'action'          => $action,
			'last_error_code' => $record['last_error_code'] ? (string) $record['last_error_code'] : null,
			'updated_at'      => $this->mysql_to_iso( (string) $record['updated_at'] ),
			'expires_at'      => $this->mysql_to_iso( (string) $record['expires_at'] ),
			'poll_after'      => Status::is_terminal( (string) $record['status'] ) || $manual_reconciliation
				? null
				: min( HOUR_IN_SECONDS, max( 1, $this->poll_wait( $record ) ?? PollingPolicy::next_delay( (int) $record['poll_count'] ) ) ),
			'stale'           => ! Status::is_terminal( (string) $record['status'] ) && ! empty( $record['last_error_code'] ) && ! empty( $record['next_poll_at'] ),
		);
		// Catalog identifiers let the browser label the payment from its own bootstrap data.
		$view['merchant_account_id'] = empty( $record['merchant_account_id'] ) ? null : (string) $record['merchant_account_id'];

		if ( ! $manual_reconciliation
			&& Status::ACTION_REQUIRED === $view['status'] && 'redirect' === $action['type']
			&& 'paypal' === ( $action['provider'] ?? null ) && ! empty( $record['upstream_id'] ) ) {
			if ( 'balance' === $view['request_type'] ) {
				$view['can_restart_topup'] = true;
			} else {
				$view['replacement'] = array(
					'plan_id'             => $record['plan_id'],
					'merchant_account_id' => $record['merchant_account_id'],
				);
			}
		}
		return $view;
	}

	/**
	 * A browser session outlives logins and project changes, so it never proves ownership alone.
	 *
	 * @param array<string, mixed> $record Local record.
	 */
	private function assert_owner( array $record, string $session_hash, string $customer_hash ): void {
		$stored = isset( $record['session_hash'] ) && is_string( $record['session_hash'] ) ? $record['session_hash'] : '';

		if ( $this->options->project_id() !== $record['project_id'] || 64 !== strlen( $stored ) || ! hash_equals( $stored, $session_hash ) ) {
			throw new CheckoutException( 'The checkout attempt was not found.', 'ATTEMPT_NOT_FOUND', 404 );
		}

		$this->assert_customer( $record, $customer_hash );
	}

	/**
	 * @param array<string, mixed> $record Local record.
	 */
	private function assert_customer( array $record, string $customer_hash ): void {
		$stored = isset( $record['customer_hash'] ) && is_string( $record['customer_hash'] ) ? $record['customer_hash'] : '';

		if ( 64 !== strlen( $stored ) || ! hash_equals( $stored, $customer_hash ) ) {
			throw new CheckoutException( 'The checkout attempt belongs to a different customer.', 'ATTEMPT_NOT_FOUND', 404 );
		}
	}

	/**
	 * @param array<string, mixed> $record Local record.
	 */
	private function poll_wait( array $record ): ?int {
		if ( empty( $record['next_poll_at'] ) ) {
			return null;
		}

		$timestamp = strtotime( (string) $record['next_poll_at'] . ' UTC' );

		return false === $timestamp ? null : $timestamp - time();
	}

	private function next_poll_at( int $poll_count, ?int $upstream_delay = null ): string {
		$delay               = PollingPolicy::next_delay( $poll_count );
		$jitter_basis_points = random_int( -1000, 1000 );
		$wait                = max( $upstream_delay ?? 0, PollingPolicy::with_jitter( $delay, $jitter_basis_points ) );

		return gmdate( 'Y-m-d H:i:s', time() + $wait );
	}

	private function uuid( mixed $value, string $error_code ): string {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The caller supplies a constant validation code.
			throw new CheckoutException( 'A checkout identifier is invalid.', $error_code, 422 );
		}

		return strtolower( $value );
	}

	private function identifier( mixed $value ): ?string {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 191 || 1 === preg_match( '/[\x00-\x20\x7f]/', $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $payment_request Upstream payment request.
	 */
	private function assert_response_identifier( array $payment_request, string $field, string $expected ): void {
		if ( ! array_key_exists( $field, $payment_request ) ) {
			return;
		}

		$actual = $this->identifier( $payment_request[ $field ] );

		if ( null === $actual || ! hash_equals( $expected, $actual ) ) {
			throw new CheckoutException( 'BotSubscription returned a checkout resource outside this attempt.', 'CHECKOUT_RESOURCE_MISMATCH', 502 );
		}
	}

	/**
	 * @param array<string, mixed> $input Public checkout input.
	 */
	private function request_fingerprint( array $input, string $request_type = 'plan' ): string {
		if ( 'balance' === $request_type ) {
			$save = array_key_exists( 'save_payment_method', $input ) ? $input['save_payment_method'] : false;
			if ( ! is_bool( $save ) ) {
				throw new CheckoutException( 'Choose whether to save the payment method.', 'INVALID_SAVE_CONSENT', 422 );
			}
			$canonical = array(
				'amount'                => DecimalAmount::normalize( $input['amount'] ?? null ),
				'merchant_account_id'   => $this->uuid( $input['merchant_account_id'] ?? null, 'INVALID_MERCHANT_ACCOUNT_ID' ),
				'save_payment_method'   => $save,
				'payment_method_id'     => isset( $input['payment_method_id'] ) && '' !== $input['payment_method_id'] ? $this->uuid( $input['payment_method_id'], 'PAYMENT_METHOD_INVALID' ) : null,
				'pay_currency'          => $this->currency( $input['pay_currency'] ?? null ),
				'pay_network'           => $this->key( $input['pay_network'] ?? null ),
				'expected_gross_amount' => array_key_exists( 'expected_gross_amount', $input ) ? DecimalAmount::normalize( $input['expected_gross_amount'], false ) : null,
			);
			if ( array_key_exists( 'replace_attempt_id', $input ) ) {
				$canonical['replace_attempt_id'] = $this->uuid( $input['replace_attempt_id'], 'INVALID_ATTEMPT_ID' );
			}
			return hash_hmac( 'sha256', 'balance-input-v1|' . wp_json_encode( $canonical, JSON_THROW_ON_ERROR ), wp_salt( 'auth' ) );
		}
		$canonical = array(
			'plan_id'             => $this->uuid( $input['plan_id'] ?? null, 'INVALID_PLAN_ID' ),
			'merchant_account_id' => $this->uuid( $input['merchant_account_id'] ?? null, 'INVALID_MERCHANT_ACCOUNT_ID' ),
			'email'               => $this->email( $input['email'] ?? null ),
			'pay_currency'        => $this->currency( $input['pay_currency'] ?? null ),
			'pay_network'         => $this->key( $input['pay_network'] ?? null ),
			'coupon_code'         => $this->coupon_code( $input['coupon_code'] ?? null ),
		);
		// Optional keys are added only when present so hosted-checkout fingerprints stay stable.
		if ( array_key_exists( 'replace_attempt_id', $input ) ) {
			$canonical['replace_attempt_id'] = $this->uuid( $input['replace_attempt_id'], 'INVALID_ATTEMPT_ID' );
		}
		if ( isset( $input['payment_method_id'] ) && '' !== $input['payment_method_id'] ) {
			$canonical['payment_method_id'] = $this->uuid( $input['payment_method_id'], 'PAYMENT_METHOD_INVALID' );
		}
		$payment_type = $this->payment_type( $input['payment_type'] ?? null );
		if ( null !== $payment_type ) {
			$canonical['payment_type'] = $payment_type;
		}
		return hash_hmac( 'sha256', 'checkout-input-v1|' . wp_json_encode( $canonical, JSON_THROW_ON_ERROR ), wp_salt( 'auth' ) );
	}

	private function payment_type( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || ! in_array( $value, array( 'standard', 'upi' ), true ) ) {
			throw new CheckoutException( 'Choose a valid payment link mode.', 'INVALID_PAYMENT_TYPE', 422 );
		}
		return $value;
	}

	/**
	 * @param array<string, mixed> $record Customer-owned attempt.
	 * @param array<string, mixed> $input Public checkout input.
	 */
	private function assert_replay( array $record, array $input, string $request_type = 'plan' ): void {
		if ( ( $record['request_type'] ?? 'plan' ) !== $request_type ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The attempt ID identifies the original payment for recovery.
			throw new CheckoutException( 'Checkout details differ from the original attempt.', 'IDEMPOTENCY_CONFLICT', 409, null, '', (string) $record['attempt_id'] );
		}
		$fingerprint = $record['request_fingerprint'] ?? null;
		if ( ! is_string( $fingerprint ) || '' === $fingerprint ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The attempt ID identifies the original payment for recovery.
			throw new CheckoutException( 'This checkout must be recovered through its existing status.', 'REPLAY_UNVERIFIABLE', 409, null, '', (string) $record['attempt_id'] );
		}
		if ( ! hash_equals( $fingerprint, $this->request_fingerprint( $input, $request_type ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The attempt ID identifies the original payment for recovery.
			throw new CheckoutException( 'Checkout details differ from the original attempt.', 'IDEMPOTENCY_CONFLICT', 409, null, '', (string) $record['attempt_id'] );
		}
	}

	/**
	 * @param array<string, mixed> $response_data Upstream payment resource.
	 * @param array<string, mixed> $record Local attempt.
	 */
	private function assert_response_plan( array $response_data, array $record ): void {
		if ( 'balance' === ( $record['request_type'] ?? 'plan' ) ) {
			if ( isset( $response_data['plan_id'] ) ) {
				throw new CheckoutException( 'BotSubscription returned a plan for a wallet top-up.', 'CHECKOUT_RESOURCE_MISMATCH', 502 );
			}
			return;
		}
		$this->assert_response_identifier( $response_data, 'plan_id', (string) $record['plan_id'] );
	}

	private function email( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( ! is_string( $value ) || strlen( $value ) > 254 ) {
			throw new CheckoutException( 'Enter a valid email address.', 'INVALID_EMAIL', 422 );
		}

		$email = sanitize_email( $value );

		if ( '' === $email || ! is_email( $email ) ) {
			throw new CheckoutException( 'Enter a valid email address.', 'INVALID_EMAIL', 422 );
		}

		return $email;
	}

	private function currency( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( ! is_string( $value ) ) {
			throw new CheckoutException( 'The selected currency is invalid.', 'INVALID_CURRENCY', 422 );
		}

		$value = strtoupper( $value );

		if ( 1 !== preg_match( '/^[A-Z0-9]{3,20}$/D', $value ) ) {
			throw new CheckoutException( 'The selected currency is invalid.', 'INVALID_CURRENCY', 422 );
		}

		return $value;
	}

	private function key( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( ! is_string( $value ) ) {
			throw new CheckoutException( 'A checkout option is invalid.', 'INVALID_CHECKOUT_OPTION', 422 );
		}

		$value = strtolower( $value );

		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $value ) ) {
			throw new CheckoutException( 'A checkout option is invalid.', 'INVALID_CHECKOUT_OPTION', 422 );
		}

		return $value;
	}

	private function coupon_code( mixed $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( ! is_string( $value ) ) {
			throw new CheckoutException( 'The coupon code is invalid.', 'INVALID_COUPON_CODE', 422 );
		}

		$value = strtoupper( trim( $value ) );

		if ( 1 !== preg_match( '/^[A-Z0-9_-]{3,64}$/', $value ) ) {
			throw new CheckoutException( 'The coupon code is invalid.', 'INVALID_COUPON_CODE', 422 );
		}

		return $value;
	}

	private function printable( mixed $value, int $max_length ): ?string {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > $max_length || 1 === preg_match( '/[\x00-\x1f\x7f]/', $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * @return array<string, string|null>|null
	 */
	private function qr( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}

		$image_url = isset( $value['image_url'] ) && is_string( $value['image_url'] )
			? $this->urls->external_https( $value['image_url'] )
			: null;
		$data      = $this->printable( $value['data'] ?? null, 4096 );

		if ( null === $image_url && null === $data ) {
			return null;
		}

		return array(
			'image_url'  => $image_url,
			'data'       => $data,
			'type'       => $this->key( $value['type'] ?? null ),
			'expires_at' => $this->iso_time( $value['expires_at'] ?? null ),
		);
	}

	private function iso_time( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$timestamp = strtotime( $value );

		return false === $timestamp ? null : gmdate( 'c', $timestamp );
	}

	private function mysql_to_iso( string $value ): string {
		$timestamp = strtotime( $value . ' UTC' );

		return false === $timestamp ? gmdate( 'c' ) : gmdate( 'c', $timestamp );
	}

	private function bounded_code( string $code ): string {
		$code = strtoupper( preg_replace( '/[^A-Za-z0-9_.-]/', '', $code ) ?? '' );

		return '' !== $code ? substr( $code, 0, 64 ) : 'UNKNOWN_ERROR';
	}

	private function public_status( int $upstream_status ): int {
		return in_array( $upstream_status, array( 400, 401, 403, 404, 409, 422, 429 ), true ) ? $upstream_status : 502;
	}

	/**
	 * @param array<string, mixed> $record Local record.
	 * @return array<string, mixed>
	 */
	private function mark_manual_reconciliation( array $record ): array {
		$attempt_id = (string) $record['attempt_id'];

		$this->attempts->update(
			$attempt_id,
			array(
				'status'          => Status::PENDING,
				'action_type'     => 'none',
				'action_payload'  => null,
				'request_payload' => null,
				'last_error_code' => 'MANUAL_RECONCILIATION_REQUIRED',
				'next_poll_at'    => null,
				'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			unresolved_only: true
		);

		$this->clear_request_expiry( $attempt_id );

		return $this->attempts->find( $attempt_id ) ?? array_merge(
			$record,
			array(
				'status'          => Status::PENDING,
				'action_type'     => 'none',
				'action_payload'  => null,
				'request_payload' => null,
				'last_error_code' => 'MANUAL_RECONCILIATION_REQUIRED',
				'next_poll_at'    => null,
				'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	private function clear_request_expiry( string $attempt_id ): void {
		wp_clear_scheduled_hook( PluginConfiguration::EXPIRE_REQUEST_HOOK, array( $attempt_id ) );
	}

	private function attempt_retention_days(): int {
		$value = (int) $this->options->all()['attempt_retention_days'];

		return max( 4, min( 30, $value ) );
	}
}
