<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$account_mode   = 'valid';
$account_calls  = 0;
$account_offset = 0;
$account_ids    = array(
	'document'   => 'c0000000-0000-4000-8000-000000000001',
	'membership' => 'c0000000-0000-4000-8000-000000000002',
	'history'    => 'c0000000-0000-4000-8000-000000000003',
);
$account_filter = static function ( $preempt, array $args, string $url ) use ( &$account_mode, &$account_calls, &$account_offset, $account_ids, $project_id, $plan_id, $payment_request_id, $customer_token, $customer_user_id, $http_response, $assert, $filter ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$kind = basename( $path );
	if ( ! in_array( $kind, array( 'payment-history', 'documents', 'memberships', 'balance', 'transactions' ), true ) ) {
		return $filter( $preempt, $args, $url );
	}
	++$account_calls;
	$assert( '/v2/projects/' . $project_id . '/' . ( 'transactions' === $kind ? 'balance/transactions' : $kind ) === $path, 'account reads remain bound to the configured project' );
	$assert( 'GET' === $args['method'] && ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'private account reads use only the signed-in customer token' );
	$query = array();
	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
	if ( 'memberships' === $kind && str_starts_with( $account_mode, 'availability' ) ) {
		$expected_query = array(
			'limit'  => '100',
			'offset' => (string) $account_offset,
		);
		$assert( $expected_query === $query, 'plan availability reads only the customer membership pages' );
		$item = array(
			'plan_id'             => $plan_id,
			'user_id'             => $customer_user_id,
			'membership_end_date' => null,
			'access_token_id'     => null,
		);
		if ( 'availability_bad' === $account_mode ) {
			$item['membership_end_date'] = 'unknown';
		}
		if ( 'availability_foreign' === $account_mode ) {
			$item['user_id'] = 'foreign';
		}
		if ( 'availability_pages' === $account_mode && 0 === $account_offset ) {
			$account_offset = 100;
			$page           = array(
				'data'  => array_fill( 0, 100, $item ),
				'total' => 101,
			);
			return $http_response( 200, $page );
		}
		$rows = array(
			$item + array( 'subscription_status' => 'CANCELLED' ),
			array(
				'plan_id'             => $account_ids['history'],
				'subscription_status' => 'PAUSED',
			) + $item,
			array(
				'plan_id'             => $account_ids['membership'],
				'subscription_status' => 'ACTIVE',
				'membership_end_date' => 1,
			) + $item,
			array(
				'plan_id'         => $account_ids['document'],
				'access_token_id' => $payment_request_id,
			) + $item,
		);
		if ( 'availability_pages' === $account_mode ) {
			$rows = array( array( 'subscription_status' => 'ACTIVE' ) + $item );
		}
		$page = array(
			'data'  => $rows,
			'total' => $account_offset + count( $rows ),
		);
		return $http_response( 200, $page );
	}
	$expected_query = 'balance' === $kind ? array() : array(
		'limit'  => '10',
		'offset' => (string) $account_offset,
	);
	$assert( $expected_query === $query, 'account reads send bounded pagination and no user or parent selectors' );
	if ( 'timeout' === $account_mode ) {
		return new WP_Error( 'http_request_failed', 'Synthetic account timeout' );
	}
	if ( 'forbidden' === $account_mode ) {
		return $http_response(
			403,
			array(
				'ok'    => false,
				'error' => array( 'error_code' => 'FORBIDDEN' ),
			)
		);
	}
	$item = match ( $kind ) {
		'transactions' => array(
			'balance_txn_id' => $account_ids['history'],
			'amount'         => '-2.000000000000000001',
			'kind'           => 'adjustment',
			'reference_id'   => 'private-reference',
			'metadata'       => null,
			'created_at'     => '2026-05-28T20:26:40.002Z',
		),
		'payment-history' => array(
			'id'           => $account_ids['history'],
			'item_type'    => 'paymentRequest',
			'direction'    => 'invoice',
			'amount'       => '12.123456789012345678',
			'currency'     => 'USD',
			'performed_at' => '2026-09-08T10:00:00Z',
		),
		'documents' => array(
			'document_id'  => $account_ids['document'],
			'kind'         => 'invoice',
			'filename'     => str_repeat( 'é', 200 ) . '.pdf',
			'file_size'    => 2048,
			'created_at'   => '2026-09-08T10:00:00Z',
			'download_url' => 'https://files.example.invalid/private?signature=private-signature',
			'storage_key'  => 'private-storage-key',
		),
		'memberships' => array(
			'membership_id'         => $account_ids['membership'],
			'plan_id'               => $plan_id,
			'payment_request_id'    => $payment_request_id,
			'membership_start_date' => '2026-09-08T10:00:00Z',
			'membership_end_date'   => null,
			'plan_name'             => 'Synthetic lifetime plan',
		),
		default => array(
			'balance'  => '-0.123456789012345678',
			'currency' => 'USD',
		),
	};
	$item['user_id']      = 'foreign_transaction' === $account_mode ? 'another-user' : $customer_user_id;
	$item['secret']       = 'private-account-secret';
	$item['raw_metadata'] = array( 'private' => 'private-account-metadata' );
	if ( 'negative_refund' === $account_mode || 'negative_adjustment' === $account_mode ) {
		$item['item_type'] = 'balanceTransaction';
		$item['direction'] = 'negative_refund' === $account_mode ? 'refund' : 'adjustment';
		$item['amount']    = '-1.123456789012345678';
	}
	if ( 'invalid_amount' === $account_mode ) {
		$item[ 'balance' === $kind ? 'balance' : 'amount' ] = '1e5';
	}
	if ( 'invalid_currency' === $account_mode ) {
		$item['currency'] = 'usd';
	}
	if ( 'invalid_date' === $account_mode ) {
		$date_key = match ( $kind ) {
			'payment-history' => 'performed_at',
			'documents' => 'created_at',
			'transactions' => 'created_at',
			default => 'membership_start_date',
		};
		$item[ $date_key ] = 'not-a-date';
	}
	$body = array(
		'ok'   => true,
		'data' => 'balance' === $kind ? $item : array( $item ),
	);
	if ( 'balance' !== $kind ) {
		$body['total']  = 11;
		$body['limit']  = 10;
		$body['offset'] = $account_offset;
	}
	if ( 'invalid_total' === $account_mode ) {
		$body['total'] = '11';
	}
	if ( 'invalid_items' === $account_mode ) {
		$body['data'] = array( 'unexpected' => $item );
	}
	if ( in_array( $kind, array( 'transactions', 'payment-history', 'memberships' ), true ) || 'no_echo' === $account_mode ) {
		unset( $body['limit'], $body['offset'] );
	}
	if ( 'duplicate_transaction' === $account_mode ) {
		$body['data'][] = $item;
	}
	if ( 'bad_echo' === $account_mode ) {
		$body['offset'] = $account_offset;
	}
	if ( 'empty_page' === $account_mode ) {
		$body['data']  = array();
		$body['total'] = 0;
	}
	if ( 'milliseconds' === $account_mode ) {
		$body['data'][0]['membership_start_date'] = 1704067200123;
		$body['data'][0]['membership_end_date']   = 1704153600000;
	}
	if ( 'wire_top_up' === $account_mode ) {
		$body['data'][0]['direction'] = 'balance_top_up';
	}
	return $http_response( 200, $body );
};
$account_post   = static function ( string $section, array $input = array(), ?string $csrf = null ) use ( $auth_post, $bootstrap_data, $authenticated_session_hash ) {
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'account_read|' . $authenticated_session_hash ), 0, 40 ) );
	return rest_do_request( $auth_post( '/botsubscription-checkout/v1/account/' . $section, $input, $csrf ?? $bootstrap_data['csrf_token'] ) );
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $account_filter, 10, 3 );

$account_mode = 'availability';
$assert( 403 === $account_post( 'plan-availability', array(), 'invalid' )->get_status(), 'availability checks require CSRF' );
$assert( 400 === $account_post( 'plan-availability', array( 'user_id' => 'other' ) )->get_status(), 'availability never accepts a user selector' );
$availability = $account_post( 'plan-availability' )->get_data()['data'];
$assert( array( $plan_id, $account_ids['history'] ) === $availability['one_time'], 'one-time purchases exclude current memberships except token grants' );
$assert( array( $account_ids['history'] ) === $availability['recurring'], 'recurring checks skip expired memberships and inactive subscriptions' );
foreach ( array( 'availability_bad', 'availability_foreign' ) as $account_mode ) {
	$assert( 502 === $account_post( 'plan-availability' )->get_status(), 'invalid membership records cannot block plan choices' );
}
$account_mode = 'availability_pages';
$availability = $account_post( 'plan-availability' )->get_data()['data'];
$assert( array( $plan_id ) === $availability['recurring'] && array( $plan_id ) === $availability['one_time'], 'plan availability follows pagination and deduplicates plan IDs' );
$account_offset = 0;

foreach ( array( 'history', 'documents', 'memberships', 'balance', 'transactions' ) as $account_section ) {
	$account_mode = 'valid';
	$before       = $account_calls;
	$response     = $account_post( $account_section, array(), 'invalid' );
	$assert( 403 === $response->get_status() && $account_calls === $before, 'account reads enforce CSRF before accessing private data' );
	$response = $account_post( $account_section, array( 'user_id' => 'another-user' ) );
	$assert( 400 === $response->get_status() && $account_calls === $before, 'account reads reject browser-supplied ownership selectors' );
	$response = $account_post( $account_section );
	$assert( 200 === $response->get_status(), 'confirmed account sections return a customer-owned projection' );
	$assert( 'no-store, private, max-age=0' === ( $response->get_headers()['Cache-Control'] ?? '' ), 'account snapshots cannot enter browser or shared caches' );
	$account_data = $response->get_data()['data'];
	$serialized   = wp_json_encode( $account_data );
	$assert( ! str_contains( $serialized, 'private-' ) && ! str_contains( $serialized, 'download_url' ) && ! str_contains( $serialized, $customer_user_id ), 'account snapshots strip customer identifiers raw metadata and signed document URLs' );
	if ( 'balance' === $account_section ) {
		$assert( '-0.123456789012345678' === $account_data['balance'] && 'USD' === $account_data['currency'], 'project balance retains signed decimal precision without floating point conversion' );
	} else {
		$assert( 11 === $account_data['total'] && 10 === $account_data['limit'] && 0 === $account_data['offset'] && 1 === count( $account_data['items'] ), 'account pagination projects flat envelope metadata' );
		if ( 'history' === $account_section ) {
			$assert( '12.123456789012345678' === $account_data['items'][0]['amount'], 'payment history preserves eighteen decimal places' );
		}
		if ( 'documents' === $account_section ) {
			$assert( str_repeat( 'é', 200 ) . '.pdf' === $account_data['items'][0]['filename'], 'document display limits count Unicode characters rather than bytes' );
		}
		if ( 'transactions' === $account_section ) {
			$assert( '-2.000000000000000001' === $account_data['items'][0]['amount'] && ! str_contains( $serialized, 'balance_txn_id' ), 'project activity preserves precision and drops internal identifiers' );
		}
		$account_offset = 10;
		$response       = $account_post( $account_section, array( 'offset' => 10 ) );
		$assert( 200 === $response->get_status() && 10 === $response->get_data()['data']['offset'], 'later account pages retain their requested offset' );
		$account_offset = 0;
		foreach ( array( -1, 1000001, '10', 1.5, true ) as $account_invalid_offset ) {
			$before   = $account_calls;
			$response = $account_post( $account_section, array( 'offset' => $account_invalid_offset ) );
			$assert( 400 === $response->get_status() && $account_calls === $before, 'account pagination rejects non-integer and out-of-range offsets before upstream access' );
		}
	}
	$account_bad_modes = 'balance' === $account_section ? array( 'invalid_amount', 'invalid_currency' ) : array( 'invalid_total', 'invalid_items', 'invalid_date' );
	if ( in_array( $account_section, array( 'transactions', 'memberships', 'history' ), true ) ) {
		$account_mode        = 'empty_page';
		$response            = $account_post( $account_section );
		$account_bad_modes[] = 'bad_echo';
		$assert( 200 === $response->get_status() && array() === $response->get_data()['data']['items'], 'empty account pages can omit both paging fields' );
	}
	if ( 'documents' === $account_section ) {
		$account_bad_modes[] = 'no_echo';
	}
	if ( 'transactions' === $account_section ) {
		$account_bad_modes = array_merge( $account_bad_modes, array( 'foreign_transaction', 'duplicate_transaction', 'invalid_amount' ) );
	}
	foreach ( $account_bad_modes as $account_mode ) {
		$response = $account_post( $account_section );
		$assert( 502 === $response->get_status(), 'malformed account responses fail closed instead of displaying fabricated data' );
	}
	foreach ( array( 'timeout', 'forbidden' ) as $account_mode ) {
		$before         = $account_calls;
		$response       = $account_post( $account_section );
		$expected_calls = 'timeout' === $account_mode ? \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS : 1;
		$assert( $response->get_status() >= 400 && $account_calls === $before + $expected_calls, 'failed account reads remain bounded and never claim an empty successful account' );
	}
}
$account_mode = 'milliseconds';
$response     = $account_post( 'memberships' );
$membership   = $response->get_data()['data']['items'][0];
$assert( '2024-01-01T00:00:00.123Z' === $membership['membership_start_date'] && '2024-01-02T00:00:00.000Z' === $membership['membership_end_date'], 'membership milliseconds normalize to UTC without rounding' );
$account_mode = 'wire_top_up';
$response     = $account_post( 'history' );
$assert( 'balanceTopUp' === $response->get_data()['data']['items'][0]['direction'], 'payment history normalizes the wire top-up direction' );
$account_mode = 'negative_refund';
$response     = $account_post( 'history' );
$assert( 502 === $response->get_status(), 'refund history must not expose a negative amount contrary to the contract' );
$account_mode = 'negative_adjustment';
$response     = $account_post( 'history' );
$assert( 200 === $response->get_status() && '-1.123456789012345678' === $response->get_data()['data']['items'][0]['amount'], 'signed balance adjustments preserve their exact value' );
$account_cookie = $_COOKIE[ $cookie_name ];
unset( $_COOKIE[ $cookie_name ] );
$before = $account_calls;
foreach ( array( 'history', 'documents', 'memberships', 'balance', 'transactions' ) as $account_section ) {
	$response = $account_post( $account_section );
	$assert( $response->get_status() >= 400 && $account_calls === $before, 'anonymous visitors cannot borrow private account data' );
}
$_COOKIE[ $cookie_name ] = $account_cookie;
$account_traces          = wp_json_encode( $traces->entries() );
foreach ( array( '/payment-history', '/documents', '/memberships', '/balance', 'private-account-' ) as $account_private_marker ) {
	$assert( ! str_contains( $account_traces, $account_private_marker ), 'account URLs and payloads never enter persisted diagnostic traces' );
}
remove_filter( 'pre_http_request', $account_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );

$download_mode   = 'valid';
$download_calls  = 0;
$download_secret = 'https://checkout.stripe.com/receipt?token=synthetic-download-secret';
$download_filter = static function ( $preempt, array $args, string $url ) use ( $filter, $assert, $http_response, $project_id, $customer_token, $account_ids, $download_secret, &$download_mode, &$download_calls ) {
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	if ( ! str_ends_with( $path, '/download' ) ) {
		return $filter( $preempt, $args, $url );
	}
	++$download_calls;
	$assert( '/v2/projects/' . $project_id . '/documents/' . $account_ids['document'] . '/download' === $path, 'document signing uses only the selected project document path' );
	$assert( 'GET' === $args['method'] && ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'document signing requires the customer credential rather than project authorization' );
	$assert( empty( $args['body'] ) && null === wp_parse_url( $url, PHP_URL_QUERY ), 'document signing sends no caller-controlled body or ownership selectors' );
	$data = array(
		'document_id'  => 'mismatch' === $download_mode ? $account_ids['history'] : $account_ids['document'],
		'download_url' => match ( $download_mode ) {
			'http' => 'http://checkout.stripe.com/receipt',
			'private' => 'https://127.0.0.1/receipt',
			'private_ipv6' => 'https://[::1]/receipt',
			'localhost' => 'https://localhost/receipt',
			'userinfo' => 'https://buyer:secret@checkout.stripe.com/receipt',
			'javascript' => 'javascript:alert(1)',
			'invalid_type' => array( $download_secret ),
			'null' => null,
			default => $download_secret,
		},
		'storage_key'  => 'synthetic-private-storage-key',
	);
	if ( 'missing' === $download_mode ) {
		unset( $data['download_url'] );
	}
	if ( 'missing_id' === $download_mode ) {
		unset( $data['document_id'] );
	}
	return $http_response(
		200,
		array(
			'ok'   => true,
			'data' => $data,
		)
	);
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $download_filter, 10, 3 );
$download_input = array( 'document_id' => $account_ids['document'] );
$before         = $download_calls;
$response       = $account_post( 'document-download', $download_input, 'invalid' );
$assert( 403 === $response->get_status() && $download_calls === $before, 'document signing enforces CSRF before contacting the backend' );
$response = $account_post( 'document-download', $download_input + array( 'user_id' => 'another-user' ) );
$assert( 400 === $response->get_status() && $download_calls === $before, 'document signing rejects browser-supplied user selectors' );
$response = $account_post( 'document-download', array( 'document_id' => 'not-a-uuid' ) );
$assert( 422 === $response->get_status() && $download_calls === $before, 'document signing rejects invalid identifiers before upstream access' );
foreach ( array( 'valid', 'missing', 'null' ) as $download_mode ) {
	$response = $account_post( 'document-download', $download_input );
	$expected = array(
		'document_id'  => $account_ids['document'],
		'download_url' => 'valid' === $download_mode ? $download_secret : null,
	);
	$assert( 200 === $response->get_status() && ( $response->get_data()['data'] ?? null ) === $expected, 'document signing returns only the matching identifier and an optional safe destination' );
	$assert( 'no-store, private, max-age=0' === ( $response->get_headers()['Cache-Control'] ?? '' ), 'short-lived document links must not enter browser or shared caches' );
}
foreach ( array( 'mismatch', 'missing_id', 'http', 'private', 'private_ipv6', 'localhost', 'userinfo', 'javascript', 'invalid_type' ) as $download_mode ) {
	$response = $account_post( 'document-download', $download_input );
	$assert( 502 === $response->get_status(), 'unverifiable document identity and unsafe download destinations fail closed: ' . $download_mode );
	$assert( ! str_contains( wp_json_encode( $response->get_data() ), 'synthetic-download-secret' ), 'document validation errors never echo signed destination secrets' );
}
$download_cookie = $_COOKIE[ $cookie_name ];
unset( $_COOKIE[ $cookie_name ] );
$before   = $download_calls;
$response = $account_post( 'document-download', $download_input );
$assert( $response->get_status() >= 400 && $download_calls === $before, 'anonymous visitors cannot obtain signed customer documents' );
$_COOKIE[ $cookie_name ] = $download_cookie;
$download_trace          = wp_json_encode( $traces->entries() );
$assert( ! str_contains( $download_trace, '/documents/' ) && ! str_contains( $download_trace, 'synthetic-download-secret' ), 'document signing requests and signed URLs are excluded from persisted traces' );
remove_filter( 'pre_http_request', $download_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
