<?php

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$botsubscription_checkout_option_name = 'botsubscription_checkout_settings';
$botsubscription_checkout_settings    = get_option( $botsubscription_checkout_option_name, array() );

wp_clear_scheduled_hook( 'botsubscription_checkout_cleanup' );
wp_clear_scheduled_hook( 'botsubscription_checkout_reconcile' );
wp_clear_scheduled_hook( 'botsubscription_checkout_repair_webhook' );
wp_clear_scheduled_hook( 'botsubscription_checkout_process_webhook' );
wp_clear_scheduled_hook( 'botsubscription_checkout_expire_request_payload' );

foreach ( array_keys( wp_roles()->roles ) as $botsubscription_checkout_role_name ) {
	$botsubscription_checkout_role = get_role( $botsubscription_checkout_role_name );

	if ( null !== $botsubscription_checkout_role ) {
		$botsubscription_checkout_role->remove_cap( 'manage_botsubscription_checkout' );
	}
}

if ( ! is_array( $botsubscription_checkout_settings ) || empty( $botsubscription_checkout_settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;

$botsubscription_checkout_attempts_table          = $wpdb->prefix . 'botsubscription_checkout_attempts';
$botsubscription_checkout_events_table            = $wpdb->prefix . 'botsubscription_checkout_events';
$botsubscription_checkout_customer_sessions_table = $wpdb->prefix . 'botsubscription_checkout_customer_sessions';

$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $botsubscription_checkout_attempts_table ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $botsubscription_checkout_events_table ) );
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $botsubscription_checkout_customer_sessions_table ) );

delete_option( $botsubscription_checkout_option_name );
delete_option( 'botsubscription_checkout_api_diagnostics' );
foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( 'botsubscription_checkout_timing_' ) . '%' ) ) as $botsubscription_checkout_timing_name ) {
	delete_option( $botsubscription_checkout_timing_name );
}
delete_option( 'botsubscription_checkout_origin_proof' );
delete_option( 'botsubscription_checkout_origin_lock' );
delete_transient( 'botsubscription_checkout_origin_status' );
delete_transient( 'botsubscription_checkout_api_origin' );
delete_option( 'botsubscription_checkout_schema_version' );
delete_transient( 'botsubscription_checkout_login_rejection' );
$botsubscription_checkout_rate_pattern         = $wpdb->esc_like( '_transient_botsubscription_checkout_rate_' ) . '%';
$botsubscription_checkout_rate_timeout_pattern = $wpdb->esc_like( '_transient_timeout_botsubscription_checkout_rate_' ) . '%';
$botsubscription_checkout_storefront_pattern   = $wpdb->esc_like( '_transient_botsubscription_checkout_storefront' ) . '%';
$botsubscription_checkout_storefront_timeouts  = $wpdb->esc_like( '_transient_timeout_botsubscription_checkout_storefront' ) . '%';

$wpdb->query(
	$wpdb->prepare(
		'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
		$wpdb->options,
		$botsubscription_checkout_rate_pattern,
		$botsubscription_checkout_rate_timeout_pattern,
		$botsubscription_checkout_storefront_pattern,
		$botsubscription_checkout_storefront_timeouts
	)
);
