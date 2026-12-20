<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Auth\CustomerContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BillingService {
	private const LIMITS = array(
		'name'       => 255,
		'email'      => 255,
		'address'    => 500,
		'city'       => 100,
		'region'     => 100,
		'postal'     => 20,
		'country'    => 2,
		'state_code' => 2,
		'vat_number' => 50,
	);

	private const COUNTRIES = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';
	private const STATES    = 'AL AK AZ AR CA CO CT DE DC FL GA HI ID IL IN IA KS KY LA ME MD MA MI MN MS MO MT NE NV NH NJ NM NY NC ND OH OK OR PA RI SC SD TN TX UT VT VA WA WV WI WY';

	public function __construct( private readonly Client $client ) {
	}

	/**
	 * @return array<string, string|null>
	 */
	public function current( CustomerContext $customer ): array {
		$data = $this->client->billing_profile( $customer->token() )->data();
		if ( ! is_array( $data ) || array_is_list( $data ) ) {
			$this->invalid_response();
		}
		$result = array();
		foreach ( self::LIMITS as $field => $limit ) {
			if ( ! array_key_exists( $field, $data ) ) {
				$this->invalid_response();
			}
			try {
				$result[ $field ] = $this->field( $field, $data[ $field ] );
			} catch ( CheckoutException ) {
				$this->invalid_response();
			}
		}
		return $result;
	}

	/**
	 * @param array<string, mixed> $input Explicit profile changes.
	 * @return array<string, string|null>
	 */
	public function update( CustomerContext $customer, array $input ): array {
		if ( array() === $input || array() !== array_diff( array_keys( $input ), array_keys( self::LIMITS ) ) ) {
			throw new CheckoutException( 'Choose valid billing fields to update.', 'INVALID_BILLING_INPUT', 422 );
		}
		$body = array();
		foreach ( $input as $field => $value ) {
			$body[ $field ] = $this->field( $field, $value );
		}
		if ( array_key_exists( 'country', $body ) && 'US' !== $body['country'] ) {
			$body['state_code'] = null;
		}
		try {
			$this->client->update_billing_profile( $customer->token(), $body );
		} catch ( ApiException $exception ) {
			if ( 422 === $exception->http_status() ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The REST controller maps the exception to a customer-safe message and typed response fields.
				throw new CheckoutException( 'The billing changes were rejected. Check the field values.', 'INVALID_BILLING_INPUT', 422, $exception->retry_after_seconds(), $exception->request_id() );
			}
			throw $exception;
		}
		return $this->current( $customer );
	}

	private function field( string $field, mixed $value ): ?string {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) ) {
			throw new CheckoutException( 'A billing field is invalid.', 'INVALID_BILLING_INPUT', 422 );
		}
		if ( ! in_array( $field, array( 'email', 'country', 'state_code' ), true ) ) {
			$value = trim( $value );
		}
		$length = preg_match_all( '/./us', $value );
		if ( false === $length || $length < 1 || $length > self::LIMITS[ $field ] ) {
			throw new CheckoutException( 'A billing field has an invalid length.', 'INVALID_BILLING_INPUT', 422 );
		}
		if ( ( 'email' === $field && ! is_email( $value ) )
			|| ( 'country' === $field && ! in_array( $value, explode( ' ', self::COUNTRIES ), true ) )
			|| ( 'state_code' === $field && ! in_array( $value, explode( ' ', self::STATES ), true ) ) ) {
			throw new CheckoutException( 'A billing field is invalid.', 'INVALID_BILLING_INPUT', 422 );
		}
		return $value;
	}

	private function invalid_response(): never {
		throw new CheckoutException( 'Billing information could not be verified.', 'INVALID_BILLING_RESPONSE', 502 );
	}
}
