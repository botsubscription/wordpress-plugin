<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! is_multisite() ) {
	exit( 1 );
}

global $wpdb;

$main  = get_current_blog_id();
$store = (int) get_sites(
	array(
		'fields' => 'ids',
		'path'   => '/store/',
	)
)[0];
$hook  = 'botsubscription_checkout_process_webhook';
foreach ( array( $main, $store ) as $site ) {
	switch_to_blog( $site );
	$settings = get_option( 'botsubscription_checkout_settings' );
	if ( ! is_array( $settings ) || ! get_role( 'administrator' )->has_cap( 'manage_botsubscription_checkout' ) ) {
		WP_CLI::error( 'Missing per-site activation data.' );
	}
	$settings['delete_on_uninstall'] = $site === $store;
	update_option( 'botsubscription_checkout_settings', $settings, false );
	wp_schedule_single_event( time() + 60, $hook, array( 7 ) );
	restore_current_blog();
}

define( 'WP_UNINSTALL_PLUGIN', 'botsubscription/botsubscription.php' );
require WP_PLUGIN_DIR . '/botsubscription/uninstall.php';

if ( get_current_blog_id() !== $main || ms_is_switched() ) {
	WP_CLI::error( 'Uninstall did not restore the original site.' );
}
foreach ( array( $main, $store ) as $site ) {
	switch_to_blog( $site );
	$table = $wpdb->prefix . 'botsubscription_checkout_attempts';
	$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	if ( ( $site === $main ) !== ( $table === $found )
		|| ( $site === $main ) !== is_array( get_option( 'botsubscription_checkout_settings' ) )
		|| get_role( 'administrator' )->has_cap( 'manage_botsubscription_checkout' )
		|| wp_next_scheduled( $hook, array( 7 ) ) ) {
		WP_CLI::error( 'Uninstall ignored a site preference or left a capability or schedule behind.' );
	}
	restore_current_blog();
}
WP_CLI::success( 'Multisite uninstall respected independent retention settings.' );
