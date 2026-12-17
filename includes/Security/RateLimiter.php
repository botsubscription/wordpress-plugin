<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Security;

use BotSubscription\Checkout\Config\PluginConfiguration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class RateLimiter {
	public function consume(
		string $session_hash,
		string $bucket = 'attempt',
		int $limit = PluginConfiguration::PUBLIC_ATTEMPT_LIMIT,
		int $window = PluginConfiguration::PUBLIC_ATTEMPT_WINDOW
	): ?int {
		$bucket = sanitize_key( $bucket );
		$limit  = max( 1, min( 100, $limit ) );
		$window = max( 1, min( HOUR_IN_SECONDS, $window ) );
		$key    = 'botsubscription_checkout_rate_' . substr( hash( 'sha256', $bucket . '|' . $session_hash ), 0, 40 );
		$state  = get_transient( $key );
		$now    = time();

		if ( ! is_array( $state )
			|| ! isset( $state['count'], $state['expires_at'] )
			|| ! is_numeric( $state['count'] )
			|| ! is_numeric( $state['expires_at'] )
			|| (int) $state['expires_at'] <= $now
		) {
			set_transient(
				$key,
				array(
					'count'      => 1,
					'expires_at' => $now + $window,
				),
				$window
			);

			return null;
		}

		$expires_at = (int) $state['expires_at'];
		$count      = max( 0, (int) $state['count'] );

		if ( $count >= $limit ) {
			return max( 1, $expires_at - $now );
		}

		$state['count'] = $count + 1;
		set_transient( $key, $state, max( 1, $expires_at - $now ) );

		return null;
	}
}
