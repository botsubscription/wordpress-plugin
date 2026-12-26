<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Storage;

use BotSubscription\Checkout\Config\PluginConfiguration;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Schema {
	/**
	 * Migrates outdated tables without interrupting the page load when the database refuses the change.
	 */
	public static function ensure_current(): bool {
		if ( PluginConfiguration::SCHEMA_VERSION === (string) get_option( PluginConfiguration::SCHEMA_VERSION_OPTION, '' ) ) {
			return true;
		}

		if ( false !== get_transient( PluginConfiguration::SCHEMA_RETRY_TRANSIENT ) ) {
			return false;
		}

		try {
			self::migrate();
			return true;
		} catch ( RuntimeException ) {
			set_transient( PluginConfiguration::SCHEMA_RETRY_TRANSIENT, '1', 5 * MINUTE_IN_SECONDS );
			return false;
		}
	}

	/**
	 * @throws RuntimeException When the database did not apply the current schema.
	 */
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

		$definitions = array(
			$attempts_table => $attempts_sql,
			$events_table   => $events_sql,
			$sessions_table => $sessions_sql,
		);

		foreach ( $definitions as $table => $sql ) {
			dbDelta( $sql );

			// dbDelta() does not report rejected statements, so compare the stored columns with the definition.
			preg_match_all( '/^\s*([a-z_]+) /m', $sql, $expected );
			if ( array() !== array_diff( $expected[1], array_keys( self::columns( $table ) ) ) ) {
				throw new RuntimeException( 'The checkout tables could not be created.' );
			}
		}

		// dbDelta() does not compare nullability.
		if ( 'YES' !== ( self::columns( $attempts_table )['plan_id'] ?? '' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Balance payments require a nullable plan ID on upgraded sites.
			$changed = $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY COLUMN plan_id varchar(191) NULL', $attempts_table ) );
			if ( false === $changed || 'YES' !== ( self::columns( $attempts_table )['plan_id'] ?? '' ) ) {
				throw new RuntimeException( 'The checkout attempt schema could not be updated.' );
			}
		}

		update_option( PluginConfiguration::SCHEMA_VERSION_OPTION, PluginConfiguration::SCHEMA_VERSION, false );
		delete_transient( PluginConfiguration::SCHEMA_RETRY_TRANSIENT );
	}

	/**
	 * @return array<string, string> Nullability by column name. Empty when the table does not exist.
	 */
	private static function columns( string $table ): array {
		global $wpdb;

		$suppressed = $wpdb->suppress_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The migration must see the columns the database actually stored.
		$rows = $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $table ), ARRAY_A );
		$wpdb->suppress_errors( $suppressed );

		return array_column( is_array( $rows ) ? $rows : array(), 'Null', 'Field' );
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
