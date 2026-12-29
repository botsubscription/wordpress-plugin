<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Support;

use BotSubscription\Checkout\Config\PluginConfiguration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ApiTraceRecorder {
	public function __construct( private readonly Redactor $redactor ) {
	}

	/**
	 * @param array<string, mixed>      $request_headers HTTP request headers.
	 * @param array<string, mixed>|null $request_body Validated request body.
	 * @param array<string, mixed>      $response_headers HTTP response headers.
	 */
	public function record(
		string $method,
		string $url,
		string $request_id,
		array $request_headers,
		?array $request_body,
		int $status,
		string $response_body,
		array $response_headers,
		string $result_code,
		int $elapsed_ms,
		string $transport_message = ''
	): void {
		if ( str_contains( $url, '/oauth/redirect-origin' ) ) {
			return;
		}
		if ( 1 === preg_match( '~/(?:payment-methods|payment-history|documents|memberships|balance|aliases)(?:/|\?|$)|/projects/resolve-alias(?:\?|$)|/targets/[^/?]+/join(?:\?|$)|/plans/[^/?]+(?:\?|$)|/users/[^/?]+/entitlement(?:\?|$)|/users/invoicing(?:\?|$)|/coupons/validate(?:\?|$)~', $url ) ) {
			// Account and coupon traces contain private customer data or discount codes.
			return;
		}
		$entry = array(
			'recorded_at' => gmdate( 'c' ),
			'request'     => array(
				'method'     => strtoupper( substr( $method, 0, 10 ) ),
				'url'        => substr( esc_url_raw( $url ), 0, 2048 ),
				'request_id' => substr( sanitize_text_field( $request_id ), 0, 128 ),
				'headers'    => $this->redactor->redact( $request_headers ),
				'body'       => $this->body_projection( $request_body ),
			),
			'response'    => array(
				'http_status'       => max( 0, min( 599, $status ) ),
				'result_code'       => substr( strtoupper( sanitize_key( $result_code ) ), 0, 64 ),
				'elapsed_ms'        => max( 0, min( 300000, $elapsed_ms ) ),
				'content_type'      => substr( sanitize_text_field( (string) ( $response_headers['content-type'] ?? '' ) ), 0, 128 ),
				'retry_after'       => substr( sanitize_text_field( (string) ( $response_headers['retry-after'] ?? '' ) ), 0, 128 ),
				'body_bytes'        => strlen( $response_body ),
				'body_sha256'       => '' === $response_body ? '' : hash( 'sha256', $response_body ),
				'body'              => $this->response_projection( $response_body ),
				'transport_message' => $this->bounded_text( $transport_message, 512 ),
			),
		);

		$entries = $this->entries();
		array_unshift( $entries, $this->protect_bodies( $entry ) );
		$entries = array_slice( $entries, 0, PluginConfiguration::MAX_DIAGNOSTIC_ENTRIES );

		if ( false === get_option( PluginConfiguration::API_DIAGNOSTICS_OPTION, false ) ) {
			add_option( PluginConfiguration::API_DIAGNOSTICS_OPTION, $entries, '', false );
			return;
		}

		update_option( PluginConfiguration::API_DIAGNOSTICS_OPTION, $entries, false );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function entries(): array {
		$entries = get_option( PluginConfiguration::API_DIAGNOSTICS_OPTION, array() );

		if ( ! is_array( $entries ) ) {
			return array();
		}

		$recent = array_values(
			array_slice(
				array_filter( $entries, static fn( $entry ) => is_array( $entry['request'] ?? null ) && is_array( $entry['response'] ?? null ) ),
				0,
				PluginConfiguration::MAX_DIAGNOSTIC_ENTRIES
			)
		);
		return array_map( array( $this, 'protect_bodies' ), $recent );
	}

	/**
	 * Reapply the same limits to older entries before displaying or exporting them.
	 *
	 * @param array<string,mixed> $entry API trace.
	 * @return array<string,mixed>
	 */
	private function protect_bodies( array $entry ): array {
		$path = wp_parse_url( (string) ( $entry['request']['url'] ?? '' ), PHP_URL_PATH );
		// Login exchanges use the buyer's browser header instead of the plugin's.
		if ( is_string( $path ) && str_ends_with( $path, '/oauth/exchange' ) ) {
			foreach ( array_keys( (array) ( $entry['request']['headers'] ?? array() ) ) as $name ) {
				if ( 0 === strcasecmp( (string) $name, 'User-Agent' ) ) {
					unset( $entry['request']['headers'][ $name ] );
				}
			}
		}
		if ( ! is_string( $path ) || preg_match( '~/(?:oauth|payment-requests|reports|webhooks)(?:/|$)~', $path ) ) {
			$projection                = TraceDetails::project( $entry );
			$entry['request']['body']  = $projection['request']['body'] ?? null;
			$entry['response']['body'] = $projection['response']['body'] ?? null;
		} elseif ( ! is_array( $entry['response']['body'] ?? null ) ) {
			$entry['response']['body'] = null;
		}
		return $entry;
	}

	public function clear(): void {
		delete_option( PluginConfiguration::API_DIAGNOSTICS_OPTION );
	}

	/**
	 * @param array<string, mixed>|null $body Request body.
	 * @return array<string, mixed>|null
	 */
	private function body_projection( ?array $body ): ?array {
		if ( null === $body ) {
			return null;
		}

		return $this->bounded_array( $this->redactor->redact( $body ) );
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function response_projection( string $body ): ?array {
		if ( '' === $body ) {
			return null;
		}

		$decoded = json_decode( $body, true, 64 );

		if ( is_array( $decoded ) ) {
			return $this->bounded_array( $this->redactor->redact( $decoded ) );
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $value Redacted body.
	 * @return array<string, mixed>
	 */
	private function bounded_array( array $value ): array {
		$encoded = wp_json_encode( $value, JSON_UNESCAPED_SLASHES );

		if ( is_string( $encoded ) && strlen( $encoded ) <= PluginConfiguration::MAX_DIAGNOSTIC_BODY_BYTES ) {
			return $value;
		}

		return array(
			'truncated'        => true,
			'top_level_fields' => array_slice( array_map( 'strval', array_keys( $value ) ), 0, 50 ),
			'redacted_bytes'   => is_string( $encoded ) ? strlen( $encoded ) : 0,
		);
	}

	private function bounded_text( string $value, int $limit ): string {
		$value = (string) $this->redactor->redact( $value );

		if ( strlen( $value ) <= $limit ) {
			return $value;
		}

		return substr( $value, 0, max( 0, $limit - 16 ) ) . '[truncated]';
	}
}
