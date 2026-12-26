<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Webhooks;

use BotSubscription\Checkout\Config\PluginConfiguration;
use JsonException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WebhookVerifier {
	private const MAX_BODY_BYTES      = 262144;
	private const FUTURE_SKEW_SECONDS = 300;

	/**
	 * Confirms the sender without interpreting the event.
	 *
	 * @throws WebhookException When the delivery is not authentic, current and meant for this project.
	 */
	public function verify_signature(
		string $raw_body,
		string $signature_header,
		string $project_header,
		string $secret,
		string $configured_project
	): void {
		if ( '' === $raw_body || strlen( $raw_body ) > self::MAX_BODY_BYTES ) {
			throw new WebhookException( 'Webhook body is missing or too large.', 'INVALID_BODY', 400 );
		}

		$signature = $this->signature( $signature_header );
		$timestamp = (int) $signature['t'];
		$now       = time();

		if ( $timestamp > $now + self::FUTURE_SKEW_SECONDS ) {
			throw new WebhookException( 'Webhook timestamp is in the future.', 'INVALID_TIMESTAMP', 400 );
		}

		if ( $timestamp < $now - PluginConfiguration::WEBHOOK_MAX_AGE_SECONDS ) {
			throw new WebhookException( 'Webhook timestamp is outside the accepted retry window.', 'STALE_WEBHOOK', 400 );
		}

		$expected = hash_hmac( 'sha256', $signature['t'] . '.' . $raw_body, $secret );

		if ( ! hash_equals( $expected, $signature['v1'] ) ) {
			throw new WebhookException( 'Webhook signature is invalid.', 'INVALID_SIGNATURE', 401 );
		}

		if ( ! hash_equals( $configured_project, $project_header ) ) {
			throw new WebhookException( 'Webhook project does not match this site.', 'PROJECT_MISMATCH', 403 );
		}
	}

	/**
	 * @return array{id: string, event: string, created_at: string, schema_version: string, data: array<string, mixed>, meta?: array<string, mixed>}
	 */
	public function verify(
		string $raw_body,
		string $signature_header,
		string $project_header,
		string $secret,
		string $configured_project
	): array {
		$this->verify_signature( $raw_body, $signature_header, $project_header, $secret, $configured_project );

		try {
			$envelope = json_decode( $raw_body, true, 32, JSON_THROW_ON_ERROR );
		} catch ( JsonException ) {
			throw new WebhookException( 'Webhook body is not valid JSON.', 'INVALID_JSON', 400 );
		}

		if ( ! is_array( $envelope ) ) {
			throw new WebhookException( 'Webhook envelope is invalid.', 'INVALID_ENVELOPE', 400 );
		}

		$id             = $envelope['id'] ?? null;
		$event          = $envelope['event'] ?? null;
		$created_at     = $envelope['created_at'] ?? null;
		$schema_version = $envelope['schema_version'] ?? null;
		$data           = $envelope['data'] ?? null;

		if ( ! is_string( $id ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $id ) ) {
			throw new WebhookException( 'Webhook event ID is invalid.', 'INVALID_EVENT_ID', 400 );
		}

		if ( ! is_string( $event ) || 1 !== preg_match( '/^[a-z-]+\.[a-z-]+$/', $event ) ) {
			throw new WebhookException( 'Webhook event name is invalid.', 'INVALID_EVENT_NAME', 400 );
		}

		if ( ! is_string( $created_at )
			|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{3})?Z$/', $created_at )
			|| false === strtotime( $created_at )
		) {
			throw new WebhookException( 'Webhook creation timestamp is invalid.', 'INVALID_CREATED_AT', 400 );
		}

		if ( 'v1' !== $schema_version || ! is_array( $data ) ) {
			throw new WebhookException( 'Webhook schema version or data is unsupported.', 'UNSUPPORTED_SCHEMA', 400 );
		}

		$data_project = $data['project_id'] ?? null;

		if ( is_string( $data_project ) && ! hash_equals( $configured_project, $data_project ) ) {
			throw new WebhookException( 'Webhook body project does not match this site.', 'PROJECT_MISMATCH', 403 );
		}

		$verified = array(
			'id'             => strtolower( $id ),
			'event'          => $event,
			'created_at'     => gmdate( 'c', (int) strtotime( $created_at ) ),
			'schema_version' => 'v1',
			'data'           => $data,
		);

		if ( isset( $envelope['meta'] ) && is_array( $envelope['meta'] ) ) {
			$verified['meta'] = $envelope['meta'];
		}

		return $verified;
	}

	/**
	 * @return array{v1: string, t: string}
	 */
	private function signature( string $header ): array {
		if ( '' === $header || strlen( $header ) > 256 ) {
			throw new WebhookException( 'Webhook signature header is missing.', 'MISSING_SIGNATURE', 401 );
		}

		$parts = array();

		foreach ( explode( ',', $header ) as $segment ) {
			$pair = explode( '=', trim( $segment ), 2 );

			if ( 2 !== count( $pair ) || isset( $parts[ $pair[0] ] ) ) {
				throw new WebhookException( 'Webhook signature header is malformed.', 'INVALID_SIGNATURE_HEADER', 401 );
			}

			$parts[ $pair[0] ] = $pair[1];
		}

		if ( ! isset( $parts['v1'], $parts['t'] )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/', $parts['v1'] )
			|| 1 !== preg_match( '/^[0-9]{10,12}$/', $parts['t'] )
		) {
			throw new WebhookException( 'Webhook signature header is malformed.', 'INVALID_SIGNATURE_HEADER', 401 );
		}

		return array(
			'v1' => $parts['v1'],
			't'  => $parts['t'],
		);
	}
}
