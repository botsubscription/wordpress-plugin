<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LocalDevelopment {
	public static function is_loopback_url( string $url ): bool {
		if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			return false;
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts )
			|| ! isset( $parts['scheme'], $parts['host'] )
			|| ! in_array( strtolower( (string) $parts['scheme'] ), array( 'http', 'https' ), true )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
		) {
			return false;
		}

		$host = strtolower( trim( rtrim( (string) $parts['host'], '.' ), '[]' ) );

		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) || '::1' === $host ) {
			return true;
		}

		return false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 )
			&& str_starts_with( $host, '127.' );
	}

	public static function is_https_or_loopback( string $url ): bool {
		return 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) )
			|| self::is_loopback_url( $url );
	}
}
