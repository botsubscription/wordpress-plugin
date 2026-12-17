<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Redactor {
	private const REDACTED = '[redacted]';

	/**
	 * @param mixed $value Value to redact.
	 * @return mixed
	 */
	public function redact( mixed $value, string $key = '' ): mixed {
		if ( in_array( strtolower( $key ), array( 'payment_method_id', 'setup_url' ), true ) ) {
			return self::REDACTED;
		}
		if ( $this->is_sensitive_key( $key ) ) {
			return self::REDACTED;
		}

		if ( is_array( $value ) ) {
			$redacted = array();

			foreach ( $value as $child_key => $child_value ) {
				$redacted[ $child_key ] = $this->redact( $child_value, (string) $child_key );
			}

			return $redacted;
		}

		if ( is_object( $value ) ) {
			return $this->redact( get_object_vars( $value ), $key );
		}

		if ( ! is_string( $value ) ) {
			return $value;
		}

		$value = preg_replace( '/Bearer\s+[A-Za-z0-9._~+\/-]+=*/i', 'Bearer ' . self::REDACTED, $value ) ?? self::REDACTED;
		$value = preg_replace( '/\b[A-Fa-f0-9]{64}\b/', self::REDACTED, $value ) ?? self::REDACTED;
		$value = preg_replace( '/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\b/', self::REDACTED, $value ) ?? self::REDACTED;

		return $value;
	}

	private function is_sensitive_key( string $key ): bool {
		return 1 === preg_match(
			'/(?:authorization|api[_-]?key|secret|token|signature|cookie|password|exchange[_-]?key|idempotency[_-]?key|raw[_-]?body|request[_-]?payload|action[_-]?payload|payment[_-]?url|pay[_-]?address|qr[_-]?code|email|phone|customer(?:[_-]?id)?|buyer(?:[_-]?id)?|platform[_-]?user[_-]?id|user[_-]?id|coupon(?:[_-]?(?:id|code))?|metadata)/i',
			$key
		);
	}
}
