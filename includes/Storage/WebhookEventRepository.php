<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Storage;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WebhookEventRepository {
	/**
	 * @param array<string, mixed> $event Verified event envelope.
	 */
	public function claim( array $event, string $payload_hash, int $retention_days, string $project_id ): string {
		global $wpdb;

		$payment_request_id = $event['data']['payment_request_id'] ?? null;
		$payment_request_id = is_string( $payment_request_id )
			&& strlen( $payment_request_id ) <= 191
			&& 0 === preg_match( '/[\x00-\x20\x7f]/', $payment_request_id )
			? $payment_request_id
			: null;
		$now                = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The event primary key arbitrates concurrent deliveries.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i
				 (event_id, event_type, project_id, payment_request_id, payload_hash, status,
				 attempt_count, last_error_code, received_at, processed_at, next_attempt_at, expires_at)
				 VALUES (%s, %s, %s, NULLIF(%s, \'\'), %s, %s, %d, NULL, %s, NULL, %s, %s)',
				Schema::events_table(),
				(string) $event['id'],
				(string) $event['event'],
				$project_id,
				$payment_request_id ?? '',
				$payload_hash,
				'accepted',
				0,
				$now,
				$now,
				gmdate( 'Y-m-d H:i:s', time() + ( max( 4, min( 30, $retention_days ) ) * DAY_IN_SECONDS ) )
			)
		);

		if ( 1 === $inserted ) {
			return 'claimed';
		}

		$existing = $this->find( (string) $event['id'] );

		if ( null === $existing ) {
			throw new RuntimeException( 'The verified webhook event could not be recorded.' );
		}

		return hash_equals( (string) $existing['payload_hash'], $payload_hash ) ? 'duplicate' : 'conflict';
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find( string $event_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Duplicate deliveries need the committed payload hash.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE event_id = %s LIMIT 1',
				Schema::events_table(),
				$event_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string, int|string|null> $fields Fields to update.
	 * @param array<string,mixed>|null       $expected Snapshot before a failed delivery check.
	 */
	public function update( string $event_id, array $fields, ?array $expected = null ): bool {
		global $wpdb;

		$allowed = array(
			'status'          => '%s',
			'attempt_count'   => '%d',
			'last_error_code' => '%s',
			'processed_at'    => '%s',
			'next_attempt_at' => '%s',
		);
		$data    = array();
		$formats = array();

		foreach ( $fields as $key => $value ) {
			if ( isset( $allowed[ $key ] ) ) {
				$data[ $key ] = $value;
				$formats[]    = $allowed[ $key ];
			}
		}

		if ( array() === $data ) {
			return false;
		}

		$where = array( 'event_id' => $event_id );
		if ( null !== $expected ) {
			$where['status']          = $expected['status'];
			$where['attempt_count']   = $expected['attempt_count'];
			$where['next_attempt_at'] = $expected['next_attempt_at'];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Persist worker progress on the event record before the next retry.
		$result = $wpdb->update(
			Schema::events_table(),
			$data,
			$where,
			$formats,
			'%s'
		);

		if ( false === $result ) {
			throw new RuntimeException( 'The webhook event could not be updated.' );
		}
		return $result > 0;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function due( string $project_id, int $limit = 50 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Retry deadlines and worker state must be evaluated together.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE project_id = %s
				 AND status IN ('accepted','retry')
				 AND next_attempt_at <= %s
				 ORDER BY received_at ASC
				 LIMIT %d",
				Schema::events_table(),
				$project_id,
				gmdate( 'Y-m-d H:i:s' ),
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	public function delete_expired(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Prune event records in one operation using the current UTC cutoff.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at <= %s',
				Schema::events_table(),
				gmdate( 'Y-m-d H:i:s' )
			)
		);

		return false === $deleted ? 0 : (int) $deleted;
	}

	/**
	 * @return array<string, int>
	 */
	public function status_counts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Support totals must include the latest delivery and retry results.
		$rows   = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', Schema::events_table() ),
			ARRAY_A
		);
		$counts = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$status = isset( $row['status'] ) ? sanitize_key( (string) $row['status'] ) : '';

			if ( '' !== $status ) {
				$counts[ $status ] = max( 0, (int) ( $row['total'] ?? 0 ) );
			}
		}

		ksort( $counts );

		return $counts;
	}
}
