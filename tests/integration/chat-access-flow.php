<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$chat_mode   = 'valid';
$chat_calls  = array();
$chat_target = 'e0000000-0000-4000-8000-000000000001';
$chat_filter = static function ( $preempt, array $args, string $url ) use ( &$chat_mode, &$chat_calls, $chat_target, $project_id, $plan_id, $customer_token, $http_response, $assert, $filter ) {
	$path      = (string) wp_parse_url( $url, PHP_URL_PATH );
	$plan_path = '/v2/projects/' . $project_id . '/plans/' . $plan_id;
	$join_path = '/v2/projects/' . $project_id . '/targets/' . $chat_target . '/join';
	if ( ! in_array( $path, array( $plan_path, $join_path ), true ) ) {
		return $filter( $preempt, $args, $url );
	}
	$chat_calls[] = $path;
	$assert( 'GET' === $args['method'] && ( $args['headers']['Authorization'] ?? '' ) === 'Bearer ' . $customer_token, 'chat discovery and join use project-scoped customer authorization' );
	$assert( empty( $args['body'] ) && ! wp_parse_url( $url, PHP_URL_QUERY ), 'chat access sends no browser ownership or external target selectors' );
	if ( $path === $plan_path ) {
		return $http_response(
			200,
			array(
				'ok'   => true,
				'data' => array(
					'plan_id'       => 'wrong_plan' === $chat_mode ? wp_generate_uuid4() : $plan_id,
					'private_field' => 'synthetic-private-plan-value',
					'plan_targets'  => array(
						array(
							'target_id'   => $chat_target,
							'kind'        => 'group',
							'target_name' => '<b>Customer chat</b>',
							'external_id' => '-100999999999999',
						),
						array(
							'target_id'   => '-100999999999999',
							'kind'        => 'group',
							'target_name' => 'External identifier',
						),
					),
				),
			)
		);
	}
	if ( 'timeout' === $chat_mode ) {
		return new WP_Error( 'http_request_failed', 'Synthetic chat timeout' );
	}
	if ( in_array( $chat_mode, array( '401', '403', '404', '429' ), true ) ) {
		$result = $http_response(
			(int) $chat_mode,
			array(
				'ok'    => false,
				'error' => array( 'error_code' => '429' === $chat_mode ? 'RATE_LIMITED' : 'FORBIDDEN' ),
			)
		);
		if ( '429' === $chat_mode ) {
			$result['headers']['retry-after'] = '30';
		}
		return $result;
	}
	$data = array(
		'already_joined' => false,
		'link'           => 'https://t.me/+synthetic-private-invite',
		'expires_at'     => '2026-09-20T10:00:00Z',
	);
	if ( 'discord' === $chat_mode ) {
		$data['link'] = 'https://discord.gg/synthetic-private-invite';
	}
	if ( 'joined' === $chat_mode ) {
		$data = array( 'already_joined' => true );
	}
	if ( 'http' === $chat_mode ) {
		$data['link'] = 'http://t.me/+synthetic-private-invite';
	}
	if ( 'private' === $chat_mode ) {
		$data['link'] = 'https://127.0.0.1/private';
	}
	if ( 'javascript' === $chat_mode ) {
		$data['link'] = 'javascript:alert(1)';
	}
	if ( 'bad_bool' === $chat_mode ) {
		$data['already_joined'] = 'true';
	}
	if ( 'bad_date' === $chat_mode ) {
		$data['expires_at'] = '2026-02-30T10:00:00Z';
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
add_filter( 'pre_http_request', $chat_filter, 10, 3 );
$chat_post  = static function ( string $section, array $body, ?string $csrf = null ) use ( $auth_post, $bootstrap_data, $authenticated_session_hash ) {
	delete_transient( 'botsubscription_checkout_rate_' . substr( hash( 'sha256', 'account_read|' . $authenticated_session_hash ), 0, 40 ) );
	return rest_do_request( $auth_post( '/botsubscription-checkout/v1/account/' . $section, $body, $csrf ?? (string) $bootstrap_data['csrf_token'] ) );
};
$chat_input = array(
	'plan_id'   => $plan_id,
	'target_id' => $chat_target,
);
$response   = $chat_post( 'targets', array( 'plan_id' => $plan_id ), 'invalid' );
$assert( 403 === $response->get_status() && array() === $chat_calls, 'chat discovery rejects invalid CSRF before API access' );
$response  = $chat_post( 'targets', array( 'plan_id' => $plan_id ) );
$chat_view = $response->get_data()['data'] ?? array();
$assert( 200 === $response->get_status() && 1 === count( $chat_calls ) && 1 === count( $chat_view['targets'] ?? array() ), 'target discovery returns internal targets without implicitly joining' );
$assert( $chat_view['targets'][0]['target_id'] === $chat_target && 'Customer chat' === $chat_view['targets'][0]['name'], 'chat projection uses internal UUIDs and sanitized names' );
$assert( ! str_contains( wp_json_encode( $chat_view ), 'synthetic-private-plan-value' ) && ! str_contains( wp_json_encode( $chat_view ), '-100999999999999' ), 'chat projection excludes private plan fields and external target identifiers' );
foreach ( array( 'valid', 'discord', 'joined' ) as $chat_mode ) {
	$before   = count( $chat_calls );
	$response = $chat_post( 'join', $chat_input );
	$view     = $response->get_data()['data'] ?? array();
	$assert( 200 === $response->get_status() && count( $chat_calls ) === $before + 2, 'explicit join revalidates the selected plan before one join request' );
	$assert( $view['plan_id'] === $plan_id && $view['target_id'] === $chat_target && is_bool( $view['already_joined'] ), 'join response preserves the requested plan and internal target identity' );
	$assert( 'no-store, private, max-age=0' === ( $response->get_headers()['Cache-Control'] ?? '' ), 'private chat links cannot be cached' );
	$assert( 'joined' === $chat_mode ? null === $view['link'] && null === $view['expires_at'] : str_starts_with( $view['link'], 'https://' ), 'already-joined results need no invite while other results expose a validated HTTPS link' );
}
foreach ( array( 'wrong_plan', 'http', 'private', 'javascript', 'bad_bool', 'bad_date' ) as $chat_mode ) {
	$before   = count( $chat_calls );
	$response = $chat_post( 'join', $chat_input );
	$assert( 502 === $response->get_status() && count( $chat_calls ) === $before + ( 'wrong_plan' === $chat_mode ? 1 : 2 ), 'unverifiable chat identity or invite fails closed without retries: ' . $chat_mode );
}
$chat_mode = 'valid';
$before    = count( $chat_calls );
$response  = $chat_post(
	'join',
	array(
		'plan_id'   => $plan_id,
		'target_id' => 'e0000000-0000-4000-8000-000000000002',
	)
);
$assert( 404 === $response->get_status() && count( $chat_calls ) === $before + 1, 'target outside the selected plan never reaches join' );
foreach ( array( 'user_id', 'project_id', 'external_id', 'link' ) as $selector ) {
	$before   = count( $chat_calls );
	$response = $chat_post( 'join', array_merge( $chat_input, array( $selector => 'untrusted' ) ) );
	$assert( 400 === $response->get_status() && count( $chat_calls ) === $before, 'browser chat ownership or destination selectors are rejected: ' . $selector );
}
foreach ( array( '403', '404', '429', 'timeout', '401' ) as $chat_mode ) {
	$before         = count( $chat_calls );
	$response       = $chat_post( 'join', $chat_input );
	$expected_calls = 'timeout' === $chat_mode ? 1 + \BotSubscription\Checkout\Api\Client::MAX_SAFE_ATTEMPTS : 2;
	$assert( $response->get_status() >= 400 && count( $chat_calls ) === $before + $expected_calls, 'chat upstream failures remain bounded without falling back to another authorization route: ' . $chat_mode );
	if ( '429' === $chat_mode ) {
		$assert( 429 === $response->get_status(), 'chat rate limiting remains actionable' );
	}
}
$chat_cookie = $_COOKIE[ $cookie_name ];
unset( $_COOKIE[ $cookie_name ] );
$before   = count( $chat_calls );
$response = $chat_post( 'join', $chat_input );
$assert( $response->get_status() >= 400 && count( $chat_calls ) === $before, 'anonymous visitors cannot obtain chat invitations' );
$_COOKIE[ $cookie_name ] = $chat_cookie;
$chat_trace              = wp_json_encode( $traces->entries() );
$assert( ! str_contains( $chat_trace, 'synthetic-private-invite' ) && ! str_contains( $chat_trace, 'synthetic-private-plan-value' ), 'chat invitations and private customer plan fields never persist in API traces' );
remove_filter( 'pre_http_request', $chat_filter, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
