<?php

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/wordpress/' );
define( 'AUTH_KEY', 'synthetic-auth-key-for-tests-only' );
define( 'SECURE_AUTH_KEY', 'synthetic-secure-auth-key-for-tests-only' );
define( 'LOGGED_IN_KEY', 'synthetic-login-key-for-tests-only' );
define( 'NONCE_KEY', 'synthetic-nonce-key-for-tests-only' );

$GLOBALS['botsubscription_checkout_test_blog_id']          = 1;
$GLOBALS['botsubscription_checkout_test_environment_type'] = 'production';

function get_current_blog_id(): int {
	return (int) $GLOBALS['botsubscription_checkout_test_blog_id'];
}

function wp_get_environment_type(): string {
	return (string) $GLOBALS['botsubscription_checkout_test_environment_type'];
}

function wp_parse_url( string $url, int $component = -1 ): array|string|int|null|false {
	return parse_url( $url, $component );
}

require_once dirname( __DIR__, 2 ) . '/includes/Config/ApiConfiguration.php';
require_once dirname( __DIR__, 2 ) . '/includes/Config/PluginConfiguration.php';
require_once dirname( __DIR__, 2 ) . '/includes/Admin/ConnectionResult.php';
require_once dirname( __DIR__, 2 ) . '/includes/Auth/AuthException.php';
require_once dirname( __DIR__, 2 ) . '/includes/Auth/CustomerContext.php';
require_once dirname( __DIR__, 2 ) . '/includes/Security/SecretProtector.php';
require_once dirname( __DIR__, 2 ) . '/includes/Security/LocalDevelopment.php';
require_once dirname( __DIR__, 2 ) . '/includes/Support/Redactor.php';
require_once dirname( __DIR__, 2 ) . '/includes/Checkout/Status.php';
require_once dirname( __DIR__, 2 ) . '/includes/Checkout/CheckoutException.php';
require_once dirname( __DIR__, 2 ) . '/includes/Checkout/DecimalAmount.php';
require_once dirname( __DIR__, 2 ) . '/includes/Realtime/PollingPolicy.php';
require_once dirname( __DIR__, 2 ) . '/includes/Webhooks/WebhookException.php';
require_once dirname( __DIR__, 2 ) . '/includes/Webhooks/WebhookVerifier.php';
