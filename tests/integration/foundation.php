<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

global $wpdb, $wp_filter;

wp_set_current_user( 1 );

$checks = array();

$assert = static function ( bool $condition, string $name ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'Failed: ' . $name . PHP_EOL );
		exit( 1 );
	}

	$checks[] = $name;
};

$assert( is_plugin_active( 'botsubscription/botsubscription.php' ), 'plugin active' );
$assert( current_user_can( 'manage_botsubscription_checkout' ), 'administrator capability' );

$settings = get_option( 'botsubscription_checkout_settings' );
$assert( is_array( $settings ), 'settings option exists' );
$assert( false === (bool) $settings['delete_on_uninstall'], 'uninstall deletion is opt-in' );

$autoload = $wpdb->get_var(
	$wpdb->prepare(
		"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
		'botsubscription_checkout_settings'
	)
);
$assert( in_array( $autoload, array( 'no', 'off' ), true ), 'settings option is not autoloaded' );

foreach ( array( 'botsubscription_checkout_attempts', 'botsubscription_checkout_events', 'botsubscription_checkout_customer_sessions' ) as $suffix ) {
	$table = $wpdb->prefix . $suffix;
	$found = $wpdb->get_var(
		$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
	);
	$assert( $table === $found, $suffix . ' table exists' );
}

	$attempt_columns = $wpdb->get_col( 'DESCRIBE ' . $wpdb->prefix . 'botsubscription_checkout_attempts' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	$assert( in_array( 'request_payload', $attempt_columns, true ), 'attempt recovery payload column' );
	$assert( in_array( 'customer_hash', $attempt_columns, true ), 'attempt customer ownership column' );
	$assert( '7' === get_option( 'botsubscription_checkout_schema_version' ), 'current schema version' );

$assert( shortcode_exists( 'botsubscription_checkout' ), 'shortcode registered' );
$assert( WP_Block_Type_Registry::get_instance()->is_registered( 'botsubscription/checkout' ), 'block registered' );

$routes = rest_get_server()->get_routes();
	$assert( isset( $routes['/botsubscription-checkout/v1/bootstrap'] ), 'bootstrap route registered' );
	$assert( isset( $routes['/botsubscription-checkout/v1/attempts'] ), 'attempt route registered' );
	$assert( isset( $routes['/botsubscription-checkout/v1/auth/context'] ), 'authentication context route registered' );
	$assert( isset( $routes['/botsubscription-checkout/v1/auth/login'] ), 'authentication login route registered' );
	$assert( isset( $routes['/botsubscription-checkout/v1/auth/exchange'] ), 'authentication exchange route registered' );
	$assert( isset( $routes['/botsubscription-checkout/v1/auth/logout'] ), 'authentication logout route registered' );
$assert( isset( $routes['/botsubscription-checkout/v1/webhooks'] ), 'webhook route registered' );
foreach ( $routes as $route => $handlers ) {
	foreach ( str_starts_with( $route, '/botsubscription-checkout/v1/' ) ? $handlers : array() as $handler ) {
		$assert( is_callable( $handler['permission_callback'] ) && '__return_true' !== $handler['permission_callback'], 'each checkout route has a permission check' );
	}
}
$assert( false !== has_action( 'admin_post_botsubscription_checkout_create_page' ), 'checkout page action registered' );
$assert( false !== has_action( 'admin_post_botsubscription_checkout_prepare_design' ), 'checkout design action registered' );
$assert( false !== has_action( 'admin_post_botsubscription_checkout_download_support_report' ), 'support report action registered' );
$assert( false !== has_action( 'admin_post_botsubscription_checkout_submit_support_report' ), 'support report submission action registered' );
$assert( false !== has_action( 'admin_post_botsubscription_checkout_remove_credentials' ), 'credential removal action registered' );
$privacy_registered = false;

foreach ( ( $wp_filter['admin_init']->callbacks ?? array() ) as $callbacks ) {
	foreach ( $callbacks as $callback ) {
		$function = $callback['function'] ?? null;

		if ( is_array( $function )
			&& isset( $function[0], $function[1] )
			&& $function[0] instanceof BotSubscription\Checkout\Privacy\PrivacyPolicy
			&& 'add_policy_content' === $function[1]
		) {
			$privacy_registered = $function;
		}
	}
}

$assert( is_callable( $privacy_registered ), 'privacy policy integration registered' );
require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
set_current_screen( 'options-privacy' );
$admin_init = $wp_filter['admin_init'];
unset( $wp_filter['admin_init'] );
add_action( 'admin_init', $privacy_registered );
do_action( 'admin_init' );
$wp_filter['admin_init'] = $admin_init;
set_current_screen( 'front' );
$policy = wp_json_encode( ( new ReflectionProperty( WP_Privacy_Policy_Content::class, 'policy_content' ) )->getValue() );
$assert( str_contains( $policy, 'billing profile from BotSubscription' ) && str_contains( $policy, 'cryptocurrency payment address' ), 'privacy policy explains billing and hosted QR images' );
$assert( str_contains( $policy, 'one-time exchange key, site origin and browser user agent' ) && str_contains( $policy, 'billing email when required by the payment option' ), 'privacy policy explains sign-in data and provider email requirements' );

$assert( false !== wp_next_scheduled( 'botsubscription_checkout_cleanup' ), 'cleanup scheduled' );
$assert( false !== wp_next_scheduled( 'botsubscription_checkout_reconcile' ), 'reconciliation scheduled' );
$assert( false !== has_action( 'botsubscription_checkout_expire_request_payload' ), 'request payload expiry handler registered' );
$assert( false !== has_action( 'botsubscription_checkout_repair_webhook' ), 'webhook repair handler registered' );

$markup = do_shortcode( '[botsubscription_checkout]' );
$assert( str_contains( $markup, 'data-botsubscription-checkout' ), 'shortcode renders mount' );
$assert( str_contains( $markup, 'data-configured="false"' ), 'unconfigured state is inert' );
$assert( ! str_contains( $markup, 'Authorization' ), 'markup contains no authorization data' );

$bootstrap_header_request = new WP_REST_Request( 'GET', '/botsubscription-checkout/v1/bootstrap' );
$bootstrap_error          = rest_do_request( $bootstrap_header_request );
$bootstrap_error          = apply_filters( 'rest_post_dispatch', $bootstrap_error, rest_get_server(), $bootstrap_header_request );
$headers                  = $bootstrap_error->get_headers();
$assert( str_contains( strtolower( (string) ( $headers['Cache-Control'] ?? '' ) ), 'no-store' ), 'REST errors are explicitly non-cacheable' );
$assert( 'nosniff' === strtolower( (string) ( $headers['X-Content-Type-Options'] ?? '' ) ), 'REST responses disable content sniffing' );

$retry_response = new WP_REST_Response(
	array(
		'code' => 'botsubscription_checkout_rate_limited',
		'data' => array(
			'status'              => 429,
			'retry_after_seconds' => 17,
		),
	),
	429
);
$retry_response = apply_filters( 'rest_post_dispatch', $retry_response, rest_get_server(), new WP_REST_Request( 'POST', '/botsubscription-checkout/v1/attempts' ) );
$assert( '17' === (string) ( $retry_response->get_headers()['Retry-After'] ?? '' ), 'bounded retry hints become HTTP Retry-After headers' );

$limiter  = new BotSubscription\Checkout\Security\RateLimiter();
$rate_key = hash( 'sha256', wp_generate_uuid4() );

for ( $index = 0; $index < BotSubscription\Checkout\Config\PluginConfiguration::PUBLIC_ATTEMPT_LIMIT; ++$index ) {
	$assert( null === $limiter->consume( $rate_key ), 'session attempt allowance ' . ( $index + 1 ) );
}

$assert( is_int( $limiter->consume( $rate_key ) ), 'session attempt rate limit returns a retry delay' );

fwrite(
	STDOUT,
	wp_json_encode(
		array(
			'status' => 'ok',
			'checks' => $checks,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . PHP_EOL
);
