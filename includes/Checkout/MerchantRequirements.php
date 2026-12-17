<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MerchantRequirements {
	/**
	 * @param array<string, mixed> $account Expanded upstream account.
	 * @return array{email_required: bool, settlement_currencies: list<string>|null}
	 */
	public static function project( array $account ): array {
		$result = array(
			'email_required'        => false,
			'settlement_currencies' => null,
		);
		$fields = $account['requirements']['fields'] ?? null;
		if ( array_key_exists( 'has_requirements', $account ) && ! is_bool( $account['has_requirements'] ) ) {
			throw new CheckoutException( 'Invalid payment requirements flag.', 'REQUIREMENTS_UNAVAILABLE', 503 );
		}
		if ( false === ( $account['has_requirements'] ?? null ) && null === $fields ) {
			return $result;
		}
		if ( ! is_array( $fields ) || ! array_is_list( $fields ) || count( $fields ) > 32 || ( true === ( $account['has_requirements'] ?? null ) && array() === $fields ) ) {
			throw new CheckoutException( 'Payment requirements are unavailable.', 'REQUIREMENTS_UNAVAILABLE', 503 );
		}
		$seen = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) || ! is_string( $field['id'] ?? null ) || ! is_bool( $field['required'] ?? null ) || isset( $seen[ $field['id'] ] ) ) {
				throw new CheckoutException( 'Invalid payment requirements.', 'REQUIREMENTS_UNAVAILABLE', 503 );
			}
			$seen[ $field['id'] ] = true;
			if ( ! $field['required'] || in_array( $field['id'], array( 'paddle_dpl_hosting', 'compliance_page_enabled', 'compliance_business_name', 'compliance_support_contact', 'compliance_business_address' ), true ) ) {
				continue;
			}
			if ( 'email' === $field['id'] && 'email' === ( $field['type'] ?? null ) ) {
				$result['email_required'] = true;
				continue;
			}
			if ( 'pay_currency' !== $field['id'] || 'enum' !== ( $field['type'] ?? null ) || false !== ( $field['is_editable'] ?? null )
				|| 'single' !== ( $field['selection']['mode'] ?? null ) || false !== ( $field['options']['allow_custom'] ?? null )
				|| 1 !== ( $field['selection']['min'] ?? 1 ) || 1 !== ( $field['selection']['max'] ?? 1 )
				|| false !== ( $field['selection']['allow_empty'] ?? false ) ) {
				throw new CheckoutException( 'Unsupported payment requirements.', 'REQUIREMENTS_UNAVAILABLE', 503 );
			}
			$options = $field['options']['enabled'] ?? null;
			if ( null === $options || array() === $options ) {
				throw new CheckoutException( 'No settlement currencies are available.', 'NO_SETTLEMENT_CURRENCIES', 409 );
			}
			if ( ! is_array( $options ) || ! array_is_list( $options ) ) {
				throw new CheckoutException( 'Settlement currencies are unavailable.', 'REQUIREMENTS_UNAVAILABLE', 503 );
			}
			$currencies = array();
			foreach ( $options as $option ) {
				$value = is_array( $option ) ? ( $option['value'] ?? null ) : null;
				if ( ! is_string( $value ) || isset( $currencies[ $value ] ) ) {
					throw new CheckoutException( 'Invalid settlement currency.', 'REQUIREMENTS_UNAVAILABLE', 503 );
				}
				// Gateway discovery can include codes the payment endpoint cannot accept.
				if ( 1 === preg_match( '/^[A-Z0-9]{3,20}$/D', $value ) ) {
					$currencies[ $value ] = $value;
				}
			}
			if ( array() === $currencies ) {
				throw new CheckoutException( 'No settlement currencies are available.', 'NO_SETTLEMENT_CURRENCIES', 409 );
			}
			$result['settlement_currencies'] = array_values( $currencies );
		}
		return $result;
	}
}
