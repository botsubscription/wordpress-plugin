<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Scheduler;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Checkout\AttemptService;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Storage\AttemptRepository;
use BotSubscription\Checkout\Storage\CustomerSessionRepository;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\WebhookEventRepository;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Webhooks\EventProcessor;
use BotSubscription\Checkout\Webhooks\WebhookRegistrationService;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Scheduler {
	public function __construct(
		private readonly AttemptRepository $attempts,
		private readonly WebhookEventRepository $events,
		private readonly CustomerSessionRepository $customer_sessions,
		private readonly AttemptService $attempt_service,
		private readonly EventProcessor $event_processor,
		private readonly OptionRepository $options,
		private readonly Logger $logger,
		private readonly WebhookRegistrationService $webhooks
	) {
	}

	public function register(): void {
		add_action( PluginConfiguration::CLEANUP_HOOK, array( $this, 'cleanup' ) );
		add_action( PluginConfiguration::RECONCILIATION_HOOK, array( $this, 'reconcile' ) );
		add_action( PluginConfiguration::EXPIRE_REQUEST_HOOK, array( $this->attempt_service, 'expire_request_payload' ) );
		add_action( PluginConfiguration::REPAIR_WEBHOOK_HOOK, array( $this, 'repair_webhook' ) );
		add_action( 'init', array( $this, 'schedule_webhook_repair' ) );
		add_action( 'botsubscription_checkout_webhook_registration_failed', array( $this, 'registration_failed' ) );
	}

	public function registration_failed( ?int $retry_after = null ): void {
		$earliest = time() + max( PluginConfiguration::WEBHOOK_REPAIR_INTERVAL, $retry_after ?? 0 );
		$existing = wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
		if ( false !== $existing && $existing < $earliest ) {
			wp_clear_scheduled_hook( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
		}
		$this->schedule_repair_after( $earliest );
	}

	public function schedule_webhook_repair(): void {
		$this->schedule_repair_after( 0 );
	}

	private function schedule_repair_after( int $earliest ): void {
		$repair_at = $this->webhooks->auto_repair_at();

		if ( null === $repair_at || false !== wp_next_scheduled( PluginConfiguration::REPAIR_WEBHOOK_HOOK ) ) {
			return;
		}

		$scheduled = wp_schedule_single_event( max( $earliest, $repair_at ), PluginConfiguration::REPAIR_WEBHOOK_HOOK, array(), true );

		if ( is_wp_error( $scheduled ) || false === $scheduled ) {
			$this->logger->debug(
				'webhook_repair_schedule_failed',
				array( 'error_code' => is_wp_error( $scheduled ) ? sanitize_key( $scheduled->get_error_code() ) : 'schedule_failed' )
			);
		}
	}

	public function repair_webhook(): void {
		if ( ! $this->webhooks->should_auto_repair() ) {
			return;
		}

		try {
			$webhook_id = $this->webhooks->register();
			$this->logger->debug( 'webhook_repair_completed', array( 'webhook_id' => $webhook_id ) );
		} catch ( Throwable $exception ) {
			$this->logger->debug(
				'webhook_repair_failed',
				array(
					'error_code' => $exception instanceof ApiException ? $exception->error_code() : 'LOCAL_REGISTRATION_FAILURE',
					'error_type' => get_class( $exception ),
				)
			);
			$this->registration_failed( $exception instanceof ApiException ? $exception->retry_after_seconds() : null );
		}
	}

	public function cleanup(): void {
		\BotSubscription\Checkout\Support\CheckoutTiming::prune();
		$attempt_count = $this->attempts->delete_expired();
		$event_count   = $this->events->delete_expired();
		$session_count = $this->customer_sessions->delete_expired();

		$this->logger->debug(
			'cleanup_completed',
			array(
				'attempts_deleted' => $attempt_count,
				'events_deleted'   => $event_count,
				'sessions_deleted' => $session_count,
			)
		);
	}

	public function reconcile(): void {
		// Deactivation removes the expiry job of each payment, so catch up on any that were missed.
		foreach ( $this->attempts->overdue_request_payloads( PluginConfiguration::REQUEST_PAYLOAD_TTL_SECONDS ) as $attempt_id ) {
			$this->attempt_service->expire_request_payload( $attempt_id );
		}

		// Records of a previously connected project cannot be read with the current credentials.
		$settings        = $this->options->all();
		$project_id      = (string) $settings['project_id'];
		$project_limited = false;

		foreach ( $this->attempts->due_for_reconciliation( $project_id, 50 ) as $attempt ) {
			if ( $project_limited && ! empty( $attempt['upstream_id'] ) ) {
				continue;
			}
			try {
				$this->attempt_service->reconcile_record( $attempt );
			} catch ( Throwable $exception ) {
				$this->attempts->defer_failed_check( $attempt, $exception instanceof ApiException ? $exception->retry_after_seconds() : null );
				// Unresolved creations use a customer credential, independent of the project's allowance.
				if ( ! empty( $attempt['upstream_id'] ) && $exception instanceof ApiException && 429 === $exception->http_status() ) {
					$project_limited = true;
					continue;
				}
				$this->logger->debug(
					'attempt_reconciliation_failed',
					array(
						'attempt_id' => (string) $attempt['attempt_id'],
						'error_type' => get_class( $exception ),
					)
				);
			}
		}

		if ( $project_limited ) {
			return;
		}
		foreach ( $this->events->due( $project_id, 50 ) as $event ) {
			if ( ! $this->event_processor->process( (string) $event['event_id'] ) ) {
				return;
			}
		}

		$this->options->save_result( $settings, array( 'last_reconciliation_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}
}
