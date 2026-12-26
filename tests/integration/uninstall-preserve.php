<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

global $wpdb;

update_option( 'botsubscription_checkout_api_diagnostics', array( array( 'synthetic' => true ) ), false );
wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'botsubscription_checkout_process_webhook', array( 'synthetic-event' ) );
wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'botsubscription_checkout_expire_request_payload', array( 'synthetic-attempt' ) );

define( 'WP_UNINSTALL_PLUGIN', 'botsubscription/botsubscription.php' );
require WP_PLUGIN_DIR . '/botsubscription/uninstall.php';

$attempts_table          = $wpdb->prefix . 'botsubscription_checkout_attempts';
$customer_sessions_table = $wpdb->prefix . 'botsubscription_checkout_customer_sessions';
$settings                = get_option( 'botsubscription_checkout_settings' );
$administrator           = get_role( 'administrator' );

if ( ! is_array( $settings )
	|| $attempts_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $attempts_table ) ) )
	|| $customer_sessions_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $customer_sessions_table ) ) )
	|| ! is_array( get_option( 'botsubscription_checkout_api_diagnostics', false ) )
	|| ( null !== $administrator && $administrator->has_cap( 'manage_botsubscription_checkout' ) )
	|| false !== wp_next_scheduled( 'botsubscription_checkout_cleanup' )
	|| false !== wp_next_scheduled( 'botsubscription_checkout_reconcile' )
	|| false !== wp_next_scheduled( 'botsubscription_checkout_repair_webhook' )
	|| false !== wp_next_scheduled( 'botsubscription_checkout_process_webhook', array( 'synthetic-event' ) )
	|| false !== wp_next_scheduled( 'botsubscription_checkout_expire_request_payload', array( 'synthetic-attempt' ) )
) {
	fwrite( STDERR, 'Default uninstall policy did not preserve plugin data.' . PHP_EOL );
	exit( 1 );
}

fwrite( STDOUT, "Default uninstall policy preserved plugin data.\n" );
