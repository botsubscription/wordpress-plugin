<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ConnectionResult {
	private function __construct(
		private readonly bool $successful,
		private readonly string $stage,
		private readonly string $error_code,
		private readonly int $http_status,
		private readonly string $request_id,
		private readonly int $plan_count,
		private readonly int $merchant_account_count,
		private readonly string $environment = '',
		private readonly int $without_chats = 0
	) {
	}

	public static function success( int $plan_count, int $merchant_account_count, string $environment = '', int $without_chats = 0 ): self {
		return new self(
			true,
			'complete',
			'OK',
			200,
			'',
			max( 0, $plan_count ),
			max( 0, $merchant_account_count ),
			$environment,
			max( 0, $without_chats )
		);
	}

	public static function failure( string $stage, string $error_code, int $http_status = 0, string $request_id = '' ): self {
		return new self(
			false,
			in_array( $stage, array( 'health', 'plans', 'merchant_accounts', 'reconciliation', 'customer_login', 'environment' ), true ) ? $stage : 'local',
			self::bounded_code( $error_code ),
			max( 0, min( 599, $http_status ) ),
			self::request_id( $request_id ),
			0,
			0
		);
	}

	public function successful(): bool {
		return $this->successful;
	}

	public function error_code(): string {
		return $this->error_code;
	}

	/**
	 * @return array<string, int|string>
	 */
	public function option_fields( string $target = 'stored' ): array {
		return array(
			'last_health_check_at'                     => gmdate( 'Y-m-d H:i:s' ),
			'last_health_check_code'                   => $this->error_code,
			'last_health_check_stage'                  => $this->stage,
			'last_health_check_http_status'            => $this->http_status,
			'last_health_check_request_id'             => $this->request_id,
			'last_health_check_target'                 => 'candidate' === $target ? 'candidate' : 'stored',
			'last_health_check_plan_count'             => $this->plan_count,
			'last_health_check_without_chats'          => $this->without_chats,
			'last_health_check_merchant_account_count' => $this->merchant_account_count,
			'last_health_check_environment'            => $this->environment,
		);
	}

	/**
	 * @return array<string, int|string>
	 */
	public function log_context(): array {
		return array(
			'stage'       => $this->stage,
			'error_code'  => $this->error_code,
			'http_status' => $this->http_status,
			'request_id'  => $this->request_id,
		);
	}

	private static function bounded_code( string $code ): string {
		$code = strtoupper( preg_replace( '/[^A-Za-z0-9_.-]/', '', $code ) ?? '' );

		return '' !== $code ? substr( $code, 0, 64 ) : 'UNKNOWN_ERROR';
	}

	private static function request_id( string $request_id ): string {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $request_id )
			? strtolower( $request_id )
			: '';
	}
}
