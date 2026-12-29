<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Support;

use BotSubscription\Checkout\Auth\LoginReadiness;
use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Frontend\PortalPages;
use BotSubscription\Checkout\Frontend\Renderer;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\AttemptRepository;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\Schema;
use BotSubscription\Checkout\Storage\WebhookEventRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Diagnostics {
	public function __construct(
		private readonly OptionRepository $options,
		private readonly SecretProtector $protector,
		private readonly AttemptRepository $attempts,
		private readonly WebhookEventRepository $events,
		private readonly ApiTraceRecorder $traces
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function snapshot(): array {
		$settings = $this->options->all();
		$login    = ( new LoginReadiness( $this->options ) )->status();
		$page     = $this->checkout_page( (int) $settings['checkout_page_id'] );

		return array(
			'report_version'  => 5,
			'generated_at'    => gmdate( 'c' ),
			'plugin'          => array(
				'version'         => BOTSUBSCRIPTION_CHECKOUT_VERSION,
				'schema_version'  => (string) get_option( PluginConfiguration::SCHEMA_VERSION_OPTION, '' ),
				'api_environment' => ApiConfiguration::environment(),
				'api_origin'      => ApiConfiguration::base_url(),
				'api_origins'     => ApiConfiguration::origins(),
			),
			'host'            => array(
				'home_url'                        => home_url( '/' ),
				'wordpress_version'               => get_bloginfo( 'version' ),
				'php_version'                     => PHP_VERSION,
				'environment_type'                => wp_get_environment_type(),
				'https'                           => 'https' === wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ),
				'multisite'                       => is_multisite(),
				'locale'                          => determine_locale(),
				'credential_protection_available' => $this->protector->is_available(),
			),
			'configuration'   => array(
				'project_configured'       => '' !== (string) $settings['project_id'],
				'credential_configured'    => '' !== (string) $settings['api_key'],
				'webhook_configured'       => '' !== (string) $settings['webhook_id'] && '' !== (string) $settings['webhook_secret'],
				'checkout_page_configured' => $page['configured'],
				'debug_enabled'            => (bool) $settings['debug_enabled'],
				'delete_on_uninstall'      => (bool) $settings['delete_on_uninstall'],
				'attempt_retention_days'   => (int) $settings['attempt_retention_days'],
				'webhook_retention_days'   => (int) $settings['webhook_retention_days'],
			),
			'activity'        => array(
				'last_health_check_at'                     => (string) $settings['last_health_check_at'],
				'last_health_check_code'                   => (string) $settings['last_health_check_code'],
				'last_health_check_stage'                  => (string) $settings['last_health_check_stage'],
				'last_health_check_http_status'            => (int) $settings['last_health_check_http_status'],
				'last_health_check_request_id'             => (string) $settings['last_health_check_request_id'],
				'last_health_check_target'                 => (string) $settings['last_health_check_target'],
				'last_health_check_plan_count'             => (int) $settings['last_health_check_plan_count'],
				'last_health_check_merchant_account_count' => (int) $settings['last_health_check_merchant_account_count'],
				'last_webhook_at'                          => (string) $settings['last_webhook_at'],
				'last_reconciliation_at'                   => (string) $settings['last_reconciliation_at'],
				'last_support_report_at'                   => (string) $settings['last_support_report_at'],
				'last_support_report_code'                 => (string) $settings['last_support_report_code'],
				'last_support_report_http_status'          => (int) $settings['last_support_report_http_status'],
				'last_support_report_request_id'           => (string) $settings['last_support_report_request_id'],
				'last_support_report_id'                   => (string) $settings['last_support_report_id'],
				'attempt_status_counts'                    => $this->attempts->status_counts(),
				'webhook_status_counts'                    => $this->events->status_counts(),
			),
			'checkout_page'   => $page,
			'login_readiness' => array(
				'code'                => $login['code'],
				'blocked'             => $login['blocked'],
				'request_id'          => $login['request_id'],
				'retry_after_seconds' => $login['retry_after_seconds'],
			),
			'api_activity'    => $this->traces->entries(),
			'scheduler'       => array(
				'cleanup'        => $this->scheduled_at( PluginConfiguration::CLEANUP_HOOK ),
				'reconciliation' => $this->scheduled_at( PluginConfiguration::RECONCILIATION_HOOK ),
			),
			'storage'         => array(
				'attempts_table'      => $this->table_exists( Schema::attempts_table() ),
				'events_table'        => $this->table_exists( Schema::events_table() ),
				'auth_sessions_table' => $this->table_exists( Schema::customer_sessions_table() ),
			),
		);
	}

	/**
	 * @return array<string, bool|int|string>
	 */
	private function checkout_page( int $page_id ): array {
		if ( $page_id <= 0 || PortalPages::posts_page_id() === $page_id || 'page' !== get_post_type( $page_id ) || 'trash' === get_post_status( $page_id ) ) {
			return array(
				'configured'    => false,
				'id'            => 0,
				'url'           => '',
				'status'        => '',
				'has_block'     => false,
				'has_shortcode' => false,
				'auto_render'   => true,
			);
		}

		$format = Renderer::checkout_format( (string) get_post_field( 'post_content', $page_id, 'raw' ) );

		return array(
			'configured'    => true,
			'id'            => $page_id,
			'url'           => (string) get_permalink( $page_id ),
			'status'        => (string) get_post_status( $page_id ),
			'has_block'     => 'block' === $format,
			'has_shortcode' => 'shortcode' === $format,
			'auto_render'   => true,
		);
	}

	private function scheduled_at( string $hook ): ?string {
		$timestamp = wp_next_scheduled( $hook );

		return false === $timestamp ? null : gmdate( 'c', $timestamp );
	}

	private function table_exists( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the actual installed table even if the schema version is current.
		$found = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		);

		return $table === $found;
	}
}
