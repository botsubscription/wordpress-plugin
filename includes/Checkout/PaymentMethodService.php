<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\CustomerContext;
use BotSubscription\Checkout\Security\UrlPolicy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PaymentMethodService {
	public function __construct(
		private readonly Client $client,
		private readonly StorefrontService $storefront,
		private readonly UrlPolicy $urls
	) {
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function methods( CustomerContext $customer ): array {
		$all = array();
		for ( $offset = 0; $offset < 1000; $offset += 100 ) {
			$response = $this->client->saved_payment_methods( $customer->token(), $offset );
			$items    = $response->data();
			$total    = $response->payload()['total'] ?? null;
			if ( ! is_array( $items ) || ! array_is_list( $items ) || count( $items ) > 100 || ! is_int( $total ) || $total < $offset + count( $items ) ) {
				throw new CheckoutException( 'Invalid saved payment methods response.', 'INVALID_PAYMENT_METHODS_RESPONSE', 502, null, $response->request_id() );
			}
			foreach ( $items as $item ) {
				$method = self::project( $item );
				if ( isset( $all[ $method['id'] ] ) ) {
					throw new CheckoutException( 'Duplicate saved payment method.', 'INVALID_PAYMENT_METHODS_RESPONSE', 502 );
				}
				$all[ $method['id'] ] = $method;
			}
			if ( $offset + count( $items ) >= $total ) {
				return array_values( $all );
			}
			if ( count( $items ) < 100 ) {
				break;
			}
		}
		throw new CheckoutException( 'Saved methods cannot be loaded completely.', 'INVALID_PAYMENT_METHODS_RESPONSE', 502 );
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function project( mixed $item ): array {
		if ( ! is_array( $item ) || ! self::is_uuid( $item['payment_method_id'] ?? null ) || ! self::is_uuid( $item['merchant_account_id'] ?? null ) || ! is_array( $item['metadata'] ?? null ) ) {
			throw new CheckoutException( 'Invalid saved payment method.', 'INVALID_PAYMENT_METHODS_RESPONSE', 502 );
		}
		$metadata = $item['metadata'];
		$label    = self::display_text( $item['label'] ?? null );
		$brand    = self::display_text( $metadata['brand'] ?? null );
		$last4    = is_string( $metadata['last4'] ?? null ) && 1 === preg_match( '/^[0-9]{4}$/', $metadata['last4'] ) ? $metadata['last4'] : '';
		$email    = $metadata['paypal_email'] ?? $metadata['paystack_email'] ?? null;
		$month    = $metadata['exp_month'] ?? null;
		$year     = $metadata['exp_year'] ?? null;
		$expiry   = is_int( $month ) && $month >= 1 && $month <= 12 && is_int( $year ) && $year >= 1000 && $year <= 9999;
		if ( '' === $label ) {
			$label = '' !== $last4 ? trim( $brand . ' •••• ' . $last4 ) : self::display_text( $email );
		}
		return array(
			'id'                  => strtolower( $item['payment_method_id'] ),
			'merchant_account_id' => strtolower( $item['merchant_account_id'] ),
			'label'               => '' !== $label ? $label : __( 'Saved payment method', 'botsubscription-checkout' ),
			'exp_month'           => $expiry ? $month : null,
			'exp_year'            => $expiry ? $year : null,
			'usable'              => ! array_key_exists( 'deactivated_at', $metadata ) && ! array_key_exists( 'provisional_hold_at', $metadata ),
		);
	}

	public function require_usable( CustomerContext $customer, string $id, string $merchant_id ): void {
		foreach ( $this->methods( $customer ) as $method ) {
			if ( $method['id'] === $id && $method['merchant_account_id'] === $merchant_id && $method['usable'] ) {
				return;
			}
		}
		throw new CheckoutException( 'This saved payment method is unavailable.', 'PAYMENT_METHOD_INVALID', 422 );
	}

	public function setup( CustomerContext $customer, string $merchant_id ): string {
		$catalog  = $this->storefront->bootstrap( $customer->token(), $customer->customer_hash() );
		$merchant = $this->storefront->require_merchant_account( $catalog['merchant_accounts'], $merchant_id );
		if ( ! ( $merchant['supports_setup'] ?? false ) ) {
			throw new CheckoutException( 'Standalone saving is unavailable.', 'PAYMENT_METHOD_SAVE_NOT_SUPPORTED', 422 );
		}
		$base = $this->urls->method_return_page();
		if ( null === $base ) {
			throw new CheckoutException( 'Setup requires a published HTTPS return page.', 'PAYMENT_METHOD_RETURN_URL_INVALID', 422 );
		}
		$response = $this->client->setup_payment_method(
			$customer->token(),
			array(
				'merchant_account_id' => $merchant_id,
				'success_url'         => add_query_arg( 'botsubscription_method_return', 'success', $base ),
				'cancel_url'          => add_query_arg( 'botsubscription_method_return', 'cancelled', $base ),
			)
		);
		$data     = $response->data();
		$url      = is_array( $data ) && is_string( $data['setup_url'] ?? null ) ? $this->urls->external_https( $data['setup_url'] ) : null;
		if ( null === $url ) {
			throw new CheckoutException( 'Setup could not be confirmed. Refresh saved methods before trying again.', 'PAYMENT_METHOD_SETUP_UNCERTAIN', 502, null, $response->request_id() );
		}
		return $url;
	}

	public function remove( CustomerContext $customer, string $id ): void {
		if ( ! self::is_uuid( $id ) ) {
			throw new CheckoutException( 'This saved payment method is unavailable.', 'PAYMENT_METHOD_INVALID', 422 );
		}
		$response = $this->client->delete_payment_method( $customer->token(), $id );
		if ( 204 !== $response->status() ) {
			throw new CheckoutException( 'Removal could not be confirmed.', 'PAYMENT_METHOD_REMOVAL_UNCERTAIN', 502, null, $response->request_id() );
		}
	}

	private static function is_uuid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value );
	}

	private static function display_text( mixed $value ): string {
		return is_string( $value ) && strlen( $value ) <= 160 ? sanitize_text_field( $value ) : '';
	}
}
