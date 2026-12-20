<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Auth;

use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\OptionRepository;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WebsiteProof {
	public const PATH   = '/.well-known/botsubscription-redirect-proof';
	public const OPTION = 'botsubscription_checkout_origin_proof';
	public const CACHE  = 'botsubscription_checkout_origin_status';

	public function __construct( private readonly OptionRepository $options, private readonly SecretProtector $protector ) {
	}

	public static function hostname( string $url ): string {
		$parts = wp_parse_url( $url );
		$host  = strtolower( $parts['host'] ?? '' );
		if ( 'https' !== ( $parts['scheme'] ?? '' ) || 443 !== ( $parts['port'] ?? 443 ) || isset( $parts['user'] ) || isset( $parts['pass'] )
			|| ! str_contains( $host, '.' ) || str_ends_with( $host, '.' ) || str_ends_with( $host, '.localhost' )
			|| filter_var( $host, FILTER_VALIDATE_IP ) || ! filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
			return '';
		}
		return $host;
	}

	public static function matches( string $project, string $host ): bool {
		$record = get_option( self::OPTION );
		return '' !== $host && is_array( $record ) && ( $record['project'] ?? null ) === $project
			&& ( $record['hostname'] ?? null ) === $host && ( $record['api'] ?? null ) === ApiConfiguration::base_url();
	}

	public static function clear(): void {
		delete_option( self::OPTION );
		delete_transient( self::CACHE );
	}

	/** @param array<string,mixed> $data Proposal response. */
	public function store( string $project, string $host, array $data ): void {
		if ( self::PATH !== ( $data['well_known_path'] ?? null ) || ! is_string( $data['pending_id'] ?? null ) || ! wp_is_uuid( $data['pending_id'] )
			|| ( $data['hostname'] ?? null ) !== $host || true !== ( $data['owner_notified'] ?? null )
			|| ! is_string( $data['secret'] ?? null ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/D', $data['secret'] ) ) {
			throw new RuntimeException( 'Invalid verification response.' );
		}
		$record = array(
			'api'             => ApiConfiguration::base_url(),
			'project'         => $project,
			'hostname'        => $host,
			'pending_id'      => $data['pending_id'],
			'well_known_path' => self::PATH,
			'secret'          => $this->protector->encrypt( $data['secret'] ),
		);
		if ( ! update_option( self::OPTION, $record, false ) ) {
			throw new RuntimeException( 'Cannot save verification proof.' );
		}
		delete_transient( self::CACHE );
	}

	public function signature( string $host, string $nonce ): ?string {
		$record  = get_option( self::OPTION );
		$project = $this->options->project_id();
		if ( ! is_array( $record ) || '' === $host || ( $record['hostname'] ?? null ) !== $host
			|| self::PATH !== ( $record['well_known_path'] ?? null ) || ( '' !== $project && ( $record['project'] ?? null ) !== $project )
			|| ! is_string( $record['secret'] ?? null ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/D', $nonce ) ) {
			return null;
		}
		try {
			if ( ApiConfiguration::base_url() !== ( $record['api'] ?? null ) ) {
				return null;
			}
			return hash_hmac( 'sha256', $nonce, $this->protector->decrypt( $record['secret'] ) );
		} catch ( RuntimeException ) {
			return null;
		}
	}

	// Run before canonical redirects. The verifier calls the exact root path even on plain permalinks.
	public function serve(): void {
		$path = filter_var(
			wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ),
			FILTER_VALIDATE_REGEXP,
			array( 'options' => array( 'regexp' => '#^' . preg_quote( self::PATH, '#' ) . '(?:\?|$)#D' ) )
		);
		if ( false === $path ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: no-store, private' );
		header( 'X-Content-Type-Options: nosniff' );
		$host      = self::hostname( home_url( '/' ) );
		$authority = filter_var( wp_unslash( $_SERVER['HTTP_HOST'] ?? '' ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[a-z0-9.-]+(?::443)?$/iD' ) ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only challenge from the domain verifier.
		$nonce     = filter_var( wp_unslash( $_GET['nonce'] ?? '' ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[A-Za-z0-9_-]{43}$/D' ) ) );
		$signature = null;
		if ( is_ssl() && isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' === $_SERVER['REQUEST_METHOD']
			&& is_string( $nonce ) && is_string( $authority ) && in_array( strtolower( $authority ), array( $host, $host . ':443' ), true ) ) {
			$signature = $this->signature( $host, $nonce );
		}
		if ( null === $signature ) {
			status_header( 404 );
			exit;
		}
		wp_send_json( array( 'signature' => $signature ), 200 );
	}
}
