<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Security;

use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Frontend\PortalPages;
use BotSubscription\Checkout\Storage\OptionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UrlPolicy {
	public function __construct( private readonly OptionRepository $options ) {
	}

	public function external_https( string $url ): ?string {
		$url = trim( $url );

		if ( '' === $url || strlen( $url ) > 2048 || preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
			return null;
		}

		if ( ! wp_http_validate_url( $url ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) ? strtolower( trim( (string) ( $parts['host'] ?? '' ), '[]' ) ) : '';
		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' )
			|| ( false !== filter_var( $host, FILTER_VALIDATE_IP )
				&& false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) ) {
			return null;
		}

		if ( ! is_array( $parts )
			|| 'https' !== strtolower( (string) ( $parts['scheme'] ?? '' ) )
			|| empty( $parts['host'] )
			|| isset( $parts['user'] )
			|| isset( $parts['pass'] )
			|| ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] )
		) {
			return null;
		}

		return esc_url_raw( $url, array( 'https' ) );
	}

	public function method_return_page(): ?string {
		$links = ( new PortalPages( $this->options ) )->permalinks();
		$base  = $links['payment-methods'] ?? $links['checkout'] ?? null;
		if ( ! is_string( $base ) || '' === $base ) {
			return null;
		}
		$local = ApiConfiguration::has_local_override() && LocalDevelopment::is_loopback_url( $base );
		if ( ! $local && null === $this->external_https( $base ) ) {
			return null;
		}
		return $links['payment-methods'] ?? add_query_arg( 'bs_page', 'payment-methods', $base );
	}

	public function return_url( string $attempt_id, string $result ): string {
		$page_id = ( new PortalPages( $this->options ) )->assigned()['checkout'];
		$base    = $page_id > 0 ? get_permalink( $page_id ) : home_url( '/' );

		if ( ! is_string( $base ) || '' === $base ) {
			$base = home_url( '/' );
		}

		return add_query_arg(
			array(
				'botsubscription_attempt' => rawurlencode( $attempt_id ),
				'botsubscription_result'  => rawurlencode( sanitize_key( $result ) ),
			),
			$base
		);
	}
}
