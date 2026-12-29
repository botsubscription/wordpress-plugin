<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Storage\AttemptRepository;
use BotSubscription\Checkout\Storage\CustomerSessionRepository;
use BotSubscription\Checkout\Storage\Schema;

$access_routes = array( '/bootstrap', '/auth/context', '/attempts/' . $attempt_id );
foreach ( $access_routes as $route ) {
	foreach ( array(
		'origin'         => 'https://other.example.org',
		'sec-fetch-site' => 'same-site',
		'referer'        => 'https://other.example.org/page',
	) as $header => $value ) {
		$before = $counts;
		$read   = new WP_REST_Request( 'GET', '/botsubscription-checkout/v1' . $route );
		$read->set_header( $header, $value );
		$denied = rest_do_request( $read );
		$assert( 403 === $denied->get_status() && $before === $counts, 'foreign browser read rejected before contacting the service' );
		$assert( ! isset( $denied->get_data()['data']['csrf_token'] ) && ! isset( $denied->get_data()['data']['action'] ), 'denied reads contain no browser credentials or payment action' );
	}
}

$access_sessions = new CustomerSessionRepository();
$access_attempts = new AttemptRepository();
$access_login    = $access_sessions->find( $authenticated_session_hash );
$access_original = $access_attempts->find( $attempt_id );
$access_restore  = static function () use ( $wpdb, $access_login, $access_original, $attempt_id ): void {
	$wpdb->replace( Schema::customer_sessions_table(), $access_login );
	$wpdb->update( Schema::attempts_table(), $access_original, array( 'attempt_id' => $attempt_id ) );
};

$access_case     = '';
$access_checks   = 0;
$access_payments = 0;
$access_rolled   = 'synthetic.access.signature';
$access_filter   = static function ( $preempt, $args, $url ) use ( &$access_case, &$access_checks, &$access_payments, $access_rolled, $customer_token, $customer_user_id, $payment_request_id, $api_key, $http_response, $assert, $access_attempts, $access_original, $attempt_id ) {
	$path = wp_parse_url( $url, PHP_URL_PATH );
	$auth = $args['headers']['Authorization'] ?? '';
	if ( str_ends_with( $path, '/oauth/session' ) ) {
		++$access_checks;
		$assert( 'Bearer ' . ( $access_payments ? $access_rolled : $customer_token ) === $auth, 'session checks use the latest customer credential' );
		if ( 'revoked' === $access_case || ( 'revoked_on_read' === $access_case && $access_payments ) ) {
			return $http_response( 401, array( 'error' => array( 'error_code' => 'UNAUTHORIZED' ) ) );
		}
		if ( 'timeout' === $access_case || ( 'recheck_timeout' === $access_case && $access_payments ) ) {
			return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
		}
		if ( 'limited' === $access_case || ( 'unavailable' === $access_case && $access_payments ) ) {
			return $http_response( 'limited' === $access_case ? 429 : 503, array( 'error' => array( 'error_code' => 'UNAVAILABLE' ) ) );
		}
		return $http_response(
			200,
			array(
				'data' => array(
					'authenticated'     => true,
					'token'             => $access_rolled,
					'expires_at'        => gmdate( 'c', time() + DAY_IN_SECONDS ),
					'allowed_platforms' => array( 'discord' ),
					'user'              => array(
						'user_id'   => 'changed' === $access_case ? 'different-buyer' : $customer_user_id,
						'platform'  => 'discord',
						'is_banned' => 'blocked' === $access_case,
					),
				),
			)
		);
	}
	$assert( 'GET' === $args['method'] && str_ends_with( $path, '/payment-requests/' . $payment_request_id ), 'a denied read never replays creation' );
	if ( 'scheduled' === $access_case ) {
		$assert( 'Bearer ' . $api_key === $auth, 'scheduled reconciliation uses the project credential' );
		return $http_response(
			200,
			array(
				'data' => array(
					'payment_request_id' => $payment_request_id,
					'status'             => 'completed',
					'provider'           => 'stripe',
				),
			)
		);
	}
	$assert( 'Bearer ' . $access_rolled === $auth, 'the payment read uses the newly rolled customer token' );
	++$access_payments;
	if ( in_array( $access_case, array( 'late_pending', 'late_authorized', 'late_failure' ), true ) ) {
		$winner = array( 'poll_count' => (int) $access_original['poll_count'] + 1 );
		if ( 'late_failure' === $access_case ) {
			$winner['status'] = 'completed';
		} elseif ( 'late_pending' === $access_case ) {
			$winner['status']         = 'pending';
			$winner['action_type']    = 'none';
			$winner['action_payload'] = null;
		}
		$access_attempts->update( $attempt_id, $winner );
	}
	if ( 'late_failure' === $access_case ) {
		return new WP_Error( 'http_request_failed', 'Synthetic timeout' );
	}
	if ( in_array( $access_case, array( 'late_pending', 'late_authorized', 'missing_status', 'unknown_status', 'invalid_status' ), true ) ) {
		$payment = array(
			'payment_request_id' => $payment_request_id,
			'provider'           => 'paypal',
		);
		if ( 'missing_status' !== $access_case ) {
			$payment['status'] = match ( $access_case ) {
				'invalid_status' => array(),
				'unknown_status' => 'processing',
				'late_authorized' => 'authorized',
				default => 'pending',
			};
		}
		return $http_response( 200, array( 'data' => $payment ) );
	}
	if ( 'malformed' === $access_case ) {
		return array(
			'headers'  => array(),
			'body'     => '{',
			'response' => array( 'code' => 200 ),
		);
	}
	$code = match ( $access_case ) {
		'forbidden' => 403,
		'missing' => 404,
		default => 401,
	};
	return $http_response( $code, array( 'error' => array( 'error_code' => 'DENIED' ) ) );
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $access_filter, 10, 3 );

foreach ( array( 'lookup', 'terminal', 'backoff', 'due', 'unresolved' ) as $branch ) {
	$access_restore();
	$access_case     = 'revoked';
	$access_checks   = 0;
	$access_payments = 0;
	$fields          = array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() + ( 'backoff' === $branch ? 300 : -1 ) ) );
	if ( 'terminal' === $branch ) {
		$fields['status'] = 'completed';
	} elseif ( 'unresolved' === $branch ) {
		$fields['upstream_id'] = null;
	}
	$wpdb->update( Schema::attempts_table(), $fields, array( 'attempt_id' => $attempt_id ) );
	$denied = 'lookup' === $branch ? $lookup( $lookup_input ) : rest_do_request( $status_request );
	$assert( 401 === $denied->get_status() && 'botsubscription_checkout_authentication_required' === $denied->get_data()['code'], $branch . ' rejects a revoked login before a page reload' );
	$assert( null === $access_sessions->find( $authenticated_session_hash ) && 1 === $access_checks && 0 === $access_payments, $branch . ' clears only the revoked login and skips payment calls' );
	$assert( ! isset( $denied->get_data()['data']['action'] ) && ! str_contains( wp_json_encode( $denied->get_data() ), $attempt_id ), $branch . ' withholds all attempt details' );
}

$access_restore();
$access_case     = 'limited';
$access_payments = 0;
$limited_lookup  = $lookup( $lookup_input );
$assert( 429 === $limited_lookup->get_status() && 0 === $access_payments, 'lookup preserves session rate limits without disclosing a saved result' );

foreach ( array(
	'changed'         => 401,
	'blocked'         => 403,
	'limited'         => 429,
	'timeout'         => 502,
	'owner_mismatch'  => 404,
	'forbidden'       => 404,
	'missing'         => 404,
	'revoked_on_read' => 401,
	'unavailable'     => 503,
	'recheck_timeout' => 502,
) as $access_case => $expected_code ) {
	$access_restore();
	$access_checks   = 0;
	$access_payments = 0;
	$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'attempt_id' => $attempt_id ) );
	$before = $access_attempts->find( $attempt_id );
	$denied = rest_do_request( $status_request );
	$assert( $expected_code === $denied->get_status() && ! isset( $denied->get_data()['data']['action'] ), $access_case . ' never returns a stale payment action' );
	$assert( $before === $access_attempts->find( $attempt_id ), $access_case . ' leaves the payment available for reconciliation' );
	$invalidated = in_array( $access_case, array( 'changed', 'blocked', 'revoked_on_read' ), true );
	$assert( ( null === $access_sessions->find( $authenticated_session_hash ) ) === $invalidated, $access_case . ' preserves valid logins' );
	$read_payment = in_array( $access_case, array( 'owner_mismatch', 'forbidden', 'missing', 'revoked_on_read', 'unavailable', 'recheck_timeout' ), true );
	$assert( (int) $read_payment === $access_payments, $access_case . ' has the expected number of payment reads' );
	if ( in_array( $access_case, array( 'owner_mismatch', 'revoked_on_read' ), true ) ) {
		$assert( 2 === $access_checks, 'an ambiguous payment response rechecks the session once' );
	}
	if ( 'owner_mismatch' === $access_case ) {
		$access_case = 'scheduled';
		do_action( PluginConfiguration::RECONCILIATION_HOOK );
		$assert( 'completed' === $access_attempts->find( $attempt_id )['status'] && 2 === $access_checks, 'a masked 404 leaves the payment available for independent scheduled completion' );
	}
}
foreach ( array( 'malformed', 'missing_status', 'unknown_status', 'invalid_status', 'late_pending', 'late_authorized', 'late_failure' ) as $access_case ) {
	$access_restore();
	$access_payments = 0;
	$wpdb->update( Schema::attempts_table(), array( 'next_poll_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'attempt_id' => $attempt_id ) );
	$delayed = rest_do_request( $status_request )->get_data()['data'];
	$after   = $access_attempts->find( $attempt_id );
	if ( 'late_failure' === $access_case ) {
		$assert( 'completed' === $delayed['status'] && ! $delayed['stale'] && null === $after['last_error_code'] && null === $after['next_poll_at'], 'a late timeout cannot mark completion stale' );
	} elseif ( str_starts_with( $access_case, 'late_' ) ) {
		$assert( 'pending' === $delayed['status'] && 'none' === $delayed['action']['type'] && ! isset( $delayed['replacement'] ), $access_case . ' preserves authorization without offering another payment' );
	} else {
		$assert( ! empty( $delayed['stale'] ) && 'redirect' === ( $delayed['action']['type'] ?? '' ), $access_case . ' preserves the saved payment action as stale' );
		$assert( (int) $after['poll_count'] === (int) $access_original['poll_count'] + 1 && $after['next_poll_at'] > gmdate( 'Y-m-d H:i:s' ), $access_case . ' backs off' );
	}
}
$access_restore();
remove_filter( 'pre_http_request', $access_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
