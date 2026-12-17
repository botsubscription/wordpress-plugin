<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TraceDetails {
	private const MESSAGE_LIMIT = 300;

	/**
	 * The copyable form leads with the support reference and UTC time so a pasted trace stands alone.
	 *
	 * @param array<string,mixed> $entry Stored API trace.
	 */
	public static function format( array $entry ): string {
		$header    = array();
		$reference = $entry['request']['request_id'] ?? null;
		if ( is_string( $reference ) && wp_is_uuid( $reference ) ) {
			$header['support_reference'] = $reference;
		}
		$timestamp = is_string( $entry['recorded_at'] ?? null ) ? strtotime( $entry['recorded_at'] ) : false;
		if ( false !== $timestamp ) {
			$header['recorded_at'] = gmdate( 'c', $timestamp );
		}
		return (string) wp_json_encode( $header + self::project( $entry ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Upstream messages name gateway configuration failures that the error code alone does not.
	 * They are untrusted text, so addresses and credential-shaped values are removed and the length is bounded.
	 *
	 * @param mixed $body Decoded response body.
	 */
	public static function error_message( mixed $body ): string {
		$value = is_array( $body ) ? ( $body['error']['message'] ?? $body['errors'][0]['message'] ?? null ) : null;
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = (string) ( new Redactor() )->redact( sanitize_text_field( $value ) );
		$value = (string) preg_replace(
			array( '/[^\s@]+@[^\s@]+\.[^\s@]+/u', '/\b[a-z]{2,4}_(?:test|live)_[A-Za-z0-9]+/i', '/\b[A-Za-z0-9_]{32,}\b/' ),
			'[redacted]',
			$value
		);
		return mb_strlen( $value ) > self::MESSAGE_LIMIT ? mb_substr( $value, 0, self::MESSAGE_LIMIT - 1 ) . '…' : $value;
	}

	/**
	 * @param array<string,mixed> $entry Stored traces can predate the current redaction rules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function project( array $entry ): array {
		$request  = $entry['request'] ?? array();
		$response = $entry['response'] ?? array();
		$method   = $request['method'] ?? '';
		$path     = wp_parse_url( (string) ( $request['url'] ?? '' ), PHP_URL_PATH );
		$summary  = array(
			'method' => in_array( $method, array( 'POST', 'GET', 'DELETE', 'PATCH', 'PUT' ), true ) ? $method : '',
		);
		if ( is_string( $path ) && preg_match( '~/(payment-requests|plans|merchant-accounts|webhooks|oauth|ping|reports)(?:/|$)~', $path, $match ) ) {
			$summary['resource'] = $match[1];
		}
		foreach ( array( 'plan_id', 'merchant_account_id' ) as $field ) {
			$value = $request['body'][ $field ] ?? null;
			if ( is_string( $value ) && wp_is_uuid( $value ) ) {
				$summary['body'][ $field ] = $value;
			}
		}
		foreach ( array( 'pay_currency', 'pay_network', 'payment_type' ) as $field ) {
			$value = $request['body'][ $field ] ?? null;
			if ( is_string( $value ) && preg_match( '/^[a-z0-9_-]{1,32}$/iD', $value ) ) {
				$summary['body'][ $field ] = $value;
			}
		}
		$result = array_intersect_key( $response, array_flip( array( 'http_status', 'elapsed_ms', 'body_bytes' ) ) );
		$result = array_filter( $result, 'is_int' );
		foreach ( array( 'error_code', 'reason' ) as $field ) {
			$value = $response['body']['error'][ $field ] ?? null;
			if ( is_string( $value ) && preg_match( '/^[A-Z0-9_]{1,64}$/D', $value ) ) {
				$result['body']['error'][ $field ] = $value;
			}
		}
		$message = self::error_message( $response['body'] ?? null );
		if ( '' !== $message ) {
			$result['body']['error']['message'] = $message;
		}
		if ( isset( $response['retry_after'] ) && is_numeric( $response['retry_after'] ) ) {
			$result['retry_after_seconds'] = absint( $response['retry_after'] );
		}
		if ( is_string( $response['body_sha256'] ?? null ) && preg_match( '/^[a-f0-9]{64}$/D', $response['body_sha256'] ) ) {
			$result['body_sha256'] = $response['body_sha256'];
		}
		return array(
			'request'  => $summary,
			'response' => $result,
		);
	}
}
