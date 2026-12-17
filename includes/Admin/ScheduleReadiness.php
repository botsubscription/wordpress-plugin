<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ScheduleReadiness {
	/**
	 * A scheduled timestamp proves queue presence, not successful execution.
	 *
	 * @param int|false $scheduled_at Next WordPress cron timestamp.
	 */
	public static function status( int|false $scheduled_at, int $now, int $grace_seconds ): string {
		if ( false === $scheduled_at || $scheduled_at <= 0 ) {
			return 'missing';
		}

		return $scheduled_at < $now - max( 0, $grace_seconds ) ? 'overdue' : 'scheduled';
	}
}
