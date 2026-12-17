<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\CustomerContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EntitlementService {
	public function __construct( private readonly Client $client ) {
	}

	/**
	 * @return array{active: bool, plan_ids: list<string>}
	 */
	public function current( CustomerContext $customer ): array {
		$response = $this->client->customer_entitlement( $customer->token(), $customer->user_id() );
		$data     = $response->data();
		if ( ! is_array( $data ) || ! is_bool( $data['active'] ?? null ) || ! is_array( $data['plans'] ?? null ) || ! array_is_list( $data['plans'] ) || count( $data['plans'] ) > 1000 ) {
			throw new CheckoutException( 'Current access could not be verified.', 'INVALID_ENTITLEMENT_RESPONSE', 502, null, $response->request_id() );
		}

		$plans = array();
		foreach ( $data['plans'] as $plan ) {
			$id = is_array( $plan ) ? ( $plan['plan_id'] ?? null ) : null;
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id ) ) {
				throw new CheckoutException( 'Current access could not be verified.', 'INVALID_ENTITLEMENT_RESPONSE', 502, null, $response->request_id() );
			}
			$plans[ strtolower( $id ) ] = true;
		}

		return array(
			'active'   => $data['active'],
			'plan_ids' => array_keys( $plans ),
		);
	}
}
