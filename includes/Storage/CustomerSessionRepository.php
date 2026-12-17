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

		$now      = gmdate( 'Y-m-d H:i:s' );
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

	public function delete( string $session_hash ): void {
		global $wpdb;

		$wpdb->delete(
			Schema::customer_sessions_table(),
			array( 'session_hash' => $session_hash ),
			array( '%s' )
		);
	}

	public function delete_all(): int {
		global $wpdb;

		$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::customer_sessions_table() ) );

		return false === $deleted ? 0 : (int) $deleted;
	}

	public function delete_expired(): int {
		global $wpdb;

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
