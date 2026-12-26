<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Lifecycle\Activator;
use BotSubscription\Checkout\Plugin;
use BotSubscription\Checkout\Storage\Schema;

require_once ABSPATH . 'wp-admin/includes/plugin.php';

global $wpdb;

wp_set_current_user( 1 );

$checks = array();
$assert = static function ( bool $condition, string $name ) use ( &$checks ): void {
	if ( ! $condition ) {
		fwrite( STDERR, 'Failed: ' . $name . PHP_EOL );
		exit( 1 );
	}

	$checks[] = $name;
};

$plugin_file    = 'botsubscription/botsubscription.php';
$version_option = 'botsubscription_checkout_schema_version';
$retry          = 'botsubscription_checkout_schema_retry';
$events_table   = Schema::events_table();
$table_exists   = static fn (): bool => $events_table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $events_table ) ) );

// WordPress skips an empty query, which mimics a database that refuses the statement.
$refuse = static fn ( string $query ): string => str_contains( $query, 'CREATE TABLE ' . $events_table ) ? '' : $query;

$assert( '7' === get_option( $version_option ) && Schema::ensure_current(), 'activation leaves a current schema' );

$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $events_table ) );
update_option( $version_option, '6', false );
add_filter( 'query', $refuse );
$assert( ! Schema::ensure_current(), 'a refused table is reported instead of ending the request' );
$assert( '6' === get_option( $version_option ), 'a failed migration never records the new version' );
$assert( false !== get_transient( $retry ), 'a failed migration waits before the next try' );
remove_filter( 'query', $refuse );
$assert( ! Schema::ensure_current() && ! $table_exists(), 'page loads during the wait do not run the migration again' );

ob_start();
( new Plugin() )->render_storage_notice();
$assert( str_contains( (string) ob_get_clean(), 'notice-error' ), 'administrators are told about the failed migration' );

delete_transient( $retry );
$assert( Schema::ensure_current() && $table_exists(), 'a later try repairs a site that already recorded the previous version' );
$assert( '7' === get_option( $version_option ), 'the version is recorded after every table exists' );

$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $events_table ) );
delete_option( $version_option );
$halt = static function ( $message ): void {
	throw new LogicException( (string) $message );
};
$stop = static fn (): Closure => $halt;
add_filter( 'wp_die_handler', $stop, PHP_INT_MAX );
add_filter( 'query', $refuse );
$message = '';
try {
	Activator::activate();
} catch ( LogicException $exception ) {
	$message = $exception->getMessage();
}
remove_filter( 'query', $refuse );
remove_filter( 'wp_die_handler', $stop, PHP_INT_MAX );
$assert( str_contains( $message, 'could not create its database tables' ), 'activation explains a refused table' );
$assert( ! is_plugin_active( $plugin_file ) && false === get_option( $version_option, false ), 'activation stops when a table is missing' );

$assert( null === activate_plugin( $plugin_file ), 'activation succeeds once the database accepts the tables' );
$assert( is_plugin_active( $plugin_file ) && $table_exists() && '7' === get_option( $version_option ), 'reactivation creates the missing table' );

fwrite(
	STDOUT,
	wp_json_encode(
		array(
			'status' => 'ok',
			'checks' => $checks,
		),
		JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
	) . PHP_EOL
);
