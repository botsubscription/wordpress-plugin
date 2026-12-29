<?php

use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\Schema;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$prior_id  = $uncertain_data['attempt_id'];
$prior_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', Schema::attempts_table(), $prior_id ), ARRAY_A );
$cases     = array(
	'cancelled'         => 'create read cancel create',
	'blocked'           => 'create read cancel create',
	'completed'         => 'create read',
	'completed_mapping' => 'create read',
	'captured'          => 'create read cancel read',
	'authorized'        => 'create read',
	'withdrawn'         => 'create read',
	'concurrent'        => 'create read',
	'refused'           => 'create read cancel read',
	'timeout'           => 'create read cancel',
	'wrong_id'          => 'create read cancel',
	'wrong_plan'        => 'create read',
	'unknown'           => 'create read',
	'crypto'            => 'create read',
	'other_buyer'       => 'create',
	'no_conflict'       => 'create',
	'other_error'       => 'create',
	'disabled'          => 'create read',
);
remove_filter( 'pre_http_request', $filter, 10 );
foreach ( $cases as $scenario => $sequence ) {
	if ( 'disabled' === $scenario ) {
		add_filter( 'botsubscription_checkout_hosted_actions', '__return_false' );
	}
	$seed                   = $prior_row;
	$seed['action_payload'] = ( new SecretProtector() )->encrypt( '{"type":"redirect","provider":"stripe","url":"https://checkout.stripe.com/c/pay/synthetic-order"}' );
	if ( 'other_buyer' === $scenario ) {
		$seed['customer_hash'] = str_repeat( '0', 64 );
	}
	$wpdb->update( Schema::attempts_table(), $seed, array( 'attempt_id' => $prior_id ) );
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'attempt|' . $session_hash ), 0, 40 ) );
	$operations = array();
	$order_key  = wp_generate_uuid4();
	$order_body = null;
	$next_id    = wp_generate_uuid4();
	$recover    = static function ( $preempt, array $args, string $url ) use ( $filter, $response, $assert, $scenario, $payment_id, $prior_id, $project_id, $plan_id, $customer_token, $order_key, $next_id, &$order_body, &$operations ) {
		$base = '/v2/projects/' . $project_id . '/payment-requests';
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! str_starts_with( $path, $base ) ) {
			return $filter( $preempt, $args, $url );
		}
		$assert( ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'purchase recovery uses the owning customer credential' );
		if ( $base === $path ) {
			$operations[] = 'create';
			$order_body ??= $args['body'];
			$assert( 'POST' === $args['method'] && $args['headers']['Idempotency-Key'] === $order_key && $args['body'] === $order_body, 'the purchase retry keeps the original key, fields and return URLs' );
			if ( 'no_conflict' !== $scenario && ( 1 === count( $operations ) || 'blocked' === $scenario ) ) {
				return $response( 409, array( 'error' => array( 'error_code' => 'other_error' === $scenario ? 'RENEWAL_IN_PROGRESS' : 'PURCHASE_IN_PROGRESS' ) ) );
			}
			return $response(
				201,
				array(
					'data' => array(
						'payment_request_id' => $next_id,
						'provider'           => 'paypal',
						'status'             => 'pending',
						'payment_url'        => 'https://www.sandbox.paypal.com/checkoutnow',
					),
				)
			);
		}
		if ( 'GET' === $args['method'] ) {
			$assert( $path === $base . '/' . $payment_id, 'only the prior order is checked' );
			$operations[] = 'read';
			if ( in_array( $scenario, array( 'withdrawn', 'concurrent' ), true ) ) {
				global $wpdb;
				$changes = 'withdrawn' === $scenario ? array( 'poll_count' => 999 ) : array( 'status' => 'completed' );
				$wpdb->update( Schema::attempts_table(), $changes, array( 'attempt_id' => $prior_id ) );
				return $response(
					200,
					array(
						'data' => array(
							'payment_request_id' => $payment_id,
							'provider'           => 'stripe',
							'status'             => 'pending',
							'payment_url'        => null,
						),
					)
				);
			}
			$status = in_array( $scenario, array( 'authorized', 'unknown' ), true ) ? $scenario : 'pending';
			if ( in_array( $scenario, array( 'completed', 'completed_mapping' ), true ) || ( 'captured' === $scenario && in_array( 'cancel', $operations, true ) ) ) {
				$status = 'completed';
			}
			return $response(
				200,
				array(
					'data' => array(
						'payment_request_id' => $payment_id,
						'plan_id'            => 'wrong_plan' === $scenario ? wp_generate_uuid4() : $plan_id,
						'provider'           => 'crypto' === $scenario ? 'nowpayments' : 'stripe',
						'status'             => $status,
						'pay_address'        => 'crypto' === $scenario ? 'synthetic' : null,
					),
				)
			);
		}
		$operations[] = 'cancel';
		$assert( 'POST' === $args['method'] && $path === $base . '/' . $payment_id . '/cancel' && $args['headers']['Idempotency-Key'] === $prior_id, 'cancellation targets only the earlier order and has a separate stable UUID' );
		if ( 'timeout' === $scenario ) {
			return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
		}
		if ( in_array( $scenario, array( 'refused', 'captured' ), true ) ) {
			return $response( 409, array( 'error' => array( 'error_code' => 'CONFLICT' ) ) );
		}
		return $response(
			200,
			array(
				'data' => array(
					'payment_request_id' => 'wrong_id' === $scenario ? wp_generate_uuid4() : $payment_id,
					'status'             => 'cancelled',
				),
			)
		);
	};
	add_filter( 'pre_http_request', $recover, 10, 3 );
	$order   = $invalid_upstream_request( $order_key );
	$attempt = rest_do_request( $order );
	$assert( implode( ' ', $operations ) === $sequence, 'bounded purchase recovery for ' . $scenario . ': ' . implode( ' ', $operations ) );
	$view = $attempt->get_data()['data'] ?? array();
	if ( in_array( $scenario, array( 'completed', 'completed_mapping', 'captured', 'concurrent' ), true ) ) {
		$assert( 'completed' === $view['status'] && $view['attempt_id'] === $prior_id, 'a completed order takes precedence over another purchase' );
		if ( in_array( $scenario, array( 'completed_mapping', 'captured' ), true ) ) {
			$failed_row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT * FROM %i WHERE idempotency_key = %s', Schema::attempts_table(), $order_key ),
				ARRAY_A
			);
			$assert( is_array( $failed_row ) && 'failed' === $failed_row['status'] && 'PURCHASE_IN_PROGRESS' === $failed_row['last_error_code'], 'the rejected checkout remains an explicit conflict record' );

			$lookup = new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts/lookup' );
			$lookup->set_header( 'content-type', 'application/json' );
			$lookup->set_header( 'origin', home_url( '/' ) );
			$lookup->set_header( 'x-botsubscription-csrf', (string) $bootstrap_data['csrf_token'] );
			$lookup->set_body( $order->get_body() );
			$recovered = rest_do_request( $lookup );
			$assert( 200 === $recovered->get_status() && ( $recovered->get_data()['data']['attempt_id'] ?? null ) === $prior_id && 'completed' === ( $recovered->get_data()['data']['status'] ?? null ), 'the three-minute server link recovers the confirmed payment' );
			$replayed = rest_do_request( $order );
			$assert( 201 === $replayed->get_status() && ( $replayed->get_data()['data']['attempt_id'] ?? null ) === $prior_id && 'completed' === ( $replayed->get_data()['data']['status'] ?? null ), 'replaying the rejected key recovers the same confirmed payment' );

			delete_transient( \BotSubscription\Checkout\Config\PluginConfiguration::COMPLETED_RECOVERY_TRANSIENT_PREFIX . $failed_row['attempt_id'] );
			$unverified = rest_do_request( $lookup );
			$assert( 409 === $unverified->get_status() && 'botsubscription_checkout_purchase_in_progress' === $unverified->get_data()['code'], 'an evicted recovery link returns neutral payment guidance' );

			$wpdb->update( Schema::attempts_table(), array( 'replaces_attempt_id' => $prior_id ), array( 'attempt_id' => $failed_row['attempt_id'] ) );
			set_transient(
				\BotSubscription\Checkout\Config\PluginConfiguration::COMPLETED_RECOVERY_TRANSIENT_PREFIX . $failed_row['attempt_id'],
				array(
					'attempt_id'           => $failed_row['attempt_id'],
					'completed_attempt_id' => $prior_id,
				),
				\BotSubscription\Checkout\Config\PluginConfiguration::COMPLETED_RECOVERY_TTL_SECONDS
			);
			$mismatched = rest_do_request( $lookup );
			$assert( 409 === $mismatched->get_status(), 'a replacement record cannot use a completed recovery link' );
			$wpdb->update( Schema::attempts_table(), array( 'replaces_attempt_id' => null ), array( 'attempt_id' => $failed_row['attempt_id'] ) );
			delete_transient( \BotSubscription\Checkout\Config\PluginConfiguration::COMPLETED_RECOVERY_TRANSIENT_PREFIX . $failed_row['attempt_id'] );
		}
	} elseif ( in_array( $scenario, array( 'cancelled', 'no_conflict' ), true ) ) {
		$assert( 201 === $attempt->get_status() && $view['attempt_id'] !== $prior_id && 'paypal' === $view['action']['provider'], 'the new checkout uses the selected provider' );
		$again = rest_do_request( $order );
		$assert( $again->get_data()['data']['attempt_id'] === $view['attempt_id'] && implode( ' ', $operations ) === $sequence, 'replaying the new order does not repeat recovery' );
	} else {
		$assert( 409 === $attempt->get_status(), 'an unconfirmed cancellation never restarts checkout: ' . $scenario );
	}
	remove_filter( 'pre_http_request', $recover, 10 );
	if ( 'disabled' === $scenario ) {
		remove_filter( 'botsubscription_checkout_hosted_actions', '__return_false' );
	}
	$wpdb->delete( Schema::attempts_table(), array( 'idempotency_key' => $order_key ) );
}
add_filter( 'pre_http_request', $filter, 10, 3 );
$wpdb->update( Schema::attempts_table(), $prior_row, array( 'attempt_id' => $prior_id ) );
