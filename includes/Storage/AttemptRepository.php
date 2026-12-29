<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Storage;

use BotSubscription\Checkout\Checkout\Status;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AttemptRepository {
	/**
	 * @param array<string, int|string|null> $record Validated attempt record.
	 */
	public function create( array $record ): void {
		global $wpdb;

		$request_type = array_key_exists( 'request_type', $record ) ? $record['request_type'] : 'plan';
		if ( ! in_array( $request_type, array( 'plan', 'balance' ), true )
			|| ( 'balance' === $request_type && null !== ( $record['plan_id'] ?? null ) )
			|| ( 'plan' === $request_type && ( ! is_string( $record['plan_id'] ?? null ) || '' === $record['plan_id'] ) ) ) {
			throw new RuntimeException( 'The checkout attempt request type is invalid.' );
		}
		$record['request_type'] = $request_type;
		$record['plan_id']      = $record['plan_id'] ?? null;
		$field_formats          = array(
			'attempt_id'          => '%s',
			'session_hash'        => '%s',
			'customer_hash'       => '%s',
			'idempotency_key'     => '%s',
			'project_id'          => '%s',
			'request_type'        => '%s',
			'plan_id'             => '%s',
			'merchant_account_id' => '%s',
			'upstream_id'         => '%s',
			'status'              => '%s',
			'action_type'         => '%s',
			'action_payload'      => '%s',
			'request_payload'     => '%s',
			'request_fingerprint' => '%s',
			'replaces_attempt_id' => '%s',
			'last_error_code'     => '%s',
			'poll_count'          => '%d',
			'next_poll_at'        => '%s',
			'created_at'          => '%s',
			'updated_at'          => '%s',
			'expires_at'          => '%s',
		);
		$formats                = array();
		foreach ( array_keys( $record ) as $field ) {
			if ( ! isset( $field_formats[ $field ] ) ) {
				throw new RuntimeException( 'The checkout attempt contains an unsupported field.' );
			}
			$formats[] = $field_formats[ $field ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- The unique idempotency key must be claimed by the insert itself.
		$inserted = $wpdb->insert(
			Schema::attempts_table(),
			$record,
			$formats
		);

		if ( false === $inserted ) {
			throw new RuntimeException( 'The checkout attempt could not be recorded.' );
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find( string $attempt_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Polls must see status changes committed by webhook workers.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE attempt_id = %s LIMIT 1',
				Schema::attempts_table(),
				$attempt_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find_by_idempotency_key( string $idempotency_key ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- A retry must resolve the latest committed payment for this key.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE idempotency_key = %s LIMIT 1',
				Schema::attempts_table(),
				$idempotency_key
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find_by_upstream_id( string $upstream_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Provider events can arrive immediately after the upstream ID is assigned.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE upstream_id = %s ORDER BY created_at DESC LIMIT 1',
				Schema::attempts_table(),
				$upstream_id
			),
			ARRAY_A
		);
		if ( null === $row && '' !== (string) $wpdb->last_error ) {
			throw new RuntimeException( 'The checkout attempt could not be read.' );
		}

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function find_latest_active( string $session_hash, string $customer_hash, string $project_id, ?string $type = null, ?string $plan_id = null ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session rotation, expiry and replacement can all invalidate an open payment.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT a.* FROM %i a
				 WHERE a.session_hash = %s
				 AND a.customer_hash = %s
				 AND a.project_id = %s
				 AND ( %s = '' OR a.request_type = %s )
				 AND ( %s = '' OR ( a.plan_id = %s AND a.upstream_id IS NOT NULL ) )
				 AND a.status IN ('submitting','action_required','pending')
				 AND a.expires_at > %s
				 AND NOT EXISTS (
				   SELECT 1 FROM %i newer
				   WHERE newer.replaces_attempt_id = a.attempt_id
				   AND newer.plan_id <=> a.plan_id AND newer.upstream_id IS NOT NULL
				 )
				 ORDER BY a.created_at DESC
				 LIMIT 1",
				Schema::attempts_table(),
				$session_hash,
				$customer_hash,
				$project_id,
				(string) $type,
				(string) $type,
				(string) $plan_id,
				(string) $plan_id,
				gmdate( 'Y-m-d H:i:s' ),
				Schema::attempts_table()
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	/**
	 * @param array<string, int|string|null> $fields Fields to update.
	 * @param array<string, mixed>|null     $expected Attempt when a status read began.
	 * @return bool Whether the row changed.
	 */
	public function update( string $attempt_id, array $fields, bool $unresolved_only = false, ?array $expected = null ): bool {
		global $wpdb;

		if ( isset( $fields['status'] ) && is_string( $fields['status'] ) && Status::is_terminal( $fields['status'] ) ) {
			$fields['action_type']     = 'none';
			$fields['action_payload']  = null;
			$fields['request_payload'] = null;
			$fields['next_poll_at']    = null;
		}

		$allowed = array(
			'upstream_id'     => '%s',
			'status'          => '%s',
			'action_type'     => '%s',
			'action_payload'  => '%s',
			'request_payload' => '%s',
			'last_error_code' => '%s',
			'poll_count'      => '%d',
			'next_poll_at'    => '%s',
			'updated_at'      => '%s',
			'expires_at'      => '%s',
		);
		$data    = array();
		$formats = array();

		foreach ( $fields as $key => $value ) {
			if ( ! isset( $allowed[ $key ] ) ) {
				continue;
			}

			$data[ $key ] = $value;
			$formats[]    = $allowed[ $key ];
		}

		if ( array() === $data ) {
			return false;
		}

		if ( null === $expected && array_key_exists( 'status', $data ) ) {
			return $this->update_status( $attempt_id, $data, $formats, $unresolved_only );
		}

		$where = array( 'attempt_id' => $attempt_id );
		if ( null !== $expected ) {
			if ( isset( $data['status'] ) && ! Status::can_transition( $expected['status'], $data['status'] ) ) {
				return false;
			}
			$where['status']      = $expected['status'];
			$where['upstream_id'] = $expected['upstream_id'];
			$where['poll_count']  = $expected['poll_count'];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Payment action data is written to the attempt table and never cached.
		$updated = $wpdb->update(
			Schema::attempts_table(),
			$data,
			$where,
			$formats,
			array( '%s' )
		);

		if ( false === $updated ) {
			throw new RuntimeException( 'The checkout attempt could not be updated.' );
		}
		return $updated > 0;
	}

	/**
	 * @param array<string, int|string|null> $data Validated update fields.
	 * @param list<string>                   $formats Database formats.
	 */
	private function update_status( string $attempt_id, array $data, array $formats, bool $unresolved_only ): bool {
		global $wpdb;

		for ( $retry = 0; $retry < 3; ++$retry ) {
			$current = $this->find_for_update( $attempt_id );
			if ( null === $current || ! is_string( $data['status'] ) || ! Status::can_transition( (string) $current['status'], $data['status'] ) ) {
				return false;
			}

			$where = array(
				'attempt_id' => $attempt_id,
				'status'     => $current['status'],
			);
			// A late creation error must never replace a recovered payment, even if its status is still pending.
			if ( $unresolved_only ) {
				$where['upstream_id'] = null;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare and update the status atomically across concurrent workers.
			$updated = $wpdb->update(
				Schema::attempts_table(),
				$data,
				$where,
				$formats,
				'%s'
			);
			if ( false === $updated ) {
				throw new RuntimeException( 'The checkout attempt could not be updated.' );
			}
			if ( $updated > 0 ) {
				return true;
			}
			$latest = $this->find_for_update( $attempt_id );
			if ( null === $latest || $latest['status'] === $current['status'] ) {
				return false;
			}
		}

		throw new RuntimeException( 'The checkout attempt changed while it was being updated.' );
	}

	private function find_for_update( string $attempt_id ): ?array {
		global $wpdb;

		$row = $this->find( $attempt_id );
		if ( null === $row && '' !== (string) $wpdb->last_error ) {
			throw new RuntimeException( 'The checkout attempt could not be read.' );
		}
		return $row;
	}

	/**
	 * Carries a customer's attempts into their new browser session. Attempts of anyone else who used the browser stay behind.
	 */
	public function reassign_session( string $old_session_hash, string $new_session_hash, string $customer_hash, string $project_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Rotate ownership of all attempts in a single update.
		$updated = $wpdb->update(
			Schema::attempts_table(),
			array(
				'session_hash' => $new_session_hash,
				'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'session_hash'  => $old_session_hash,
				'customer_hash' => $customer_hash,
				'project_id'    => $project_id,
			),
			array( '%s', '%s' ),
			array( '%s', '%s', '%s' )
		);

		if ( false === $updated ) {
			throw new RuntimeException( 'The checkout session could not be rotated.' );
		}

		return (int) $updated;
	}

	/** @param array<string, mixed> $record Snapshot selected by the scheduler. */
	public function defer_failed_check( array $record, ?int $retry_after ): void {
		global $wpdb;

		// Move failed checks behind untouched rows without delaying interactive reads unless the service requested it.
		$now    = time();
		$fields = array( 'updated_at' => gmdate( 'Y-m-d H:i:s', $now ) );
		if ( null !== $retry_after && $retry_after > 0 ) {
			$fields['next_poll_at'] = gmdate( 'Y-m-d H:i:s', $now + min( HOUR_IN_SECONDS, $retry_after ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Only defer an attempt that did not advance during the API call.
		$wpdb->update(
			Schema::attempts_table(),
			$fields,
			array_intersect_key( $record, array_flip( array( 'attempt_id', 'status', 'upstream_id', 'updated_at', 'next_poll_at', 'last_error_code' ) ) ),
			'%s',
			'%s'
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function due_for_reconciliation( string $project_id, int $limit = 50 ): array {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The due set changes as workers complete checks and deadlines pass.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				 WHERE project_id = %s
				 AND status IN ('submitting','action_required','pending')
				 AND (last_error_code IS NULL OR last_error_code <> 'MANUAL_RECONCILIATION_REQUIRED')
				 AND (next_poll_at IS NULL OR next_poll_at <= %s)
				 AND expires_at > %s
				 ORDER BY updated_at ASC
				 LIMIT %d",
				Schema::attempts_table(),
				$project_id,
				$now,
				$now,
				max( 1, min( 100, $limit ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Encrypted requests that are too old to replay, whichever project created them.
	 *
	 * @return list<string> Attempt IDs.
	 */
	public function overdue_request_payloads( int $max_age_seconds, int $limit = 100 ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The overdue set changes with time and with every resolved payment.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT attempt_id FROM %i WHERE request_payload <> '' AND created_at <= %s ORDER BY created_at ASC LIMIT %d",
				Schema::attempts_table(),
				gmdate( 'Y-m-d H:i:s', time() - $max_age_seconds ),
				max( 1, min( 100, $limit ) )
			)
		);

		return array_map( 'strval', $ids );
	}

	public function delete_expired(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Expire payment records against the current UTC cutoff in one operation.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at <= %s',
				Schema::attempts_table(),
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Support totals reflect concurrent payments at the time of the check.
		$rows   = $wpdb->get_results(
			$wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', Schema::attempts_table() ),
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
