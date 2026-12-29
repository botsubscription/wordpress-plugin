<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

global $wpdb;

$settings                        = get_option( 'botsubscription_checkout_settings', array() );
$settings['delete_on_uninstall'] = true;
update_option( 'botsubscription_checkout_settings', $settings, false );
update_option( 'botsubscription_checkout_api_diagnostics', array( array( 'synthetic' => true ) ), false );
set_transient( 'botsubscription_checkout_storefront', array( 'synthetic' => true ), HOUR_IN_SECONDS );
set_transient( 'botsubscription_checkout_storefront_synthetic', array( 'synthetic' => true ), HOUR_IN_SECONDS );
set_transient( 'botsubscription_checkout_rate_synthetic', array( 'count' => 1 ), HOUR_IN_SECONDS );
set_transient( 'botsubscription_checkout_login_rejection', array( 'synthetic' => true ), 120 );
set_transient( 'botsubscription_checkout_schema_retry', '1', 120 );
for ( $index = 0; $index < 105; ++$index ) {
	add_option( 'botsubscription_checkout_timing_' . $index, 'sample', '', false );
}
add_option( 'botsubscription_checkout_timingother', 'preserve', '', false );
get_option( '_transient_botsubscription_checkout_rate_synthetic' );

define( 'WP_UNINSTALL_PLUGIN', 'botsubscription/botsubscription.php' );
$deny_drop = static function ( string $sql ): string {
	return str_starts_with( $sql, 'DROP TABLE IF EXISTS' ) && str_contains( $sql, 'botsubscription_checkout_events' ) ? '' : $sql;
};
$stop      = static function (): Closure {
	return static function ( string $message ): never {
		throw new RuntimeException( $message );
	};
};

$deny_settings = static function ( string $sql ): string {
	return str_starts_with( $sql, 'DELETE FROM' ) && str_contains( $sql, 'botsubscription_checkout_settings' ) ? '' : $sql;
};
add_filter( 'wp_die_handler', $stop, PHP_INT_MAX );
foreach ( array( $deny_drop, $deny_settings ) as $deny ) {
	update_option( 'botsubscription_checkout_settings', $settings, false );
	add_filter( 'query', $deny );
	try {
		require WP_PLUGIN_DIR . '/botsubscription/uninstall.php';
		WP_CLI::error( 'Incomplete deletion was not reported.' );
	} catch ( RuntimeException $error ) {
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'botsubscription_checkout_settings', 'options' );
		if ( ! str_contains( $error->getMessage(), 'could not remove all' ) || array( 'delete_on_uninstall' => true ) !== get_option( 'botsubscription_checkout_settings' ) ) {
			WP_CLI::error( 'Incomplete uninstall did not retain only the deletion preference.' );
		}
	} finally {
		remove_filter( 'query', $deny );
	}
}
remove_filter( 'wp_die_handler', $stop, PHP_INT_MAX );
require WP_PLUGIN_DIR . '/botsubscription/uninstall.php';

$attempts_table          = $wpdb->prefix . 'botsubscription_checkout_attempts';
$events_table            = $wpdb->prefix . 'botsubscription_checkout_events';
$customer_sessions_table = $wpdb->prefix . 'botsubscription_checkout_customer_sessions';
$role                    = get_role( 'administrator' );
$rate_pattern            = $wpdb->esc_like( '_transient_botsubscription_checkout_rate_' ) . '%';
$rate_timeout_pattern    = $wpdb->esc_like( '_transient_timeout_botsubscription_checkout_rate_' ) . '%';
$storefront_pattern      = $wpdb->esc_like( '_transient_botsubscription_checkout_storefront' ) . '%';
$storefront_timeouts     = $wpdb->esc_like( '_transient_timeout_botsubscription_checkout_storefront' ) . '%';
$transient_rows          = (int) $wpdb->get_var(
	$wpdb->prepare(
		'SELECT COUNT(*) FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s',
		$wpdb->options,
		$rate_pattern,
		$rate_timeout_pattern,
		$storefront_pattern,
		$storefront_timeouts
	)
);

$clean = false === get_option( 'botsubscription_checkout_settings', false )
	&& false === get_option( 'botsubscription_checkout_api_diagnostics', false )
	&& false === get_option( 'botsubscription_checkout_schema_version', false )
	&& 0 === $transient_rows
	&& false === get_option( '_transient_botsubscription_checkout_rate_synthetic' )
	&& false === get_option( 'botsubscription_checkout_timing_0' )
	&& false === get_option( 'botsubscription_checkout_timing_104' )
	&& 'preserve' === get_option( 'botsubscription_checkout_timingother' )
	&& false === get_transient( 'botsubscription_checkout_login_rejection' )
	&& false === get_transient( 'botsubscription_checkout_schema_retry' )
	&& false === get_option( '_transient_timeout_botsubscription_checkout_login_rejection', false )
	&& null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $attempts_table ) ) )
	&& null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $events_table ) ) )
	&& null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $customer_sessions_table ) ) )
	&& false === wp_next_scheduled( 'botsubscription_checkout_cleanup' )
	&& false === wp_next_scheduled( 'botsubscription_checkout_reconcile' )
	&& false === wp_next_scheduled( 'botsubscription_checkout_repair_webhook' )
	&& false === wp_next_scheduled( 'botsubscription_checkout_process_webhook' )
	&& false === wp_next_scheduled( 'botsubscription_checkout_expire_request_payload' )
	&& ( null === $role || ! $role->has_cap( 'manage_botsubscription_checkout' ) );

if ( ! $clean ) {
	fwrite( STDERR, 'Opt-in uninstall did not remove all plugin data.' . PHP_EOL );
	exit( 1 );
}

fwrite( STDOUT, "Opt-in uninstall removed plugin data and capability.\n" );
