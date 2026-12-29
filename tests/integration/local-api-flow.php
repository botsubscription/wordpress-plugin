<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Frontend\PortalPages;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Security\UrlPolicy;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Support\Redactor;

$options = new OptionRepository();
$client  = new Client( $options, new SecretProtector(), new Logger( $options, new Redactor() ), new ApiTraceRecorder( new Redactor() ) );
delete_transient( Client::PREFERRED_ORIGIN_TRANSIENT );
$failover_urls   = array();
$failover_keys   = array();
$failover_bodies = array();
$failover_mode   = 'first_timeout';
$failover        = static function ( $preempt, array $request, string $url ) use ( &$failover_urls, &$failover_keys, &$failover_bodies, &$failover_mode ) {
	$failover_urls[]   = $url;
	$failover_keys[]   = $request['headers']['Idempotency-Key'] ?? '';
	$failover_bodies[] = $request['body'] ?? null;
	if ( ! ApiConfiguration::is_allowed_url( $url ) || true !== $request['reject_unsafe_urls'] || 0 !== $request['redirection'] || true !== $request['sslverify'] ) {
		throw new RuntimeException( 'Failover request violated API transport security boundary.' );
	}
	$attempt = count( $failover_urls );
	if ( 'expiring_replay' === $failover_mode ) {
		sleep( 1 );
		return new WP_Error( 'http_request_failed', 'Temporary timeout' );
	}
	if ( in_array( $failover_mode, array( 'both_delayed', 'one_delayed' ), true ) ) {
		if ( 1 === $attempt || 'both_delayed' === $failover_mode ) {
			return array(
				'headers'  => array( 'retry-after' => 1 === $attempt ? '120' : '30' ),
				'body'     => '{"code":503}',
				'response' => array( 'code' => 503 ),
			);
		}
		if ( 2 === $attempt ) {
			return new WP_Error( 'http_request_failed', 'Temporary timeout' );
		}
	}
	if ( 'first_timeout' === $failover_mode && 1 === $attempt ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Connection timed out after 4000 milliseconds' );
	}
	if ( 'second_round' === $failover_mode && $attempt <= 2 ) {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => wp_json_encode(
				array(
					'ok'   => false,
					'code' => 1 === $attempt ? 503 : 524,
				)
			),
			'response' => array(
				'code'    => 1 === $attempt ? 503 : 524,
				'message' => 'Gateway error',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
	if ( 'all_fail' === $failover_mode || 'mutation_timeout' === $failover_mode ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
	}

	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => wp_json_encode(
			array(
				'ok'   => true,
				'code' => 200,
			)
		),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};
add_filter( 'pre_http_request', $failover, 10, 3 );
$client->ping();
if ( array( 'https://api.botsubscription.com/v2/ping', 'https://api2.botsubscription.com/v2/ping' ) !== $failover_urls ) {
	throw new RuntimeException( 'Timeout on primary API did not fail over immediately to api2.' );
}
$failover_urls = array();
$failover_mode = 'healthy';
$client->ping();
if ( array( 'https://api2.botsubscription.com/v2/ping' ) !== $failover_urls ) {
	throw new RuntimeException( 'Healthy failover route was not promoted for subsequent requests.' );
}
$failover_urls = array();
$failover_mode = 'second_round';
$client->ping();
if ( array( 'https://api2.botsubscription.com/v2/ping', 'https://api.botsubscription.com/v2/ping', 'https://api2.botsubscription.com/v2/ping' ) !== $failover_urls ) {
	throw new RuntimeException( 'Transient gateway failures did not rotate across routes and retry.' );
}
$failover_urls = array();
$failover_mode = 'all_fail';
$all_failed    = false;
try {
	$client->ping();
} catch ( ApiException ) {
	$all_failed = true;
}
if ( ! $all_failed || array( 'https://api2.botsubscription.com/v2/ping', 'https://api.botsubscription.com/v2/ping', 'https://api2.botsubscription.com/v2/ping', 'https://api.botsubscription.com/v2/ping' ) !== $failover_urls ) {
	throw new RuntimeException( 'Safe reads did not bound failover retries to four rotating attempts.' );
}
$failover_urls   = array();
$failover_mode   = 'mutation_timeout';
$mutation_failed = false;
try {
	$client->exchange_customer_token( str_repeat( 'A', 43 ), 'https://shop.example.org', 'Test browser', false );
} catch ( ApiException ) {
	$mutation_failed = true;
}
if ( ! $mutation_failed || array( 'https://api2.botsubscription.com/v2/oauth/exchange' ) !== $failover_urls ) {
	throw new RuntimeException( 'Non-retryable mutations must never auto-retry across failover routes.' );
}
$failover_urls = array();
$failover_mode = 'healthy';
$client->ping();
if ( array( 'https://api.botsubscription.com/v2/ping' ) !== $failover_urls ) {
	throw new RuntimeException( 'Failed mutation transport did not rotate the preferred route for the next call.' );
}
$failover_urls    = array();
$failover_keys    = array();
$failover_bodies  = array();
$failover_mode    = 'first_timeout';
$saved_before_mut = $options->all();
$options->save( array_replace( $saved_before_mut, array( 'project_id' => '41000000-0000-4000-8000-000000000001' ) ) );
$payment_key = wp_generate_uuid4();
$client->create_payment_request(
	array(
		'plan_id'             => '51000000-0000-4000-8000-000000000001',
		'merchant_account_id' => '61000000-0000-4000-8000-000000000001',
	),
	$payment_key,
	str_repeat( 't', 40 )
);
if ( array( 'https://api.botsubscription.com/v2/projects/41000000-0000-4000-8000-000000000001/payment-requests', 'https://api2.botsubscription.com/v2/projects/41000000-0000-4000-8000-000000000001/payment-requests' ) !== $failover_urls
	|| array( $payment_key, $payment_key ) !== $failover_keys
	|| $failover_bodies[0] !== $failover_bodies[1] ) {
	throw new RuntimeException( 'Idempotent mutation failover must reuse the exact Idempotency-Key and body across origins.' );
}
$failover_urls = array();
$failover_mode = 'expiring_replay';
try {
	$client->create_payment_request( array(), $payment_key, str_repeat( 't', 40 ), time() );
	throw new RuntimeException( 'An expired replay reached the gateway.' );
} catch ( ApiException $exception ) {
	if ( 'REPLAY_EXPIRED' !== $exception->error_code() || $failover_urls ) {
		throw new RuntimeException( 'A delayed session read cannot extend the replay deadline.' );
	}
}
try {
	$client->create_balance_topup( array(), wp_generate_uuid4(), str_repeat( 't', 40 ), time() + 1 );
	throw new RuntimeException( 'An expired replay reached another gateway.' );
} catch ( ApiException $exception ) {
	if ( 'REPLAY_EXPIRED' !== $exception->error_code() || 1 !== count( $failover_urls ) ) {
		throw new RuntimeException( 'Replay may only start while the recovery window is open.' );
	}
}
$options->save( $saved_before_mut );
$failover_urls = array();
$failover_mode = 'both_delayed';
try {
	$client->ping();
	throw new RuntimeException( 'Two unavailable gateways did not return an error.' );
} catch ( ApiException $exception ) {
	if ( 2 !== count( $failover_urls ) || 30 !== $exception->retry_after_seconds() ) {
		throw new RuntimeException( 'A delayed gateway was retried or its delay was lost.' );
	}
}
$failover_urls = array();
$failover_mode = 'one_delayed';
$client->ping();
if ( 3 !== count( $failover_urls ) || $failover_urls[0] === $failover_urls[1] || $failover_urls[1] !== $failover_urls[2] ) {
	throw new RuntimeException( 'Only the alternate route can retry during a gateway cooldown.' );
}
remove_filter( 'pre_http_request', $failover, 10 );
delete_transient( Client::PREFERRED_ORIGIN_TRANSIENT );

$local  = false;
$calls  = 0;
$filter = static function ( $preempt, array $request, string $url ) use ( &$local, &$calls ) {
	++$calls;
	$expected = $local ? 'http://127.0.0.1:8000/v2/ping' : 'https://api.botsubscription.com/v2/ping';
	if ( $url !== $expected || ! $local !== $request['reject_unsafe_urls']
		|| 0 !== $request['redirection'] || true !== $request['sslverify']
		|| isset( $request['headers']['Authorization'] ) ) {
		fwrite( STDERR, "Failed: API transport did not preserve its local-development security boundary.\n" );
		exit( 1 );
	}

	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => wp_json_encode(
			array(
				'ok'   => true,
				'code' => 200,
			)
		),
		'response' => array(
			'code'    => 200,
			'message' => 'OK',
		),
		'cookies'  => array(),
		'filename' => null,
	);
};

add_filter( 'pre_http_request', $filter, 10, 3 );
$client->ping();
$urls  = new UrlPolicy( $options );
$page  = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'Method setup',
	)
);
$prior = $options->all();
$options->save( array_replace( $prior, array( 'checkout_page_id' => $page ) ) );
$base      = 'http://localhost:8080/?page_id=' . $page;
$page_link = static function () use ( &$base ): string {
	return $base;
};
add_filter( 'page_link', $page_link );
if ( null !== $urls->method_return_page() ) {
	throw new RuntimeException( 'Loopback setup requires the explicit API override.' );
}
define( 'BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN', 'http://127.0.0.1:8000' );
if ( $base . '&bs_page=payment-methods' !== $urls->method_return_page() || null !== $urls->external_https( $base ) ) {
	throw new RuntimeException( 'Only the local return page can use loopback HTTP.' );
}
$base = 'http://example.org/checkout';
if ( null !== $urls->method_return_page() ) {
	throw new RuntimeException( 'Public setup still requires HTTPS.' );
}
remove_filter( 'page_link', $page_link );

$portal = new PortalPages( $options );
wp_set_current_user( 0 );
if ( $portal->publish_missing() ) {
	throw new RuntimeException( 'Only page publishers may provision the account portal.' );
}
wp_set_current_user( 1 );
$existing = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'My receipts',
		'post_content' => 'Keep this copy.',
	)
);

$settings                                  = $options->all();
$settings['account_page_ids']['documents'] = $existing;
$options->save( $settings );
$classic_menu = wp_create_nav_menu( 'Store navigation' );
update_option( 'nav_menu_options', array( 'auto_add' => array( $classic_menu ) ) );
wp_update_nav_menu_item(
	$classic_menu,
	0,
	array(
		'menu-item-object-id' => $existing,
		'menu-item-object'    => 'page',
		'menu-item-type'      => 'post_type',
		'menu-item-status'    => 'publish',
	)
);
if ( ! $portal->publish_missing() ) {
	throw new RuntimeException( 'Missing account pages could not be published.' );
}
$ids = $portal->assigned();
if ( 8 !== count( array_unique( $ids ) ) || 8 !== count( $portal->permalinks() )
	|| $existing !== $ids['documents'] || 'Keep this copy.' !== get_post_field( 'post_content', $existing )
	|| ! has_block( 'botsubscription/checkout', $ids['memberships'] )
	|| ! $portal->publish_missing() || $ids !== $portal->assigned() ) {
	throw new RuntimeException( 'Page publishing must preserve existing assignments and be repeatable.' );
}
$public_page = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_status' => 'publish',
		'post_title'  => 'Public information',
		'post_name'   => 'public-information',
	)
);
$menu_pages  = array_map( 'intval', wp_list_pluck( wp_get_nav_menu_items( $classic_menu ), 'object_id' ) );
if ( array( $existing, $public_page ) !== $menu_pages ) {
	throw new RuntimeException( 'Account provisioning must preserve deliberate menu choices and restore automatic insertion for ordinary pages.' );
}
wp_delete_nav_menu( $classic_menu );
foreach ( array( 0, 1 ) as $user_id ) {
	wp_set_current_user( $user_id );
	$menus = array(
		'block'   => do_blocks( '<!-- wp:page-list /-->' ),
		'classic' => wp_list_pages( array( 'echo' => false ) ),
	);
	foreach ( $menus as $kind => $menu ) {
		if ( ! str_contains( $menu, 'Public information' ) || ! str_contains( $menu, 'Method setup' ) ) {
			throw new RuntimeException( 'Automatic navigation must keep public pages and checkout in the ' . $kind . ' list.' );
		}
		foreach ( PortalPages::sections() as $slug => $label ) {
			if ( str_contains( $menu, (string) get_permalink( $ids[ $slug ] ) . '"' ) ) {
				throw new RuntimeException( 'Account link leaked into the automatic ' . $kind . ' list: ' . $slug );
			}
		}
	}
}
$custom_list = wp_list_pages(
	array(
		'echo'    => false,
		'exclude' => $public_page,
	)
);
if ( ! in_array( $existing, wp_list_pluck( get_pages(), 'ID' ), true )
	|| str_contains( $custom_list, 'Public information' ) ) {
	throw new RuntimeException( 'Menu filtering must leave page queries and existing exclusions intact.' );
}
wp_delete_post( $public_page, true );
fwrite( STDOUT, "Account pages remain published outside automatic WordPress navigation.\n" );
$method_page = $ids['payment-methods'];
$method_link = static function ( $link, $id ) use ( $method_page ): string {
	return $id === $method_page ? 'https://example.org/my-wallet/' : $link;
};
add_filter( 'page_link', $method_link, 10, 2 );
if ( 'https://example.org/my-wallet/' !== $urls->method_return_page() ) {
	throw new RuntimeException( 'Method setup must use the assigned permalink.' );
}
remove_filter( 'page_link', $method_link );
wp_update_post(
	array(
		'ID'          => $method_page,
		'post_status' => 'draft',
	)
);
if ( isset( $portal->permalinks()['payment-methods'] ) || ! $portal->publish_missing() || $ids !== $portal->assigned() ) {
	throw new RuntimeException( 'An assigned draft must stay unpublished.' );
}
foreach ( PortalPages::sections() as $slug => $label ) {
	wp_delete_post( $ids[ $slug ], true );
}
$options->save( $prior );
wp_delete_post( $page, true );
$local = true;
$client->ping();
remove_filter( 'pre_http_request', $filter, 10 );
if ( 2 !== $calls || ! ApiConfiguration::has_local_override() ) {
	fwrite( STDERR, "Failed: both API transport branches must be exercised.\n" );
	exit( 1 );
}

fwrite( STDOUT, "Explicit loopback API transport preserves redirect and TLS safeguards.\n" );
