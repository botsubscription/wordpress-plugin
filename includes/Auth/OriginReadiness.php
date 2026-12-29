<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Auth;

use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Storage\OptionRepository;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OriginReadiness {
	public function __construct( private readonly Client $client, private readonly OptionRepository $options ) {
	}

	/** @return array<string,mixed> */
	public function read( string $project, ?string $key, string $host ): array {
		$data = $this->client->redirect_origin( $project, $key )->data();
		if ( ! is_array( $data ) || ! array_key_exists( 'hostname', $data ) || ! array_key_exists( 'pending', $data )
			|| ! is_bool( $data['verified'] ?? null ) || ! is_bool( $data['login_ready'] ?? null ) || ! is_bool( $data['payment_returns_ready'] ?? null )
			|| ! is_array( $data['reasons'] ?? null ) || ! array_is_list( $data['reasons'] )
			|| ( null !== $data['pending'] && ! is_array( $data['pending'] ) ) ) {
			throw new RuntimeException( 'Invalid website status.' );
		}
		$current = $data['hostname'] ?? '';
		if ( ! is_string( $current ) || ( null !== $data['hostname'] && ( '' === $current || WebsiteProof::hostname( 'https://' . $current ) !== $current ) ) ) {
			throw new RuntimeException( 'Invalid project host.' );
		}
		$pending = $data['pending'];
		if ( null !== $pending && ( ! is_string( $pending['pending_id'] ?? null ) || ! wp_is_uuid( $pending['pending_id'] )
			|| ! is_bool( $pending['confirmed'] ?? null ) || ! array_key_exists( 'hostname', $pending )
			|| ! array_key_exists( 'expires_at', $pending ) || ( null !== $pending['expires_at'] && ( ! is_string( $pending['expires_at'] ) || false === strtotime( $pending['expires_at'] ) ) ) ) ) {
			throw new RuntimeException( 'Invalid pending verification.' );
		}
		foreach ( $data['reasons'] as $reason ) {
			if ( ! in_array( $reason, array( 'NO_HOSTNAME', 'PENDING_CONFIRMATION', 'NOT_VERIFIED', 'VERIFICATION_EXPIRED', 'OWNER_CHANGED', 'PROJECTION_PENDING', 'PAYMENT_RETURN_NOT_ALLOWED' ), true ) ) {
				throw new RuntimeException( 'Website status unavailable.' );
			}
		}
		$matches = '' !== $host && $current === $host;
		return array(
			'host'    => $current,
			'pending' => $pending,
			'login'   => $matches && $data['login_ready'],
			'payment' => $matches && $data['payment_returns_ready'],
			'reasons' => $data['reasons'],
		);
	}

	/** Sites provisioned outside website verification retain their existing return policy. */
	public function checkout_ready(): bool {
		$known = self::local_status( $this->options, $binding, $host );
		if ( null !== $known ) {
			return $known;
		}
		try {
			$status    = $this->read( $this->options->project_id(), null, $host );
			$ready     = $status['login'] && $status['payment'];
			$confirmed = true;
		} catch ( RuntimeException ) {
			$ready     = false;
			$confirmed = false;
		}
		self::remember( (string) $binding, $ready, $confirmed );
		return $ready;
	}

	/** Records a check made on the administration screen for the connected project. */
	public static function record( OptionRepository $options, bool $ready ): void {
		self::local_status( $options, $binding );
		if ( null !== $binding ) {
			self::remember( $binding, $ready );
		}
	}

	/**
	 * The most recent answer from BotSubscription for the current website. Checkout must use local_status() instead, which ignores expired results.
	 *
	 * @return array{ready: bool, checked_at: int}|null
	 */
	public static function last_check( OptionRepository $options ): ?array {
		self::local_status( $options, $binding );
		$cached = get_transient( WebsiteProof::CACHE );
		if ( null === $binding || ! is_array( $cached ) || ( $cached['binding'] ?? '' ) !== $binding || ! isset( $cached['last_ready'], $cached['checked_at'] ) ) {
			return null;
		}
		return array(
			'ready'      => true === $cached['last_ready'],
			'checked_at' => (int) $cached['checked_at'],
		);
	}

	/** A failed request pauses checkout briefly but keeps the previous answer for administrators. */
	private static function remember( string $binding, bool $ready, bool $confirmed = true ): void {
		$now    = time();
		$value  = array(
			'binding'     => $binding,
			'ready'       => $ready,
			'fresh_until' => $now + ( $ready ? 60 : 15 ),
		);
		$cached = get_transient( WebsiteProof::CACHE );
		if ( $confirmed ) {
			$value['last_ready'] = $ready;
			$value['checked_at'] = $now;
		} elseif ( is_array( $cached ) && ( $cached['binding'] ?? '' ) === $binding ) {
			$value += array_intersect_key( $cached, array_flip( array( 'last_ready', 'checked_at' ) ) );
		}
		set_transient( WebsiteProof::CACHE, $value, WEEK_IN_SECONDS );
	}

	/** An expired or missing result is inconclusive until the next storefront request checks the website. */
	public static function local_status( OptionRepository $options, ?string &$binding = null, ?string &$host = null ): ?bool {
		$proof   = get_option( WebsiteProof::OPTION );
		$project = $options->project_id();
		if ( ! is_array( $proof ) || ( $proof['project'] ?? null ) !== $project ) {
			return true;
		}
		$host = WebsiteProof::hostname( ( new LoginReadiness( $options ) )->return_url() );
		if ( '' === $host || ( $proof['hostname'] ?? null ) !== $host || ApiConfiguration::base_url() !== ( $proof['api'] ?? null ) || ! isset( $proof['pending_id'] ) ) {
			return false;
		}
		$binding = hash( 'sha256', $project . '|' . $host . '|' . $proof['api'] . '|' . $proof['pending_id'] );
		$cached  = get_transient( WebsiteProof::CACHE );
		if ( is_array( $cached ) && ( $cached['binding'] ?? '' ) === $binding && (int) ( $cached['fresh_until'] ?? 0 ) > time() ) {
			return true === ( $cached['ready'] ?? false );
		}
		return null;
	}
}
