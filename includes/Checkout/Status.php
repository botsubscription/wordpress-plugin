<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Status {
	public const SUBMITTING      = 'submitting';
	public const ACTION_REQUIRED = 'action_required';
	public const PENDING         = 'pending';
	public const COMPLETED       = 'completed';
	public const FAILED          = 'failed';
	public const CANCELLED       = 'cancelled';
	public const EXPIRED         = 'expired';

	private const TERMINAL = array(
		self::COMPLETED,
		self::FAILED,
		self::CANCELLED,
		self::EXPIRED,
	);

	public static function from_upstream( string $status, bool $has_action = false ): string {
		return match ( strtolower( $status ) ) {
			'completed' => self::COMPLETED,
			'failed'    => self::FAILED,
			'cancelled' => self::CANCELLED,
			'expired'   => self::EXPIRED,
			'pending', 'authorized' => $has_action ? self::ACTION_REQUIRED : self::PENDING,
			default => $has_action ? self::ACTION_REQUIRED : self::PENDING,
		};
	}

	public static function is_terminal( string $status ): bool {
		return in_array( $status, self::TERMINAL, true );
	}

	public static function can_transition( string $from, string $to ): bool {
		if ( $from === $to ) {
			return true;
		}

		if ( self::is_terminal( $from ) ) {
			return self::COMPLETED === $to && self::COMPLETED !== $from;
		}

		return match ( $from ) {
			self::SUBMITTING => in_array( $to, array( self::ACTION_REQUIRED, self::PENDING, ...self::TERMINAL ), true ),
			self::ACTION_REQUIRED => in_array( $to, array( self::PENDING, ...self::TERMINAL ), true ),
			self::PENDING => in_array( $to, array( self::ACTION_REQUIRED, ...self::TERMINAL ), true ),
			default => false,
		};
	}
}
