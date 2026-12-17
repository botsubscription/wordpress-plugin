<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Realtime;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PollingPolicy {
	private const SCHEDULE = array( 2, 3, 5, 8, 13, 20, 20, 30, 30, 45, 60 );

	public static function next_delay( int $poll_count ): int {
		$index = max( 0, min( count( self::SCHEDULE ) - 1, $poll_count ) );

		return self::SCHEDULE[ $index ];
	}

	public static function with_jitter( int $seconds, int $random_basis_points ): int {
		$basis_points = max( -1500, min( 1500, $random_basis_points ) );

		return max( 1, (int) round( $seconds * ( 1 + ( $basis_points / 10000 ) ) ) );
	}

	public static function browser_timeout_seconds(): int {
		return 600;
	}
}
