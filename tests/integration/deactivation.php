<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

global $wpdb;

$checks = array();
$assert = static function ( bool $condition, string $name ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'Failed: ' . $name . PHP_EOL );
		exit( 1 );
	}
	$checks[] = $name;
};

$assert( ! is_plugin_active( 'botsubscription-checkout/botsubscription-checkout.php' ), 'plugin deactivated' );
$assert( false === wp_next_scheduled( 'botsubscription_checkout_cleanup' ), 'cleanup schedule removed' );
$assert( false === wp_next_scheduled( 'botsubscription_checkout_reconcile' ), 'reconciliation schedule removed' );
$assert( false === wp_next_scheduled( 'botsubscription_checkout_repair_webhook' ), 'webhook repair schedule removed' );
$assert( false === wp_next_scheduled( 'botsubscription_checkout_expire_request_payload' ), 'request payload expiry schedules removed' );
$assert( is_array( get_option( 'botsubscription_checkout_settings' ) ), 'settings preserved on deactivation' );

$attempts_table = $wpdb->prefix . 'botsubscription_checkout_attempts';
$assert(
	$attempts_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $attempts_table ) ) ),
	'attempt table preserved on deactivation'
);

$customer_sessions_table = $wpdb->prefix . 'botsubscription_checkout_customer_sessions';
$assert(
	$customer_sessions_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $customer_sessions_table ) ) ),
	'customer-session table preserved on deactivation'
);

fwrite(
	STDOUT,
	wp_json_encode(
		array(
			'status' => 'ok',
			'checks' => $checks,
		),
		JSON_PRETTY_PRINT
	) . PHP_EOL
);
