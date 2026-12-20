<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Config;

use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ApiConfiguration {
	private const DASHBOARD_URL = 'https://dash.botsubscription.com';
	private const ENVIRONMENT   = 'production';

	private const ORIGINS = array(
		'production' => array(
			'https://api.botsubscription.com',
			'https://api2.botsubscription.com',
		),
	);

	public static function environment(): string {
		return self::ENVIRONMENT;
	}

	public static function dashboard_url(): string {
		return self::DASHBOARD_URL;
	}

	public static function base_url(): string {
		return self::origins()[0];
	}

	/**
	 * Ordered allowlisted API origins for outbound transport.
	 *
	 * @return non-empty-list<string>
	 */
	public static function origins(): array {
		if ( self::has_local_override() ) {
			return array( self::validate_local_origin( BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN ) );
		}

		return self::ORIGINS[ self::ENVIRONMENT ];
	}

	/**
	 * A loopback API origin is accepted only on sites that WordPress itself reports as local or development.
	 */
	public static function has_local_override(): bool {
		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true )
			&& defined( 'BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN' );
	}

	private static function validate_local_origin( mixed $origin ): string {
		if ( ! is_string( $origin )
			|| 1 !== preg_match( '#\Ahttps?://(?:127\.0\.0\.1|\[::1\])(?::([1-9][0-9]{0,4}))?/?\z#', $origin, $matches )
			|| ( isset( $matches[1] ) && (int) $matches[1] > 65535 ) ) {
			throw new RuntimeException( 'The development API override must be an HTTP or HTTPS loopback IP origin with a valid port.' );
		}

		return rtrim( $origin, '/' );
	}

	public static function url( string $path ): string {
		return self::url_for_origin( self::base_url(), $path );
	}

	public static function url_for_origin( string $origin, string $path ): string {
		if ( ! in_array( $origin, self::origins(), true ) ) {
			throw new InvalidArgumentException( 'API origin must belong to the configured allowlist.' );
		}

		if ( ! str_starts_with( $path, '/' ) || str_starts_with( $path, '//' ) ) {
			throw new InvalidArgumentException( 'API paths must be absolute paths on the configured origin.' );
		}

		return $origin . $path;
	}

	public static function is_allowed_url( string $url ): bool {
		foreach ( self::origins() as $origin ) {
			if ( str_starts_with( $url, $origin . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	public static function health_path(): string {
		return '/v2/ping';
	}
}
