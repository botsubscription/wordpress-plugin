<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use BotSubscription\Checkout\Admin\ConnectionResult;
use BotSubscription\Checkout\Auth\AuthException;
use BotSubscription\Checkout\Auth\CustomerContext;
use BotSubscription\Checkout\Checkout\CheckoutException;
use BotSubscription\Checkout\Checkout\DecimalAmount;
use BotSubscription\Checkout\Checkout\Status;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Realtime\PollingPolicy;
use BotSubscription\Checkout\Security\LocalDevelopment;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Support\Redactor;
use BotSubscription\Checkout\Webhooks\WebhookException;
use BotSubscription\Checkout\Webhooks\WebhookVerifier;

$failures = array();
$checks   = 0;

function check( bool $condition, string $message ): void {
	global $checks, $failures;

	++$checks;

	if ( ! $condition ) {
		$failures[] = $message;
	}
}

check( 'https://api.botsubscription.com' === ApiConfiguration::base_url(), 'The API origin is centralized.' );
check( 'https://dash.botsubscription.com' === ApiConfiguration::dashboard_url(), 'The BotSubscription Dashboard URL is centralized.' );
check(
	array( 'https://api.botsubscription.com', 'https://api2.botsubscription.com' ) === ApiConfiguration::origins(),
	'Production exposes the primary and failover API origins.'
);
check( 'https://api.botsubscription.com/v2/ping' === ApiConfiguration::url( '/v2/ping' ), 'API paths stay on the configured origin.' );
check(
	'https://api2.botsubscription.com/v2/ping' === ApiConfiguration::url_for_origin( 'https://api2.botsubscription.com', '/v2/ping' ),
	'Allowlisted failover origin URLs are constructed safely.'
);
check(
	ApiConfiguration::is_allowed_url( 'https://api.botsubscription.com/v2/ping' )
	&& ApiConfiguration::is_allowed_url( 'https://api2.botsubscription.com/v2/ping' )
	&& ! ApiConfiguration::is_allowed_url( 'https://api2.botsubscription.com.example/v2/ping' ),
	'Allowed API URL checks match only configured origins.'
);
$unapproved_origin_rejected = false;
try {
	ApiConfiguration::url_for_origin( 'https://api3.botsubscription.com', '/v2/ping' );
} catch ( InvalidArgumentException ) {
	$unapproved_origin_rejected = true;
}
check( $unapproved_origin_rejected, 'Unapproved API origins are rejected.' );

foreach ( array(
	array( '00012.5000', '12.5' ),
	array( '00001', '1' ),
	array( '0.000000000000000001', '0.000000000000000001' ),
	array( '9999.999999999999999999', '9999.999999999999999999' ),
	array( '10000.000000000000000000', '10000' ),
) as $decimal_case ) {
	check( DecimalAmount::normalize( $decimal_case[0] ) === $decimal_case[1], 'Top-up normalization preserves exact decimal precision and canonicalizes zeros: ' . $decimal_case[0] );
}
foreach ( array( '10001', '10000.000000000000000001', '100000', '0', '000.000', 1, 1.5, null, false, array(), '-1', '+1', '1e2', '1.1234567890123456789', '1.', '.1', ' 1', '1 ', str_repeat( '0', 128 ) . '1' ) as $invalid_decimal ) {
	$decimal_rejected = false;
	try {
		DecimalAmount::normalize( $invalid_decimal );
	} catch ( CheckoutException $exception ) {
		$decimal_rejected = 'INVALID_TOPUP_AMOUNT' === $exception->error_code() && 422 === $exception->http_status();
	}
	check( $decimal_rejected, 'Invalid top-up decimal is rejected without float coercion: ' . json_encode( $invalid_decimal ) );
}
check( '10000.000000000000000001' === DecimalAmount::normalize( '10000.000000000000000001', false ), 'Expected gross may exceed the principal cap without losing fractional precision.' );
check( '12345678901234567890.123456789012345678' === DecimalAmount::normalize( '00012345678901234567890.123456789012345678', false ), 'Expected gross normalization remains exact above native integer precision.' );
foreach ( array( '0', '-1', 2, '1e2', '1.1234567890123456789' ) as $invalid_gross ) {
	$gross_rejected = false;
	try {
		DecimalAmount::normalize( $invalid_gross, false );
	} catch ( CheckoutException ) {
		$gross_rejected = true;
	}
	check( $gross_rejected, 'Expected gross still requires a positive decimal string with supported precision: ' . json_encode( $invalid_gross ) );
}

check( ! LocalDevelopment::is_loopback_url( 'http://localhost:8080/checkout' ), 'Production does not allow insecure loopback checkout URLs.' );
$GLOBALS['botsubscription_checkout_test_environment_type'] = 'development';
check( LocalDevelopment::is_loopback_url( 'http://localhost:8080/checkout' ), 'Development allows an exact localhost URL.' );
check( LocalDevelopment::is_loopback_url( 'http://127.0.0.42:8080/checkout' ), 'Development allows the IPv4 loopback range.' );
check( LocalDevelopment::is_loopback_url( 'http://[::1]:8080/checkout' ), 'Development allows the IPv6 loopback address.' );
check( ! LocalDevelopment::is_loopback_url( 'http://192.168.1.10/checkout' ), 'Development does not allow private-network HTTP as a loopback exception.' );
check( ! LocalDevelopment::is_loopback_url( 'http://example.test/checkout' ), 'Development does not allow arbitrary HTTP hosts.' );
check( ! LocalDevelopment::is_loopback_url( 'http://localhost.example/checkout' ), 'Development does not allow hosts that merely contain the localhost label.' );
check( ! LocalDevelopment::is_loopback_url( 'http://user@localhost:8080/checkout' ), 'Development rejects loopback URLs containing user information.' );
check( LocalDevelopment::is_https_or_loopback( 'https://merchant.example/checkout' ), 'Public HTTPS checkout URLs remain valid.' );
$GLOBALS['botsubscription_checkout_test_environment_type'] = 'production';

$connection_success = ConnectionResult::success( 3, 2 )->option_fields();
check( 'OK' === $connection_success['last_health_check_code'], 'Successful connection diagnostics have a stable code.' );
check( 3 === $connection_success['last_health_check_plan_count'] && 2 === $connection_success['last_health_check_merchant_account_count'], 'Successful connection diagnostics retain safe resource counts.' );
$connection_failure = ConnectionResult::failure( 'plans', 'unauthorized', 401, 'B0000000-0000-4000-8000-000000000001' )->option_fields( 'candidate' );
check( 'UNAUTHORIZED' === $connection_failure['last_health_check_code'] && 'candidate' === $connection_failure['last_health_check_target'], 'Candidate connection failures retain bounded diagnostic context.' );

$invalid_path_rejected = false;
try {
	ApiConfiguration::url( '//example.test' );
} catch ( InvalidArgumentException ) {
	$invalid_path_rejected = true;
}
check( $invalid_path_rejected, 'Protocol-relative API paths are rejected.' );

$protector = new SecretProtector();
$envelope  = $protector->encrypt( 'synthetic-project-key' );
check( 'synthetic-project-key' === $protector->decrypt( $envelope ), 'Protected secrets round-trip.' );
check( str_starts_with( $envelope, 'v2:' ), 'New protected secrets use the site-bound envelope.' );

$GLOBALS['botsubscription_checkout_test_blog_id'] = 2;
$cross_site_rejected                              = false;
try {
	$protector->decrypt( $envelope );
} catch ( RuntimeException ) {
	$cross_site_rejected = true;
}
check( $cross_site_rejected, 'A protected secret cannot be moved to another multisite blog.' );
$GLOBALS['botsubscription_checkout_test_blog_id'] = 1;

$unsupported_rejected = false;
try {
	$protector->decrypt( 'v1:sodium:' . substr( $envelope, strlen( 'v2:sodium:' ) ) );
} catch ( RuntimeException ) {
	$unsupported_rejected = true;
}
check( $unsupported_rejected, 'Envelopes without a supported site-bound prefix are rejected.' );

$tampered        = substr( $envelope, 0, -2 ) . 'AA';
$tamper_rejected = false;
try {
	$protector->decrypt( $tampered );
} catch ( RuntimeException ) {
	$tamper_rejected = true;
}
check( $tamper_rejected, 'Tampered secrets fail authentication.' );

$redactor = new Redactor();
$redacted = $redactor->redact(
	array(
		'authorization'   => 'Bearer visible-token',
		'customer_token'  => 'synthetic.customer.signature',
		'exchange_key'    => str_repeat( 'E', 43 ),
		'user_id'         => 'synthetic-platform-user',
		'nested'          => array( 'webhook_secret' => str_repeat( 'a', 64 ) ),
		'email'           => 'buyer@example.invalid',
		'coupon_code'     => 'PRIVATE-CODE',
		'Idempotency-Key' => '20000000-0000-4000-8000-000000000001',
		'message'         => 'Authorization: Bearer visible-token',
		'error_code'      => 'UPSTREAM_UNAVAILABLE',
	)
);
check( '[redacted]' === $redacted['authorization'], 'Authorization fields are redacted.' );
check( '[redacted]' === $redacted['customer_token'] && '[redacted]' === $redacted['exchange_key'], 'Customer and one-time exchange credentials are redacted.' );
check( '[redacted]' === $redacted['user_id'], 'Platform customer identifiers are redacted.' );
check( '[redacted]' === $redacted['nested']['webhook_secret'], 'Nested secrets are redacted.' );
check( '[redacted]' === $redacted['email'] && '[redacted]' === $redacted['coupon_code'], 'Personal and commercial checkout inputs are redacted.' );
check( '[redacted]' === $redacted['Idempotency-Key'], 'Idempotency keys are redacted.' );
check( ! str_contains( $redacted['message'], 'visible-token' ), 'Bearer values inside text are redacted.' );
check( 'UPSTREAM_UNAVAILABLE' === $redacted['error_code'], 'Safe error categories remain diagnostic.' );

$customer_context = new CustomerContext(
	true,
	'synthetic.customer.signature',
	hash( 'sha256', 'synthetic-customer' ),
	array( 'discord' ),
	'discord'
);
$customer_public  = $customer_context->public_data();
check( true === $customer_public['authenticated'] && 'discord' === $customer_public['platform'], 'Authenticated customer context exposes only its safe platform state.' );
check( ! str_contains( json_encode( $customer_public, JSON_THROW_ON_ERROR ), 'synthetic.customer.signature' ), 'Customer bearer credentials never enter the public authentication projection.' );

$unauthenticated_token_rejected = false;
try {
	( new CustomerContext( false, null, null, array( 'discord' ), null ) )->token();
} catch ( AuthException $exception ) {
	$unauthenticated_token_rejected = 'AUTHENTICATION_REQUIRED' === $exception->error_code();
}
check( $unauthenticated_token_rejected, 'Unauthenticated contexts cannot provide a customer bearer credential.' );

check( Status::can_transition( Status::SUBMITTING, Status::ACTION_REQUIRED ), 'Submitting may require an external action.' );
check( Status::can_transition( Status::ACTION_REQUIRED, Status::PENDING ), 'External action may become pending.' );
check( Status::can_transition( Status::PENDING, Status::COMPLETED ), 'Pending may complete.' );
check( ! Status::can_transition( Status::COMPLETED, Status::PENDING ), 'Terminal states cannot reopen.' );
check( Status::can_transition( Status::FAILED, Status::COMPLETED ), 'Authoritative completion may correct a prior non-success terminal state.' );
check( ! Status::can_transition( Status::COMPLETED, Status::FAILED ), 'Authoritative completion cannot be downgraded.' );
check( Status::PENDING === Status::from_upstream( 'authorized' ), 'Authorized upstream payments remain pending.' );
check( Status::FAILED === Status::from_upstream( 'failed' ), 'Failed upstream payments are terminal.' );
check( Status::CANCELLED === Status::from_upstream( 'cancelled' ), 'Cancelled upstream payments are terminal.' );
check( Status::EXPIRED === Status::from_upstream( 'expired' ), 'Expired upstream payments are terminal.' );

check( 2 === PollingPolicy::next_delay( 0 ), 'Polling starts with a short delay.' );
check( 60 === PollingPolicy::next_delay( 999 ), 'Polling delay is bounded.' );
check( 10 === PollingPolicy::with_jitter( 10, 0 ), 'Zero jitter preserves the delay.' );
check( 12 === PollingPolicy::with_jitter( 10, 5000 ), 'Jitter is bounded to fifteen percent.' );

$project_id     = '40000000-0000-4000-8000-000000000001';
$event          = array(
	'id'             => '20000000-0000-4000-8000-000000000001',
	'event'          => 'payment-request.completed',
	'created_at'     => gmdate( 'Y-m-d\TH:i:s.000\Z' ),
	'schema_version' => 'v1',
	'data'           => array(
		'project_id'         => $project_id,
		'payment_request_id' => '30000000-0000-4000-8000-000000000001',
	),
);
$raw_body       = json_encode( $event, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR );
$timestamp      = (string) time();
$webhook_secret = str_repeat( 'ab', 32 );
$signature      = hash_hmac( 'sha256', $timestamp . '.' . $raw_body, $webhook_secret );
$verifier       = new WebhookVerifier();
$verified       = $verifier->verify( $raw_body, 'v1=' . $signature . ',t=' . $timestamp, $project_id, $webhook_secret, $project_id );
check( $event['id'] === $verified['id'], 'A correctly signed webhook is accepted.' );

$tampered_webhook_rejected = false;
try {
	$verifier->verify( $raw_body . ' ', 'v1=' . $signature . ',t=' . $timestamp, $project_id, $webhook_secret, $project_id );
} catch ( WebhookException $exception ) {
	$tampered_webhook_rejected = 'INVALID_SIGNATURE' === $exception->error_code();
}
check( $tampered_webhook_rejected, 'A modified webhook body fails signature verification.' );

$stale_timestamp        = (string) ( time() - 345601 );
$stale_signature        = hash_hmac( 'sha256', $stale_timestamp . '.' . $raw_body, $webhook_secret );
$stale_webhook_rejected = false;
try {
	$verifier->verify( $raw_body, 'v1=' . $stale_signature . ',t=' . $stale_timestamp, $project_id, $webhook_secret, $project_id );
} catch ( WebhookException $exception ) {
	$stale_webhook_rejected = 'STALE_WEBHOOK' === $exception->error_code();
}
check( $stale_webhook_rejected, 'A signed event outside the retry window is rejected.' );

$wrong_project_rejected = false;
try {
	$verifier->verify( $raw_body, 'v1=' . $signature . ',t=' . $timestamp, '50000000-0000-4000-8000-000000000001', $webhook_secret, $project_id );
} catch ( WebhookException $exception ) {
	$wrong_project_rejected = 'PROJECT_MISMATCH' === $exception->error_code();
}
check( $wrong_project_rejected, 'A signed event for another project is rejected.' );

$origin_validator = new ReflectionMethod( ApiConfiguration::class, 'validate_local_origin' );
foreach ( array( 'http://127.0.0.1:8000', 'http://127.0.0.1:8000/', 'https://[::1]:443' ) as $origin ) {
	check( rtrim( $origin, '/' ) === $origin_validator->invoke( null, $origin ), 'A literal loopback origin is accepted and normalized.' );
}
foreach ( array( 'http://localhost:8000', 'http://127.0.0.1.example:8000', 'http://192.168.1.1:8000', 'https://example.test', 'http://user@127.0.0.1:8000', 'http://127.0.0.1:8000/v2', 'http://127.0.0.1:8000?host=remote', 'http://127.0.0.1:8000#fragment', 'http://127.0.0.1:0', 'http://127.0.0.1:65536', "http://127.0.0.1:8000\n", true ) as $origin ) {
	$rejected = false;
	try {
		$origin_validator->invoke( null, $origin );
	} catch ( RuntimeException ) {
		$rejected = true;
	}
	check( $rejected, 'Non-loopback, ambiguous, and malformed API overrides fail closed.' );
}
define( 'BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN', 'http://127.0.0.1:8000/' );
foreach ( array( 'production', 'staging' ) as $environment ) {
	$GLOBALS['botsubscription_checkout_test_environment_type'] = $environment;
	check( ! ApiConfiguration::has_local_override(), 'Non-development sites never enable the loopback API exception.' );
	check( 'https://api.botsubscription.com' === ApiConfiguration::base_url(), 'Non-development sites retain the configured HTTPS origin.' );
}
foreach ( array( 'local', 'development' ) as $environment ) {
	$GLOBALS['botsubscription_checkout_test_environment_type'] = $environment;
	check( ApiConfiguration::has_local_override(), 'An explicit local API override is active only in development environments.' );
	check( array( 'http://127.0.0.1:8000' ) === ApiConfiguration::origins(), 'Local API override disables public failover routes.' );
	check( 'http://127.0.0.1:8000/v2/ping' === ApiConfiguration::url( '/v2/ping' ), 'Local API paths preserve the selected port.' );
}

require_once dirname( __DIR__, 2 ) . '/includes/Checkout/CheckoutException.php';
require_once dirname( __DIR__, 2 ) . '/includes/Checkout/MerchantRequirements.php';
$requirement_field    = array(
	'id'          => 'pay_currency',
	'type'        => 'enum',
	'required'    => true,
	'is_editable' => false,
	'selection'   => array( 'mode' => 'single' ),
	'options'     => array(
		'allow_custom' => false,
		'enabled'      => array( array( 'value' => 'BTC' ), array( 'value' => 'USDT' ) ),
	),
);
$requirements_account = array( 'requirements' => array( 'fields' => array( $requirement_field ) ) );
$requirements_result  = \BotSubscription\Checkout\Checkout\MerchantRequirements::project( $requirements_account );
check( array( 'BTC', 'USDT' ) === $requirements_result['settlement_currencies'], 'Enabled settlement currencies are projected without plan-currency filtering.' );
check( false === $requirements_result['email_required'], 'Crypto requirements do not invent a billing email requirement.' );
$network_account = $requirements_account;
$network_account['requirements']['fields'][0]['options']['enabled'] = array(
	array( 'value' => 'USDTARBITRUM' ),
	array( 'value' => str_repeat( 'A', 20 ) ),
	array( 'value' => str_repeat( 'B', 21 ) ),
	array( 'value' => 'AB' ),
	array( 'value' => 'BTC' ),
);
check(
	array( 'USDTARBITRUM', str_repeat( 'A', 20 ), 'BTC' ) === \BotSubscription\Checkout\Checkout\MerchantRequirements::project( $network_account )['settlement_currencies'],
	'Only enabled settlement codes within the payment input limits are offered.'
);
$email_requirement = array(
	'id'          => 'email',
	'type'        => 'email',
	'required'    => true,
	'is_editable' => true,
);
$admin_requirement = array(
	'id'       => 'paddle_dpl_hosting',
	'required' => true,
);
$email_account     = array( 'requirements' => array( 'fields' => array( $email_requirement, $admin_requirement ) ) );
check( true === \BotSubscription\Checkout\Checkout\MerchantRequirements::project( $email_account )['email_required'], 'Editable billing email remains customer input while merchant configuration is excluded.' );
check( null === \BotSubscription\Checkout\Checkout\MerchantRequirements::project( array( 'has_requirements' => false ) )['settlement_currencies'], 'An explicit absence of requirements preserves ordinary currency behavior.' );
foreach ( array( 'empty', 'missing', 'unknown', 'multiple', 'duplicate', 'custom', 'flag', 'declared_empty', 'omitted_options', 'invalid_codes', 'duplicate_code' ) as $invalid_case ) {
	$invalid_field = $requirement_field;
	if ( 'empty' === $invalid_case ) {
		$invalid_field['options']['enabled'] = array();
	} elseif ( 'omitted_options' === $invalid_case ) {
		unset( $invalid_field['options']['enabled'] );
	} elseif ( 'invalid_codes' === $invalid_case ) {
		$invalid_field['options']['enabled'] = array( array( 'value' => 'A' ), array( 'value' => 'BTC/ETH' ) );
	} elseif ( 'duplicate_code' === $invalid_case ) {
		$invalid_field['options']['enabled'][] = array( 'value' => 'BTC' );
	} elseif ( 'unknown' === $invalid_case ) {
		$invalid_field['id'] = 'unrecognized_input';
	} elseif ( 'multiple' === $invalid_case ) {
		$invalid_field['selection']['mode'] = 'multiple';
	} elseif ( 'custom' === $invalid_case ) {
		$invalid_field['options']['allow_custom'] = true;
	}
	$invalid_account = 'missing' === $invalid_case ? array() : array( 'requirements' => array( 'fields' => 'duplicate' === $invalid_case ? array( $invalid_field, $invalid_field ) : array( $invalid_field ) ) );
	if ( 'flag' === $invalid_case ) {
		$invalid_account['has_requirements'] = 'false';
	} elseif ( 'declared_empty' === $invalid_case ) {
		$invalid_account['has_requirements']       = true;
		$invalid_account['requirements']['fields'] = array();
	}
	$rejected = false;
	try {
		\BotSubscription\Checkout\Checkout\MerchantRequirements::project( $invalid_account );
	} catch ( \BotSubscription\Checkout\Checkout\CheckoutException $exception ) {
		$unavailable = in_array( $invalid_case, array( 'empty', 'omitted_options', 'invalid_codes' ), true );
		$rejected    = $unavailable
			? 'NO_SETTLEMENT_CURRENCIES' === $exception->error_code() && 409 === $exception->http_status()
			: 'REQUIREMENTS_UNAVAILABLE' === $exception->error_code();
	}
	check( $rejected, 'Unsafe requirements fail closed: ' . $invalid_case );
}

if ( array() !== $failures ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

fwrite( STDOUT, sprintf( '%d PHP checks passed.%s', $checks, PHP_EOL ) );
