<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Storage;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CustomerSessionRepository {
	/**
	 * @return array<string, mixed>|null
	 */
	public function find( string $session_hash ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Revocation must take effect on the next request without a cache delay.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE session_hash = %s LIMIT 1',
				Schema::customer_sessions_table(),
				$session_hash
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) ) {
			return null;
		}

		$expires_at = strtotime( (string) ( $row['expires_at'] ?? '' ) . ' UTC' );

		if ( false === $expires_at || $expires_at <= time() ) {
			$this->delete( $session_hash );
			return null;
		}

		return $row;
	}

	public function save(
		string $session_hash,
		string $project_id,
		string $customer_hash,
		string $platform,
		string $token_envelope,
		string $expires_at
	): void {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Replace the encrypted session atomically without copying it to an object cache.
		$replaced = $wpdb->replace(
			Schema::customer_sessions_table(),
			array(
				'session_hash'  => $session_hash,
				'project_id'    => $project_id,
				'customer_hash' => $customer_hash,
				'platform'      => $platform,
				'token_payload' => $token_envelope,
				'created_at'    => $now,
				'updated_at'    => $now,
				'expires_at'    => $expires_at,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( false === $replaced ) {
			throw new RuntimeException( 'The customer session could not be stored.' );
		}
	}

	/**
	 * Renews an existing login. Returns false when a logout removed it in the meantime, so it is never recreated.
	 *
	 * Every token envelope is encrypted with a new nonce, so a matching row always counts as changed.
	 */
	public function renew( string $session_hash, string $token_envelope, string $expires_at ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The affected row count shows whether the login still exists.
		$updated = $wpdb->update(
			Schema::customer_sessions_table(),
			array(
				'token_payload' => $token_envelope,
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'    => $expires_at,
			),
			array( 'session_hash' => $session_hash ),
			array( '%s', '%s', '%s' ),
			array( '%s' )
		);

		if ( false === $updated ) {
			throw new RuntimeException( 'The customer session could not be renewed.' );
		}

		return $updated > 0;
	}

	/** Returns false when the database refused the deletion. */
	public function delete( string $session_hash ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Revocation must remove the stored session immediately.
		return false !== $wpdb->delete(
			Schema::customer_sessions_table(),
			array( 'session_hash' => $session_hash ),
			array( '%s' )
		);
	}

	public function delete_all(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Disconnect invalidates every session for this site in one operation.
		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::customer_sessions_table() ) );

		return false === $deleted ? 0 : (int) $deleted;
	}

	public function delete_expired(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Remove expired credentials against the current UTC cutoff.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at <= %s',
				Schema::customer_sessions_table(),
				gmdate( 'Y-m-d H:i:s' )
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}
}
