<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Webhooks;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Checkout\AttemptService;
use BotSubscription\Checkout\Checkout\CheckoutException;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\WebhookEventRepository;
use BotSubscription\Checkout\Support\Logger;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EventProcessor {
	private const MAX_ATTEMPTS = 5;

	public function __construct(
		private readonly WebhookEventRepository $events,
		private readonly AttemptService $attempts,
		private readonly OptionRepository $options,
		private readonly Logger $logger
	) {
	}

	public function register(): void {
		add_action( PluginConfiguration::PROCESS_WEBHOOK_HOOK, array( $this, 'process' ) );
	}

	/** Returns false when the project is rate limited and the batch should stop. */
	public function process( string $event_id ): bool {
		$event = $this->events->find( $event_id );

		if ( null === $event || ! in_array( (string) $event['status'], array( 'accepted', 'retry' ), true )
			|| $event['project_id'] !== $this->options->project_id()
			|| (string) $event['next_attempt_at'] > gmdate( 'Y-m-d H:i:s' ) ) {
			return true;
		}

		$event_type = (string) $event['event_type'];

		if ( 'webhook.test' === $event_type ) {
			$this->finish( $event_id, 'processed' );
			return true;
		}

		if ( ! in_array(
			$event_type,
			array(
				'payment-request.completed',
				'payment-request.failed',
				'payment-request.cancelled',
				'payment-request.expired',
			),
			true
		) ) {
			$this->finish( $event_id, 'ignored' );
			return true;
		}

		$payment_request_id = (string) ( $event['payment_request_id'] ?? '' );

		if ( '' === $payment_request_id ) {
			$this->finish( $event_id, 'ignored', 'MISSING_PAYMENT_REQUEST_ID' );
			return true;
		}

		try {
			$this->attempts->reconcile_upstream_id( $payment_request_id );
			$this->finish( $event_id, 'processed' );
		} catch ( CheckoutException $exception ) {
			if ( 'ATTEMPT_NOT_FOUND' === $exception->error_code() ) {
				$this->finish( $event_id, 'ignored', 'ATTEMPT_NOT_FOUND' );
				return true;
			}

			$this->retry( $event, $exception->error_code() );
		} catch ( ApiException $exception ) {
			$this->retry( $event, $exception->error_code(), $exception->retry_after_seconds() );
			return 429 !== $exception->http_status();
		} catch ( Throwable $exception ) {
			$this->logger->debug( 'webhook_processing_failed', array( 'error_type' => get_class( $exception ) ) );
			$this->retry( $event, 'PROCESSING_FAILED' );
		}
		return true;
	}

	private function retry( array $event, string $error_code, ?int $retry_after = null ): void {
		$attempt_count = (int) $event['attempt_count'] + 1;
		$event_id      = (string) $event['event_id'];

		if ( $attempt_count >= self::MAX_ATTEMPTS ) {
			$this->finish( $event_id, 'failed', $error_code, $attempt_count, $event );
			return;
		}

		$delay = min( 3600, max( $retry_after ?? 0, 30 * ( 2 ** ( $attempt_count - 1 ) ) ) );
		$next  = time() + $delay;

		$updated = $this->events->update(
			$event_id,
			array(
				'status'          => 'retry',
				'attempt_count'   => $attempt_count,
				'last_error_code' => $this->bounded_code( $error_code ),
				'next_attempt_at' => gmdate( 'Y-m-d H:i:s', $next ),
			),
			$event
		);
		if ( ! $updated ) {
			return;
		}

		// Reconciliation can run before the queued callback. WordPress suppresses identical events within ten minutes.
		wp_clear_scheduled_hook( PluginConfiguration::PROCESS_WEBHOOK_HOOK, array( $event_id ) );
		wp_schedule_single_event(
			$next,
			PluginConfiguration::PROCESS_WEBHOOK_HOOK,
			array( $event_id )
		);
	}

	private function finish( string $event_id, string $status, ?string $error_code = null, ?int $attempt_count = null, ?array $expected = null ): void {
		$fields = array(
			'status'          => $status,
			'processed_at'    => gmdate( 'Y-m-d H:i:s' ),
			'next_attempt_at' => null,
			'last_error_code' => null === $error_code ? null : $this->bounded_code( $error_code ),
		);

		if ( null !== $attempt_count ) {
			$fields['attempt_count'] = $attempt_count;
		}

		$this->events->update( $event_id, $fields, $expected );
	}

	private function bounded_code( string $code ): string {
		$code = strtoupper( preg_replace( '/[^A-Za-z0-9_.-]/', '', $code ) ?? '' );

		return '' !== $code ? substr( $code, 0, 64 ) : 'UNKNOWN_ERROR';
	}
}
