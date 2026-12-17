<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Api;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ApiResponse {
	/**
	 * @param array<string, mixed> $payload Decoded response payload.
	 */
	public function __construct(
		private readonly int $status,
		private readonly string $request_id,
		private readonly array $payload
	) {
	}

	public function status(): int {
		return $this->status;
	}

	public function request_id(): string {
		return $this->request_id;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function payload(): array {
		return $this->payload;
	}

	public function data(): mixed {
		return $this->payload['data'] ?? null;
	}
}
