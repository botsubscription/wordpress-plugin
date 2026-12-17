<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\CustomerContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CouponPreviewService {
	public function __construct( private readonly Client $client, private readonly StorefrontService $storefront ) {
	}

	/**
	 * @return array{eligible: bool, original_amount: string, applied_amount: string|null, final_amount: string, currency: string}
	 */
	public function preview( CustomerContext $customer, string $plan_id, string $code ): array {
		$code = strtoupper( trim( $code ) );
		if ( 1 !== preg_match( '/^[A-Z0-9_-]{3,64}$/', $code ) ) {
			throw new CheckoutException( 'The coupon code is invalid.', 'INVALID_COUPON_CODE', 422 );
		}
		$catalog  = $this->storefront->bootstrap( $customer->token(), $customer->customer_hash() );
		$plan     = $this->storefront->require_plan( $catalog['plans'], $plan_id );
		$response = $this->client->validate_coupon(
			array(
				'code'     => $code,
				'plan_id'  => $plan['id'],
				'amount'   => $plan['price'],
				'currency' => $plan['currency'],
				'user_id'  => $customer->user_id(),
			),
			$customer->token()
		);
		$data     = $response->data();
		if ( ! is_array( $data ) || ! is_bool( $data['eligible'] ?? null ) || ( $data['currency'] ?? null ) !== $plan['currency']
			|| ! self::decimal( $data['original_amount'] ?? null ) || ! self::decimal( $data['final_amount'] ?? null )
			|| ! array_key_exists( 'applied_amount', $data )
			|| ( null !== $data['applied_amount'] && ! self::decimal( $data['applied_amount'] ) )
			|| ( $data['eligible'] && null === $data['applied_amount'] ) ) {
			throw new CheckoutException( 'The coupon preview is unavailable.', 'INVALID_COUPON_RESPONSE', 502, null, $response->request_id() );
		}
		return array(
			'eligible'        => $data['eligible'],
			'original_amount' => $data['original_amount'],
			'applied_amount'  => $data['applied_amount'],
			'final_amount'    => $data['final_amount'],
			'currency'        => $data['currency'],
		);
	}

	private static function decimal( mixed $value ): bool {
		return is_string( $value ) && strlen( $value ) <= 64 && 1 === preg_match( '/^(?:0|[1-9][0-9]*)(?:\.[0-9]{1,18})?$/', $value );
	}
}
