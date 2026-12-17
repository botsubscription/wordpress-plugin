<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Auth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CustomerContext {
	/**
	 * @param list<string> $allowed_platforms Project login platforms.
	 */
	public function __construct(
		private readonly bool $authenticated,
		private readonly ?string $token,
		private readonly ?string $customer_hash,
		private readonly array $allowed_platforms,
		private readonly ?string $platform,
		private readonly ?string $user_id = null,
		private readonly ?string $display_name = null
	) {
	}

	public function authenticated(): bool {
		return $this->authenticated;
	}

	public function token(): string {
		if ( ! $this->authenticated || null === $this->token ) {
			throw new AuthException( 'A BotSubscription customer session is required.', 'AUTHENTICATION_REQUIRED', 401 );
		}

		return $this->token;
	}

	public function customer_hash(): string {
		if ( ! $this->authenticated || null === $this->customer_hash ) {
			throw new AuthException( 'A BotSubscription customer session is required.', 'AUTHENTICATION_REQUIRED', 401 );
		}

		return $this->customer_hash;
	}

	public function user_id(): string {
		if ( ! $this->authenticated || null === $this->user_id ) {
			throw new AuthException( 'A BotSubscription customer session is required.', 'AUTHENTICATION_REQUIRED', 401 );
		}

		return $this->user_id;
	}

	/**
	 * @return array{authenticated: bool, allowed_platforms: list<string>, platform: string|null, display_name?: string}
	 */
	public function public_data(): array {
		$data = array(
			'authenticated'     => $this->authenticated,
			'allowed_platforms' => $this->allowed_platforms,
			'platform'          => $this->platform,
		);
		if ( $this->authenticated && null !== $this->display_name ) {
			$data['display_name'] = $this->display_name;
		}
		return $data;
	}
}
