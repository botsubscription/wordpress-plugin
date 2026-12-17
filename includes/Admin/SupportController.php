<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\ApiResponse;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Support\Diagnostics;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Support\Redactor;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SupportController {
	public const DOWNLOAD_ACTION = 'botsubscription_checkout_download_support_report';
	public const SUBMIT_ACTION   = 'botsubscription_checkout_submit_support_report';

	public function __construct(
		private readonly Diagnostics $diagnostics,
		private readonly Redactor $redactor,
		private readonly OptionRepository $options,
		private readonly Client $client,
		private readonly Logger $logger
	) {
	}

	public function register(): void {
		add_action( 'admin_post_' . self::DOWNLOAD_ACTION, array( $this, 'download' ) );
		add_action( 'admin_post_' . self::SUBMIT_ACTION, array( $this, 'submit' ) );
	}

	public function download(): never {
		$this->authorize( self::DOWNLOAD_ACTION );

		$payload = wp_json_encode(
			$this->redactor->redact( $this->diagnostics->snapshot() ),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
		);

		if ( ! is_string( $payload ) ) {
			wp_die( esc_html__( 'The support report could not be created.', 'botsubscription-checkout' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="botsubscription-checkout-support.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $payload; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	public function submit(): never {
		$this->authorize( self::SUBMIT_ACTION );

		$confirmed = isset( $_POST['confirm_support_report'] )
			? sanitize_key( wp_unslash( $_POST['confirm_support_report'] ) )
			: '';

		if ( '1' !== $confirmed ) {
			$this->redirect( 'support_report_confirmation_required' );
		}

		$settings = $this->options->all();

		if ( '' === (string) $settings['api_key'] ) {
			$this->redirect( 'support_report_connection_required' );
		}

		$snapshot = $this->redactor->redact( $this->diagnostics->snapshot() );
		$traces   = isset( $snapshot['api_activity'] ) && is_array( $snapshot['api_activity'] )
			? array_slice( $snapshot['api_activity'], 0, 5 )
			: array();
		unset( $snapshot['api_activity'] );
		$console_logs = $this->serialize_console_logs( $traces );

		$last_code = strtoupper( (string) $settings['last_health_check_code'] );
		$title     = 'BotSubscription Checkout diagnostic';

		if ( '' !== $last_code ) {
			$title .= ' · ' . substr( sanitize_text_field( $last_code ), 0, 64 );
		}

		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] )
			? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 512 )
			: '';

		$response = null;

		try {
			$response = $this->client->create_report(
				array(
					'target'       => 'platform',
					'title'        => $title,
					'description'  => 'A WordPress administrator explicitly submitted this redacted BotSubscription Checkout diagnostic report.',
					'console_logs' => $console_logs,
					'url'          => AdminPage::url( 'support' ),
					'user_agent'   => $user_agent,
					'metadata'     => $snapshot,
				)
			);
			$data     = $response->data();

			if ( ! is_array( $data ) ) {
				$data = $response->payload();
			}

			if ( isset( $data['report'] ) && is_array( $data['report'] ) ) {
				$data = $data['report'];
			}

			$report_id = '';
			$id_value  = $data['id'] ?? $data['report_id'] ?? null;

			if ( is_string( $id_value ) && '' !== trim( $id_value ) ) {
				$report_id = substr( sanitize_text_field( $id_value ), 0, 128 );
			}

			$settings['last_support_report_at']          = gmdate( 'c' );
			$settings['last_support_report_code']        = 'OK';
			$settings['last_support_report_http_status'] = $response->status();
			$settings['last_support_report_request_id']  = $response->request_id();
			$settings['last_support_report_id']          = $report_id;
			$this->options->save( $settings );
			$this->logger->debug(
				'support_report_submitted',
				array(
					'http_status' => $response->status(),
					'request_id'  => $response->request_id(),
					'report_id'   => $report_id,
				)
			);
			$this->redirect( 'support_report_sent' );
		} catch ( ApiException $exception ) {
			$settings['last_support_report_at']          = gmdate( 'c' );
			$settings['last_support_report_code']        = '' !== $exception->diagnostic_code() ? $exception->diagnostic_code() : $exception->error_code();
			$settings['last_support_report_http_status'] = $exception->http_status();
			$settings['last_support_report_request_id']  = $exception->request_id();
			$settings['last_support_report_id']          = '';
			$this->options->save( $settings );
			$this->logger->debug(
				'support_report_failed',
				array(
					'error_code'  => $settings['last_support_report_code'],
					'http_status' => $exception->http_status(),
					'request_id'  => $exception->request_id(),
				)
			);
			$this->redirect( 'support_report_failed' );
		} catch ( RuntimeException $exception ) {
			$settings['last_support_report_at']          = gmdate( 'c' );
			$settings['last_support_report_code']        = 'INVALID_REPORT_RESPONSE';
			$settings['last_support_report_http_status'] = $response instanceof ApiResponse ? $response->status() : 0;
			$settings['last_support_report_request_id']  = $response instanceof ApiResponse ? $response->request_id() : '';
			$settings['last_support_report_id']          = '';
			$this->options->save( $settings );
			$this->logger->debug( 'support_report_failed', array( 'error_type' => get_class( $exception ) ) );
			$this->redirect( 'support_report_failed' );
		}
	}

	private function authorize( string $action ): void {
		if ( ! current_user_can( PluginConfiguration::ADMIN_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to view BotSubscription diagnostics.', 'botsubscription-checkout' ) );
		}

		check_admin_referer( $action );
	}

	/**
	 * @param list<array<string, mixed>> $traces Redacted API traces.
	 */
	private function serialize_console_logs( array $traces ): string {
		$bounded = array();
		$result  = '[]';

		foreach ( $traces as $trace ) {
			$candidate   = $bounded;
			$candidate[] = $trace;
			$encoded     = wp_json_encode( $candidate, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

			if ( ! is_string( $encoded ) || strlen( $encoded ) > PluginConfiguration::MAX_REPORT_CONSOLE_BYTES ) {
				continue;
			}

			$bounded = $candidate;
			$result  = $encoded;
		}

		return $result;
	}

	private function redirect( string $status ): never {
		wp_safe_redirect( AdminPage::url( 'support', $status ) );
		exit;
	}
}
