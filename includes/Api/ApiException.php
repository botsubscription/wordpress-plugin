<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Api;

use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ApiException extends RuntimeException {
	public function __construct(
		string $message,
		private readonly string $error_code,
		private readonly int $http_status = 0,
		private readonly string $request_id = '',
		private readonly ?int $retry_after_seconds = null,
		private readonly string $diagnostic_code = '',
		private readonly string $current_hostname = ''
	) {
		parent::__construct( $message, $http_status );
	}

	public function error_code(): string {
		return $this->error_code;
	}

	public function http_status(): int {
		return $this->http_status;
	}

	public function request_id(): string {
		return $this->request_id;
	}

	public function retry_after_seconds(): ?int {
		return $this->retry_after_seconds;
	}

	public function diagnostic_code(): string {
		return $this->diagnostic_code;
	}

	public function current_hostname(): string {
		return $this->current_hostname;
	}
}
