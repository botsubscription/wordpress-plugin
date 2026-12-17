<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Storage;

use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\SecretProtector;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class OptionRepository {
	public function initialize(): void {
		$current = get_option( PluginConfiguration::SETTINGS_OPTION, false );

		if ( false === $current ) {
			add_option( PluginConfiguration::SETTINGS_OPTION, $this->defaults(), '', false );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public function all(): array {
		$value = get_option( PluginConfiguration::SETTINGS_OPTION, array() );

		return array_merge( $this->defaults(), is_array( $value ) ? $value : array() );
	}

	/**
	 * @param array<string, mixed> $settings Settings to persist.
	 */
	public function save( array $settings ): void {
		update_option(
			PluginConfiguration::SETTINGS_OPTION,
			array_merge( $this->defaults(), $settings ),
			false
		);
	}

	public function project_id(): string {
		return (string) $this->all()['project_id'];
	}

	public function has_api_key(): bool {
		return '' !== (string) $this->all()['api_key'];
	}

	public function api_key( SecretProtector $protector ): string {
		$envelope = (string) $this->all()['api_key'];

		if ( '' === $envelope ) {
			throw new RuntimeException( 'The BotSubscription API key is not configured.' );
		}

		return $protector->decrypt( $envelope );
	}

	public function webhook_secret( SecretProtector $protector ): string {
		$envelope = (string) $this->all()['webhook_secret'];

		if ( '' === $envelope ) {
			throw new RuntimeException( 'The BotSubscription webhook secret is not configured.' );
		}

		return $protector->decrypt( $envelope );
	}

	public function debug_enabled(): bool {
		return (bool) $this->all()['debug_enabled'];
	}

	public function delete_on_uninstall(): bool {
		return (bool) $this->all()['delete_on_uninstall'];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function defaults(): array {
		return array(
			'api_key'                                  => '',
			'project_id'                               => '',
			'webhook_id'                               => '',
			'webhook_secret'                           => '',
			'webhook_auto_repair'                      => true,
			'checkout_page_id'                         => 0,
			'account_page_ids'                         => array(),
			'hide_coupon_field'                        => false,
			'debug_enabled'                            => false,
			'delete_on_uninstall'                      => false,
			'attempt_retention_days'                   => PluginConfiguration::ATTEMPT_RETENTION_DAYS,
			'webhook_retention_days'                   => PluginConfiguration::WEBHOOK_RETENTION_DAYS,
			'last_health_check_at'                     => '',
			'last_health_check_code'                   => '',
			'last_health_check_stage'                  => '',
			'last_health_check_http_status'            => 0,
			'last_health_check_request_id'             => '',
			'last_health_check_target'                 => '',
			'last_health_check_plan_count'             => 0,
			'last_health_check_without_chats'          => 0,
			'last_health_check_merchant_account_count' => 0,
			'last_health_check_environment'            => '',
			'last_webhook_at'                          => '',
			'last_webhook_registration_at'             => '',
			'last_webhook_registration_code'           => '',
			'last_webhook_registration_http_status'    => 0,
			'last_webhook_registration_request_id'     => '',
			'last_reconciliation_at'                   => '',
			'last_support_report_at'                   => '',
			'last_support_report_code'                 => '',
			'last_support_report_http_status'          => 0,
			'last_support_report_request_id'           => '',
			'last_support_report_id'                   => '',
		);
	}
}
