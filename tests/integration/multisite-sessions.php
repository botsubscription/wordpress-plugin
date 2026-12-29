<?php

use BotSubscription\Checkout\Security\PublicSession;
use BotSubscription\Checkout\Storage\OptionRepository;

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() || is_main_site() ) {
	exit( 1 );
}

$session = new PublicSession( new OptionRepository() );
$prefix  = 'botsubscription_checkout_session';
$store   = get_current_blog_id();
$main    = get_main_site_id();

// Both sites see the same browser cookies when the network shares a domain and path.
$_COOKIE[ $prefix ] = str_repeat( 'a', 43 );
if ( null !== $session->current() ) {
	WP_CLI::error( 'A subsite accepted the former shared cookie.' );
}
$store_token = $session->current_or_create();
if ( ( $_COOKIE[ $prefix . '_' . $store ] ?? null ) !== $store_token ) {
	WP_CLI::error( 'The subsite did not issue its own checkout cookie.' );
}
switch_to_blog( $main );
try {
	if ( null !== $session->current() ) {
		WP_CLI::error( 'The main site reused another checkout session.' );
	}
	$main_token = $session->rotate();
	if ( ( $_COOKIE[ $prefix . '_' . $main ] ?? null ) !== $main_token || $main_token === $store_token ) {
		WP_CLI::error( 'The main site did not issue an independent checkout cookie.' );
	}
} finally {
	restore_current_blog();
}
if ( $store_token !== $session->current_or_create() ) {
	WP_CLI::error( 'Main site sign-in replaced the subsite session.' );
}
$rotated = $session->rotate();
if ( $store_token === $rotated || $rotated !== $session->current() ) {
	WP_CLI::error( 'Subsite sign-in did not rotate its own session.' );
}
switch_to_blog( $main );
try {
	if ( $main_token !== $session->current() ) {
		WP_CLI::error( 'Subsite sign-in replaced the main site session.' );
	}
} finally {
	restore_current_blog();
}
do_shortcode( '[botsubscription_checkout]' );
$inline = implode( '', (array) wp_scripts()->get_data( 'botsubscription-checkout', 'before' ) );
if ( ! str_contains( $inline, '"siteId":' . $store ) ) {
	WP_CLI::error( 'Checkout tab storage is missing the storefront ID.' );
}
WP_CLI::success( 'Checkout sessions remain independent across sites.' );
