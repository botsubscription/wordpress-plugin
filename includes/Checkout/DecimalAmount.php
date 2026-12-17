<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DecimalAmount {
	public static function normalize( mixed $value, bool $enforce_topup_limit = true ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 128 || 1 !== preg_match( '/^[0-9]+(?:\.[0-9]{1,18})?$/', $value ) ) {
			throw new CheckoutException( 'Enter a valid top-up amount.', 'INVALID_TOPUP_AMOUNT', 422 );
		}
		$parts    = explode( '.', $value, 2 );
		$whole    = ltrim( $parts[0], '0' );
		$whole    = '' === $whole ? '0' : $whole;
		$fraction = rtrim( $parts[1] ?? '', '0' );
		if ( ( '0' === $whole && '' === $fraction ) || ( $enforce_topup_limit && ( strlen( $whole ) > 5 || ( 5 === strlen( $whole ) && ( strcmp( $whole, '10000' ) > 0 || ( '10000' === $whole && '' !== $fraction ) ) ) ) ) ) {
			throw new CheckoutException( 'The top-up amount must be greater than zero and no more than 10,000.', 'INVALID_TOPUP_AMOUNT', 422 );
		}
		return $whole . ( '' === $fraction ? '' : '.' . $fraction );
	}
}
