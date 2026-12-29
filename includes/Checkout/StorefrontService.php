<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\ApiResponse;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Support\CheckoutTiming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StorefrontService {
	private const CACHE_KEY = 'botsubscription_checkout_storefront';
	private const CACHE_TTL = 60;

	public function __construct( private readonly Client $client ) {
	}

	/**
	 * @return array{plans: list<array<string, mixed>>, merchant_accounts: list<array<string, mixed>>, auth_restricted_total: int}
	 */
	public function bootstrap( string $customer_token = '', string $customer_hash = '', ?CheckoutTiming $timing = null ): array {
		$timing?->start( 'catalog' );
		$catalog = $this->catalog( $customer_token, $customer_hash );
		$timing?->start( 'environment' );
		// A mode change must take effect even while the catalog is cached.
		$catalog['merchant_accounts'] = $this->matching_accounts( $catalog['merchant_accounts'], $this->payment_environment() );
		$timing?->start( 'options' );
		return $catalog;
	}

	public function payment_environment( ?string $project_id = null, ?string $api_key = null ): string {
		$response = $this->client->payment_environment( $project_id, $api_key );
		$data     = $response->data();
		$mode     = is_array( $data ) ? ( $data['environment'] ?? null ) : null;
		if ( ! in_array( $mode, array( 'sandbox', 'production' ), true ) ) {
			CheckoutException::reject_response( $response, 'Invalid payment environment.', 'INVALID_PAYMENT_ENVIRONMENT' );
		}
		return $mode;
	}

	/**
	 * @param list<array<string, mixed>> $accounts Normalized merchant accounts.
	 * @return list<array<string, mixed>>
	 */
	public function matching_accounts( array $accounts, string $environment ): array {
		return array_values( array_filter( $accounts, static fn( array $account ): bool => ( $account['environment'] ?? null ) === $environment ) );
	}

	/** @return array{plans: list<array<string, mixed>>, merchant_accounts: list<array<string, mixed>>, auth_restricted_total: int} */
	private function catalog( string $customer_token, string $customer_hash ): array {
		if ( ( '' !== $customer_token && 1 !== preg_match( '/^[a-f0-9]{64}$/', $customer_hash ) )
			|| ( '' === $customer_token && '' !== $customer_hash ) ) {
			throw new CheckoutException( 'The customer catalog identity is unavailable.', 'CUSTOMER_CONTEXT_INVALID', 401 );
		}

		$cache_key = $this->cache_key( $customer_hash );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached )
			&& isset( $cached['plans'], $cached['merchant_accounts'], $cached['auth_restricted_total'] )
			&& is_array( $cached['plans'] )
			&& is_array( $cached['merchant_accounts'] )
		) {
			return $cached;
		}

		list($plans, $auth_restricted_total) = $this->load_plans( null, null, $customer_token );
		$data                                = array(
			'plans'                 => $plans,
			'merchant_accounts'     => $this->load_merchant_accounts(),
			'auth_restricted_total' => $auth_restricted_total,
		);

		set_transient( $cache_key, $data, self::CACHE_TTL );

		return $data;
	}

	/** @return list<array<string, mixed>> */
	public function customer_plans( string $customer_token, string $customer_hash ): array {
		return $this->catalog( $customer_token, $customer_hash )['plans'];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function plans(): array {
		return $this->bootstrap()['plans'];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function plans_for_connection( string $project_id, string $api_key ): array {
		return $this->load_plans( $project_id, $api_key )[0];
	}

	/**
	 * @return array{0: list<array<string, mixed>>, 1: int}
	 */
	private function load_plans( ?string $project_id = null, ?string $api_key = null, string $customer_token = '' ): array {
		$offset                = 0;
		$limit                 = 100;
		$all                   = array();
		$iterations            = 0;
		$total                 = null;
		$auth_restricted_total = 0;

		do {
			if ( '' !== $customer_token ) {
				$response = $this->client->plans_for_customer( $customer_token, $limit, $offset );
			} else {
				$response = null === $project_id || null === $api_key
					? $this->client->plans( $limit, $offset )
					: $this->client->plans_for_connection( $project_id, $api_key, $limit, $offset );
			}

			try {
				$page  = $this->extract_list( $response );
				$total = $this->extract_total( $response, $offset + count( $page ) );

				if ( 0 === $offset ) {
					$payload               = $response->payload();
					$value                 = $payload['auth_restricted_total'] ?? ( $payload['data']['auth_restricted_total'] ?? 0 );
					$auth_restricted_total = is_numeric( $value ) ? max( 0, (int) $value ) : 0;
				}

				foreach ( $page as $item ) {
					$plan = $this->normalize_plan( $item );
					if ( null !== $api_key ) {
						$plan['empty_targets'] = array() === ( $item['plan_targets'] ?? null );
					}
					$all[] = $plan;
				}
			} catch ( CheckoutException $exception ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the API request ID when propagating the validation failure.
				throw $this->with_request_id( $exception, $response );
			}

			$offset += count( $page );
			++$iterations;
		} while ( count( $page ) === $limit && $offset < $total && $iterations < 10 );

		if ( $offset < $total ) {
			CheckoutException::reject_response( $response, 'The plan catalog is too large to load safely.', 'CATALOG_LIMIT_EXCEEDED' );
		}

		return array( $all, $auth_restricted_total );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function merchant_accounts(): array {
		return $this->bootstrap()['merchant_accounts'];
	}

	/**
	 * @param array<string, mixed> $merchant Catalog payment option.
	 * @return array{email_required: bool, settlement_currencies: list<string>|null}
	 */
	public function requirements( array $merchant ): array {
		$response = $this->client->merchant_requirements( $merchant['id'] );
		$data     = $response->data();
		try {
			if ( ! is_array( $data ) || ( $data['merchant_account_id'] ?? null ) !== $merchant['id'] || $this->key( $data['provider'] ?? null ) !== $merchant['provider'] || ( array_key_exists( 'active', $data ) && true !== $data['active'] ) ) {
				throw new CheckoutException( 'Payment requirements are unavailable.', 'REQUIREMENTS_UNAVAILABLE', 503 );
			}
			return MerchantRequirements::project( $data );
		} catch ( CheckoutException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the API request ID when propagating the validation failure.
			throw $this->with_request_id( $exception, $response );
		}
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function merchant_accounts_for_connection( string $project_id, string $api_key ): array {
		return $this->load_merchant_accounts( $project_id, $api_key );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function load_merchant_accounts( ?string $project_id = null, ?string $api_key = null ): array {
		$response = null === $project_id || null === $api_key
			? $this->client->merchant_accounts()
			: $this->client->merchant_accounts_for_connection( $project_id, $api_key );
		try {
			$items = $this->extract_merchant_accounts( $response );
			$all   = array();
			$seen  = array();

			foreach ( $items as $item ) {
				$normalized = $this->normalize_merchant_account( $item );

				if ( null !== $normalized ) {
					if ( isset( $seen[ $normalized['id'] ] ) ) {
						throw new CheckoutException( 'BotSubscription returned a duplicate payment option.', 'INVALID_MERCHANT_ACCOUNTS_RESPONSE', 502 );
					}

					$seen[ $normalized['id'] ] = true;
					$all[]                     = $normalized;
				}
			}
		} catch ( CheckoutException $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Preserve the API request ID when propagating the validation failure.
			throw $this->with_request_id( $exception, $response );
		}

		return $all;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function extract_merchant_accounts( ApiResponse $response ): array {
		$data = $response->data();

		if ( ! is_array( $data ) || ( array() !== $data && array_is_list( $data ) ) ) {
			throw new CheckoutException( 'BotSubscription returned an invalid merchant accounts response.', 'INVALID_MERCHANT_ACCOUNTS_RESPONSE', 502 );
		}

		$accounts = array();

		foreach ( $data as $provider_name => $provider ) {
			$provider_key = $this->key( $provider_name );

			if ( null === $provider_key || ! is_array( $provider ) ) {
				throw new CheckoutException( 'BotSubscription returned an invalid merchant account provider.', 'INVALID_MERCHANT_ACCOUNTS_RESPONSE', 502 );
			}

			$installed = $provider['installed_merchant_accounts'] ?? null;
			foreach ( array( 'supports_standalone_setup', 'supports_saved_payment_methods' ) as $capability ) {
				if ( array_key_exists( $capability, $provider ) && ! is_bool( $provider[ $capability ] ) ) {
					throw new CheckoutException( 'BotSubscription returned an invalid payment capability.', 'INVALID_MERCHANT_ACCOUNTS_RESPONSE', 502 );
				}
			}

			if ( ! is_array( $installed ) || ! array_is_list( $installed ) || array() === $installed ) {
				throw new CheckoutException( 'BotSubscription returned an invalid installed merchant account list.', 'INVALID_MERCHANT_ACCOUNTS_RESPONSE', 502 );
			}

			foreach ( $this->array_items( $installed, 'merchant accounts' ) as $account ) {
				$account_provider = $this->key( $account['provider'] ?? null );

				if ( null === $account_provider || ! hash_equals( $provider_key, $account_provider ) ) {
					throw new CheckoutException( 'BotSubscription returned a payment option under the wrong provider.', 'INVALID_MERCHANT_ACCOUNT_ITEM', 502 );
				}

				$account['supports_standalone_setup'] = true === ( $provider['supports_standalone_setup'] ?? $provider['supports_saved_payment_methods'] ?? false );
				$accounts[]                           = $account;
			}
		}

		return $accounts;
	}

	private function with_request_id( CheckoutException $exception, ApiResponse $response ): CheckoutException {
		return new CheckoutException(
			$exception->getMessage(),
			$exception->error_code(),
			$exception->http_status(),
			$exception->retry_after_seconds(),
			$response->request_id()
		);
	}

	/**
	 * @param list<array<string, mixed>> $plans Normalized plans.
	 * @return array<string, mixed>
	 */
	public function require_plan( array $plans, string $plan_id ): array {
		foreach ( $plans as $plan ) {
			if ( $plan['id'] === $plan_id ) {
				return $plan;
			}
		}

		throw new CheckoutException( 'The selected plan is no longer available.', 'PLAN_NOT_AVAILABLE', 409 );
	}

	/**
	 * @param list<array<string, mixed>> $accounts Normalized merchant accounts.
	 * @return array<string, mixed>
	 */
	public function require_merchant_account( array $accounts, string $merchant_account_id ): array {
		foreach ( $accounts as $account ) {
			if ( $account['id'] === $merchant_account_id ) {
				return $account;
			}
		}

		throw new CheckoutException( 'The selected payment option is no longer available.', 'MERCHANT_ACCOUNT_NOT_AVAILABLE', 409 );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function extract_list( ApiResponse $response ): array {
		$data = $response->data();

		if ( is_array( $data ) && array_is_list( $data ) ) {
			return $this->array_items( $data, 'plans' );
		}

		if ( is_array( $data ) ) {
			foreach ( array( 'data', 'items', 'accounts' ) as $key ) {
				if ( isset( $data[ $key ] ) && is_array( $data[ $key ] ) && array_is_list( $data[ $key ] ) ) {
					return $this->array_items( $data[ $key ], 'plans' );
				}
			}
		}

		throw new CheckoutException( 'BotSubscription returned an invalid plans response.', 'INVALID_PLANS_RESPONSE', 502 );
	}

	/**
	 * @param list<mixed> $items Items to validate.
	 * @return list<array<string, mixed>>
	 */
	private function array_items( array $items, string $resource_label ): array {
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				if ( 'plans' === $resource_label ) {
					throw new CheckoutException( 'BotSubscription returned an invalid plans item.', 'INVALID_PLANS_ITEM', 502 );
				}
				throw new CheckoutException( 'BotSubscription returned an invalid merchant accounts item.', 'INVALID_MERCHANT_ACCOUNTS_ITEM', 502 );
			}
		}

		/** @var list<array<string, mixed>> $items */
		return $items;
	}

	private function extract_total( ApiResponse $response, int $minimum ): int {
		$payload = $response->payload();
		$value   = $payload['total'] ?? ( $payload['data']['total'] ?? null );

		if ( ! is_int( $value ) && ( ! is_string( $value ) || 1 !== preg_match( '/^(?:0|[1-9][0-9]*)$/', $value ) ) ) {
			throw new CheckoutException( 'BotSubscription omitted the plan catalog total.', 'INVALID_PLANS_RESPONSE', 502 );
		}

		$total = (int) $value;

		if ( $total < $minimum ) {
			throw new CheckoutException( 'BotSubscription returned an inconsistent plan catalog total.', 'INVALID_PLANS_RESPONSE', 502 );
		}

		return $total;
	}

	/**
	 * @param array<string, mixed> $item Upstream plan.
	 * @return array<string, mixed>
	 */
	private function normalize_plan( array $item ): array {
		$id       = $this->identifier( $item['plan_id'] ?? ( $item['id'] ?? null ) );
		$name     = $this->text( $item['plan_name'] ?? ( $item['name'] ?? null ), 160 );
		$price    = $this->decimal( $item['plan_price'] ?? ( $item['price'] ?? null ) );
		$currency = $this->currency( $item['plan_currency'] ?? ( $item['currency'] ?? null ) );

		if ( isset( $item['plan_data'] ) && ! is_array( $item['plan_data'] ) ) {
			throw new CheckoutException( 'BotSubscription returned invalid plan metadata.', 'INVALID_PLAN_ITEM', 502 );
		}

		$data = isset( $item['plan_data'] ) ? $item['plan_data'] : array();

		if ( null === $id || null === $name || null === $price || null === $currency ) {
			throw new CheckoutException( 'BotSubscription returned a plan with missing required fields.', 'INVALID_PLAN_ITEM', 502 );
		}

		$formatted = $this->text( $item['plan_price_formatted'] ?? null, 80 ) ?? ( $price . ' ' . $currency );

		return array(
			'id'                    => $id,
			'name'                  => $name,
			'price'                 => $price,
			'currency'              => $currency,
			'price_formatted'       => $formatted,
			'duration'              => $this->duration( $item['plan_duration'] ?? null ),
			'description'           => $this->text( $data['plan_description'] ?? ( $item['plan_description'] ?? null ), 2000 ),
			'recurring'             => $this->boolean( $data, 'plan_recurring', false ),
			'one_time'              => $this->boolean( $data, 'plan_one_time', true ),
			'trial'                 => $this->text( $data['plan_trial'] ?? null, 80 ),
			'additional_currencies' => $this->currencies( $data['plan_additional_currencies'] ?? array() ),
			'merchant_account_ids'  => $this->identifiers( $data['plan_merchant_accounts'] ?? array() ),
		);
	}

	/**
	 * @param array<string, mixed> $item Upstream merchant account.
	 * @return array<string, mixed>|null
	 */
	private function normalize_merchant_account( array $item ): ?array {
		if ( array_key_exists( 'active', $item ) ) {
			if ( ! is_bool( $item['active'] ) ) {
				throw new CheckoutException( 'BotSubscription returned an invalid payment option state.', 'INVALID_MERCHANT_ACCOUNT_ITEM', 502 );
			}

			if ( false === $item['active'] ) {
				return null;
			}
		}

		$id       = $this->identifier( $item['merchant_account_id'] ?? ( $item['id'] ?? null ) );
		$provider = $this->key( $item['provider'] ?? ( $item['name'] ?? null ) );

		if ( null === $id || null === $provider ) {
			throw new CheckoutException( 'BotSubscription returned a payment option with missing required fields.', 'INVALID_MERCHANT_ACCOUNT_ITEM', 502 );
		}

		return array(
			'id'                   => $id,
			'provider'             => $provider,
			'label'                => $this->merchant_label( $item['label'] ?? ( $item['display_name'] ?? ucfirst( $provider ) ) ),
			'environment'          => $this->key( $item['environment'] ?? null ),
			'supported_currencies' => $this->currencies( $item['supported_currencies'] ?? array() ),
			'supported_networks'   => $this->keys( $item['supported_networks'] ?? array() ),
			'supports_setup'       => true === ( $item['supports_standalone_setup'] ?? false ),
		);
	}

	/** BotSubscription can return a plural unit for a single period, such as "1 months". */
	private function duration( mixed $value ): ?string {
		$duration = $this->text( $value, 80 );
		return null === $duration ? null : preg_replace( '/^1 (day|week|month|year)s$/iD', '1 $1', $duration );
	}

	private function merchant_label( mixed $value ): ?string {
		$label = $this->text( $value, 160 );
		return 'Paypal' === $label ? 'PayPal' : $label;
	}

	private function identifier( mixed $value ): ?string {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 191 || 1 === preg_match( '/[\x00-\x20\x7f]/', $value ) ) {
			return null;
		}

		return $value;
	}

	private function text( mixed $value, int $max_length ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = trim( wp_strip_all_tags( $value, true ) );

		if ( '' === $value ) {
			return null;
		}

		return function_exists( 'mb_substr' )
			? mb_substr( $value, 0, $max_length )
			: substr( $value, 0, $max_length );
	}

	private function decimal( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,18})?$/', $value ) ? $value : null;
	}

	private function currency( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^[A-Z0-9]{3,9}$/', $value ) ? $value : null;
	}

	private function key( mixed $value ): ?string {
		if ( ! is_string( $value ) ) {
			return null;
		}

		$value = strtolower( $value );

		return 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/', $value ) ? $value : null;
	}

	/**
	 * @param array<string, mixed> $values Upstream object containing the field.
	 */
	private function boolean( array $values, string $field, bool $fallback ): bool {
		if ( ! array_key_exists( $field, $values ) ) {
			return $fallback;
		}

		if ( ! is_bool( $values[ $field ] ) ) {
			throw new CheckoutException( 'BotSubscription returned an invalid plan flag.', 'INVALID_PLAN_ITEM', 502 );
		}

		return $values[ $field ];
	}

	/**
	 * @return list<string>
	 */
	private function currencies( mixed $values ): array {
		if ( ! is_array( $values ) ) {
			throw new CheckoutException( 'BotSubscription returned an invalid currency list.', 'INVALID_STOREFRONT_ITEM', 502 );
		}

		$result = array();

		foreach ( $values as $value ) {
			$currency = $this->currency( $value );

			if ( null === $currency ) {
				throw new CheckoutException( 'BotSubscription returned an invalid currency.', 'INVALID_STOREFRONT_ITEM', 502 );
			}

			$result[] = $currency;
		}

		return array_values( array_unique( $result ) );
	}

	/**
	 * @return list<string>
	 */
	private function identifiers( mixed $values ): array {
		if ( ! is_array( $values ) ) {
			throw new CheckoutException( 'BotSubscription returned an invalid identifier list.', 'INVALID_STOREFRONT_ITEM', 502 );
		}

		$result = array();

		foreach ( $values as $value ) {
			$identifier = $this->identifier( $value );

			if ( null === $identifier ) {
				throw new CheckoutException( 'BotSubscription returned an invalid identifier.', 'INVALID_STOREFRONT_ITEM', 502 );
			}

			$result[] = $identifier;
		}

		return array_values( array_unique( $result ) );
	}

	/**
	 * @return list<string>
	 */
	private function keys( mixed $values ): array {
		if ( ! is_array( $values ) ) {
			throw new CheckoutException( 'BotSubscription returned an invalid option list.', 'INVALID_STOREFRONT_ITEM', 502 );
		}

		$result = array();

		foreach ( $values as $value ) {
			$key = $this->key( $value );

			if ( null === $key ) {
				throw new CheckoutException( 'BotSubscription returned an invalid checkout option.', 'INVALID_STOREFRONT_ITEM', 502 );
			}

			$result[] = $key;
		}

		return array_values( array_unique( $result ) );
	}

	private function cache_key( string $customer_hash ): string {
		if ( 1 !== preg_match( '/^[a-f0-9]{64}$/', $customer_hash ) ) {
			return self::CACHE_KEY;
		}

		return self::CACHE_KEY . '_' . substr(
			hash( 'sha256', $this->client_project_cache_context() . '|' . $customer_hash ),
			0,
			32
		);
	}

	private function client_project_cache_context(): string {
		$settings = get_option( PluginConfiguration::SETTINGS_OPTION, array() );

		return is_array( $settings ) ? (string) ( $settings['project_id'] ?? '' ) : '';
	}
}
