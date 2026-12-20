<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Storage;

use BotSubscription\Checkout\Config\PluginConfiguration;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Schema {
	public static function migrate(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset_collate = $wpdb->get_charset_collate();
		$attempts_table  = self::attempts_table();
		$events_table    = self::events_table();
		$sessions_table  = self::customer_sessions_table();

		$attempts_sql = "CREATE TABLE {$attempts_table} (
			attempt_id char(36) NOT NULL,
			session_hash char(64) NOT NULL,
			customer_hash char(64) NULL,
			idempotency_key char(36) NOT NULL,
			project_id varchar(191) NOT NULL,
			request_type varchar(16) NOT NULL DEFAULT 'plan',
			plan_id varchar(191) NULL,
			merchant_account_id varchar(191) NULL,
			upstream_id varchar(191) NULL,
			status varchar(32) NOT NULL,
			action_type varchar(32) NOT NULL DEFAULT 'none',
			action_payload longtext NULL,
			request_payload longtext NULL,
			request_fingerprint char(64) NULL,
			replaces_attempt_id char(36) NULL,
			last_error_code varchar(64) NULL,
			poll_count int unsigned NOT NULL DEFAULT 0,
			next_poll_at datetime NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (attempt_id),
			UNIQUE KEY idempotency_key (idempotency_key),
			KEY upstream_id (upstream_id),
			KEY replaces_attempt_id (replaces_attempt_id),
			KEY session_status (session_hash,status),
			KEY customer_hash (customer_hash),
			KEY next_poll_at (next_poll_at),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		$events_sql = "CREATE TABLE {$events_table} (
			event_id char(36) NOT NULL,
			event_type varchar(96) NOT NULL,
			project_id varchar(191) NOT NULL,
			payment_request_id varchar(191) NULL,
			payload_hash char(64) NOT NULL,
			status varchar(24) NOT NULL,
			attempt_count int unsigned NOT NULL DEFAULT 0,
			last_error_code varchar(64) NULL,
			received_at datetime NOT NULL,
			processed_at datetime NULL,
			next_attempt_at datetime NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (event_id),
			KEY status_next_attempt (status,next_attempt_at),
			KEY payment_request_id (payment_request_id),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		$sessions_sql = "CREATE TABLE {$sessions_table} (
			session_hash char(64) NOT NULL,
			project_id varchar(191) NOT NULL,
			customer_hash char(64) NOT NULL,
			platform varchar(16) NOT NULL,
			token_payload longtext NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			expires_at datetime NOT NULL,
			PRIMARY KEY  (session_hash),
			KEY expires_at (expires_at)
		) {$charset_collate};";

		dbDelta( $attempts_sql );
		dbDelta( $events_sql );
		dbDelta( $sessions_sql );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read column metadata after dbDelta because it does not compare nullability.
		$plan_column = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $attempts_table, 'plan_id' ), ARRAY_A );
		if ( is_array( $plan_column ) && 'NO' === $plan_column['Null'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Balance payments require a nullable plan ID on upgraded sites.
			$changed = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY COLUMN plan_id varchar(191) NULL', $attempts_table ) );
			if ( false === $changed ) {
				throw new RuntimeException( 'The checkout attempt schema could not be updated.' );
			}
		}

		update_option( PluginConfiguration::SCHEMA_VERSION_OPTION, PluginConfiguration::SCHEMA_VERSION, false );
	}

	public static function attempts_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'botsubscription_checkout_attempts';
	}

	public static function events_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'botsubscription_checkout_events';
	}

	public static function customer_sessions_table(): string {
		global $wpdb;

		return $wpdb->prefix . 'botsubscription_checkout_customer_sessions';
	}
}
