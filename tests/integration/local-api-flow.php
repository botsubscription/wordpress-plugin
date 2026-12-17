<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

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
$local   = false;
$calls   = 0;
$filter  = static function ( $preempt, array $request, string $url ) use ( &$local, &$calls ) {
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
