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

$assert( ! is_plugin_active( 'botsubscription/botsubscription.php' ), 'plugin deactivated' );
$assert( false === wp_next_scheduled( 'botsubscription_checkout_cleanup' ), 'cleanup schedule removed' );
$assert( false === wp_next_scheduled( 'botsubscription_checkout_reconcile' ), 'reconciliation schedule removed' );
$assert( false === wp_next_scheduled( 'botsubscription_checkout_repair_webhook' ), 'webhook repair schedule removed' );
$leftover_jobs = array();
foreach ( _get_cron_array() as $jobs ) {
	foreach ( array_keys( $jobs ) as $hook ) {
		if ( str_starts_with( (string) $hook, 'botsubscription_checkout_' ) ) {
			$leftover_jobs[] = $hook;
		}
	}
}
$assert( array() === $leftover_jobs, 'jobs for individual payments and webhook events are removed' );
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

define( 'BOTSUBSCRIPTION_CHECKOUT_FILE', WP_PLUGIN_DIR . '/other-copy/botsubscription.php' );
require WP_PLUGIN_DIR . '/botsubscription/botsubscription.php';
$assert( ! defined( 'BOTSUBSCRIPTION_CHECKOUT_VERSION' ), 'second copy does not bootstrap' );
add_filter(
	'wp_die_handler',
	static function (): Closure {
		return static function (): never {
			throw new RuntimeException( 'duplicate blocked' );
		};
	}
);
try {
	do_action( 'activate_' . plugin_basename( WP_PLUGIN_DIR . '/botsubscription/botsubscription.php' ), false );
	$assert( false, 'activation should stop when another copy is active' );
} catch ( RuntimeException $exception ) {
	$assert( 'duplicate blocked' === $exception->getMessage(), 'second copy cannot activate' );
}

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
