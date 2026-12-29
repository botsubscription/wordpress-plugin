<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

$settings = get_option( 'botsubscription_checkout_settings' );
$opted_in = array_merge( $settings, array( 'delete_on_uninstall' => true ) );
update_option( 'botsubscription_checkout_settings', $opted_in, false );
define( 'WP_UNINSTALL_PLUGIN', 'inactive-copy/botsubscription.php' );
require WP_PLUGIN_DIR . '/botsubscription/uninstall.php';
$legacy = static fn() => array( 'older-copy/botsubscription-checkout.php' );
add_filter( 'option_active_plugins', $legacy );
require WP_PLUGIN_DIR . '/botsubscription/uninstall.php';
remove_filter( 'option_active_plugins', $legacy );
if ( get_option( 'botsubscription_checkout_settings' ) !== $opted_in
	|| ! get_role( 'administrator' )->has_cap( 'manage_botsubscription_checkout' )
	|| ! wp_next_scheduled( 'botsubscription_checkout_cleanup' ) ) {
	WP_CLI::error( 'Deleting an inactive copy disturbed the active installation.' );
}
update_option( 'botsubscription_checkout_settings', $settings, false );
WP_CLI::success( 'Active installation survived duplicate removal.' );
