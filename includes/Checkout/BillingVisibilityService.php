<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Storage\OptionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BillingVisibilityService {
	public function __construct(
		private readonly Client $client,
		private readonly OptionRepository $options
	) {
	}

	public function enabled(): bool {
		$aliases = $this->client->project_aliases()->data();
		if ( ! is_array( $aliases ) || ! is_string( $aliases['checkout_link'] ?? null ) ) {
			$this->invalid_response();
		}
		$link = $aliases['checkout_link'];
		if ( '' === $link ) {
			return false;
		}
		if ( strlen( $link ) > 2048 || 1 === preg_match( '/[\x00-\x20\x7f\\\\]/', $link ) ) {
			$this->invalid_response();
		}
		$parts = wp_parse_url( $link );
		if ( ! is_array( $parts )
			|| ! in_array( $parts['scheme'] ?? '', array( 'https', 'http' ), true )
			|| ! is_string( $parts['host'] ?? null ) || '' === $parts['host']
			|| strlen( $parts['host'] ) > 253
			|| isset( $parts['user'] ) || isset( $parts['pass'] )
			|| isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| ! $this->valid_hostname( $parts['host'] ) ) {
			$this->invalid_response();
		}
		// The canonical URL supplies alias data only; it is never a request destination.
		$hostname = $parts['host'];
		if ( 'http' === $parts['scheme'] ) {
			// A bare hostname makes the resolver assume HTTPS, including on loopback.
			$hostname = 'http://' . $hostname . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		}
		$resolved = $this->client->resolve_billing_alias( $hostname, $parts['path'] ?? '/' )->data();
		if ( ! is_array( $resolved )
			|| ! is_string( $resolved['project_id'] ?? null )
			|| $resolved['project_id'] !== $this->options->project_id()
			|| ( array_key_exists( 'invoice_details_allowed', $resolved ) && ! is_bool( $resolved['invoice_details_allowed'] ) ) ) {
			$this->invalid_response();
		}
		return true === ( $resolved['invoice_details_allowed'] ?? false );
	}

	private function valid_hostname( string $hostname ): bool {
		if ( str_starts_with( $hostname, '[' ) && str_ends_with( $hostname, ']' ) ) {
			return false !== filter_var( substr( $hostname, 1, -1 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 );
		}
		return false !== filter_var( $hostname, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME );
	}

	private function invalid_response(): never {
		throw new CheckoutException( 'Billing availability could not be verified.', 'INVALID_BILLING_VISIBILITY', 502 );
	}
}
