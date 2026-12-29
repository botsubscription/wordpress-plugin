<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Auth;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\ApiResponse;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Security\LocalDevelopment;
use BotSubscription\Checkout\Security\PublicSession;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Security\UrlPolicy;
use BotSubscription\Checkout\Storage\AttemptRepository;
use BotSubscription\Checkout\Storage\CustomerSessionRepository;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\CheckoutTiming;
use BotSubscription\Checkout\Support\Logger;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CustomerSessionService {
	private const EXCHANGE_KEY_LENGTH = 43;
	private const MAX_TOKEN_BYTES     = 8192;

	public function __construct(
		private readonly OptionRepository $options,
		private readonly PublicSession $public_session,
		private readonly CustomerSessionRepository $sessions,
		private readonly AttemptRepository $attempts,
		private readonly SecretProtector $protector,
		private readonly Client $client,
		private readonly UrlPolicy $urls,
		private readonly Logger $logger
	) {
	}

	/** Preliminary REST permission check. Sensitive reads also require a verified customer context. */
	public function local_customer_hash( string $session_hash ): ?string {
		$row = $this->sessions->find( $session_hash );
		return null !== $row && $this->options->project_id() === $row['project_id'] ? (string) $row['customer_hash'] : null;
	}

	public function context( string $session_hash, ?CheckoutTiming $timing = null ): CustomerContext {
		return $this->verified_context( $session_hash, $timing ) ?? $this->unauthenticated_context();
	}

	private function verified_context( string $session_hash, ?CheckoutTiming $timing ): ?CustomerContext {
		$this->assert_session_hash( $session_hash );
		$row   = $this->sessions->find( $session_hash );
		$token = '';

		if ( null === $row || ! hash_equals( $this->options->project_id(), (string) ( $row['project_id'] ?? '' ) ) ) {
			if ( null !== $row ) {
				$this->sessions->delete( $session_hash );
			}

			return null;
		}

		try {
			$token    = $this->protector->decrypt( (string) ( $row['token_payload'] ?? '' ) );
			$response = $this->client->customer_session( $token );
			$timing?->start( 'identity' );
			$context = $this->authenticated_context( $response, $token );

			if ( ! hash_equals( (string) $row['customer_hash'], $context->customer_hash() ) ) {
				$this->sessions->delete( $session_hash );
				throw new AuthException( 'The BotSubscription customer session changed identity.', 'AUTHENTICATION_INVALID', 401 );
			}

			// Another tab can log out while this request waits for the API.
			return $this->store_context( $session_hash, $context, $response, $token, false ) ? $context : null;
		} catch ( ApiException $exception ) {
			if ( 401 === $exception->http_status() ) {
				$this->sessions->delete( $session_hash );
				return null;
			}

			throw $exception;
		} catch ( RuntimeException $exception ) {
			$this->sessions->delete( $session_hash );
			$this->logger->debug( 'customer_session_invalid', array( 'error_type' => get_class( $exception ) ) );

			if ( $exception instanceof AuthException ) {
				throw $exception;
			}

			return null;
		} finally {
			if ( '' !== $token ) {
				$this->clear_secret( $token );
			}
		}
	}

	public function require_context( string $session_hash, ?CheckoutTiming $timing = null ): CustomerContext {
		$context = $this->verified_context( $session_hash, $timing );

		if ( null === $context ) {
			throw new AuthException( 'Log in to BotSubscription before starting checkout.', 'AUTHENTICATION_REQUIRED', 401 );
		}

		return $context;
	}

	public function login_url( string $platform ): string {
		$readiness = new LoginReadiness( $this->options );
		$status    = $readiness->status();
		if ( $status['blocked'] ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Login failures carry typed HTTP status and retry metadata for the REST controller.
			throw new AuthException( $status['message'], $status['code'], 503, $status['retry_after_seconds'], $status['request_id'] );
		}
		$platform = strtolower( $platform );

		if ( ! in_array( $platform, array( 'discord', 'telegram' ), true ) ) {
			throw new AuthException( 'The selected login platform is invalid.', 'INVALID_LOGIN_PLATFORM', 422 );
		}

		$context = $this->unauthenticated_context();

		if ( ! in_array( $platform, $context->public_data()['allowed_platforms'], true ) ) {
			throw new AuthException( 'The selected login platform is not available for this project.', 'LOGIN_PLATFORM_NOT_AVAILABLE', 409 );
		}

		try {
			$response = $this->client->oauth_init( $platform, $this->login_return_url() );
		} catch ( ApiException $exception ) {
			if ( 400 === $exception->http_status() ) {
				$readiness->record_rejection( $exception->request_id() );
				$retry = $readiness->status()['retry_after_seconds'];
				$this->logger->debug(
					'customer_login_init_rejected',
					array(
						'error_code'  => $exception->error_code(),
						'http_status' => $exception->http_status(),
						'request_id'  => $exception->request_id(),
					)
				);
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Login failures carry typed HTTP status and retry metadata for the REST controller.
				throw new AuthException(
					'BotSubscription rejected customer login initialization.',
					'LOGIN_INITIALIZATION_REJECTED',
					503,
					max( $retry, $exception->retry_after_seconds() ?? 0 ),
					$exception->request_id()
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			throw $exception;
		}

		$data = $response->data();
		$url  = is_array( $data ) && isset( $data['authorization_url'] ) && is_string( $data['authorization_url'] )
			? $this->urls->external_https( $data['authorization_url'] )
			: null;

		if ( null === $url ) {
			throw new AuthException( 'BotSubscription returned an invalid login URL.', 'INVALID_LOGIN_RESPONSE', 502 );
		}

		return $url;
	}

	public function exchange( string $exchange_key, string $user_agent, string $public_token, bool $scoped ): CustomerContext {
		if ( self::EXCHANGE_KEY_LENGTH !== strlen( $exchange_key ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $exchange_key ) ) {
			throw new AuthException( 'The login exchange key is invalid or expired.', 'LOGIN_EXPIRED', 400 );
		}

		if ( '' === $user_agent || strlen( $user_agent ) > 1024 || 1 === preg_match( '/[\r\n]/', $user_agent ) ) {
			throw new AuthException( 'The browser identity could not be verified.', 'LOGIN_CLIENT_INVALID', 400 );
		}

		$old_hash = $this->public_session->hash( $public_token );
		$redirect = $this->login_return_url();
		$token    = '';

		try {
			$exchange    = $this->client->exchange_customer_token( $exchange_key, $this->origin( $redirect ), $user_agent, $scoped );
			$data        = $exchange->data();
			$token_value = is_array( $data ) ? $this->token( $data['token'] ?? null ) : null;

			if ( null === $token_value ) {
				throw new AuthException( 'BotSubscription returned an invalid customer token.', 'INVALID_EXCHANGE_RESPONSE', 502 );
			}

			$token = $token_value;

			$session_response = $this->client->customer_session( $token );
			$context          = $this->authenticated_context( $session_response, $token );
			$new_public_token = $this->public_session->rotate();
			$new_hash         = $this->public_session->hash( $new_public_token );

			$this->attempts->reassign_session( $old_hash, $new_hash, $context->customer_hash(), $this->options->project_id() );
			$this->sessions->delete( $old_hash );
			$this->store_context( $new_hash, $context, $session_response, $token, true );
			return $context;
		} catch ( ApiException $exception ) {
			$status = $exception->http_status();

			if ( 0 === $status || $status >= 500 ) {
				// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Login failures carry typed HTTP status and retry metadata for the REST controller.
				throw new AuthException(
					'The one-time login response was not received. Start login again.',
					'LOGIN_RESTART_REQUIRED',
					503,
					$exception->retry_after_seconds(),
					$exception->request_id()
				);
				// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Login failures carry typed HTTP status and retry metadata for the REST controller.
			throw new AuthException(
				'The login exchange key is invalid or expired.',
				'LOGIN_EXPIRED',
				in_array( $status, array( 400, 401, 429 ), true ) ? $status : 400,
				$exception->retry_after_seconds(),
				$exception->request_id()
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		} finally {
			if ( '' !== $token ) {
				$this->clear_secret( $token );
			}
		}
	}

	public function logout( string $session_hash ): void {
		$row   = $this->sessions->find( $session_hash );
		$token = '';

		if ( null === $row ) {
			// A failed read also looks like a missing row.
			$this->end_local_session( $session_hash );
			return;
		}

		try {
			$token = $this->protector->decrypt( (string) $row['token_payload'] );
		} catch ( RuntimeException $exception ) {
			$this->logger->debug(
				'customer_logout_local_session_invalid',
				array( 'error_type' => get_class( $exception ) )
			);

			$this->end_local_session( $session_hash );
			return;
		}

		try {
			$this->client->logout_customer_session( $token );
		} catch ( ApiException $exception ) {
			$this->logger->debug(
				'customer_logout_upstream_failed',
				array(
					'error_code'  => $exception->error_code(),
					'http_status' => $exception->http_status(),
					'request_id'  => $exception->request_id(),
				)
			);

			if ( 401 === $exception->http_status() ) {
				$this->end_local_session( $session_hash );
				return;
			}

			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Login failures carry typed HTTP status and retry metadata for the REST controller.
			throw new AuthException(
				'BotSubscription logout could not be confirmed.',
				'LOGOUT_RETRY_REQUIRED',
				429 === $exception->http_status() ? 429 : 503,
				$exception->retry_after_seconds(),
				$exception->request_id()
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		} finally {
			$this->clear_secret( $token );
		}

		$this->end_local_session( $session_hash );
	}

	/** A remaining row would keep saved payments readable in this browser, so a logout must not report success. */
	private function end_local_session( string $session_hash ): void {
		if ( ! $this->sessions->delete( $session_hash ) ) {
			throw new RuntimeException( 'The local customer session could not be removed.' );
		}
	}

	public function invalidate( string $session_hash ): void {
		$this->sessions->delete( $session_hash );
	}

	private function unauthenticated_context(): CustomerContext {
		$response = $this->client->public_customer_session();
		$data     = $response->data();

		if ( ! is_array( $data ) || false !== ( $data['authenticated'] ?? null ) ) {
			throw new AuthException( 'BotSubscription returned an invalid public session.', 'INVALID_SESSION_RESPONSE', 502 );
		}

		$platforms = $this->platforms( $data['allowed_platforms'] ?? null );

		return new CustomerContext( false, null, null, $platforms, null );
	}

	private function authenticated_context( ApiResponse $response, string $fallback_token ): CustomerContext {
		$data = $response->data();

		if ( ! is_array( $data ) || true !== ( $data['authenticated'] ?? null ) || ! is_array( $data['user'] ?? null ) ) {
			throw new AuthException( 'BotSubscription returned an invalid customer session.', 'INVALID_SESSION_RESPONSE', 502 );
		}

		$user       = $data['user'];
		$platforms  = $this->platforms( $data['allowed_platforms'] ?? null );
		$platform   = is_string( $user['platform'] ?? null ) ? strtolower( $user['platform'] ) : '';
		$user_id    = $this->identifier( $user['user_id'] ?? null );
		$is_banned  = $user['is_banned'] ?? false;
		$next_token = null === ( $data['token'] ?? null ) ? $fallback_token : $this->token( $data['token'] );

		if ( ! in_array( $platform, $platforms, true ) || null === $user_id || ! is_bool( $is_banned ) || $is_banned || null === $next_token ) {
			throw new AuthException( 'The BotSubscription customer session is unavailable.', 'ACCOUNT_UNAVAILABLE', 403 );
		}

		$this->expiry( $data['expires_at'] ?? null );

		return new CustomerContext(
			true,
			$next_token,
			hash_hmac( 'sha256', 'customer|' . $platform . '|' . $user_id, wp_salt( 'auth' ) ),
			$platforms,
			$platform,
			$user_id,
			$this->display_name( $user )
		);
	}

	/** @param array<string, mixed> $user Validated session user. */
	private function display_name( array $user ): ?string {
		foreach ( array( 'display_name', 'username' ) as $field ) {
			$value = $user[ $field ] ?? null;
			if ( ! is_string( $value ) || strlen( $value ) > 1020 || 1 !== preg_match( '/^.{1,255}$/uD', $value ) ) {
				continue;
			}
			$name = sanitize_text_field( $value );
			if ( '' !== $name ) {
				return $name;
			}
		}
		return null;
	}

	/** Returns false when the login to renew no longer exists. Only a new login may create a row. */
	private function store_context( string $session_hash, CustomerContext $context, ApiResponse $response, string $fallback_token, bool $new_login ): bool {
		$data       = $response->data();
		$expires_at = is_array( $data ) ? $this->expiry( $data['expires_at'] ?? null ) : null;
		$token      = $context->token();
		$platform   = $context->public_data()['platform'];

		if ( null === $expires_at || ! is_string( $platform ) ) {
			throw new AuthException( 'BotSubscription returned an invalid customer session.', 'INVALID_SESSION_RESPONSE', 502 );
		}

		$envelope = $this->protector->encrypt( $token );
		$expires  = gmdate( 'Y-m-d H:i:s', $expires_at );
		$stored   = true;

		if ( $new_login ) {
			$this->sessions->save( $session_hash, $this->options->project_id(), $context->customer_hash(), $platform, $envelope, $expires );
		} else {
			$stored = $this->sessions->renew( $session_hash, $envelope, $expires );
		}

		if ( ! hash_equals( $fallback_token, $token ) ) {
			$this->clear_secret( $fallback_token );
		}

		return $stored;
	}

	/**
	 * @return list<string>
	 */
	private function platforms( mixed $value ): array {
		if ( ! is_array( $value ) || 1 !== count( $value ) || ! is_string( $value[0] ?? null ) ) {
			throw new AuthException( 'BotSubscription returned an invalid login platform.', 'INVALID_SESSION_RESPONSE', 502 );
		}

		$platform = strtolower( $value[0] );

		if ( ! in_array( $platform, array( 'discord', 'telegram' ), true ) ) {
			throw new AuthException( 'BotSubscription returned an unsupported login platform.', 'INVALID_SESSION_RESPONSE', 502 );
		}

		return array( $platform );
	}

	private function token( mixed $value ): ?string {
		if ( ! is_string( $value ) || strlen( $value ) > self::MAX_TOKEN_BYTES ) {
			return null;
		}

		return 1 === preg_match( '/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $value ) ? $value : null;
	}

	private function identifier( mixed $value ): ?string {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 191 || 1 === preg_match( '/[\x00-\x20\x7f]/', $value ) ) {
			return null;
		}

		return $value;
	}

	private function expiry( mixed $value ): ?int {
		if ( ! is_string( $value ) || strlen( $value ) > 64 ) {
			return null;
		}

		$timestamp = strtotime( $value );

		if ( false === $timestamp || $timestamp <= time() || $timestamp > time() + ( 7 * DAY_IN_SECONDS ) ) {
			return null;
		}

		return $timestamp;
	}

	private function login_return_url(): string {
		$url = ( new LoginReadiness( $this->options ) )->return_url();

		if ( ! is_string( $url ) || '' === $url || ! LocalDevelopment::is_https_or_loopback( $url ) ) {
			throw new AuthException( 'The checkout page needs a public HTTPS URL or an explicitly local loopback URL.', 'LOGIN_RETURN_URL_UNAVAILABLE', 503 );
		}

		return $url;
	}

	private function origin( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			throw new AuthException( 'The login return origin is invalid.', 'LOGIN_RETURN_URL_UNAVAILABLE', 503 );
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = strtolower( (string) $parts['host'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : null;
		$origin = $scheme . '://' . $host;

		if ( null !== $port && ! ( 'https' === $scheme && 443 === $port ) && ! ( 'http' === $scheme && 80 === $port ) ) {
			$origin .= ':' . $port;
		}

		return $origin;
	}

	private function assert_session_hash( string $session_hash ): void {
		if ( 64 !== strlen( $session_hash ) || 1 !== preg_match( '/^[a-f0-9]{64}$/', $session_hash ) ) {
			throw new AuthException( 'The local customer session is invalid.', 'AUTHENTICATION_INVALID', 401 );
		}
	}

	private function clear_secret( string &$secret ): void {
		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $secret );
			return;
		}

		$secret = str_repeat( "\0", strlen( $secret ) );
	}
}
