<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Checkout;

use BotSubscription\Checkout\Api\ApiResponse;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CheckoutException extends RuntimeException {
	public function __construct(
		string $message,
		private readonly string $error_code,
		private readonly int $http_status = 400,
		private readonly ?int $retry_after_seconds = null,
		private readonly string $request_id = '',
		private readonly string $attempt_id = '',
		public readonly bool $method_rejected_before_submission = false,
		public readonly bool $hosted_plan_rejected = false,
		public readonly bool $options_rejected_before_submission = false
	) {
		parent::__construct( $message, $http_status );
	}

	public function error_code(): string {
		return $this->error_code;
	}

	public static function reject_response( ApiResponse $response, string $message, string $code ): never {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The REST controller maps the error code and request ID to JSON.
		throw new self( $message, $code, 502, null, $response->request_id() );
	}

	public function http_status(): int {
		return $this->http_status;
	}

	public function retry_after_seconds(): ?int {
		return $this->retry_after_seconds;
	}

	public function request_id(): string {
		return $this->request_id;
	}

	public function attempt_id(): string {
		return $this->attempt_id;
	}
}
