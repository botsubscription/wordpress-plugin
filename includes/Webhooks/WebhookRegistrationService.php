<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Webhooks;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\LocalDevelopment;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\OptionRepository;
use RuntimeException;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WebhookRegistrationService {
	public function __construct(
		private readonly OptionRepository $options,
		private readonly SecretProtector $protector,
		private readonly Client $client
	) {
	}

	public function register(): string {
		$settings = $this->options->all();
		$existing = (string) $settings['webhook_id'];

		if ( '' !== $existing ) {
			if ( $this->is_uuid( $existing ) ) {
				return $existing;
			}

			$this->record_failure( $settings, 'INVALID_SAVED_WEBHOOK_ID' );
			throw new RuntimeException( 'The saved webhook identifier is invalid.' );
		}

		$url = $this->url();

		if ( ! $this->is_url_valid( $url ) ) {
			$this->record_failure( $settings, 'WEBHOOK_URL_INVALID' );
			throw new RuntimeException( 'The WordPress webhook URL is invalid.' );
		}

		try {
			$response = $this->client->create_webhook( $url );
		} catch ( ApiException $exception ) {
			$this->record_failure(
				$settings,
				'' !== $exception->diagnostic_code() ? $exception->diagnostic_code() : $exception->error_code(),
				$exception->http_status(),
				$exception->request_id(),
				$exception->retry_after_seconds()
			);
			throw $exception;
		}

		$data = $response->data();

		if ( ! is_array( $data ) ) {
			$this->record_failure( $settings, 'INVALID_WEBHOOK_RESPONSE', $response->status(), $response->request_id() );
			throw new RuntimeException( 'Webhook creation returned no resource.' );
		}

		$webhook_id = isset( $data['id'] ) && is_string( $data['id'] ) ? $data['id'] : '';
		$secret     = isset( $data['secret'] ) && is_string( $data['secret'] ) ? $data['secret'] : '';

		if ( ! $this->is_uuid( $webhook_id ) || 1 !== preg_match( '/^[A-Fa-f0-9]{64}$/', $secret ) ) {
			if ( $this->is_uuid( $webhook_id ) ) {
				try {
					$this->client->delete_webhook( $webhook_id );
				} catch ( Throwable ) {
					// The invalid creation response remains the actionable failure.
				}
			}

			$this->record_failure( $settings, 'INVALID_WEBHOOK_RESPONSE', $response->status(), $response->request_id() );
			$this->clear_secret( $secret );
			throw new RuntimeException( 'Webhook creation returned an invalid resource.' );
		}

		$fields = array();
		try {
			$fields['webhook_secret'] = $this->protector->encrypt( $secret );
		} catch ( Throwable $exception ) {
			try {
				$this->client->delete_webhook( $webhook_id );
			} catch ( Throwable ) {
				// The original storage failure remains the actionable local error.
			}

			$this->record_failure( $settings, 'WEBHOOK_SECRET_STORAGE_FAILED', $response->status(), $response->request_id() );
			$this->clear_secret( $secret );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The previous exception preserves the failure chain and is never rendered.
			throw new RuntimeException( 'The webhook signing secret could not be protected.', 0, $exception );
		}

		$this->clear_secret( $secret );
		$fields['webhook_id']                            = $webhook_id;
		$fields['webhook_auto_repair']                   = true;
		$fields['webhook_retry_after']                   = 0;
		$fields['last_webhook_at']                       = '';
		$fields['last_webhook_registration_at']          = gmdate( 'c' );
		$fields['last_webhook_registration_code']        = 'OK';
		$fields['last_webhook_registration_http_status'] = $response->status();
		$fields['last_webhook_registration_request_id']  = $response->request_id();
		if ( ! $this->options->save_result( $settings, $fields, true ) ) {
			$current = $this->options->all();
			if ( $current['project_id'] === $settings['project_id'] && $current['api_key'] === $settings['api_key'] && $current['webhook_id'] !== $webhook_id ) {
				$this->client->delete_webhook( $webhook_id );
			}
			throw new RuntimeException( 'The webhook connection changed during registration.' );
		}
		wp_clear_scheduled_hook( PluginConfiguration::REPAIR_WEBHOOK_HOOK );

		return $webhook_id;
	}

	public function should_auto_repair(): bool {
		$deadline = $this->repair_deadline();
		return null !== $deadline && $deadline <= time();
	}

	public function auto_repair_at(): ?int {
		$deadline = $this->repair_deadline();
		return null === $deadline ? null : max( time() + 60, $deadline );
	}

	private function repair_deadline(): ?int {
		$settings = $this->options->all();

		if ( ! $this->is_auto_repair_eligible( $settings ) ) {
			return null;
		}

		$last_attempt = strtotime( (string) $settings['last_webhook_registration_at'] );

		return false === $last_attempt ? 0 : $last_attempt + max( PluginConfiguration::WEBHOOK_REPAIR_INTERVAL, (int) $settings['webhook_retry_after'] );
	}

	public function set_auto_repair( bool $enabled ): void {
		$settings                        = $this->options->all();
		$settings['webhook_auto_repair'] = $enabled;
		$this->options->save( $settings );

		if ( ! $enabled ) {
			wp_clear_scheduled_hook( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
		}
	}

	public function url(): string {
		return rest_url( PluginConfiguration::REST_NAMESPACE . '/webhooks' );
	}

	public function site_url_is_valid(): bool {
		return $this->is_url_valid( $this->url() );
	}

	public function uses_local_polling(): bool {
		return LocalDevelopment::is_loopback_url( $this->url() );
	}

	private function is_url_valid( string $url ): bool {
		if ( LocalDevelopment::is_loopback_url( $url ) ) {
			return false;
		}

		if ( ! wp_http_validate_url( $url ) ) {
			return false;
		}

		return 'https' === wp_parse_url( $url, PHP_URL_SCHEME );
	}

	private function is_uuid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value );
	}

	/**
	 * @param array<string, mixed> $settings Current settings.
	 */
	private function is_auto_repair_eligible( array $settings ): bool {
		return (bool) $settings['webhook_auto_repair']
			&& '' === (string) $settings['webhook_id']
			&& '' !== (string) $settings['api_key']
			&& 'OK' === (string) $settings['last_health_check_code']
			&& $this->is_uuid( (string) $settings['project_id'] )
			&& $this->site_url_is_valid();
	}

	/**
	 * @param array<string, mixed> $settings Current settings.
	 */
	private function record_failure( array $settings, string $code, int $http_status = 0, string $request_id = '', ?int $retry_after = null ): void {
		$fields = array(
			'webhook_auto_repair'                   => true,
			'webhook_retry_after'                   => min( HOUR_IN_SECONDS, max( 0, $retry_after ?? 0 ) ),
			'last_webhook_registration_at'          => gmdate( 'c' ),
			'last_webhook_registration_code'        => strtoupper( substr( sanitize_key( $code ), 0, 64 ) ),
			'last_webhook_registration_http_status' => max( 0, min( 599, $http_status ) ),
			'last_webhook_registration_request_id'  => substr( sanitize_text_field( $request_id ), 0, 128 ),
		);
		if ( $this->options->save_result( $settings, $fields, true ) ) {
			do_action( 'botsubscription_checkout_webhook_registration_failed', $retry_after );
		}
	}

	private function clear_secret( string &$secret ): void {
		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $secret );
			return;
		}

		$secret = '';
	}
}
