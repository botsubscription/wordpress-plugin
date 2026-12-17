<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Support;

use BotSubscription\Checkout\Storage\OptionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Logger {
	public function __construct(
		private readonly OptionRepository $options,
		private readonly Redactor $redactor
	) {
	}

	/**
	 * @param array<string, mixed> $context Safe structured context.
	 */
	public function debug( string $category, array $context = array() ): void {
		if ( ! $this->options->debug_enabled() ) {
			return;
		}

		$entry = array(
			'component' => 'botsubscription-checkout',
			'category'  => sanitize_key( $category ),
			'context'   => $this->redactor->redact( $context ),
		);

		$encoded = wp_json_encode( $entry, JSON_UNESCAPED_SLASHES );

		if ( is_string( $encoded ) ) {
			error_log( $encoded ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
