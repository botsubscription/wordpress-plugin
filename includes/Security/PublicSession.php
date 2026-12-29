<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Security;

use BotSubscription\Checkout\Storage\OptionRepository;
use RuntimeException;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PublicSession {
	private const COOKIE_NAME = 'botsubscription_checkout_session';
	private const TOKEN_BYTES = 32;

	public function __construct( private readonly OptionRepository $options ) {
	}

	public function current_or_create(): string {
		$existing = $this->current();

		if ( null !== $existing ) {
			return $existing;
		}

		return $this->issue();
	}

	public function rotate(): string {
		return $this->issue();
	}

	private function cookie_name(): string {
		return is_multisite() ? self::COOKIE_NAME . '_' . get_current_blog_id() : self::COOKIE_NAME;
	}

	private function issue(): string {
		if ( headers_sent() ) {
			throw new RuntimeException( 'The checkout session could not be started after response headers were sent.' );
		}

		$name   = $this->cookie_name();
		$token  = $this->base64url( random_bytes( self::TOKEN_BYTES ) );
		$path   = defined( 'COOKIEPATH' ) && COOKIEPATH ? (string) COOKIEPATH : '/';
		$domain = defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : '';

		$issued = setcookie(
			$name,
			$token,
			array(
				'expires'  => time() + ( $this->retention_days() * DAY_IN_SECONDS ),
				'path'     => $path,
				'domain'   => $domain,
				'secure'   => 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		if ( ! $issued ) {
			throw new RuntimeException( 'The checkout session cookie could not be issued.' );
		}

		$_COOKIE[ $name ] = $token;

		return $token;
	}

	public function current(): ?string {
		$name = $this->cookie_name();
		if ( ! is_string( $_COOKIE[ $name ] ?? null ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Reject invalid tokens without normalizing them into valid session IDs.
		$token = wp_unslash( $_COOKIE[ $name ] );

		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/D', $token ) ? $token : null;
	}

	public function hash( string $token ): string {
		return hash_hmac( 'sha256', 'session|' . $token, wp_salt( 'auth' ) );
	}

	public function csrf_token( string $token ): string {
		return $this->base64url( hash_hmac( 'sha256', 'csrf|' . $token, wp_salt( 'nonce' ), true ) );
	}

	public function verify_read( WP_REST_Request $request ): bool {
		$site = $request->get_header( 'sec-fetch-site' );
		if ( null !== $site && ! in_array( $site, array( 'same-origin', 'none' ), true ) ) {
			return false;
		}
		if ( array_key_exists( '_jsonp', $request->get_query_params() ) ) {
			return false;
		}

		// Same-origin GETs can omit Origin and payment return pages suppress Referer.
		if ( null === $request->get_header( 'origin' ) && null === $request->get_header( 'referer' ) ) {
			return true;
		}
		return $this->same_origin( $request );
	}

	public function verify_mutation( WP_REST_Request $request ): bool {
		$token = $this->current();

		if ( null === $token || ! $this->same_origin( $request ) ) {
			return false;
		}

		$provided = $request->get_header( 'x-botsubscription-csrf' );

		return is_string( $provided )
			&& 43 === strlen( $provided )
			&& hash_equals( $this->csrf_token( $token ), $provided );
	}

	private function same_origin( WP_REST_Request $request ): bool {
		$source = $request->get_header( 'origin' );

		if ( null === $source ) {
			$source = $request->get_header( 'referer' );
		} elseif ( ! preg_match( '#^https?://[^/?\#@,\s]+/?$#iD', $source ) ) {
			return false;
		}

		if ( ! is_string( $source ) || '' === $source ) {
			return false;
		}

		$expected = $this->origin( home_url( '/' ) );
		return '' !== $expected && hash_equals( $expected, $this->origin( $source ) );
	}

	private function origin( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = strtolower( (string) $parts['host'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );

		return $scheme . '://' . $host . ':' . $port;
	}

	private function base64url( string $value ): string {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	private function retention_days(): int {
		$days = (int) $this->options->all()['attempt_retention_days'];

		return max( 4, min( 30, $days ) );
	}
}
