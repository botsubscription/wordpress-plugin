<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Webhooks;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WebhookException extends RuntimeException {
	public function __construct(
		string $message,
		private readonly string $error_code,
		private readonly int $http_status
	) {
		parent::__construct( $message, $http_status );
	}

	public function error_code(): string {
		return $this->error_code;
	}

	public function http_status(): int {
		return $this->http_status;
	}
}
