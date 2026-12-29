<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Auth;

use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Frontend\PortalPages;
use BotSubscription\Checkout\Security\LocalDevelopment;
use BotSubscription\Checkout\Storage\OptionRepository;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LoginReadiness {
	private const TRANSIENT = 'botsubscription_checkout_login_rejection';
	private const COOLDOWN  = 120;

	public function __construct( private readonly OptionRepository $options ) {
	}

	public function return_url(): string {
		$page_id = ( new PortalPages( $this->options ) )->assigned()['checkout'];
		$url     = $page_id > 0 && 'page' === get_post_type( $page_id ) && 'publish' === get_post_status( $page_id ) ? get_permalink( $page_id ) : false;
		return is_string( $url ) ? $url : '';
	}

	/** @return array{code: string, blocked: bool, message: string, request_id: string, retry_after_seconds: int} */
	public function status(): array {
		$url     = $this->return_url();
		$code    = 'UNVERIFIED';
		$request = '';
		$retry   = 0;
		if ( '' === $url || ! LocalDevelopment::is_https_or_loopback( $url ) ) {
			$code = 'LOGIN_RETURN_URL_UNAVAILABLE';
		} else {
			$rejection = get_transient( self::TRANSIENT );
			if ( is_array( $rejection ) && ( $rejection['configuration'] ?? '' ) === $this->fingerprint() && (int) ( $rejection['until'] ?? 0 ) > time() ) {
				$code    = 'LOGIN_INITIALIZATION_REJECTED';
				$request = (string) $rejection['request_id'];
				$retry   = (int) $rejection['until'] - time();
			} elseif ( 'http' === wp_parse_url( $url, PHP_URL_SCHEME ) ) {
				$code = 'LOCAL_HTTP_UNVERIFIED';
			}
		}
		$message = match ( $code ) {
			'LOGIN_RETURN_URL_UNAVAILABLE' => __( 'Customer login is unavailable because the checkout return page is not configured with a supported URL. Ask the site administrator to publish a checkout page with HTTPS.', 'botsubscription' ),
			'LOGIN_INITIALIZATION_REJECTED' => __( 'Login is paused because the service rejected this site’s configuration. Try again when the button becomes available.', 'botsubscription' ),
			'LOCAL_HTTP_UNVERIFIED' => __( 'Local testing: this checkout uses HTTP. Login will work only if the login service explicitly permits this local return URL; otherwise use a working HTTPS checkout address.', 'botsubscription' ),
			default => '',
		};
		return array(
			'code'                => $code,
			'blocked'             => in_array( $code, array( 'LOGIN_RETURN_URL_UNAVAILABLE', 'LOGIN_INITIALIZATION_REJECTED' ), true ),
			'message'             => $message,
			'request_id'          => $request,
			'retry_after_seconds' => $retry,
		);
	}

	public function record_rejection( string $request_id ): void {
		$request_id = 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $request_id ) ? $request_id : '';
		set_transient(
			self::TRANSIENT,
			array(
				'configuration' => $this->fingerprint(),
				'request_id'    => $request_id,
				'until'         => time() + self::COOLDOWN,
			),
			self::COOLDOWN
		);
	}

	private function fingerprint(): string {
		try {
			$origin = ApiConfiguration::base_url();
		} catch ( RuntimeException ) {
			$origin = 'invalid';
		}
		return hash( 'sha256', $this->options->project_id() . '|' . $origin . '|' . wp_get_environment_type() . '|' . $this->return_url() );
	}
}
