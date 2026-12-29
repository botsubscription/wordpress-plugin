<?php

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$botsubscription_checkout_drop_failed    = false;
$botsubscription_checkout_uninstall_site = static function () use ( &$botsubscription_checkout_drop_failed ): void {
	// Plugin folders on the same site share settings, schedules and tables.
	foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
		if ( WP_UNINSTALL_PLUGIN !== $plugin && in_array( basename( $plugin ), array( 'botsubscription.php', 'botsubscription-checkout.php' ), true ) ) {
			return;
		}
	}

	$option_name = 'botsubscription_checkout_settings';
	$settings    = get_option( $option_name, array() );

	wp_unschedule_hook( 'botsubscription_checkout_cleanup' );
	wp_unschedule_hook( 'botsubscription_checkout_reconcile' );
	wp_unschedule_hook( 'botsubscription_checkout_repair_webhook' );
	wp_unschedule_hook( 'botsubscription_checkout_process_webhook' );
	wp_unschedule_hook( 'botsubscription_checkout_expire_request_payload' );

	foreach ( array_keys( wp_roles()->roles ) as $role_name ) {
		$role = get_role( $role_name );

		if ( null !== $role && isset( $role->capabilities['manage_botsubscription_checkout'] ) ) {
			$role->remove_cap( 'manage_botsubscription_checkout' );
		}
	}

	if ( ! is_array( $settings ) || empty( $settings['delete_on_uninstall'] ) ) {
		return;
	}

	global $wpdb;

	$failed = false;
	foreach ( array( 'botsubscription_checkout_attempts', 'botsubscription_checkout_events', 'botsubscription_checkout_customer_sessions' ) as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Only the site's own tables are dropped after opt-in deletion.
		$dropped = $wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
		$failed  = $failed || false === $dropped;
	}

	if ( ! $failed && ! delete_option( $option_name ) ) {
		// WordPress can cache a missing option even when the database refused the deletion.
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( $option_name, 'options' );
		$failed = false !== get_option( $option_name, false );
	}
	if ( $failed ) {
		$botsubscription_checkout_drop_failed = true;
		update_option( $option_name, array( 'delete_on_uninstall' => true ), false );
	}
	delete_option( 'botsubscription_checkout_api_diagnostics' );
	delete_option( 'botsubscription_checkout_origin_proof' );
	delete_option( 'botsubscription_checkout_origin_lock' );
	delete_transient( 'botsubscription_checkout_origin_status' );
	delete_transient( 'botsubscription_checkout_api_origin' );
	delete_option( 'botsubscription_checkout_schema_version' );
	delete_transient( 'botsubscription_checkout_schema_retry' );
	delete_transient( 'botsubscription_checkout_login_rejection' );
	delete_transient( 'botsubscription_checkout_storefront' );

	$prefixes = array(
		'botsubscription_checkout_timing_',
		'_transient_botsubscription_checkout_rate_',
		'_transient_timeout_botsubscription_checkout_rate_',
		'_transient_botsubscription_checkout_storefront_',
		'_transient_timeout_botsubscription_checkout_storefront_',
		'_transient_botsubscription_checkout_completed_recovery_',
		'_transient_timeout_botsubscription_checkout_completed_recovery_',
	);
	foreach ( $prefixes as $prefix ) {
		$cursor = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The Options API cannot enumerate current keys by prefix.
			$batch = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT option_id, option_name FROM %i WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id LIMIT 100',
					$wpdb->options,
					$wpdb->esc_like( $prefix ) . '%',
					$cursor
				)
			);
			if ( ! is_array( $batch ) ) {
				break;
			}
			foreach ( $batch as $row ) {
				$cursor = (int) $row->option_id;
				delete_option( $row->option_name );
			}
		} while ( 100 === count( $batch ) );
	}
};

if ( ! is_multisite() ) {
	$botsubscription_checkout_uninstall_site();
} else {
	$botsubscription_checkout_offset = 0;
	do {
		$botsubscription_checkout_sites = get_sites(
			array(
				'fields'  => 'ids',
				'number'  => 100,
				'offset'  => $botsubscription_checkout_offset,
				'orderby' => 'id',
				'order'   => 'ASC',
			)
		);
		foreach ( $botsubscription_checkout_sites as $botsubscription_checkout_site_id ) {
			switch_to_blog( (int) $botsubscription_checkout_site_id );
			try {
				$botsubscription_checkout_uninstall_site();
			} finally {
				restore_current_blog();
			}
		}
		$botsubscription_checkout_offset += count( $botsubscription_checkout_sites );
	} while ( 100 === count( $botsubscription_checkout_sites ) );
}

if ( $botsubscription_checkout_drop_failed ) {
	wp_die( esc_html__( 'WordPress could not remove all BotSubscription tables or settings. Ask your host to check database permissions, then retry deleting the plugin.', 'botsubscription' ) );
}
