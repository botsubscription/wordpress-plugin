<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Admin\AdminPage;
use BotSubscription\Checkout\Admin\ConnectionController;
use BotSubscription\Checkout\Admin\ConnectionValidator;
use BotSubscription\Checkout\Admin\SupportController;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Checkout\StorefrontService;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\AttemptRepository;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\WebhookEventRepository;
use BotSubscription\Checkout\Support\Diagnostics;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Support\Redactor;
use BotSubscription\Checkout\Webhooks\WebhookRegistrationService;

$operation = (string) ( $args[0] ?? '' );
if ( ! in_array( $operation, array( 'save_local_connection', 'verify_local_connection' ), true ) ) {
	// Exercise public webhook registration without routing any traffic outside the HTTP mock.
	add_filter(
		'rest_url',
		static function ( string $url, string $path ): string {
			return str_ends_with( $path, '/webhooks' ) ? 'https://example.org/wp-json/' . ltrim( $path, '/' ) : $url;
		},
		10,
		2
	);
}
$project_id              = '40000000-0000-4000-8000-000000000001';
$api_key                 = 'synthetic-project-api-key-for-integration-tests';
$invalid_api_key         = 'synthetic-invalid-project-api-key-for-tests';
$webhook_id              = 'a0000000-0000-4000-8000-000000000001';
$secret                  = str_repeat( 'a', 64 );
$unauthorized_request_id = 'b0000000-0000-4000-8000-000000000001';
$forbidden_request_id    = 'b0000000-0000-4000-8000-000000000002';
$scoped_request_id       = 'b0000000-0000-4000-8000-000000000006';
$report_request_id       = 'b0000000-0000-4000-8000-000000000003';
$report_failure_id       = 'b0000000-0000-4000-8000-000000000004';
$report_malformed_id     = 'b0000000-0000-4000-8000-000000000005';
$report_id               = 'c0000000-0000-4000-8000-000000000001';
$merchant_account_ids    = array(
	'nowpayments'           => '60000000-0000-4000-8000-000000000001',
	'paystack'              => '60000000-0000-4000-8000-000000000002',
	'fastspring'            => '60000000-0000-4000-8000-000000000003',
	'nowpayments_secondary' => '60000000-0000-4000-8000-000000000004',
);
$protector               = new SecretProtector();

$fail = static function ( string $message ): never {
	fwrite( STDERR, 'Failed: ' . $message . PHP_EOL );
	exit( 1 );
};

$assert = static function ( bool $condition, string $message ) use ( $fail ): void {
	if ( ! $condition ) {
		$fail( $message );
	}
};

$response = static function ( int $status, array $body = array() ): array {
	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => array() === $body ? '' : wp_json_encode( $body, JSON_UNESCAPED_SLASHES ),
		'response' => array(
			'code'    => $status,
			'message' => 'Synthetic response',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};

$http_filter = static function ( $preempt, array $request, string $url ) use ( $operation, $api_key, $invalid_api_key, $project_id, $webhook_id, $secret, $unauthorized_request_id, $forbidden_request_id, $scoped_request_id, $report_request_id, $report_failure_id, $report_malformed_id, $report_id, $merchant_account_ids, $response, $fail ) {
	$method           = strtoupper( (string) ( $request['method'] ?? 'GET' ) );
	$path             = (string) wp_parse_url( $url, PHP_URL_PATH );
	$expected_api_key = 'save_invalid' === $operation ? $invalid_api_key : $api_key;

	if ( ! ApiConfiguration::is_allowed_url( $url ) || ! str_starts_with( $path, '/v2/' ) ) {
		if ( isset( $request['headers']['X-Request-ID'] ) ) {
			$fail( 'admin request left the configured API origin' );
		}

		return $response( 204 );
	}

	if ( '/v2/ping' !== $path && ! str_ends_with( $path, '/oauth/session' ) && ( $request['headers']['Authorization'] ?? '' ) !== 'Bearer ' . $expected_api_key ) {
		$fail( 'admin request omitted server authorization' );
	}

	$envelope = static fn ( int $code, mixed $data ): array => array(
		'ok'         => true,
		'request_id' => wp_generate_uuid4(),
		'code'       => $code,
		'data'       => $data,
	);

	if ( 'GET' === $method && '/v2/ping' === $path ) {
		return $response( 200, $envelope( 200, array( 'status' => 'ok' ) ) );
	}

	if ( 'GET' === $method && '/v2/projects/' . $project_id . '/oauth/session' === $path ) {
		if ( isset( $request['headers']['Authorization'] ) ) {
			$fail( 'login readiness sent a site credential to the customer session probe' );
		}
		if ( 'verify_login_discovery_unavailable' === $operation ) {
			return $response( 503, array( 'code' => 503 ) );
		}
		return $response(
			200,
			$envelope(
				200,
				array(
					'authenticated'     => false,
					'allowed_platforms' => 'verify_login_discovery_invalid' === $operation ? array() : array( 'discord' ),
				)
			)
		);
	}

	if ( 'GET' === $method && str_contains( $path, '/plans' ) ) {
		if ( in_array( $operation, array( 'save_invalid', 'save_connection' ), true ) ) {
			$options = new OptionRepository();
			$options->save( array_merge( $options->all(), array( 'last_reconciliation_at' => 'save_invalid' === $operation ? '2026-01-01 01:00:00' : '2026-01-01 02:00:00' ) ) );
		}
		if ( 'check_timeout' === $operation ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 15000 milliseconds' );
		}

		if ( 'save_invalid' === $operation ) {
			return $response(
				401,
				array(
					'ok'         => false,
					'request_id' => $unauthorized_request_id,
					'code'       => 401,
					'error'      => array( 'error_code' => 'UNAUTHORIZED' ),
				)
			);
		}

		$plans = array();
		if ( 'save_connection' === $operation ) {
			$plans[] = array(
				'plan_id'       => wp_generate_uuid4(),
				'plan_name'     => 'Universal membership',
				'plan_price'    => '29.99',
				'plan_currency' => 'USD',
				'is_universal'  => true,
				'plan_targets'  => array(),
			);
		}
		$body          = $envelope( 200, $plans );
		$body['total'] = count( $plans );
		return $response( 200, $body );
	}

	if ( 'GET' === $method && '/v2/projects/' . $project_id . '/settings/environment' === $path ) {
		return $response( 200, $envelope( 200, array( 'environment' => 'sandbox' ) ) );
	}

	if ( 'GET' === $method && str_contains( $path, '/merchant-accounts' ) ) {
		if ( 'check_forbidden' === $operation ) {
			return $response(
				403,
				array(
					'ok'         => false,
					'request_id' => $forbidden_request_id,
					'code'       => 403,
					'error'      => array( 'error_code' => 'FORBIDDEN' ),
				)
			);
		}

		$body          = $envelope(
			200,
			array(
				'nowpayments' => array(
					'installed_merchant_accounts' => array(
						array(
							'merchant_account_id'  => $merchant_account_ids['nowpayments'],
							'provider'             => 'nowpayments',
							'label'                => 'Cryptocurrency',
							'active'               => true,
							'environment'          => 'sandbox',
							'supported_currencies' => array( 'USD' ),
						),
						array(
							'merchant_account_id'  => $merchant_account_ids['nowpayments_secondary'],
							'provider'             => 'nowpayments',
							'label'                => 'Cryptocurrency backup',
							'active'               => true,
							'environment'          => 'sandbox',
							'supported_currencies' => array( 'USD' ),
						),
					),
				),
				'paystack'    => array(
					'installed_merchant_accounts' => array(
						array(
							'merchant_account_id'  => $merchant_account_ids['paystack'],
							'provider'             => 'paystack',
							'label'                => 'Paystack',
							'active'               => true,
							'environment'          => 'production',
							'supported_currencies' => array( 'NGN', 'USD' ),
						),
					),
				),
				'fastspring'  => array(
					'installed_merchant_accounts' => array(
						array(
							'merchant_account_id'  => $merchant_account_ids['fastspring'],
							'provider'             => 'fastspring',
							'label'                => 'FastSpring',
							'active'               => true,
							'environment'          => 'production',
							'supported_currencies' => array( 'USD', 'EUR' ),
						),
					),
				),
			)
		);
		$body['total'] = 3;

		return $response( 200, $body );
	}

	if ( 'GET' === $method && preg_match( '#^/v2/projects/' . preg_quote( $project_id, '#' ) . '/payment-requests/[0-9a-f-]{36}$#', $path ) ) {
		if ( 'save_scoped' === $operation ) {
			return $response(
				403,
				array(
					'ok'         => false,
					'request_id' => $scoped_request_id,
					'code'       => 403,
					'error'      => array( 'error_code' => 'FORBIDDEN' ),
				)
			);
		}

		return $response(
			404,
			array(
				'ok'         => false,
				'request_id' => wp_generate_uuid4(),
				'code'       => 404,
				'error'      => array( 'error_code' => 'NOT_FOUND' ),
			)
		);
	}

	if ( 'POST' === $method && '/v2/projects/' . $project_id . '/reports' === $path ) {
		$options = new OptionRepository();
		$options->save( array_merge( $options->all(), array( 'webhook_retention_days' => 17 ) ) );
		$body    = json_decode( (string) ( $request['body'] ?? '' ), true );
		$encoded = wp_json_encode( $body, JSON_UNESCAPED_SLASHES );
		$logs    = is_string( $body['console_logs'] ?? null ) ? json_decode( $body['console_logs'], true ) : null;

		if ( ! is_array( $body )
			|| 'platform' !== ( $body['target'] ?? null )
			|| '' === (string) ( $body['title'] ?? '' )
			|| '' === (string) ( $body['description'] ?? '' )
			|| ! is_string( $body['console_logs'] ?? null )
			|| strlen( $body['console_logs'] ) > PluginConfiguration::MAX_REPORT_CONSOLE_BYTES
			|| ! is_array( $logs )
			|| count( $logs ) > 5
			|| ! is_array( $body['metadata'] ?? null )
			|| ! is_string( $encoded )
			|| ! str_contains( $encoded, ApiConfiguration::base_url() . '/v2/projects/' . $project_id . '/' )
			|| str_contains( $encoded, $api_key )
			|| str_contains( $encoded, $secret )
		) {
			$fail( 'support report payload is incomplete or not redacted' );
		}

		if ( 'submit_report_failed' === $operation ) {
			return $response(
				429,
				array(
					'ok'         => false,
					'request_id' => $report_failure_id,
					'code'       => 429,
					'error'      => array( 'error_code' => 'RATE_LIMITED' ),
				)
			);
		}

		if ( 'submit_report_minimal' === $operation ) {
			$body               = $envelope( 201, array( 'id' => $report_id ) );
			$body['request_id'] = $report_malformed_id;

			return $response( 201, $body );
		}

		$body               = $envelope(
			201,
			array(
				'id'         => $report_id,
				'title'      => 'BotSubscription Checkout diagnostic',
				'created_at' => gmdate( 'c' ),
			)
		);
		$body['request_id'] = $report_request_id;

		return $response( 201, $body );
	}

	if ( 'POST' === $method && str_ends_with( $path, '/integrations/webhooks' ) ) {
		$options = new OptionRepository();
		$options->save( array_merge( $options->all(), array( 'attempt_retention_days' => 11 ) ) );
		if ( 'save_local_connection' === $operation ) {
			$fail( 'Loopback checkout must skip webhook registration.' );
		}
		if ( 'save_connection_webhook_failed' === $operation ) {
			$failure                           = $response(
				503,
				array(
					'ok'         => false,
					'request_id' => wp_generate_uuid4(),
					'code'       => 503,
					'error'      => array( 'error_code' => 'UPSTREAM_UNAVAILABLE' ),
				)
			);
			$failure['headers']['retry-after'] = '3600';
			return $failure;
		}

		$body = json_decode( (string) ( $request['body'] ?? '' ), true );
		if ( ! is_array( $body ) || ! str_contains( (string) ( $body['url'] ?? '' ), '/botsubscription-checkout/v1/webhooks' ) ) {
			$fail( 'webhook registration URL is invalid' );
		}

		return $response(
			201,
			$envelope(
				201,
				array(
					'id'     => $webhook_id,
					'url'    => (string) $body['url'],
					'secret' => $secret,
				)
			)
		);
	}

	if ( 'POST' === $method && str_ends_with( $path, '/integrations/webhooks/' . $webhook_id . '/test' ) ) {
		return $response( 202, $envelope( 202, array( 'status' => 'queued' ) ) );
	}

	if ( 'DELETE' === $method && str_ends_with( $path, '/integrations/webhooks/' . $webhook_id ) ) {
		return $response( 204 );
	}

	$fail( 'unexpected admin upstream request: ' . $method . ' ' . $url );
};

if ( 'reset' === $operation ) {
	$settings = ( new OptionRepository() )->all();

	$settings['project_id'] = '';
	$settings['api_key']    = '';

	$settings['webhook_id']          = '';
	$settings['webhook_secret']      = '';
	$settings['webhook_auto_repair'] = true;

	$settings['checkout_page_id'] = 0;
	$settings['debug_enabled']    = false;

	$settings['last_health_check_at']          = '';
	$settings['last_health_check_code']        = '';
	$settings['last_health_check_stage']       = '';
	$settings['last_health_check_http_status'] = 0;
	$settings['last_health_check_request_id']  = '';
	$settings['last_health_check_target']      = '';

	$settings['last_webhook_registration_at']          = '';
	$settings['last_webhook_registration_code']        = '';
	$settings['last_webhook_registration_http_status'] = 0;
	$settings['last_webhook_registration_request_id']  = '';

	$settings['last_support_report_at']          = '';
	$settings['last_support_report_code']        = '';
	$settings['last_support_report_http_status'] = 0;
	$settings['last_support_report_request_id']  = '';
	$settings['last_support_report_id']          = '';
	( new OptionRepository() )->save( $settings );
	delete_option( PluginConfiguration::API_DIAGNOSTICS_OPTION );
	delete_transient( 'botsubscription_checkout_storefront' );
	delete_transient( Client::PREFERRED_ORIGIN_TRANSIENT );
	fwrite( STDOUT, "Admin flow reset.\n" );
	exit( 0 );
}

$render_admin = static function ( string $section = 'health' ) use ( $protector ): string {
	$options    = new OptionRepository();
	$redactor   = new Redactor();
	$traces     = new ApiTraceRecorder( $redactor );
	$logger     = new Logger( $options, $redactor );
	$client     = new Client( $options, $protector, $logger, $traces );
	$storefront = new StorefrontService( $client );
	$validator  = new ConnectionValidator( $client, $storefront );
	$webhooks   = new WebhookRegistrationService( $options, $protector, $client );
	$page       = new AdminPage( $options, $protector, $validator, $logger, $webhooks, $traces );

	wp_set_current_user( 1 );
	set_current_screen( 'toplevel_page_botsubscription-checkout' );
	ob_start();
	$page->render( $section );

	return (string) ob_get_clean();
};

if ( 'verify_invalid_origin' === $operation ) {
	define( 'BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN', 'http://127.0.0.1:invalid' );
	$page = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_title'  => 'Health check',
			'post_status' => 'publish',
		)
	);

	$config                     = ( new OptionRepository() )->all();
	$config['checkout_page_id'] = $page;
	add_filter( 'pre_option_' . PluginConfiguration::SETTINGS_OPTION, static fn() => $config );
	add_filter( 'page_link', static fn() => 'https://store.example.org/checkout/' );
	add_filter(
		'pre_option_' . \BotSubscription\Checkout\Auth\WebsiteProof::OPTION,
		static fn() => array(
			'project'  => $config['project_id'],
			'hostname' => 'store.example.org',
		)
	);
	$health = $render_admin();
	$assert( str_contains( $health, 'Invalid development API override' ) && str_contains( $health, 'Unavailable' ) && str_contains( $health, 'Reconcile pending checkouts' ), 'invalid origin keeps health recovery controls available' );
	wp_delete_post( $page, true );
	exit( 0 );
}

if ( 'verify_proof_routing' === $operation ) {
	$_SERVER['HTTPS'] = 'on';
	$core_url         = static fn() => 'https://example.org/wp/';
	add_filter( 'site_url', $core_url );
	foreach ( array( 'https://example.org/', 'https://shop.example.org/', 'https://example.net/', 'https://example.org/store/' ) as $home ) {
		$public_url = static fn() => $home;
		add_filter( 'home_url', $public_url );
		$website    = $render_admin( 'website' );
		remove_filter( 'home_url', $public_url );
		$subdirectory = str_ends_with( $home, '/store/' );
		$assert( str_contains( $website, 'data-bs-website' ), 'verification remains available regardless of routing' );
		$assert( str_contains( $website, 'Verification uses the domain root.' ) === $subdirectory, 'only a non-root public home needs routing guidance' );
		if ( $subdirectory ) {
			$assert( str_contains( $website, is_multisite() ? 'own subdomain or mapped domain' : 'Ask your host to route' ), 'routing guidance reflects the site type' );
		}
	}
	remove_filter( 'site_url', $core_url );
	unset( $_SERVER['HTTPS'] );
	WP_CLI::success( 'Website proof guidance follows the public home URL.' );
	exit( 0 );
}

if ( 'verify_local_connection' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$markup   = $render_admin();
	$assert( 'OK' === $settings['last_health_check_code'] && '' === $settings['webhook_id'], 'Loopback checkout keeps verified credentials without registration.' );
	$assert( '' === $settings['last_webhook_registration_at'] && false === wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ), 'Loopback checkout does not attempt or schedule webhook registration.' );
	$assert( str_contains( $markup, 'Local polling only' ) && ! str_contains( $markup, 'Retry webhook registration' ) && ! str_contains( $markup, 'no verified webhook' ), 'Local polling has an actionable readiness state.' );
	exit( 0 );
}

if ( 'verify_invalid' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( '2026-01-01 01:00:00' === $settings['last_reconciliation_at'], 'failed validation preserves concurrent settings' );
	$assert( '' === $settings['project_id'], 'invalid project credentials were persisted' );
	$assert( '' === $settings['api_key'], 'invalid API key was persisted' );
	$assert( 'UNAUTHORIZED' === $settings['last_health_check_code'], 'invalid credential failure code was not persisted' );
	$assert( 'plans' === $settings['last_health_check_stage'], 'invalid credential failure stage was not persisted' );
	$assert( 401 === (int) $settings['last_health_check_http_status'], 'invalid credential HTTP status was not persisted' );
	$assert( $unauthorized_request_id === $settings['last_health_check_request_id'], 'invalid credential request ID was not persisted' );
	$assert( 'candidate' === $settings['last_health_check_target'], 'candidate validation target was not persisted' );
	$markup = $render_admin();
	$assert( str_contains( $markup, 'The API key was rejected' ), 'invalid credential guidance is not actionable' );
	$assert( ! str_contains( $markup, $invalid_api_key ), 'invalid API key appears in administrator output' );
	$assert( ! str_contains( $render_admin( 'connection' ), 'Verify your website first' ), 'disconnected connection screen stays focused on connecting credentials first' );
	$_SERVER['HTTPS']     = 'on';
	$site_url             = static fn() => 'https://shop.example.org';
	add_filter( 'home_url', $site_url );
	$disconnected_website = $render_admin( 'website' );
	remove_filter( 'home_url', $site_url );
	unset( $_SERVER['HTTPS'] );
	$assert( str_contains( $disconnected_website, 'Connect your project first' ) && str_contains( $disconnected_website, 'class="bs-website-advanced"' ), 'disconnected website screen directs admins to connect first and keeps one-time keys under advanced disclosure' );
	$overview_markup = $render_admin( 'overview' );
	$assert( str_contains( $overview_markup, 'href="https://dash.botsubscription.com"' ) && str_contains( $overview_markup, 'Manage plans, payment providers, and project settings in BotSubscription.' ), 'admin header and overview link directly to the BotSubscription Dashboard' );
	$assert( 1 === preg_match( '#</a>\s*<span class="bs-admin-version"><span class="screen-reader-text">Plugin version </span>v' . preg_quote( BOTSUBSCRIPTION_CHECKOUT_VERSION, '#' ) . '</span>\s*</span>\s*<span class="bs-admin-environment">#', $overview_markup ), 'admin header shows the plugin version beside the logo, before the environment badge' );
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$menu_options = new OptionRepository();
	$menu_redact  = new Redactor();
	$menu_traces  = new ApiTraceRecorder( $menu_redact );
	$menu_logger  = new Logger( $menu_options, $menu_redact );
	$menu_client  = new Client( $menu_options, $protector, $menu_logger, $menu_traces );
	$menu_page    = new AdminPage(
		$menu_options,
		$protector,
		new ConnectionValidator( $menu_client, new StorefrontService( $menu_client ) ),
		$menu_logger,
		new WebhookRegistrationService( $menu_options, $protector, $menu_client ),
		$menu_traces
	);
	$menu_page->add_page();
	$dashboard_submenus = array_filter(
		$GLOBALS['submenu']['botsubscription-checkout'] ?? array(),
		static fn( array $item ): bool => 'https://dash.botsubscription.com' === ( $item[2] ?? '' )
	);
	$assert( array() !== $dashboard_submenus, 'sidebar submenu preserves the exact HTTPS BotSubscription Dashboard URL' );
	fwrite( STDOUT, "Invalid credentials were rejected before storage.\n" );
	exit( 0 );
}

if ( 'verify_scoped_rejected' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( '' === $settings['project_id'], 'restricted project credentials were persisted' );
	$assert( '' === $settings['api_key'], 'restricted API key was persisted' );
	$assert( 'FORBIDDEN' === $settings['last_health_check_code'], 'restricted API key failure code was not persisted' );
	$assert( 'reconciliation' === $settings['last_health_check_stage'], 'restricted API key failure stage was not persisted' );
	$assert( 403 === (int) $settings['last_health_check_http_status'], 'restricted API key HTTP status was not persisted' );
	$assert( $scoped_request_id === $settings['last_health_check_request_id'], 'restricted API key request ID was not persisted' );
	$assert( str_contains( $render_admin(), 'unrestricted payment reconciliation' ), 'restricted API key guidance is not actionable' );
	fwrite( STDOUT, "Restricted API keys are rejected before storage.\n" );
	exit( 0 );
}

if ( 'verify_saved' === $operation ) {
	$timer = new \BotSubscription\Checkout\Support\CheckoutTiming();
	$timer->start( 'website' );
	$timer->finish( false, 503 );
	$timed = $render_admin( 'support' );
	$assert( str_contains( $timed, 'Checkout timings' ) && str_contains( $timed, 'HTTP 503' ) && str_contains( $timed, '<dt>Website verification</dt>' ), 'support shows failed checkout steps' );
	$overlapping = new \BotSubscription\Checkout\Support\CheckoutTiming();
	( new \BotSubscription\Checkout\Support\CheckoutTiming() )->finish( true, 201 );
	$overlapping->finish( false, 409 );
	$assert( array( 409, 201, 503 ) === array_column( \BotSubscription\Checkout\Support\CheckoutTiming::recent(), 'status' ), 'overlapping submissions retain independent timing records' );
	for ( $i = 0; $i < 13; ++$i ) {
		( new \BotSubscription\Checkout\Support\CheckoutTiming() )->finish( false, 201 );
	}
	$assert( 12 === count( \BotSubscription\Checkout\Support\CheckoutTiming::recent() ), 'timing history stays bounded' );
	\BotSubscription\Checkout\Support\CheckoutTiming::prune( true );
	$assert( array() === \BotSubscription\Checkout\Support\CheckoutTiming::recent(), 'timings cleared on disconnect' );
	$assert( ! str_contains( $render_admin( 'website' ), 'data-bs-website' ), 'HTTP does not offer verification' );
	$_SERVER['HTTPS'] = 'on';
	$site_url         = static fn() => 'https://shop.example.org';
	add_filter( 'home_url', $site_url );
	$website          = $render_admin( 'website' );
	remove_filter( 'home_url', $site_url );
	unset( $_SERVER['HTTPS'] );
	$assert( str_contains( $website, 'data-bs-website' ) && ! str_contains( $website, 'name="key"' ) && ! str_contains( $website, 'bs-website-advanced' ) && ! str_contains( $website, $api_key ), 'connected website wizard uses saved credentials privately' );
	$assert( str_contains( $website, 'data-bs-replace hidden' ) && str_contains( $website, 'name="confirm_replace"' ) && str_contains( $website, 'value="replace" hidden disabled' ), 'website wizard keeps domain replacement behind an explicit confirmation control' );
	$settings = ( new OptionRepository() )->all();
	$assert( true === $settings['hide_coupon_field'], 'coupon visibility was not saved' );
	$assert( 1 === preg_match( '/<input\b[^>]*name="hide_coupon_field"[^>]*\schecked\s*=/', $render_admin( 'checkout' ) ), 'coupon visibility control was not checked' );
	$assert( $project_id === $settings['project_id'], 'verified project was not saved' );
	$assert( $api_key === $protector->decrypt( (string) $settings['api_key'] ), 'verified API key was not protected and saved' );
	$assert( 'OK' === $settings['last_health_check_code'], 'successful pre-save validation was not persisted' );
	$assert( 'stored' === $settings['last_health_check_target'], 'successful connection was not marked as stored' );
	$assert( 'sandbox' === $settings['last_health_check_environment'] && 2 === (int) $settings['last_health_check_merchant_account_count'], 'connection counts matching accounts independently of the provider total' );
	$assert( 1 === (int) $settings['last_health_check_without_chats'] && str_contains( $render_admin(), 'Plans without chat access: 1' ), 'successful connection warns about plans without chat targets' );
	$assert( $webhook_id === $settings['webhook_id'], 'webhook was not registered automatically after connection' );
	$assert( 11 === $settings['attempt_retention_days'], 'registration preserves concurrent retention edits' );
	$assert( '2026-01-01 02:00:00' === $settings['last_reconciliation_at'], 'successful validation preserves concurrent settings' );
	$assert( $secret === $protector->decrypt( (string) $settings['webhook_secret'] ), 'automatic webhook secret was not protected' );
	$markup = $render_admin( 'connection' );
	$assert( str_contains( $markup, 'API credentials passed the last connection check' ), 'verified API credential indicator is missing' );
	$overview = $render_admin( 'overview' );
	foreach ( array( 'connection', 'checkout', 'pages', 'data', 'health', 'support' ) as $section ) {
		$assert( str_contains( $overview, AdminPage::url( $section ) ), 'overview links to each administration page' );
	}
	$assert( ! str_contains( $overview, '<form' ) && ! str_contains( $markup, 'name="hide_coupon_field"' ), 'overview and connection do not include unrelated settings' );
	$assert( str_contains( $render_admin( 'data' ), 'name="attempt_retention_days"' ) && ! str_contains( $render_admin( 'data' ), 'name="checkout_page_id"' ), 'retention settings have a dedicated form' );
	$markup .= $render_admin() . $render_admin( 'support' );
	$assert( str_contains( $markup, '<details class="botsubscription-checkout-disconnect">' ), 'credential removal is separate from ordinary settings' );
	$assert( str_contains( $markup, 'Before going live, test sign-in, a sandbox payment' ), 'API readiness must not imply a verified purchase' );
	$assert( str_contains( $markup, 'Scheduled; execution not verified' ), 'scheduled task evidence must not imply successful execution' );
	$assert( str_contains( $markup, 'Delivery has not been observed.' ), 'registered webhook without receipt must explain the delivery evidence gap' );
	$assert( str_contains( $markup, 'An API key is saved securely' ), 'saved API key indicator is missing' );
	$assert( 1 === preg_match( '/id="botsubscription-project-id"[^>]*disabled/', $markup ), 'saved project field is not disabled' );
	$assert( 1 === preg_match( '/id="botsubscription-api-key"[^>]*disabled/', $markup ), 'saved API key field is not disabled' );
	$assert( 0 === preg_match( '/id="botsubscription-project-id"[^>]*name="project_id"/', $markup ), 'saved project field remains submittable' );
	$assert( 0 === preg_match( '/id="botsubscription-api-key"[^>]*name="api_key"/', $markup ), 'saved API key field remains submittable' );
	$assert( str_contains( $markup, 'Saved securely. Remove credentials to change.' ), 'locked API key guidance is missing' );
	$assert( str_contains( $markup, 'Remove saved credentials' ), 'credential removal flow is not discoverable' );
	$assert( ! str_contains( $markup, 'Retry webhook registration' ), 'webhook retry is shown after automatic registration succeeded' );
	$assert( str_contains( $markup, 'Download redacted support report' ), 'support report action is not discoverable' );
	$assert( str_contains( $markup, 'Report diagnostics to BotSubscription' ), 'direct support report action is not discoverable' );
	$assert( ! str_contains( $markup, $api_key ), 'administrator output reveals the API key' );
	$assert( ! str_contains( $markup, 'PROBE_NOT_FOUND' ) && ! str_contains( $markup, '>NOT_FOUND<' ), 'expected reconciliation probe is presented as an API failure' );
	$traces       = new ApiTraceRecorder( new Redactor() );
	$reference    = wp_generate_uuid4();
	$request_body = array(
		'plan_id' => $reference,
		'email'   => 'private-field',
	);
	$traces->record( 'GET', 'https://api.example.test/oauth/session', wp_generate_uuid4(), array(), null, 200, '{"data":{"display_name":"private login"}}', array(), 'OK', 20 );
	$traces->record( 'GET', 'https://api.example.test/plans', wp_generate_uuid4(), array(), null, 502, 'private proxy page', array(), 'MALFORMED_RESPONSE', 20 );
	$traces->record( 'POST', 'https://api.example.test/payment-requests', $reference, array(), $request_body, 400, '{"error":{"message":"Paystack key sk_test_0123456789abcdef rejected for buyer@example.test","error_code":"BAD_REQUEST","detail":"private response detail"}}', array(), 'BAD_REQUEST', 20 );
	$stored = wp_json_encode( get_option( PluginConfiguration::API_DIAGNOSTICS_OPTION ) );
	$assert( ! str_contains( $stored, 'private-field' ) && ! str_contains( $stored, 'private response detail' ) && ! str_contains( $stored, 'private login' ) && ! str_contains( $stored, 'private proxy page' ), 'diagnostics persisted private fields or non-JSON response text' );
	$assert( ! str_contains( $stored, 'sk_test_0123456789abcdef' ) && ! str_contains( $stored, 'buyer@example.test' ), 'diagnostics persisted a credential or address from an upstream error message' );
	$errors = $render_admin( 'support' );
	$assert( str_contains( $errors, 'Recent API errors' ) && str_contains( $errors, $reference ) && str_contains( $errors, 'BAD_REQUEST' ), 'support references identify recent API errors' );
	$assert( str_contains( $errors, 'Paystack key [redacted] rejected for [redacted]' ), 'support shows the redacted upstream error message' );
	$assert( str_contains( $errors, '&quot;support_reference&quot;: &quot;' . $reference ) && str_contains( $errors, 'data-bs-copy=' ), 'support details can be copied with their reference' );
	$assert( strpos( $errors, 'Recent API errors' ) < strpos( $errors, 'Report a problem' ), 'recent API errors are visible before the report card' );
	$assert( str_contains( $errors, 'plan_id' ) && str_contains( $errors, 'body_sha256' ) && ! str_contains( $errors, 'private-field' ) && ! str_contains( $errors, 'private response detail' ) && ! str_contains( $errors, 'https://api.example.test/payment-requests' ), 'support details contain only selected fields' );
	$assert( str_contains( $errors, wp_date( (string) get_option( 'date_format' ) ) ) && 1 !== preg_match( '/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/', $errors ), 'support times use the site date and time settings' );
	$schedules = array();
	foreach ( array( PluginConfiguration::RECONCILIATION_HOOK, PluginConfiguration::CLEANUP_HOOK ) as $hook ) {
		$schedules[ $hook ] = wp_get_scheduled_event( $hook );
		$assert( false !== $schedules[ $hook ], 'operational schedule fixture is missing' );
		wp_clear_scheduled_hook( $hook );
	}
	$missing_markup = $render_admin();
	$assert( str_contains( $missing_markup, 'Background payment recovery is missing or overdue.' ), 'missing recovery schedule must have actionable guidance' );
	$assert( str_contains( $missing_markup, 'Privacy cleanup is missing or overdue.' ), 'missing cleanup schedule must have actionable guidance' );
	$assert( strpos( $missing_markup, 'Privacy cleanup is missing or overdue.' ) < strpos( $missing_markup, 'bs-admin-card' ), 'privacy cleanup fault must precede settings' );
	$assert( 2 === substr_count( $missing_markup, 'Error: task is not scheduled' ), 'missing schedules must be visible in readiness details' );
	$assert( str_contains( $missing_markup, 'Restore missing schedules' ), 'missing schedule repair action is not discoverable' );
	$repair_redirect = static function ( string $location ): never {
		throw new RuntimeException( $location );
	};
	$repair_die      = static function (): Closure {
		return static function (): never {
			throw new RuntimeException( 'repair_denied' );
		};
	};
	$repair_http     = static function () use ( $fail ): never {
		$fail( 'local schedule repair made an HTTP request' );
	};
	add_filter( 'wp_redirect', $repair_redirect, -100 );
	add_filter( 'wp_die_handler', $repair_die );
	add_filter( 'pre_http_request', $repair_http, -100 );
	$repair = static function () use ( $assert ): string {
		try {
			do_action( 'admin_post_' . ConnectionController::RESTORE_SCHEDULES_ACTION );
		} catch ( RuntimeException $exception ) {
			return $exception->getMessage();
		}
		$assert( false, 'schedule repair did not redirect or deny access' );
		return '';
	};
	wp_set_current_user( 0 );
	$assert( 'repair_denied' === $repair(), 'schedule repair allowed an unauthorized user' );
	wp_set_current_user( 1 );
	$_REQUEST['_wpnonce'] = 'invalid';
	$assert( 'repair_denied' === $repair(), 'schedule repair allowed an invalid nonce' );
	foreach ( array(
		array( SupportController::SUBMIT_ACTION, 'confirm_support_report', 'support_report_confirmation_required' ),
		array( ConnectionController::REMOVE_CREDENTIALS_ACTION, 'confirm_remove_credentials', 'credential_removal_confirmation_required' ),
	) as list( $sensitive_action, $confirmation, $expected ) ) {
		foreach ( array( '1', '1!', array( '1' ) ) as $value ) {
			$_POST[ $confirmation ] = $value;
			$_REQUEST['_wpnonce']   = '1' === $value ? 'invalid' : wp_create_nonce( $sensitive_action );
			try {
				do_action( 'admin_post_' . $sensitive_action );
				$fail( 'sensitive action must stop without a valid nonce and explicit confirmation' );
			} catch ( RuntimeException $exception ) {
				$assert( str_contains( $exception->getMessage(), '1' === $value ? 'repair_denied' : $expected ), 'invalid authorization or confirmation was accepted' );
			}
		}
		unset( $_POST[ $confirmation ] );
	}
	foreach ( $schedules as $hook => $event ) {
		$assert( false === wp_next_scheduled( $hook ), 'denied repair changed a schedule' );
	}
	$_REQUEST['_wpnonce'] = wp_create_nonce( ConnectionController::RESTORE_SCHEDULES_ACTION );
	$assert( str_contains( $repair(), 'schedules_restored' ), 'missing schedules were not restored' );
	$repaired = array();
	foreach ( $schedules as $hook => $event ) {
		$repaired[ $hook ] = wp_get_scheduled_event( $hook );
		$assert( $event->schedule === $repaired[ $hook ]->schedule, 'restored recurrence differs from activation' );
	}
	$assert( str_contains( $repair(), 'schedules_restored' ), 'repeated repair failed' );
	foreach ( $repaired as $hook => $event ) {
		$assert( wp_next_scheduled( $hook ) === $event->timestamp, 'repeated repair changed an existing timestamp' );
	}
	wp_clear_scheduled_hook( PluginConfiguration::CLEANUP_HOOK );
	$assert( str_contains( $repair(), 'schedules_restored' ), 'single missing schedule was not restored' );
	$assert( wp_next_scheduled( PluginConfiguration::RECONCILIATION_HOOK ) === $repaired[ PluginConfiguration::RECONCILIATION_HOOK ]->timestamp, 'single schedule repair changed another task' );
	$overdue_at = time() - ( 2 * DAY_IN_SECONDS );
	wp_clear_scheduled_hook( PluginConfiguration::RECONCILIATION_HOOK );
	wp_schedule_event( $overdue_at, 'hourly', PluginConfiguration::RECONCILIATION_HOOK );
	$assert( str_contains( $repair(), 'schedules_restored' ), 'repair rejected an existing overdue task' );
	$assert( wp_next_scheduled( PluginConfiguration::RECONCILIATION_HOOK ) === $overdue_at, 'repair hid an overdue task by resetting its timestamp' );
	$_REQUEST['_wpnonce'] = wp_create_nonce( ConnectionController::RECONCILE_ACTION );
	foreach ( array( 'reconciliation_scheduled', 'reconciliation_queued' ) as $expected ) {
		try {
			do_action( 'admin_post_' . ConnectionController::RECONCILE_ACTION );
			$fail( 'manual reconciliation did not redirect' );
		} catch ( RuntimeException $exception ) {
			$assert( AdminPage::url( 'health', $expected ) === $exception->getMessage(), 'manual reconciliation collided with another job' );
		}
	}
	wp_clear_scheduled_hook( PluginConfiguration::RECONCILIATION_HOOK );
	$assert( false === wp_next_scheduled( PluginConfiguration::RECONCILIATION_HOOK ), 'manual checks masked missing hourly schedule' );
	wp_clear_scheduled_hook( PluginConfiguration::RECONCILIATION_HOOK, array( 'manual' ) );
	$save_section = static function ( string $section, string $nonce_section, ?int $page = null, ?string $snapshot = null ) use ( $assert ): string {
		$action = 'botsubscription_checkout_save_settings';
		$_POST  = array(
			'settings_section'       => $section,
			'attempt_retention_days' => 19,
			'project_id'             => wp_generate_uuid4(),
		);
		if ( null !== $page ) {
			$_POST['checkout_page_id'] = (string) $page;
		}
		if ( null !== $snapshot ) {
			$_POST[ $section . '_snapshot' ] = $snapshot;
			if ( 'data' === $section ) {
				$_POST['delete_on_uninstall'] = '1';
			}
		}
		$_REQUEST['_wpnonce'] = wp_create_nonce( $action . '_' . $nonce_section );
		try {
			do_action( 'admin_post_' . $action );
		} catch ( RuntimeException $exception ) {
			return $exception->getMessage();
		}
		$assert( false, 'settings save did not redirect or deny access' );
		return '';
	};
	$options      = new OptionRepository();
	$assert( 'repair_denied' === $save_section( 'data', 'checkout' ) && $settings === $options->all(), 'a checkout nonce allowed a data settings change' );
	$options->save( array_merge( $settings, array( 'delete_on_uninstall' => true ) ) );
	preg_match( '/name="data_snapshot" value="([a-f0-9]+)"/', $render_admin( 'data' ), $data_snapshot );
	$refuse = static fn( $value, $old ) => $old;
	add_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $refuse, 10, 2 );
	$assert( AdminPage::url( 'data', 'settings_not_saved' ) === $save_section( 'data', 'data' ) && $options->delete_on_uninstall(), 'a refused deletion opt-out reports the failure' );
	$assert( AdminPage::url( 'checkout', 'settings_not_saved' ) === $save_section( 'checkout', 'checkout' ), 'a refused checkout change reports the failure' );
	remove_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $refuse );
	$assert( AdminPage::url( 'data', 'saved' ) === $save_section( 'data', 'data' ), 'data settings did not return to the correct page' );
	$assert( AdminPage::url( 'data', 'saved' ) === $save_section( 'data', 'data' ) && ! $options->delete_on_uninstall(), 'an unchanged save succeeds' );
	$after_data = $options->all();
	$assert( AdminPage::url( 'data', 'data_settings_changed' ) === $save_section( 'data', 'data', null, $data_snapshot[1] ) && ! $options->delete_on_uninstall(), 'a stale data form cannot restore deletion on uninstall' );
	$assert( 19 === $after_data['attempt_retention_days'] && $after_data['hide_coupon_field'] && $settings['project_id'] === $after_data['project_id'], 'data settings affected the checkout or connection' );
	$draft = wp_insert_post(
		array(
			'post_type'  => 'page',
			'post_title' => 'Checkout draft',
		)
	);
	preg_match( '/name="checkout_snapshot" value="([a-f0-9]+)"/', $render_admin( 'checkout' ), $snapshot );
	$assert( $draft > 0 && AdminPage::url( 'checkout', 'saved' ) === $save_section( 'checkout', 'checkout', $draft, $snapshot[1] ), 'could not assign draft' );
	$assert( AdminPage::url( 'checkout', 'checkout_settings_changed' ) === $save_section( 'checkout', 'checkout', 0, $snapshot[1] ), 'a stale settings tab cannot clear the assigned page' );
	$assert( AdminPage::url( 'checkout', 'saved' ) === $save_section( 'checkout', 'checkout' ), 'checkout settings did not return to the correct page' );
	$after_checkout = $options->all();
	$assert( $draft === $after_checkout['checkout_page_id'], 'omitting the selection cleared a draft' );
	$_REQUEST['_wpnonce'] = wp_create_nonce( ConnectionController::PREPARE_DESIGN_ACTION );
	$_GET['page_id']      = (string) ( $draft + 1 );
	try {
		do_action( 'admin_post_' . ConnectionController::PREPARE_DESIGN_ACTION );
		$fail( 'stale design link did not stop' );
	} catch ( RuntimeException $exception ) {
		$assert( AdminPage::url( 'checkout', 'checkout_settings_changed' ) === $exception->getMessage() && '' === get_post_field( 'post_content', $draft ), 'a stale design link cannot change the newly assigned checkout' );
	}
	unset( $_GET['page_id'] );
	$no_link   = static fn() => '';
	add_filter( 'get_edit_post_link', $no_link );
	$no_editor = $render_admin( 'checkout' );
	remove_filter( 'get_edit_post_link', $no_link );
	$assert( ! str_contains( $no_editor, 'href=""' ) && ! str_contains( $no_editor, ConnectionController::PREPARE_DESIGN_ACTION ) && str_contains( $no_editor, 'Ask a page editor' ), 'checkout offered an unavailable editor' );
	preg_match( '/name="checkout_snapshot" value="([a-f0-9]+)"/', $no_editor, $snapshot );
	$save_section( 'checkout', 'checkout', 0, $snapshot[1] );
	$assert( 0 === $options->all()['checkout_page_id'], 'explicitly clearing the selection failed' );
	$deny_pages = static function ( array $caps ): array {
		unset( $caps['edit_pages'], $caps['edit_others_pages'] );
		return $caps;
	};
	add_filter( 'user_has_cap', $deny_pages );
	$assert( ! str_contains( $render_admin( 'checkout' ), ConnectionController::CREATE_PAGE_ACTION ), 'draft creation was offered without page permissions' );
	$_REQUEST['_wpnonce'] = wp_create_nonce( ConnectionController::CREATE_PAGE_ACTION );
	try {
		do_action( 'admin_post_' . ConnectionController::CREATE_PAGE_ACTION );
		$fail( 'draft creation did not stop' );
	} catch ( RuntimeException $exception ) {
		$assert( 'repair_denied' === $exception->getMessage(), 'draft creation ignored page permissions' );
	}
	$assert( AdminPage::url( 'checkout', 'checkout_design_forbidden' ) === $save_section( 'checkout', 'checkout', $draft ), 'checkout assignment ignored page permissions' );
	remove_filter( 'user_has_cap', $deny_pages );
	$posts = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_status' => 'publish',
			'post_title'  => 'Journal',
		)
	);
	update_option( 'show_on_front', 'page' );
	update_option( 'page_for_posts', $posts );
	$assert( ! str_contains( $render_admin( 'checkout' ), '<option value="' . $posts . '"' ), 'posts index was selectable' );
	$assert( AdminPage::url( 'checkout', 'invalid_page' ) === $save_section( 'checkout', 'checkout', $posts ), 'posts index was accepted as checkout' );
	$after_checkout['checkout_page_id'] = $posts;
	$options->save( $after_checkout );
	$assert( str_contains( $render_admin( 'checkout' ), 'The WordPress posts page cannot' ), 'existing posts index assignment had no warning' );
	update_option( 'page_for_posts', 0 );
	update_option( 'show_on_front', 'posts' );
	wp_delete_post( $posts, true );
	$after_checkout['account_page_ids'] = array( 'billing' => $draft );
	$after_checkout['checkout_page_id'] = 0;
	$options->save( $after_checkout );
	$assert( ! str_contains( $render_admin( 'checkout' ), '<option value="' . $draft . '"' ), 'an assigned account page was offered for checkout' );
	$release = $render_admin( 'pages' );
	$assert( str_contains( $release, 'name="account_pages[billing]"' ) && ! str_contains( $release, 'name="publish_missing"' ), 'a page can be released without a published checkout' );
	preg_match( '/name="page_snapshot" value="([a-f0-9]+)"/', $release, $snapshot );
	$action               = 'botsubscription_checkout_account_pages';
	$_REQUEST['_wpnonce'] = wp_create_nonce( $action );
	foreach ( array( 'invalid_page', 'invalid_account_pages', 'account_pages_released' ) as $expected ) {
		$_POST = array(
			'page_snapshot' => $snapshot[1],
			'account_pages' => array( 'billing' => 0 ),
		);
		if ( 'invalid_page' === $expected ) {
			$_POST['publish_missing'] = 1;
		} elseif ( 'invalid_account_pages' === $expected ) {
			$_POST['account_pages']['documents'] = $draft;
		}
		try {
			do_action( 'admin_post_' . $action );
		} catch ( RuntimeException $exception ) {
			$assert( AdminPage::url( 'pages', $expected ) === $exception->getMessage(), 'without checkout only releasing assignments is allowed' );
		}
	}
	$assert( str_contains( $render_admin( 'checkout' ), '<option value="' . $draft . '"' ), 'a released page is available for checkout' );
	wp_delete_post( $draft, true );
	$broken            = $settings;
	$broken['api_key'] = 'unreadable';
	$options->save( $broken );
	foreach ( array( ConnectionController::TEST_WEBHOOK_ACTION, ConnectionController::UNREGISTER_WEBHOOK_ACTION ) as $action ) {
		$_REQUEST['_wpnonce'] = wp_create_nonce( $action );
		try {
			do_action( 'admin_post_' . $action );
			$fail( 'webhook action must redirect after a key error' );
		} catch ( RuntimeException $exception ) {
			$assert( AdminPage::url( 'health', 'webhook_key_unreadable' ) === $exception->getMessage(), 'unreadable webhook credentials did not show a recovery notice' );
		}
		$assert( $broken === $options->all(), 'unreadable credentials changed the webhook registration' );
	}
	$assert( ! $after_checkout['hide_coupon_field'] && 19 === $after_checkout['attempt_retention_days'] && $settings['api_key'] === $after_checkout['api_key'], 'checkout settings affected data or credentials' );
	$options->save( $settings );
	$_POST = array();
	remove_filter( 'wp_die_handler', $repair_die );
	remove_filter( 'pre_http_request', $repair_http, -100 );
	$disconnect = static function ( $preempt ) use ( $options ) {
		$options->save( array() );
		return $preempt;
	};
	$options->save( $settings );
	$assert( $options->save_result( $settings, array( 'project_id' => $settings['project_id'] ) ), 'unchanged settings remain a successful save' );
	add_filter( 'pre_http_request', $disconnect, 9 );
	add_filter( 'pre_http_request', $http_filter, 10, 3 );
	$_REQUEST['_wpnonce'] = wp_create_nonce( ConnectionController::CHECK_ACTION );
	try {
		do_action( 'admin_post_' . ConnectionController::CHECK_ACTION );
	} catch ( RuntimeException $exception ) {
		$assert( AdminPage::url( 'connection', 'connection_not_saved' ) === $exception->getMessage(), 'stale validation must report the changed connection' );
	}
	remove_filter( 'wp_redirect', $repair_redirect, -100 );
	remove_filter( 'pre_http_request', $disconnect, 9 );
	remove_filter( 'pre_http_request', $http_filter, 10 );
	$assert( ! $options->has_api_key() && '' === $options->project_id(), 'connection validation cannot restore removed credentials' );
	$options->save( $settings );
	unset( $_REQUEST['_wpnonce'] );
	foreach ( $schedules as $hook => $event ) {
		wp_clear_scheduled_hook( $hook );
	}
	foreach ( $schedules as $hook => $event ) {
		$assert( false === wp_next_scheduled( $hook ), 'rendering readiness must not mutate the schedule' );
		wp_schedule_event( time() - ( 2 * DAY_IN_SECONDS ), $event->schedule, $hook, $event->args );
	}
	$overdue_markup = $render_admin();
	$assert( 2 === substr_count( $overdue_markup, 'Error: task is overdue' ), 'overdue schedules must be visible in readiness details' );
	foreach ( $schedules as $hook => $event ) {
		wp_clear_scheduled_hook( $hook );
		wp_schedule_event( $event->timestamp, $event->schedule, $hook, $event->args );
	}
	fwrite( STDOUT, "Verified credentials and locked-key interface confirmed.\n" );
	exit( 0 );
}

if ( 'verify_auto_webhook_failure' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( $project_id === $settings['project_id'], 'automatic webhook failure discarded the verified project' );
	$assert( $api_key === $protector->decrypt( (string) $settings['api_key'] ), 'automatic webhook failure discarded the verified API key' );
	$assert( '' === $settings['webhook_id'], 'failed automatic webhook registration stored an identifier' );
	$assert( 11 === $settings['attempt_retention_days'], 'failed registration preserves concurrent retention edits' );
	$assert( '' === $settings['webhook_secret'], 'failed automatic webhook registration stored a secret' );
	$assert( true === (bool) $settings['webhook_auto_repair'], 'failed automatic webhook registration disabled self-healing' );
	$assert( '' !== (string) $settings['last_webhook_registration_at'], 'failed automatic webhook registration did not retain its attempt time' );
	$assert( 'UPSTREAM_UNAVAILABLE' === (string) $settings['last_webhook_registration_code'], 'failed automatic webhook registration did not retain its safe error code' );
	$assert( 503 === (int) $settings['last_webhook_registration_http_status'], 'failed automatic webhook registration did not retain its HTTP status' );
	$assert( '' !== (string) $settings['last_webhook_registration_request_id'], 'failed automatic webhook registration did not retain its request ID' );
	$assert( wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ) >= strtotime( $settings['last_webhook_registration_at'] ) + 3600, 'first registration failure respects the service retry delay' );
	wp_clear_scheduled_hook( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
	$settings['last_webhook_registration_at'] = gmdate( 'c', time() - 901 );
	( new OptionRepository() )->save( $settings );
	do_action( 'botsubscription_checkout_webhook_registration_failed', null );
	$assert( wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ) >= strtotime( $settings['last_webhook_registration_at'] ) + 3600, 'a lost repair schedule retains the service delay' );
	$_GET['botsubscription_status'] = 'connection_saved_webhook_failed';
	$markup                         = $render_admin();
	$assert( str_contains( $markup, 'webhook registration failed' ), 'automatic webhook failure guidance is missing' );
	$assert( str_contains( $markup, 'Retry webhook registration now' ), 'automatic webhook failure has no immediate retry action' );
	$assert( str_contains( $markup, 'Critical readiness problem' ), 'missing webhook is not presented as a critical readiness problem' );
	$assert( strpos( $markup, 'Critical readiness problem' ) < strpos( $markup, 'bs-admin-card' ), 'critical webhook notice must precede module navigation and settings' );
	$assert( 1 === substr_count( $markup, 'Critical readiness problem' ), 'critical webhook notice must not be duplicated in its section' );
	$assert( str_contains( $markup, AdminPage::url( 'health' ) ), 'critical notices must link to recovery details' );

	$settings['last_webhook_registration_at'] = gmdate( 'c', time() - 3601 );
	( new OptionRepository() )->save( $settings );
	$limit   = static function () use ( $response ): array {
		$failure                           = $response( 429, array( 'code' => 429 ) );
		$failure['headers']['retry-after'] = '3600';
		return $failure;
	};
	$blocked = static fn( $value, $old ) => $old;
	add_filter( 'pre_http_request', $limit );
	add_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $blocked, 10, 2 );
	$started = time();
	do_action( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
	remove_filter( 'pre_http_request', $limit );
	remove_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $blocked );
	$assert( wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ) >= $started + 3600, 'automatic repair respects a longer upstream delay even if saving fails' );
	add_filter( 'pre_http_request', $http_filter, 10, 3 );
	$refuse  = static function ( $value, $old ) {
		return empty( $value['webhook_id'] ) ? $value : $old;
	};
	$deleted = 0;
	$observe = static function ( $preempt, $request ) use ( &$deleted ) {
		if ( 'DELETE' === $request['method'] ) {
			++$deleted;
		}
		return $preempt;
	};
	add_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $refuse, 10, 2 );
	add_filter( 'pre_http_request', $observe, 9, 2 );
	$repair_started = time();
	do_action( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
	remove_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $refuse, 10 );
	remove_filter( 'pre_http_request', $observe, 9 );
	$assert( 1 === $deleted && '' === ( new OptionRepository() )->all()['webhook_id'] && false !== wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ), 'failed registration storage cleans up the remote webhook and leaves repair scheduled' );
	$assert( wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ) >= $repair_started + PluginConfiguration::WEBHOOK_REPAIR_INTERVAL, 'failed registration storage respects the repair interval' );
	do_action( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
	remove_filter( 'pre_http_request', $http_filter, 10 );
	$repaired = ( new OptionRepository() )->all();
	$assert( $webhook_id === $repaired['webhook_id'], 'automatic webhook repair did not save the recovered webhook' );
	$assert( 'OK' === $repaired['last_webhook_registration_code'], 'automatic webhook repair did not record success' );
	$assert( false === wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ), 'successful webhook repair left a stale retry scheduled' );
	unset( $_GET['botsubscription_status'] );
	$notice_post = array(
		'post_type'   => 'page',
		'post_title'  => 'Checkout notice test',
		'post_status' => 'publish',
	);
	$notice_page = wp_insert_post( $notice_post );

	$child_page = wp_insert_post(
		array(
			'post_type'   => 'page',
			'post_title'  => 'History & receipts',
			'post_status' => 'draft',
			'post_parent' => $notice_page,
		)
	);

	$notice_settings                     = $repaired;
	$notice_settings['checkout_page_id'] = $notice_page;
	$notice_settings['account_page_ids'] = array( 'payment-history' => $child_page );
	$disconnected                        = array_merge(
		$notice_settings,
		array(
			'project_id' => '',
			'api_key'    => '',
		)
	);
	( new OptionRepository() )->save( $disconnected );
	$assert( str_contains( $render_admin(), '<dd class="is-attention">Unavailable</dd>' ), 'published checkout alone cannot enable sign-in' );
	( new OptionRepository() )->save( array_merge( $notice_settings, array( 'last_health_check_code' => 'UPSTREAM_UNAVAILABLE' ) ) );
	$assert( str_contains( $render_admin(), '<dd class="is-ok">Enabled</dd>' ), 'a failed connection check alone does not disable sign-in' );
	( new OptionRepository() )->save( $notice_settings );
	$assert( str_contains( $render_admin(), '<dd class="is-ok">Enabled</dd>' ), 'configured checkout allows customer sign-in' );
	$page_reads   = did_filter( 'get_pages' );
	$pages_markup = $render_admin( 'pages' );
	$assert( 1 === did_filter( 'get_pages' ) - $page_reads, 'account page selectors share one page list' );
	$assert( ! str_contains( $pages_markup, '<option value="' . $notice_page . '"' ), 'checkout cannot be assigned as an account page' );
	$assert( 7 === substr_count( $pages_markup, '<option value="0">Use checkout page</option>' ), 'all account selectors offer the checkout fallback' );
	$assert( 7 === preg_match_all( '/&nbsp;&nbsp;History &(?:amp|#0*38); receipts<\/option>/', $pages_markup ), 'nested drafts under checkout remain selectable with escaped titles' );
	$assert( 1 === substr_count( $pages_markup, '<option value="' . $child_page . '" selected=' ), 'only the assigned section selects the draft' );
	$publish_pages = static function ( array $pages, ?string $stale = null, ?string $expected = null ) use ( $assert, $render_admin ): void {
		preg_match( '/name="page_snapshot" value="([a-f0-9]+)"/', $render_admin( 'pages' ), $snapshot );
		$action               = 'botsubscription_checkout_account_pages';
		$_POST                = array(
			'publish_missing' => '1',
			'account_pages'   => $pages,
			'page_snapshot'   => $stale ?? $snapshot[1],
		);
		$_REQUEST['_wpnonce'] = wp_create_nonce( $action );
		$redirect             = static function ( string $url ): never {
			throw new RuntimeException( $url );
		};
		add_filter( 'wp_redirect', $redirect, -100 );
		try {
			do_action( 'admin_post_' . $action );
		} catch ( RuntimeException $exception ) {
			$assert( AdminPage::url( 'pages', $expected ?? ( null === $stale ? 'account_pages_saved' : 'account_pages_changed' ) ) === $exception->getMessage(), 'account page reassignment failed' );
		} finally {
			remove_filter( 'wp_redirect', $redirect, -100 );
			unset( $_REQUEST['_wpnonce'] );
			$_POST = array();
		}
	};

	$refuse_pages = static fn( $value, $old ) => $old;
	$published    = (int) wp_count_posts( 'page' )->publish;
	add_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $refuse_pages, 10, 2 );
	$publish_pages( array( 'payment-history' => '0' ), null, 'account_pages_failed' );
	$assert( (int) wp_count_posts( 'page' )->publish === $published, 'failed page reassignment stops publication' );
	$publish_pages( array(), null, 'account_pages_failed' );
	$assert( (int) wp_count_posts( 'page' )->publish === $published + 1, 'publication stops after the first failed assignment' );
	remove_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $refuse_pages );
	$publish_pages(
		array(
			'payment-history' => '0',
			'billing'         => (string) $child_page,
		)
	);
	$assignments = ( new OptionRepository() )->all()['account_page_ids'];
	$assert( $assignments['billing'] === $child_page && $assignments['payment-history'] !== $child_page, 'publish ignored the cleared and moved assignment' );
	preg_match( '/name="page_snapshot" value="([a-f0-9]+)"/', $pages_markup, $old_snapshot );
	$published = wp_count_posts( 'page' )->publish;
	$publish_pages( array_fill_keys( array_keys( $assignments ), '0' ), $old_snapshot[1] );
	$current_assignments = ( new OptionRepository() )->all()['account_page_ids'];
	$assert( wp_count_posts( 'page' )->publish === $published && $assignments === $current_assignments, 'stale form cannot replace assigned pages' );
	$publish_pages( array() );
	$assert( ( new OptionRepository() )->all()['account_page_ids'] === $assignments, 'omitted assignments changed during publish' );
	$deny_child = static function ( array $caps, string $cap, int $user_id, array $args ) use ( $child_page ): array {
		return 'edit_post' === $cap && ( $args[0] ?? null ) === $child_page ? array( 'do_not_allow' ) : $caps;
	};
	add_filter( 'map_meta_cap', $deny_child, 10, 4 );
	$assert( ! current_user_can( 'edit_post', $child_page ), 'delegated editor fixture must deny the existing assignment' );
	$publish_pages( $assignments );
	remove_filter( 'map_meta_cap', $deny_child );
	foreach ( array_diff( $assignments, array( $child_page ) ) as $created ) {
		wp_delete_post( $created, true );
	}
	( new OptionRepository() )->save( $notice_settings );
	wp_delete_post( $child_page, true );
	$warning_markup = $render_admin() . $render_admin( 'checkout' ) . $pages_markup;
	$assert( str_contains( $warning_markup, 'Publish missing account pages' ), 'published checkout offers account page provisioning' );
	$assert( 7 === substr_count( $warning_markup, 'account_pages[' ), 'each account section has its own page selector' );
	$assert( str_contains( $warning_markup, 'Local testing mode' ), 'published local checkout must show local customer-login mode' );
	$assert( str_contains( $warning_markup, 'exact host and port' ), 'published local checkout must explain the upstream return-host requirement' );
	$assert( ! str_contains( $warning_markup, 'id="botsubscription-critical-heading"' ), 'ordinary login uncertainty must not produce a critical summary' );
	$assert( strpos( $warning_markup, 'Customer login readiness' ) > strpos( $warning_markup, 'id="botsubscription-readiness"' ), 'ordinary login detail follows the readiness summary' );
	$assert( strpos( $warning_markup, 'Customer login readiness' ) > strpos( $warning_markup, 'bs-admin-technical' ), 'ordinary login detail stays inside technical details' );
	wp_update_post(
		array(
			'ID'          => $notice_page,
			'post_status' => 'draft',
		)
	);
	$blocked_markup = $render_admin( 'checkout' );
	$assert( str_contains( $render_admin(), '<dd class="is-attention">Unavailable</dd>' ), 'draft checkout prevents customer sign-in' );
	$assert( str_contains( $blocked_markup, 'id="botsubscription-critical-heading"' ), 'blocked customer login must have a critical summary' );
	$assert( strpos( $blocked_markup, 'id="botsubscription-critical-heading"' ) < strpos( $blocked_markup, 'bs-admin-card' ), 'blocked customer login must be highlighted before settings' );
	$assert( 1 === substr_count( $blocked_markup, 'notice-error' ), 'blocked login must not repeat a critical notice lower on the page' );
	$assert( ! str_contains( $blocked_markup, 'Publish missing account pages' ), 'account provisioning requires a published checkout' );
	$assert( ! str_contains( $blocked_markup, 'Customer login return URL:' ), 'draft checkout page must not advertise a usable login return URL' );
	$assert( str_contains( $blocked_markup, 'Edit page content' ), 'draft checkout page must retain its edit link' );
	$notice_settings['last_health_check_code'] = 'UPSTREAM_UNAVAILABLE';
	$notice_settings['webhook_id']             = 'invalid-webhook-id';
	( new OptionRepository() )->save( $notice_settings );
	$invalid_webhook_markup = $render_admin( 'checkout' );
	$assert( str_contains( $invalid_webhook_markup, 'Error: saved webhook identifier is invalid' ), 'invalid saved webhook must be reported' );
	$assert( strpos( $invalid_webhook_markup, 'Error: saved webhook identifier is invalid' ) < strpos( $invalid_webhook_markup, 'bs-admin-card' ), 'invalid saved webhook must be highlighted even after a failed connection check' );
	( new OptionRepository() )->save( $repaired );
	wp_delete_post( $notice_page, true );
	fwrite( STDOUT, "Automatic webhook failure preserved the connection, surfaced a critical error, and self-healed.\n" );
	exit( 0 );
}

if ( 'verify_credentials_locked' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( $project_id === $settings['project_id'], 'locked save changed the project' );
	$assert( $api_key === $protector->decrypt( (string) $settings['api_key'] ), 'locked save changed the API key' );
	$assert( 'OK' === $settings['last_health_check_code'], 'locked save changed connection diagnostics' );
	$assert( 'stored' === $settings['last_health_check_target'], 'locked save changed the diagnostic target' );
	$_GET['botsubscription_status'] = 'credentials_locked';
	$markup                         = $render_admin();
	$assert( str_contains( $markup, 'saved project and API key are read-only' ), 'read-only credential guidance is missing' );
	$assert( ! str_contains( $markup, $invalid_api_key ), 'attempted replacement appears in administrator output' );
	fwrite( STDOUT, "Locked credentials rejected an attempted replacement.\n" );
	exit( 0 );
}

if ( 'verify_forbidden' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( $api_key === $protector->decrypt( (string) $settings['api_key'] ), 'stored connection check changed the API key' );
	$assert( 'FORBIDDEN' === $settings['last_health_check_code'], 'permission failure code was not persisted' );
	$assert( 'merchant_accounts' === $settings['last_health_check_stage'], 'permission failure stage was not persisted' );
	$assert( 403 === (int) $settings['last_health_check_http_status'], 'permission failure HTTP status was not persisted' );
	$assert( $forbidden_request_id === $settings['last_health_check_request_id'], 'permission failure request ID was not persisted' );
	$assert( 'stored' === $settings['last_health_check_target'], 'saved connection check target was not persisted' );
	$markup = $render_admin();
	$assert( str_contains( $markup, 'does not have permission to read merchant accounts' ), 'permission failure guidance is not actionable' );
	$assert( str_contains( $markup, $forbidden_request_id ), 'permission failure request ID is not visible' );
	fwrite( STDOUT, "Stored connection failure diagnostics verified.\n" );
	exit( 0 );
}

if ( 'verify_timeout' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( 'UPSTREAM_TIMEOUT' === $settings['last_health_check_code'], 'transport timeout was not categorized safely' );
	$assert( 'plans' === $settings['last_health_check_stage'], 'transport timeout stage was not persisted' );
	$assert( 0 === (int) $settings['last_health_check_http_status'], 'transport timeout invented an HTTP status' );
	$assert( 1 === preg_match( '/^[0-9a-f-]{36}$/', (string) $settings['last_health_check_request_id'] ), 'transport timeout request ID is unavailable' );
	$markup = $render_admin();
	$assert( str_contains( $markup, 'connection to BotSubscription timed out' ), 'transport timeout guidance is not actionable' );
	fwrite( STDOUT, "Transport failure diagnostics verified.\n" );
	exit( 0 );
}

if ( 'verify_report_failed' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( 'RATE_LIMITED' === $settings['last_support_report_code'], 'support report failure code was not persisted' );
	$assert( 429 === (int) $settings['last_support_report_http_status'], 'support report failure status was not persisted' );
	$assert( $report_failure_id === $settings['last_support_report_request_id'], 'support report failure request ID was not persisted' );
	$assert( '' === $settings['last_support_report_id'], 'failed support report stored a report ID' );
	fwrite( STDOUT, "Support report failure diagnostics verified.\n" );
	exit( 0 );
}

if ( 'verify_report_not_submitted' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( '' === $settings['last_support_report_at'], 'unconfirmed support report was attempted' );
	$assert( '' === $settings['last_support_report_code'], 'unconfirmed support report stored a result' );
	fwrite( STDOUT, "Support report consent enforcement verified.\n" );
	exit( 0 );
}

if ( 'verify_minimal_report_response' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( 'OK' === $settings['last_support_report_code'], 'minimal support report response was not accepted' );
	$assert( 201 === (int) $settings['last_support_report_http_status'], 'minimal support report response lost its HTTP status' );
	$assert( $report_malformed_id === $settings['last_support_report_request_id'], 'minimal support report response lost its request ID' );
	$assert( $report_id === $settings['last_support_report_id'], 'minimal support report response lost its report ID' );
	fwrite( STDOUT, "Minimal HTTP 201 support report response verified.\n" );
	exit( 0 );
}

if ( 'verify_report_submitted' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( 'OK' === $settings['last_support_report_code'], 'successful support report result was not persisted' );
	$assert( 201 === (int) $settings['last_support_report_http_status'], 'successful support report status was not persisted' );
	$assert( $report_request_id === $settings['last_support_report_request_id'], 'support report request ID was not persisted' );
	$assert( $report_id === $settings['last_support_report_id'], 'support report ID was not persisted' );
	$assert( 17 === $settings['webhook_retention_days'], 'support reporting preserves concurrent retention edits' );
	$markup = $render_admin( 'support' );
	$assert( str_contains( $markup, $report_id ), 'support report ID is not visible to the administrator' );
	$assert( str_contains( $markup, $report_request_id ), 'support report request ID is not visible to the administrator' );
	fwrite( STDOUT, "Direct redacted support report submission verified.\n" );
	exit( 0 );
}

if ( 'verify_registered' === $operation ) {
	global $wpdb;

	$settings = ( new OptionRepository() )->all();
	$page_id  = (int) $settings['checkout_page_id'];
	$assert( $project_id === $settings['project_id'], 'project changed while its webhook was registered' );
	$assert( 'OK' === $settings['last_health_check_code'], 'readiness check result was not persisted' );
	$assert( $webhook_id === $settings['webhook_id'], 'webhook identifier was not persisted' );
	$assert( $secret === $protector->decrypt( (string) $settings['webhook_secret'] ), 'webhook secret was not protected correctly' );
	$assert( $page_id > 0 && 'page' === get_post_type( $page_id ), 'checkout page was not created' );
	$assert( 'draft' === get_post_status( $page_id ), 'created checkout page is not a draft' );
	$assert( str_contains( $render_admin( 'checkout' ), '<option value="' . $page_id . '" selected=' ), 'created draft is not selected in checkout settings' );
	$assert( str_contains( (string) get_post_field( 'post_content', $page_id ), 'wp:botsubscription/checkout' ), 'created page does not contain the checkout block' );
	$markup = $render_admin();
	$assert( str_contains( $render_admin( 'checkout' ), 'id="botsubscription-design"' ), 'checkout screen provides the design editor' );
	$assert( ! str_contains( $markup, 'Local testing mode' ), 'draft checkout must not advertise usable local login' );
	$assert( str_contains( $markup, 'No published checkout page selected' ), 'draft checkout must explain the publication requirement' );
	$assert( '' === $settings['last_webhook_at'] && str_contains( $markup, 'Delivery has not been observed.' ), 'a new webhook cannot inherit delivery evidence' );

	$redactor    = new Redactor();
	$traces      = new ApiTraceRecorder( $redactor );
	$diagnostics = new Diagnostics(
		new OptionRepository(),
		$protector,
		new AttemptRepository(),
		new WebhookEventRepository(),
		$traces
	);
	$legacy      = static fn() => array(
		array(
			'request'  => array(
				'url'     => ApiConfiguration::base_url() . '/v2/oauth/exchange',
				'headers' => array( 'user-AGENT' => 'SyntheticBuyer/1' ),
			),
			'response' => array(),
		),
	);
	add_filter( 'pre_option_' . PluginConfiguration::API_DIAGNOSTICS_OPTION, $legacy );
	$export      = wp_json_encode( $diagnostics->snapshot(), JSON_UNESCAPED_SLASHES );
	remove_filter( 'pre_option_' . PluginConfiguration::API_DIAGNOSTICS_OPTION, $legacy );
	$assert( str_contains( $export, '/oauth/exchange' ) && ! str_contains( $export, 'SyntheticBuyer/1' ), 'older exchanges omit the buyer browser header in reports' );
	$report = $redactor->redact( $diagnostics->snapshot() );
	$json   = wp_json_encode( $report, JSON_UNESCAPED_SLASHES );
	$assert( is_string( $json ), 'support report is not serializable' );
	$assert( 5 === (int) $report['report_version'], 'support report version was not updated' );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_for_posts', $page_id );
	$unusable = $diagnostics->snapshot();
	$assert( ! $unusable['configuration']['checkout_page_configured'] && ! $unusable['checkout_page']['configured'], 'diagnostics reported the posts index as usable' );
	update_option( 'page_for_posts', 0 );
	update_option( 'show_on_front', 'posts' );
	$assert( array_key_exists( 'blocked', $report['login_readiness'] ?? array() ), 'support report omits login readiness' );
	$assert( ! array_key_exists( 'message', $report['login_readiness'] ), 'support report should use stable login codes rather than translated messages' );
	$assert( ! str_contains( $json, $api_key ), 'support report contains the API key' );
	$assert( ! str_contains( $json, $secret ), 'support report contains the webhook secret' );
	$assert( str_contains( $json, ApiConfiguration::base_url() . '/v2/projects/' . $project_id . '/plans' ), 'support report omits the exact API request URL' );
	$assert( str_contains( $json, 'http_status' ), 'support report omits HTTP response status' );
	$assert( str_contains( $json, 'body_sha256' ), 'support report omits the response body hash' );
	$assert( str_contains( $json, 'NOT_FOUND' ), 'support report omits the unrestricted-key capability probe outcome' );
	$assert( str_contains( $json, '[redacted]' ), 'support report does not show deterministic header/body redaction' );
	$trace_autoload = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
			PluginConfiguration::API_DIAGNOSTICS_OPTION
		)
	);
	$assert( in_array( $trace_autoload, array( 'no', 'off' ), true ), 'API diagnostics option is autoloaded' );
	$assert( true === ( $report['storage']['attempts_table'] ?? false ), 'support report cannot confirm attempt storage' );
	$assert( true === ( $report['storage']['events_table'] ?? false ), 'support report cannot confirm event storage' );
	$assert( true === ( $report['storage']['auth_sessions_table'] ?? false ), 'support report cannot confirm customer-session storage' );
	$settings['last_webhook_at'] = '2025-01-01 10:00:00';
	( new OptionRepository() )->save( $settings );
	$assert( ! str_contains( $render_admin(), 'Delivery has not been observed.' ), 'recorded delivery removes the warning' );
	fwrite( STDOUT, "Admin connection and diagnostics verified.\n" );
	exit( 0 );
}

if ( 'verify_removed' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( '' === $settings['webhook_id'], 'webhook identifier remains after removal' );
	$assert( '' === $settings['webhook_secret'], 'webhook secret remains after removal' );
	$assert( '2025-01-01 10:00:00' === $settings['last_webhook_at'], 'manual removal preserves the last delivery until replacement' );
	$assert( false === (bool) $settings['webhook_auto_repair'], 'manual webhook removal did not pause automatic repair' );
	$assert( 'DISABLED_BY_ADMINISTRATOR' === $settings['last_webhook_registration_code'], 'manual webhook removal did not retain its safe status' );
	$assert( false === wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ), 'manual webhook removal left a repair scheduled' );
	$markup = $render_admin();
	$assert( str_contains( $markup, 'Retry webhook registration' ), 'webhook retry action is missing after removal' );
	$assert( str_contains( $markup, 'Automatic repair paused' ), 'manual webhook removal does not explain the paused repair state' );
	fwrite( STDOUT, "Admin webhook removal verified.\n" );
	exit( 0 );
}

if ( 'verify_credential_removal_blocked' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$assert( $project_id === $settings['project_id'], 'blocked credential removal changed the project' );
	$assert( $api_key === $protector->decrypt( (string) $settings['api_key'] ), 'blocked credential removal deleted the API key' );
	fwrite( STDOUT, "Credential removal safeguards verified.\n" );
	exit( 0 );
}

if ( 'verify_credentials_removed' === $operation ) {
	global $wpdb;

	$settings = ( new OptionRepository() )->all();
	$assert( '' === $settings['project_id'], 'project ID remains after credential removal' );
	$assert( '' === $settings['api_key'], 'API key remains after credential removal' );
	$assert( '' === $settings['webhook_id'], 'webhook ID remains after credential removal' );
	$assert( '' === $settings['webhook_secret'], 'webhook secret remains after credential removal' );
	$assert( '' === $settings['last_health_check_code'], 'connection diagnostics remain after credential removal' );
	$assert( false === get_option( PluginConfiguration::API_DIAGNOSTICS_OPTION, false ), 'API traces remain after credential removal' );
	$assert( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'botsubscription_checkout_customer_sessions' ) ), 'customer sessions remain after credential removal' );
	$assert( (int) $settings['checkout_page_id'] > 0, 'credential removal deleted the checkout page selection' );
	$assert( str_contains( $render_admin(), '<dd class="is-attention">Unavailable</dd>' ), 'removing credentials disables customer sign-in' );
	$markup = $render_admin( 'connection' ) . $render_admin( 'support' );
	$assert( str_contains( $markup, 'Not configured' ), 'removed credential state is not visible' );
	$assert( 1 === preg_match( '/id="botsubscription-project-id"[^>]*name="project_id"[^>]*required/', $markup ), 'project ID input was not unlocked after removal' );
	$assert( 1 === preg_match( '/id="botsubscription-api-key"[^>]*name="api_key"[^>]*required/', $markup ), 'API key input was not unlocked after removal' );
	$assert( ! str_contains( $markup, 'Report diagnostics to BotSubscription' ), 'report submission remains available without credentials' );
	fwrite( STDOUT, "Confirmed credential removal and trace cleanup verified.\n" );
	exit( 0 );
}

if ( 'verify_reconcile_scheduled' === $operation ) {
	$timestamp = wp_next_scheduled( PluginConfiguration::RECONCILIATION_HOOK, array( 'manual' ) );
	$assert( false !== $timestamp && $timestamp <= time() + 10, 'manual reconciliation was not scheduled promptly' );
	fwrite( STDOUT, "Manual reconciliation scheduling verified.\n" );
	exit( 0 );
}

if ( 'verify_design_prepared' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$page_id  = (int) $settings['checkout_page_id'];
	$content  = (string) get_post_field( 'post_content', $page_id, 'raw' );

	$original = '<p>Selected checkout page content. C:\Example\Files [[botsubscription_checkout]]</p><!-- wp:paragraph {"anchor":"a\u003cb"} /-->';
	$assert( $original . "\n\n" . '<!-- wp:botsubscription/checkout /-->' === $content, 'checkout design preparation changed existing page content' );
	$assert( has_block( 'botsubscription/checkout', $content ), 'checkout design preparation did not add the editable block' );
	$assert( 1 === substr_count( $content, '<!-- wp:botsubscription/checkout' ), 'checkout design preparation added more than one block' );
	fwrite( STDOUT, "Editable checkout design block prepared without replacing page content.\n" );
	exit( 0 );
}

wp_set_current_user( 1 );
add_filter( 'pre_http_request', $http_filter, 10, 3 );
remove_all_filters( 'wp_redirect' );

if ( in_array( $operation, array( 'verify_login_discovery_invalid', 'verify_login_discovery_unavailable' ), true ) ) {
	$options   = new OptionRepository();
	$logger    = new Logger( $options, new Redactor() );
	$client    = new Client( $options, $protector, $logger, new ApiTraceRecorder( new Redactor() ) );
	$validator = new ConnectionValidator( $client, new StorefrontService( $client ) );
	$result    = $validator->validate( $project_id, $api_key );
	$assert( ! $result->successful(), 'unavailable customer login must fail readiness' );
	$assert( 'customer_login' === $result->option_fields()['last_health_check_stage'], 'login discovery failure must have its own stage' );
	$expected = 'verify_login_discovery_invalid' === $operation ? 'INVALID_SESSION_RESPONSE' : 'UPSTREAM_ERROR';
	$assert( $expected === $result->error_code(), 'login readiness must distinguish invalid data from backend unavailability' );
	fwrite( STDOUT, "Customer login discovery failure is actionable.\n" );
	exit( 0 );
}

$actions = array(
	'create_page'                     => ConnectionController::CREATE_PAGE_ACTION,
	'prepare_design'                  => ConnectionController::PREPARE_DESIGN_ACTION,
	'check'                           => ConnectionController::CHECK_ACTION,
	'check_forbidden'                 => ConnectionController::CHECK_ACTION,
	'check_timeout'                   => ConnectionController::CHECK_ACTION,
	'register_webhook'                => ConnectionController::REGISTER_WEBHOOK_ACTION,
	'test_webhook'                    => ConnectionController::TEST_WEBHOOK_ACTION,
	'unregister_webhook'              => ConnectionController::UNREGISTER_WEBHOOK_ACTION,
	'reconcile'                       => ConnectionController::RECONCILE_ACTION,
	'change_project'                  => 'botsubscription_checkout_save_settings',
	'save_invalid'                    => 'botsubscription_checkout_save_settings',
	'save_scoped'                     => 'botsubscription_checkout_save_settings',
	'save_connection'                 => 'botsubscription_checkout_save_settings',
	'save_local_connection'           => 'botsubscription_checkout_save_settings',
	'save_connection_webhook_failed'  => 'botsubscription_checkout_save_settings',
	'attempt_replace'                 => 'botsubscription_checkout_save_settings',
	'submit_report_unconfirmed'       => SupportController::SUBMIT_ACTION,
	'submit_report_failed'            => SupportController::SUBMIT_ACTION,
	'submit_report_minimal'           => SupportController::SUBMIT_ACTION,
	'submit_report'                   => SupportController::SUBMIT_ACTION,
	'remove_credentials_with_webhook' => ConnectionController::REMOVE_CREDENTIALS_ACTION,
	'remove_credentials_unconfirmed'  => ConnectionController::REMOVE_CREDENTIALS_ACTION,
	'remove_credentials'              => ConnectionController::REMOVE_CREDENTIALS_ACTION,
);

if ( ! isset( $actions[ $operation ] ) ) {
	$fail( 'unknown admin flow operation' );
}

$action               = $actions[ $operation ];
$_REQUEST['_wpnonce'] = wp_create_nonce( $action );
$_POST['_wpnonce']    = $_REQUEST['_wpnonce'];

if ( 'prepare_design' === $operation ) {
	$_GET['page_id'] = (string) ( new OptionRepository() )->all()['checkout_page_id'];
}

if ( 'change_project' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$_POST    = array(
		'_wpnonce'               => $_REQUEST['_wpnonce'],
		'project_id'             => '40000000-0000-4000-8000-000000000099',
		'checkout_page_id'       => (string) $settings['checkout_page_id'],
		'attempt_retention_days' => '7',
		'webhook_retention_days' => '14',
	);
}

if ( in_array( $operation, array( 'save_invalid', 'save_scoped', 'save_connection', 'save_local_connection', 'save_connection_webhook_failed' ), true ) ) {
	$_POST = array(
		'_wpnonce'               => $_REQUEST['_wpnonce'],
		'project_id'             => $project_id,
		'api_key'                => 'save_invalid' === $operation ? $invalid_api_key : $api_key,
		'checkout_page_id'       => '0',
		'attempt_retention_days' => '7',
		'webhook_retention_days' => '14',
		'debug_enabled'          => '1',
		'hide_coupon_field'      => '1',
	);
}

if ( 'attempt_replace' === $operation ) {
	$settings = ( new OptionRepository() )->all();
	$_POST    = array(
		'_wpnonce'               => $_REQUEST['_wpnonce'],
		'project_id'             => $project_id,
		'api_key'                => $invalid_api_key,
		'checkout_page_id'       => (string) $settings['checkout_page_id'],
		'attempt_retention_days' => '7',
		'webhook_retention_days' => '14',
	);
}

if ( in_array( $operation, array( 'submit_report_failed', 'submit_report_minimal', 'submit_report' ), true ) ) {
	$_POST['confirm_support_report'] = '1';
}

if ( in_array( $operation, array( 'remove_credentials_with_webhook', 'remove_credentials' ), true ) ) {
	$_POST['confirm_remove_credentials'] = '1';
}

if ( in_array( $operation, array( 'save_connection', 'save_invalid', 'create_page', 'remove_credentials' ), true ) ) {
	global $wpdb;

	$before_settings = ( new OptionRepository() )->all();
	$before_sessions = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'botsubscription_checkout_customer_sessions' ) );
	$before_traces   = get_option( PluginConfiguration::API_DIAGNOSTICS_OPTION );
	$drafts          = (int) wp_count_posts( 'page' )->draft;

	$refuse = static fn( $value, $old ) => $old;
	$stop   = static function ( string $url ): never {
		throw new RuntimeException( $url );
	};
	add_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $refuse, 10, 2 );
	add_filter( 'wp_redirect', $stop, -100 );
	try {
		do_action( 'admin_post_' . $action );
	} catch ( RuntimeException $error ) {
		$expected = 'create_page' === $operation ? AdminPage::url( 'checkout', 'checkout_page_not_assigned' ) : AdminPage::url( 'connection', 'connection_not_saved' );
		$assert( $expected === $error->getMessage(), 'refused settings write reports a storage error' );
		if ( 'create_page' === $operation ) {
			$assert( (int) wp_count_posts( 'page' )->draft === $drafts + 1 && ( new OptionRepository() )->all() === $before_settings, 'a failed assignment preserves the draft and selection' );
		}
		if ( 'remove_credentials' === $operation ) {
			$assert( ( new OptionRepository() )->all() === $before_settings && get_option( PluginConfiguration::API_DIAGNOSTICS_OPTION ) === $before_traces, 'refused disconnect keeps settings and diagnostics' );
			$assert( $before_sessions === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'botsubscription_checkout_customer_sessions' ) ), 'refused disconnect preserves customer sessions' );
		}
	} finally {
		remove_filter( 'pre_update_option_' . PluginConfiguration::SETTINGS_OPTION, $refuse );
		remove_filter( 'wp_redirect', $stop, -100 );
	}
}
do_action( 'admin_post_' . $action );
$fail( 'admin action did not terminate after redirect' );
