<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Admin\WebsiteController;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\OriginReadiness;
use BotSubscription\Checkout\Auth\WebsiteProof;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Support\Redactor;

$check = static function ( $ok, string $test ): void {
	if ( ! $ok ) {
		throw new LogicException( 'Failed: ' . $test );
	}
};
$host  = 'shop.example.org';
foreach ( array( 'http://shop.example.org', 'https://localhost', 'https://127.0.0.1', 'https://shop.example.org:8443', 'https://user@shop.example.org' ) as $url ) {
	$check( '' === WebsiteProof::hostname( $url ), 'invalid origin rejected' );
}
add_filter( 'home_url', static fn( $url ) => 'https://shop.example.org' . wp_parse_url( $url, PHP_URL_PATH ) );
$options         = new OptionRepository();
$original        = $options->all();
$protector       = new SecretProtector();
$redactor        = new Redactor();
$traces          = new ApiTraceRecorder( $redactor );
$client          = new Client( $options, $protector, new Logger( $options, $redactor ), $traces );
$proof           = new WebsiteProof( $options, $protector );
$readiness       = new OriginReadiness( $client, $options );
$controller      = new WebsiteController( $options, $protector, $client, $proof, $readiness );
$project         = wp_generate_uuid4();
$key             = wp_generate_password( 36, false ) . '%41<';
$secret          = wp_generate_password( 41, false ) . '_-';
$id              = wp_generate_uuid4();
$operation       = wp_generate_uuid4();
$origin          = array(
	'hostname'              => null,
	'pending'               => null,
	'verified'              => false,
	'verified_until'        => null,
	'login_ready'           => false,
	'payment_returns_ready' => false,
	'reasons'               => array( 'NO_HOSTNAME' ),
);
$state           = $origin;
$failure         = '';
$failure_code    = 200;
$failure_details = array();
$expect_replace  = false;
$expected_op     = $operation;
$writes          = 0;
$filter          = static function ( $preempt, $args, $url ) use ( &$state, &$failure, &$failure_code, &$failure_details, &$expect_replace, &$expected_op, &$writes, $check, $host, $id, $project, $key, $secret ) {
	$method = $args['method'];
	$path   = '/v2/projects/' . $project . '/oauth/redirect-origin' . ( 'POST' === $method ? '/verify' : '' );
	$check( wp_parse_url( $url, PHP_URL_PATH ) === $path, 'project path' );
	$check( 'Bearer ' . $key === $args['headers']['Authorization'], 'bound project key' );
	$data = $state;
	$code = 200;
	if ( 'GET' !== $method ) {
		++$writes;
		$check( $expected_op === $args['headers']['Idempotency-Key'], 'stable write ID' );
		$expected = array( 'pending_id' => $id );
		if ( 'PUT' === $method ) {
			$expected = array( 'hostname' => $host );
			if ( $expect_replace ) {
				$expected['replace_existing'] = true;
			}
		}
		$check( json_decode( $args['body'], true ) === $expected, 'only expected hostname, replace flag or local proof ID sent' );
		$data = array(
			'secret'          => $secret,
			'hostname'        => $host,
			'owner_notified'  => true,
			'pending_id'      => $id,
			'well_known_path' => WebsiteProof::PATH,
			'expires_at'      => gmdate( 'c', time() + DAY_IN_SECONDS ),
		);
		if ( 'POST' === $method ) {
			$data = array(
				'hostname' => $host,
				'version'  => 1,
			);
		}
		if ( '' !== $failure || 200 !== $failure_code ) {
			$code = 200 !== $failure_code ? $failure_code : 409;
		}
	}
	$error = array(
		'error_code' => 404 === $code ? 'NOT_FOUND' : 'CONFLICT',
	);
	if ( '' !== $failure ) {
		$error['reason'] = $failure;
	}
	if ( array() !== $failure_details ) {
		$error['details'] = $failure_details;
	}
	$body = 200 === $code ? array( 'data' => $data ) : array( 'error' => $error );
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( $body ),
		'response' => array( 'code' => $code ),
	);
};
add_filter( 'pre_http_request', $filter, 10, 3 );
wp_set_current_user( 1 );
$_SERVER['HTTPS']          = 'on';
$_SERVER['REQUEST_METHOD'] = 'POST';
$_REQUEST['_wpnonce']      = wp_create_nonce( WebsiteController::ACTION );
$_POST                     = wp_slash(
	array(
		'step'      => 'status',
		'operation' => $operation,
		'project'   => " $project\n",
		'key'       => "\t$key ",
	)
);

$halt = static function (): void {
	throw new RuntimeException( 'ajax_complete' );
};
$stop = static fn (): Closure => $halt;
add_filter( 'wp_doing_ajax', '__return_true' );
add_filter( 'wp_die_ajax_handler', $stop, PHP_INT_MAX );
ob_start();
try {
	$controller->handle();
} catch ( RuntimeException $exception ) {
	$check( 'ajax_complete' === $exception->getMessage(), 'website status returned a JSON response' );
}
$ajax = json_decode( (string) ob_get_clean(), true );
remove_filter( 'wp_die_ajax_handler', $stop, PHP_INT_MAX );
remove_filter( 'wp_doing_ajax', '__return_true' );
$check( 'propose' === ( $ajax['data']['next'] ?? '' ) && 0 === $writes, 'the verification form preserves punctuation in the credential' );
$pasted = $controller->run( 'status', $operation, " $project\n", "\t$key " );
$check( 'propose' === $pasted['next'] && 0 === $writes, 'pasted credentials tolerate surrounding whitespace' );
$check( $controller->run( 'status', $operation, $project, $key . ' invalid' )['error'], 'internal whitespace in credentials is rejected' );

$run                            = static fn( $step, $confirm = false, $replace_host = '', $op = null ) => $controller->run( $step, $op ?? $operation, $project, $key, $confirm, $replace_host );
$check( 'propose' === $run( 'status' )['next'] && 0 === $writes, 'status cannot mutate' );
$state['hostname']              = 'another.example.org';
$state['verified']              = true;
$state['login_ready']           = true;
$state['payment_returns_ready'] = true;
$state['reasons']               = array();
$existing_prompt                = $run( 'propose' );
$check( 'replace' === ( $existing_prompt['next'] ?? '' ) && 'another.example.org' === ( $existing_prompt['replace_host'] ?? '' ) && ! $existing_prompt['login'] && ! $existing_prompt['payment'] && str_contains( $existing_prompt['message'], 'another.example.org' ) && str_contains( $existing_prompt['message'], $host ) && 0 === $writes, 'existing portal requires explicit replacement confirmation' );
$check( ( $run( 'replace', false, 'another.example.org' )['error'] ?? false ) && 0 === $writes, 'unconfirmed replacement never writes' );
$mismatch_prompt = $run( 'replace', true, 'stale.example.org' );
$check( 'replace' === ( $mismatch_prompt['next'] ?? '' ) && 'another.example.org' === ( $mismatch_prompt['replace_host'] ?? '' ) && 0 === $writes, 'mismatched confirmed host never writes' );
$state['pending']  = array(
	'pending_id' => wp_generate_uuid4(),
	'hostname'   => 'third.example.org',
	'confirmed'  => false,
	'expires_at' => gmdate( 'c', time() + HOUR_IN_SECONDS ),
);
$unrelated_pending = $run( 'replace', true, 'another.example.org' );
$check( ( $unrelated_pending['error'] ?? false ) && ! isset( $unrelated_pending['next'] ) && $unrelated_pending['poll'] && 0 === $writes, 'unrelated pending proposal blocks replacement' );
$state['pending'] = null;
$expect_replace   = true;
$failure          = 'HOSTNAME_REPLACEMENT_REQUIRES_CONFIRMATION';
$failure_details  = array( array( 'current_hostname' => 'another.example.org' ) );
$restricted_res   = $run( 'replace', true, 'another.example.org' );
$check( ( $restricted_res['error'] ?? false ) && ! isset( $restricted_res['next'] ) && str_contains( $restricted_res['message'], 'another.example.org' ) && ! get_option( WebsiteProof::OPTION ) && 1 === $writes, 'restricted key replacement conflict fails cleanly without looping' );
$failure         = '';
$failure_details = array();
$failure_code    = 409;
$cleared_res     = $run( 'replace', true, 'another.example.org' );
$check( ( $cleared_res['error'] ?? false ) && ( $cleared_res['poll'] ?? false ) && ! isset( $cleared_res['next'] ) && ! get_option( WebsiteProof::OPTION ) && 2 === $writes, 'mid-request hostname change re-checks status without looping' );
$failure_code     = 200;
$expect_replace   = false;
$state            = $origin;
$state['reasons'] = array( 'UNAVAILABLE' );
$check( $run( 'propose' )['poll'] && 2 === $writes, 'retry unavailable reads without writes' );
unset( $state['payment_returns_ready'] );
$check( $run( 'propose' )['error'] && 2 === $writes, 'old API fails closed' );
$state        = $origin;
$failure_code = 409;
foreach ( array( 'owner_unreachable', 'HOSTNAME_REPLACEMENT_REQUIRES_CONFIRMATION' ) as $failure ) {
	$check( $run( 'propose' )['error'] && ! get_option( WebsiteProof::OPTION ), 'failed proposal stores nothing' );
}
$failure         = 'HOSTNAME_REPLACEMENT_REQUIRES_CONFIRMATION';
$failure_details = array( array( 'current_hostname' => 'portal.example.com' ) );
$race_prompt     = $run( 'propose' );
$check( 'replace' === ( $race_prompt['next'] ?? '' ) && 'portal.example.com' === ( $race_prompt['replace_host'] ?? '' ) && wp_is_uuid( $race_prompt['operation'] ?? '' ) && $race_prompt['operation'] !== $operation && ! get_option( WebsiteProof::OPTION ), 'replacement conflict on propose offers fresh operation key' );
$failure                        = '';
$failure_details                = array();
$failure_code                   = 200;
$state['hostname']              = 'portal.example.com';
$state['verified']              = true;
$state['login_ready']           = true;
$state['payment_returns_ready'] = true;
$state['reasons']               = array();
$expect_replace                 = true;
$expected_op                    = $race_prompt['operation'];
$replace_started                = $run( 'replace', true, 'portal.example.com', $race_prompt['operation'] );
$check( ( $replace_started['poll'] ?? false ) && empty( $replace_started['error'] ) && 6 === $writes, 'confirmed replacement sends replace_existing with fresh operation key' );
$state['pending'] = array(
	'pending_id' => $id,
	'hostname'   => $host,
	'confirmed'  => false,
	'expires_at' => gmdate( 'c', time() + HOUR_IN_SECONDS ),
);
$pending_replace  = $run( 'status' );
$check( ( $pending_replace['poll'] ?? false ) && empty( $pending_replace['error'] ) && ! $pending_replace['login'] && ! $pending_replace['payment'] && ! isset( $pending_replace['next'] ) && str_contains( $pending_replace['message'], 'portal.example.com' ), 'pending replacement with healthy prior host polls without trusting empty reasons' );
$state['pending']['confirmed'] = true;
$confirmed_replace             = $run( 'status' );
$check( 'verify' === ( $confirmed_replace['next'] ?? '' ) && ! $confirmed_replace['login'] && ! $confirmed_replace['payment'] && ( $confirmed_replace['poll'] ?? false ), 'confirmed replacement allows proof retry while prior host stays active' );
$expect_replace = false;
$expected_op    = $confirmed_replace['operation'];
$failure_code   = 404;
$verify_gone    = $run( 'verify', false, '', $confirmed_replace['operation'] );
$check( ( $verify_gone['error'] ?? false ) && ( $verify_gone['poll'] ?? false ) && 7 === $writes, 'verify 404 after auto-activation re-checks status' );
$failure_code = 200;
$expected_op  = $operation;
WebsiteProof::clear();
$state = $origin;
$check( $run( 'propose' )['poll'] && 8 === $writes, 'owner confirmation started' );
$check( ! $options->has_api_key(), 'setup credential cannot grant payment access' );
$check( ! str_contains( wp_json_encode( get_option( WebsiteProof::OPTION ) ), $secret ), 'encrypted proof' );
$check( ! str_contains( wp_json_encode( $traces->entries() ), 'redirect-origin' ), 'private endpoints excluded from traces' );
$nonce = wp_generate_password( 41, false ) . '-_';
$check( hash_hmac( 'sha256', $nonce, $secret ) === $proof->signature( $host, $nonce ), 'challenge response' );
$check( null === $proof->signature( 'another.example.org', $nonce ) && null === $proof->signature( $host, '' ), 'invalid challenge refused' );
$state['pending'] = array(
	'pending_id' => $id,
	'hostname'   => $host,
	'confirmed'  => false,
	'expires_at' => gmdate( 'c', time() + HOUR_IN_SECONDS ),
);
$state['reasons'] = array( 'PENDING_CONFIRMATION' );
$check( $run( 'verify' )['poll'] && 8 === $writes, 'unconfirmed proposal cannot be retried' );
$state['reasons'] = array( 'NOT_VERIFIED' );
$check( $run( 'verify' )['poll'] && 8 === $writes, 'pending confirmation flag is authoritative' );
$state['pending']['confirmed']  = true;
$state['pending']['pending_id'] = wp_generate_uuid4();
$check( $run( 'verify' )['error'] && 8 === $writes, 'foreign pending ID is never retried' );
$state['pending']['pending_id'] = $id;
$state['pending']['expires_at'] = gmdate( 'c', time() - 60 );
$check( $run( 'verify' )['error'] && 8 === $writes, 'expired approval cannot be retried' );
$state['pending']['expires_at'] = null;
$check( 'verify' === $run( 'propose' )['next'] && 8 === $writes, 'a pending approval cannot be overwritten' );
$check( $run( 'verify' )['poll'] && 9 === $writes, 'confirmed proposal retries proof' );
$state['pending']               = null;
$state['hostname']              = $host;
$state['payment_returns_ready'] = true;
$state['reasons']               = array( 'PROJECTION_PENDING' );
$partial                        = $run( 'status' );
$check( $partial['payment'] && ! $partial['login'] && $partial['poll'], 'independent payment and login flags' );
$state['login_ready'] = true;
$state['verified']    = true;
$state['reasons']     = array();
$ready                = $run( 'status' );
$check( $ready['login'] && $ready['payment'] && ! isset( $ready['next'] ), 'both returns ready' );
$saved_proof = get_option( WebsiteProof::OPTION );
update_option( WebsiteProof::OPTION, array_replace( $saved_proof, array( 'hostname' => 'earlier.example.org' ) ) );
$migrated = $run( 'status' );
$check( ! empty( $migrated['error'] ) && str_contains( $migrated['message'], 'Remove local website proof' ), 'domain changes require resolving the old local proof' );
update_option( WebsiteProof::OPTION, array_replace( $saved_proof, array( 'project' => wp_generate_uuid4() ) ) );
$check( $run( 'status' )['login'], 'an unrelated proof does not block a ready project' );
update_option( WebsiteProof::OPTION, $saved_proof );
$settings                     = $original;
$settings['api_key']          = $protector->encrypt( $key );
$settings['project_id']       = $project;
$settings['checkout_page_id'] = (int) get_posts( array( 'post_type' => 'page' ) )[0]->ID;
$options->save( $settings );
$check( $readiness->checkout_ready(), 'connected key reads checkout readiness' );
$check( true === OriginReadiness::local_status( $options ), 'local status reflects confirmed readiness' );
delete_transient( WebsiteProof::CACHE );
$run( 'status' );
$check( true === OriginReadiness::local_status( $options ), 'an administrator check confirms customer login' );
$expired_check = get_transient( WebsiteProof::CACHE );
set_transient( WebsiteProof::CACHE, array_replace( $expired_check, array( 'fresh_until' => time() - 1 ) ), HOUR_IN_SECONDS );
$check( null === OriginReadiness::local_status( $options ), 'checkout ignores an expired website check' );
$check( true === OriginReadiness::last_check( $options )['ready'] && OriginReadiness::last_check( $options )['checked_at'] === $expired_check['checked_at'], 'System health keeps the last confirmed website check' );
$outage = static fn () => new WP_Error( 'http_request_failed', 'Synthetic outage' );
add_filter( 'pre_http_request', $outage, 20 );
$check( ! $readiness->checkout_ready(), 'checkout stays closed while the website status is unavailable' );
$check( true === OriginReadiness::last_check( $options )['ready'], 'an outage does not replace the last confirmed website check' );
remove_filter( 'pre_http_request', $outage, 20 );
delete_transient( WebsiteProof::CACHE );
$check( $readiness->checkout_ready(), 'checkout reopens after the website status returns' );
$exchange = static function ( $preempt, $args, $url ) use ( $check, $host, $nonce ) {
	$path     = '/v2/oauth/exchange';
	$origin   = 'https://' . $host;
	$expected = array( 'key' => $nonce );
	$check( wp_parse_url( $url, PHP_URL_PATH ) === $path, 'local proof does not change an unscoped exchange' );
	$check( 'POST' === $args['method'] && ! isset( $args['headers']['Authorization'] ) && $origin === $args['headers']['Origin'], 'exchange sends origin without project credentials' );
	$check( json_decode( $args['body'], true ) === $expected, 'exchange sends only the sign-in key' );
	return array(
		'headers'  => array(),
		'body'     => '{"data":{}}',
		'response' => array( 'code' => 200 ),
	);
};
remove_filter( 'pre_http_request', $filter, 10 );
add_filter( 'pre_http_request', $exchange, 10, 3 );
$client->exchange_customer_token( $nonce, 'https://' . $host, 'Test browser', false );
remove_filter( 'pre_http_request', $exchange, 10 );
add_filter( 'pre_http_request', $filter, 10, 3 );
delete_transient( WebsiteProof::CACHE );
$state['payment_returns_ready'] = false;
$state['reasons']               = array( 'PAYMENT_RETURN_NOT_ALLOWED' );
$check( ! $readiness->checkout_ready(), 'login alone cannot enable payment' );
$check( false === OriginReadiness::local_status( $options ), 'local status reflects pending website approval' );
delete_transient( WebsiteProof::CACHE );
$check( null === OriginReadiness::last_check( $options ), 'a missing check is not reported as confirmed' );
$check( null === OriginReadiness::local_status( $options ), 'missing status does not imply website approval or rejection' );
$check( ! WebsiteProof::matches( wp_generate_uuid4(), $host ), 'proof cannot authorize another project' );
$options->save( $original );
$check( hash_hmac( 'sha256', $nonce, $secret ) === $proof->signature( $host, $nonce ), 'proof survives disconnect for key rotation' );
$_SERVER['HTTPS']          = 'on';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST']      = $host;
$_SERVER['REQUEST_URI']    = WebsiteProof::PATH . '/?nonce=' . $nonce;
$proof->serve();
$_SERVER['REQUEST_URI'] = WebsiteProof::PATH . '%20?nonce=' . $nonce;
$proof->serve();
$_SERVER['REQUEST_URI'] = WebsiteProof::PATH . '?nonce=' . $nonce . '&ts=1';
$_GET['nonce']          = $nonce;
ob_start();
add_action(
	'shutdown',
	static function () use ( $secret, $nonce, $proof, $host, $check ): void {
		$response = json_decode( (string) ob_get_clean(), true );
		WebsiteProof::clear();
		$check( array( 'signature' => hash_hmac( 'sha256', $nonce, $secret ) ) === $response, 'proof endpoint only serves the literal-key signature' );
		$check( null === $proof->signature( $host, $nonce ), 'proof cleared' );
		fwrite( STDOUT, "Website verification checks passed.\n" );
	},
	0
);
$proof->serve();
throw new LogicException( 'Proof route did not terminate the request.' );
