<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Checkout\CheckoutException;
use BotSubscription\Checkout\Checkout\StorefrontService;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ConnectionValidator {
	public function __construct(
		private readonly Client $client,
		private readonly StorefrontService $storefront
	) {
	}

	public function validate( string $project_id, string $api_key ): ConnectionResult {
		try {
			$this->client->ping();
		} catch ( RuntimeException $exception ) {
			return $this->failure( 'health', $exception );
		}

		try {
			$plans = $this->storefront->plans_for_connection( $project_id, $api_key );
		} catch ( RuntimeException $exception ) {
			return $this->failure( 'plans', $exception );
		}

		try {
			$merchant_accounts = $this->storefront->merchant_accounts_for_connection( $project_id, $api_key );
		} catch ( RuntimeException $exception ) {
			return $this->failure( 'merchant_accounts', $exception );
		}

		try {
			$this->client->verify_reconciliation_key_for_connection( $project_id, $api_key );
		} catch ( RuntimeException $exception ) {
			return $this->failure( 'reconciliation', $exception );
		}

		try {
			$response  = $this->client->public_customer_session_for_connection( $project_id );
			$data      = $response->data();
			$platforms = is_array( $data ) ? ( $data['allowed_platforms'] ?? null ) : null;
			if ( ! is_array( $data ) || false !== ( $data['authenticated'] ?? null )
				|| ! is_array( $platforms ) || 1 !== count( $platforms )
				|| ! in_array( $platforms[0] ?? null, array( 'discord', 'telegram' ), true ) ) {
				return ConnectionResult::failure( 'customer_login', 'INVALID_SESSION_RESPONSE', 502, $response->request_id() );
			}
		} catch ( RuntimeException $exception ) {
			return $this->failure( 'customer_login', $exception );
		}

		try {
			$environment = $this->storefront->payment_environment( $project_id, $api_key );
		} catch ( RuntimeException $exception ) {
			return $this->failure( 'environment', $exception );
		}

		$eligible      = $this->storefront->matching_accounts( $merchant_accounts, $environment );
		$without_chats = count( array_filter( array_column( $plans, 'empty_targets' ) ) );
		return ConnectionResult::success( count( $plans ), count( $eligible ), $environment, $without_chats );
	}

	private function failure( string $stage, RuntimeException $exception ): ConnectionResult {
		if ( $exception instanceof ApiException ) {
			return ConnectionResult::failure(
				$stage,
				'' !== $exception->diagnostic_code() ? $exception->diagnostic_code() : $exception->error_code(),
				$exception->http_status(),
				$exception->request_id()
			);
		}

		if ( $exception instanceof CheckoutException ) {
			return ConnectionResult::failure(
				$stage,
				$exception->error_code(),
				$exception->http_status(),
				$exception->request_id()
			);
		}

		return ConnectionResult::failure( $stage, 'LOCAL_CONFIGURATION_ERROR' );
	}
}
