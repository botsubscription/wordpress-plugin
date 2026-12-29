<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Http;

use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\WebhookEventRepository;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Webhooks\WebhookException;
use BotSubscription\Checkout\Webhooks\WebhookVerifier;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WebhookController {
	private bool $rejection_logged = false;

	public function __construct(
		private readonly OptionRepository $options,
		private readonly SecretProtector $protector,
		private readonly WebhookVerifier $verifier,
		private readonly WebhookEventRepository $events,
		private readonly Logger $logger
	) {
	}

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	public function routes(): void {
		register_rest_route(
			PluginConfiguration::REST_NAMESPACE,
			'/webhooks',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'receive' ),
				'permission_callback' => array( $this, 'permit' ),
			)
		);
	}

	/**
	 * BotSubscription signs each delivery with the webhook secret, so the signature takes the place of a WordPress user.
	 */
	public function permit( WP_REST_Request $request ): bool|WP_Error {
		if ( ! $this->transport_ready() ) {
			return $this->error( 'HTTPS_REQUIRED', 503 );
		}

		try {
			$this->verifier->verify_signature(
				$request->get_body(),
				(string) $request->get_header( 'x-webhook-signature' ),
				(string) $request->get_header( 'x-project-id' ),
				$this->options->webhook_secret( $this->protector ),
				$this->options->project_id()
			);

			return true;
		} catch ( WebhookException $exception ) {
			$this->log_rejection( 'webhook_rejected', array( 'error_code' => $exception->error_code() ) );
			return $this->error( $exception->error_code(), $exception->http_status() );
		} catch ( RuntimeException $exception ) {
			$this->log_rejection( 'webhook_unavailable', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'WEBHOOK_UNAVAILABLE', 503 );
		}
	}

	/**
	 * WordPress repeats the permission check after the response to build the Allow header.
	 *
	 * @param array<string, string> $context Safe diagnostic fields.
	 */
	private function log_rejection( string $event, array $context ): void {
		if ( ! $this->rejection_logged ) {
			$this->rejection_logged = true;
			$this->logger->debug( $event, $context );
		}
	}

	public function receive( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->transport_ready() ) {
			return $this->error( 'HTTPS_REQUIRED', 503 );
		}

		try {
			$settings = $this->options->all();
			$project  = (string) $settings['project_id'];
			$secret   = $this->options->webhook_secret( $this->protector );
			$raw_body = $request->get_body();
			$event    = $this->verifier->verify(
				$raw_body,
				(string) $request->get_header( 'x-webhook-signature' ),
				(string) $request->get_header( 'x-project-id' ),
				$secret,
				$project
			);

			$claim = $this->events->claim(
				$event,
				hash( 'sha256', $raw_body ),
				(int) $settings['webhook_retention_days'],
				$project
			);

			if ( 'conflict' === $claim ) {
				$this->logger->debug( 'webhook_event_conflict', array( 'event_id' => $event['id'] ) );
				return $this->error( 'EVENT_ID_CONFLICT', 400 );
			}

			$this->options->save_result( $settings, array( 'last_webhook_at' => gmdate( 'Y-m-d H:i:s' ) ), true );

			if ( 'claimed' === $claim ) {
				wp_schedule_single_event(
					time() + 1,
					PluginConfiguration::PROCESS_WEBHOOK_HOOK,
					array( (string) $event['id'] )
				);
			}

			return $this->response( 'claimed' === $claim ? 'accepted' : 'duplicate', 'claimed' === $claim ? 202 : 200 );
		} catch ( WebhookException $exception ) {
			$this->logger->debug( 'webhook_rejected', array( 'error_code' => $exception->error_code() ) );
			return $this->error( $exception->error_code(), $exception->http_status() );
		} catch ( RuntimeException $exception ) {
			$this->logger->debug( 'webhook_unavailable', array( 'error_type' => get_class( $exception ) ) );
			return $this->error( 'WEBHOOK_UNAVAILABLE', 503 );
		}
	}

	private function response( string $status, int $code ): WP_REST_Response {
		$response = new WP_REST_Response( array( 'status' => $status ), $code );
		$response->header( 'Cache-Control', 'no-store' );
		$response->header( 'X-Content-Type-Options', 'nosniff' );

		return $response;
	}

	private function error( string $code, int $status ): WP_Error {
		return new WP_Error(
			'botsubscription_checkout_webhook_' . strtolower( $code ),
			__( 'Webhook delivery was not accepted.', 'botsubscription' ),
			array( 'status' => $status )
		);
	}

	private function transport_ready(): bool {
		if ( 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ) {
			return true;
		}

		return in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}
}
