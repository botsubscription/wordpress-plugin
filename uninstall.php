<?php

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$botsubscription_checkout_option_name = 'botsubscription_checkout_settings';
$botsubscription_checkout_settings    = get_option( $botsubscription_checkout_option_name, array() );

wp_unschedule_hook( 'botsubscription_checkout_cleanup' );
wp_unschedule_hook( 'botsubscription_checkout_reconcile' );
wp_unschedule_hook( 'botsubscription_checkout_repair_webhook' );
wp_unschedule_hook( 'botsubscription_checkout_process_webhook' );
wp_unschedule_hook( 'botsubscription_checkout_expire_request_payload' );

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

foreach ( array( 'botsubscription_checkout_attempts', 'botsubscription_checkout_events', 'botsubscription_checkout_customer_sessions' ) as $botsubscription_checkout_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only the site's own tables are dropped after opt-in deletion.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $botsubscription_checkout_table ) );
}

delete_option( $botsubscription_checkout_option_name );
delete_option( 'botsubscription_checkout_api_diagnostics' );
delete_option( 'botsubscription_checkout_origin_proof' );
delete_option( 'botsubscription_checkout_origin_lock' );
delete_transient( 'botsubscription_checkout_origin_status' );
delete_transient( 'botsubscription_checkout_api_origin' );
delete_option( 'botsubscription_checkout_schema_version' );
delete_transient( 'botsubscription_checkout_schema_retry' );
delete_transient( 'botsubscription_checkout_login_rejection' );
delete_transient( 'botsubscription_checkout_storefront' );

$botsubscription_checkout_prefixes = array(
	'botsubscription_checkout_timing_',
	'_transient_botsubscription_checkout_rate_',
	'_transient_timeout_botsubscription_checkout_rate_',
	'_transient_botsubscription_checkout_storefront_',
	'_transient_timeout_botsubscription_checkout_storefront_',
);
foreach ( $botsubscription_checkout_prefixes as $botsubscription_checkout_prefix ) {
	$botsubscription_checkout_cursor = 0;
	do {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The Options API cannot enumerate current keys by prefix.
		$botsubscription_checkout_batch = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_id, option_name FROM %i WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id LIMIT 100',
				$wpdb->options,
				$wpdb->esc_like( $botsubscription_checkout_prefix ) . '%',
				$botsubscription_checkout_cursor
			)
		);
		if ( ! is_array( $botsubscription_checkout_batch ) ) {
			break;
		}
		foreach ( $botsubscription_checkout_batch as $botsubscription_checkout_row ) {
			$botsubscription_checkout_cursor = (int) $botsubscription_checkout_row->option_id;
			delete_option( $botsubscription_checkout_row->option_name );
		}
	} while ( 100 === count( $botsubscription_checkout_batch ) );
}
