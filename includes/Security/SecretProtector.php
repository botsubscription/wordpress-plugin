<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Security;

use RuntimeException;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SecretProtector {
	private const SODIUM_PREFIX  = 'v2:sodium:';
	private const OPENSSL_PREFIX = 'v2:aes-256-gcm:';
	private const CONTEXT        = 'botsubscription-checkout-secret-storage-v1';

	public function is_available(): bool {
		return function_exists( 'sodium_crypto_secretbox' )
			|| ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) );
	}

	public function encrypt( string $plaintext ): string {
		if ( '' === $plaintext ) {
			throw new RuntimeException( 'An empty secret cannot be protected.' );
		}

		$key = $this->key();

		try {
			if ( function_exists( 'sodium_crypto_secretbox' ) ) {
				$nonce      = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$ciphertext = sodium_crypto_secretbox( $plaintext, $nonce, $key );

				return self::SODIUM_PREFIX . base64_encode( $nonce . $ciphertext );
			}

			if ( function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) ) {
				$nonce      = random_bytes( 12 );
				$tag        = '';
				$ciphertext = openssl_encrypt(
					$plaintext,
					'aes-256-gcm',
					$key,
					OPENSSL_RAW_DATA,
					$nonce,
					$tag,
					self::CONTEXT,
					16
				);

				if ( false === $ciphertext ) {
					throw new RuntimeException( 'OpenSSL could not protect the secret.' );
				}

				return self::OPENSSL_PREFIX . base64_encode( $nonce . $tag . $ciphertext );
			}
		} finally {
			$this->clear( $key );
		}

		throw new RuntimeException( 'Authenticated secret encryption is unavailable on this host.' );
	}

	public function decrypt( string $envelope ): string {
		if ( str_starts_with( $envelope, self::SODIUM_PREFIX ) ) {
			$algorithm = 'sodium';
			$encoded   = substr( $envelope, strlen( self::SODIUM_PREFIX ) );
		} elseif ( str_starts_with( $envelope, self::OPENSSL_PREFIX ) ) {
			$algorithm = 'openssl';
			$encoded   = substr( $envelope, strlen( self::OPENSSL_PREFIX ) );
		} else {
			throw new RuntimeException( 'The stored secret uses an unsupported format.' );
		}

		$key = $this->key();

		try {
			if ( 'sodium' === $algorithm ) {
				return $this->decrypt_sodium( $encoded, $key );
			}

			return $this->decrypt_openssl( $encoded, $key );
		} catch ( Throwable $exception ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception preserves the failure chain and is never rendered.
			throw new RuntimeException( 'The stored secret could not be decrypted.', 0, $exception );
		} finally {
			$this->clear( $key );
		}
	}

	private function decrypt_sodium( string $encoded, string $key ): string {
		if ( ! function_exists( 'sodium_crypto_secretbox_open' ) ) {
			throw new RuntimeException( 'Sodium is required to decrypt this secret.' );
		}

		$payload = base64_decode( $encoded, true );

		if ( false === $payload || strlen( $payload ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			throw new RuntimeException( 'The protected secret is malformed.' );
		}

		$nonce      = substr( $payload, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ciphertext = substr( $payload, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plaintext  = sodium_crypto_secretbox_open( $ciphertext, $nonce, $key );

		if ( false === $plaintext ) {
			throw new RuntimeException( 'The protected secret failed authentication.' );
		}

		return $plaintext;
	}

	private function decrypt_openssl( string $encoded, string $key ): string {
		if ( ! function_exists( 'openssl_decrypt' ) ) {
			throw new RuntimeException( 'OpenSSL is required to decrypt this secret.' );
		}

		$payload = base64_decode( $encoded, true );

		if ( false === $payload || strlen( $payload ) <= 28 ) {
			throw new RuntimeException( 'The protected secret is malformed.' );
		}

		$nonce      = substr( $payload, 0, 12 );
		$tag        = substr( $payload, 12, 16 );
		$ciphertext = substr( $payload, 28 );
		$plaintext  = openssl_decrypt(
			$ciphertext,
			'aes-256-gcm',
			$key,
			OPENSSL_RAW_DATA,
			$nonce,
			$tag,
			self::CONTEXT
		);

		if ( false === $plaintext ) {
			throw new RuntimeException( 'The protected secret failed authentication.' );
		}

		return $plaintext;
	}

	/**
	 * Keys are bound to the multisite blog so a copied option cannot be decrypted on another site.
	 */
	private function key(): string {
		$parts = array();

		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY' ) as $constant ) {
			if ( defined( $constant ) ) {
				$parts[] = (string) constant( $constant );
			}
		}

		if ( 4 !== count( $parts ) ) {
			throw new RuntimeException( 'WordPress secret keys are required to protect BotSubscription credentials.' );
		}

		$blog_id = function_exists( 'get_current_blog_id' ) ? max( 1, (int) get_current_blog_id() ) : 1;

		return hash_hkdf( 'sha256', implode( '|', $parts ), 32, self::CONTEXT . '|blog:' . $blog_id );
	}

	private function clear( string &$value ): void {
		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $value );
			return;
		}

		$value = str_repeat( "\0", strlen( $value ) );
	}
}
