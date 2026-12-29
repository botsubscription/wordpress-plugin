<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Api\ApiException;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Frontend\PortalPages;
use BotSubscription\Checkout\Frontend\Renderer;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\CustomerSessionRepository;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Webhooks\WebhookRegistrationService;
use RuntimeException;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ConnectionController {
	public const CHECK_ACTION              = 'botsubscription_checkout_check_connection';
	public const REGISTER_WEBHOOK_ACTION   = 'botsubscription_checkout_register_webhook';
	public const TEST_WEBHOOK_ACTION       = 'botsubscription_checkout_test_webhook';
	public const UNREGISTER_WEBHOOK_ACTION = 'botsubscription_checkout_unregister_webhook';
	public const RECONCILE_ACTION          = 'botsubscription_checkout_reconcile_now';
	public const RESTORE_SCHEDULES_ACTION  = 'botsubscription_checkout_restore_schedules';
	public const CREATE_PAGE_ACTION        = 'botsubscription_checkout_create_page';
	public const PREPARE_DESIGN_ACTION     = 'botsubscription_checkout_prepare_design';
	public const REMOVE_CREDENTIALS_ACTION = 'botsubscription_checkout_remove_credentials';

	public function __construct(
		private readonly OptionRepository $options,
		private readonly SecretProtector $protector,
		private readonly Client $client,
		private readonly ConnectionValidator $validator,
		private readonly Logger $logger,
		private readonly ApiTraceRecorder $traces,
		private readonly WebhookRegistrationService $webhooks,
		private readonly CustomerSessionRepository $customer_sessions
	) {
	}

	public function register(): void {
		add_action( 'admin_post_' . self::CHECK_ACTION, array( $this, 'check' ) );
		add_action( 'admin_post_' . self::REGISTER_WEBHOOK_ACTION, array( $this, 'register_webhook' ) );
		add_action( 'admin_post_' . self::TEST_WEBHOOK_ACTION, array( $this, 'test_webhook' ) );
		add_action( 'admin_post_' . self::UNREGISTER_WEBHOOK_ACTION, array( $this, 'unregister_webhook' ) );
		add_action( 'admin_post_' . self::RECONCILE_ACTION, array( $this, 'reconcile' ) );
		add_action( 'admin_post_' . self::RESTORE_SCHEDULES_ACTION, array( $this, 'restore_schedules' ) );
		add_action( 'admin_post_' . self::CREATE_PAGE_ACTION, array( $this, 'create_page' ) );
		add_action( 'admin_post_' . self::PREPARE_DESIGN_ACTION, array( $this, 'prepare_design' ) );
		add_action( 'admin_post_' . self::REMOVE_CREDENTIALS_ACTION, array( $this, 'remove_credentials' ) );
	}

	public function check(): void {
		$this->authorize( self::CHECK_ACTION );

		$settings = $this->options->all();
		$api_key  = null;

		try {
			$api_key = $this->options->api_key( $this->protector );
			$result  = $this->validator->validate( (string) $settings['project_id'], $api_key );
		} catch ( RuntimeException ) {
			$result = ConnectionResult::failure( 'local', 'CREDENTIAL_DECRYPTION_FAILED' );
		}

		$this->clear_secret( $api_key );
		if ( ! $this->options->save_result( $settings, $result->option_fields() ) ) {
			$this->redirect( 'connection_not_saved' );
		}

		if ( $result->successful() ) {
			delete_transient( 'botsubscription_checkout_storefront' );
			$settings = $this->options->all();

			if ( '' === (string) $settings['webhook_id'] && (bool) $settings['webhook_auto_repair'] && ! $this->webhooks->uses_local_polling() ) {
				try {
					$this->webhooks->register();
				} catch ( ApiException | RuntimeException $exception ) {
					$this->logger->debug(
						'webhook_registration_failed',
						array( 'error_code' => $exception instanceof ApiException ? $exception->error_code() : 'INVALID_RESPONSE' )
					);
				}
			}

			$this->redirect( 'connection_ok' );
		}

		$this->logger->debug( 'connection_check_failed', $result->log_context() );
		$this->redirect( 'connection_failed' );
	}

	public function register_webhook(): void {
		$this->authorize( self::REGISTER_WEBHOOK_ACTION );

		$settings = $this->options->all();

		if ( '' !== (string) $settings['webhook_id'] ) {
			$this->redirect( 'webhook_exists' );
		}

		if ( ! $this->webhooks->site_url_is_valid() ) {
			$this->redirect( 'webhook_url_invalid' );
		}

		try {
			$this->webhooks->register();
			$this->redirect( 'webhook_registered' );
		} catch ( ApiException | RuntimeException $exception ) {
			$this->logger->debug(
				'webhook_registration_failed',
				array( 'error_code' => $exception instanceof ApiException ? $exception->error_code() : 'INVALID_RESPONSE' )
			);
			$this->redirect( 'webhook_registration_failed' );
		}
	}

	public function test_webhook(): void {
		$this->authorize( self::TEST_WEBHOOK_ACTION );

		$webhook_id = (string) $this->options->all()['webhook_id'];

		if ( ! $this->is_uuid( $webhook_id ) ) {
			$this->redirect( 'webhook_missing' );
		}

		try {
			$this->client->test_webhook( $webhook_id );
			$this->redirect( 'webhook_test_scheduled' );
		} catch ( ApiException $exception ) {
			$this->logger->debug( 'webhook_test_failed', array( 'error_code' => $exception->error_code() ) );
			$this->redirect( 'webhook_test_failed' );
		} catch ( RuntimeException $exception ) {
			$this->redirect( 'webhook_key_unreadable' );
		}
	}

	public function unregister_webhook(): void {
		$this->authorize( self::UNREGISTER_WEBHOOK_ACTION );

		$settings   = $this->options->all();
		$webhook_id = (string) $settings['webhook_id'];

		if ( ! $this->is_uuid( $webhook_id ) ) {
			$this->redirect( 'webhook_missing' );
		}

		try {
			$this->client->delete_webhook( $webhook_id );
		} catch ( ApiException $exception ) {
			if ( 404 !== $exception->http_status() ) {
				$this->logger->debug( 'webhook_deletion_failed', array( 'error_code' => $exception->error_code() ) );
				$this->redirect( 'webhook_deletion_failed' );
			}
		} catch ( RuntimeException $exception ) {
			$this->redirect( 'webhook_key_unreadable' );
		}

		$fields = array(
			'webhook_id'                            => '',
			'webhook_secret'                        => '',
			'webhook_auto_repair'                   => false,
			'webhook_retry_after'                   => 0,
			'last_webhook_registration_at'          => gmdate( 'c' ),
			'last_webhook_registration_code'        => 'DISABLED_BY_ADMINISTRATOR',
			'last_webhook_registration_http_status' => 0,
			'last_webhook_registration_request_id'  => '',
		);
		if ( ! $this->options->save_result( $settings, $fields, true ) ) {
			$this->redirect( 'connection_not_saved' );
		}
		wp_clear_scheduled_hook( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
		$this->redirect( 'webhook_removed' );
	}

	public function reconcile(): void {
		$this->authorize( self::RECONCILE_ACTION );

		$scheduled = wp_schedule_single_event( time() + 1, PluginConfiguration::RECONCILIATION_HOOK, array( 'manual' ), true );

		if ( is_wp_error( $scheduled ) ) {
			$this->redirect( 'duplicate_event' === $scheduled->get_error_code() ? 'reconciliation_queued' : 'reconciliation_failed' );
		}

		$this->redirect( 'reconciliation_scheduled' );
	}

	public function restore_schedules(): void {
		$this->authorize( self::RESTORE_SCHEDULES_ACTION );
		$schedules = array(
			PluginConfiguration::RECONCILIATION_HOOK => array( 'hourly', 15 * MINUTE_IN_SECONDS ),
			PluginConfiguration::CLEANUP_HOOK        => array( 'daily', HOUR_IN_SECONDS ),
		);
		$failed    = false;
		foreach ( $schedules as $hook => $schedule ) {
			if ( false !== wp_next_scheduled( $hook ) ) {
				continue;
			}
			$result = wp_schedule_event( time() + $schedule[1], $schedule[0], $hook, array(), true );
			$failed = $failed || true !== $result;
		}
		$this->redirect( $failed ? 'schedules_restore_failed' : 'schedules_restored' );
	}

	public function create_page(): void {
		$this->authorize( self::CREATE_PAGE_ACTION );
		if ( ! current_user_can( get_post_type_object( 'page' )->cap->create_posts ) ) {
			wp_die( esc_html__( 'You are not allowed to create pages.', 'botsubscription' ) );
		}

		$settings = $this->options->all();
		$page_id  = (int) $settings['checkout_page_id'];

		if ( $page_id > 0 && 'page' === get_post_type( $page_id ) && 'trash' !== get_post_status( $page_id ) ) {
			$this->redirect( 'checkout_page_exists' );
		}

		$result = wp_insert_post(
			array(
				'post_title'   => __( 'Checkout', 'botsubscription' ),
				'post_content' => '<!-- wp:botsubscription/checkout /-->',
				'post_status'  => 'draft',
				'post_type'    => 'page',
			),
			true
		);

		if ( $result instanceof WP_Error || $result <= 0 ) {
			$this->redirect( 'checkout_page_failed' );
		}

		if ( ! $this->options->save_result( $settings, array( 'checkout_page_id' => $result ) ) ) {
			$this->redirect( 'checkout_page_not_assigned' );
		}
		$this->redirect( 'checkout_page_created' );
	}

	public function prepare_design(): void {
		$this->authorize( self::PREPARE_DESIGN_ACTION );

		$page_id = (int) $this->options->all()['checkout_page_id'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- authorize() verifies the design action nonce above.
		if ( ! isset( $_GET['page_id'] ) || absint( $_GET['page_id'] ) !== $page_id ) {
			$this->redirect( 'checkout_settings_changed' );
		}

		if ( $page_id <= 0 || PortalPages::posts_page_id() === $page_id || 'page' !== get_post_type( $page_id ) || 'trash' === get_post_status( $page_id ) ) {
			$this->redirect( 'checkout_design_page_missing' );
		}

		if ( ! current_user_can( 'edit_post', $page_id ) ) {
			$this->redirect( 'checkout_design_forbidden' );
		}

		$content = (string) get_post_field( 'post_content', $page_id, 'raw' );
		$format  = Renderer::checkout_format( $content );

		if ( 'block' !== $format ) {
			if ( 'shortcode' === $format ) {
				$this->redirect( 'checkout_design_shortcode' );
			}

			$separator = '' === trim( $content ) ? '' : "\n\n";
			$updated   = wp_update_post(
				wp_slash(
					array(
						'ID'           => $page_id,
						'post_content' => $content . $separator . '<!-- wp:botsubscription/checkout /-->',
					)
				),
				true
			);

			if ( $updated instanceof WP_Error || $updated <= 0 ) {
				$this->redirect( 'checkout_design_failed' );
			}
		}

		$edit_url = get_edit_post_link( $page_id, '' );

		if ( ! is_string( $edit_url ) || '' === $edit_url ) {
			$this->redirect( 'checkout_design_failed' );
		}

		wp_safe_redirect( add_query_arg( 'botsubscription_checkout_design', '1', $edit_url ) );
		exit;
	}

	public function remove_credentials(): void {
		$this->authorize( self::REMOVE_CREDENTIALS_ACTION );

		$settings = $this->options->all();

		if ( '' !== (string) $settings['webhook_id'] ) {
			$this->redirect( 'remove_webhook_before_credentials' );
		}

		$fields = array(
			'project_id'                               => '',
			'api_key'                                  => '',
			'webhook_id'                               => '',
			'webhook_secret'                           => '',
			'webhook_auto_repair'                      => true,
			'webhook_retry_after'                      => 0,
			'last_webhook_registration_at'             => '',
			'last_webhook_registration_code'           => '',
			'last_webhook_registration_http_status'    => 0,
			'last_webhook_registration_request_id'     => '',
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
		);
		if ( ! $this->options->save_result( $settings, $fields, true ) ) {
			$this->redirect( 'connection_not_saved' );
		}
		$this->traces->clear();
		\BotSubscription\Checkout\Support\CheckoutTiming::prune( true );
		delete_transient( \BotSubscription\Checkout\Auth\WebsiteProof::CACHE );
		$this->customer_sessions->delete_all();
		wp_clear_scheduled_hook( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
		delete_transient( 'botsubscription_checkout_storefront' );
		$this->logger->debug( 'credentials_removed' );
		$this->redirect( 'credentials_removed' );
	}

	private function authorize( string $action ): void {
		if ( ! current_user_can( PluginConfiguration::ADMIN_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to manage BotSubscription.', 'botsubscription' ) );
		}

		check_admin_referer( $action );
		if ( self::REMOVE_CREDENTIALS_ACTION === $action && ( ! isset( $_POST['confirm_remove_credentials'] ) || '1' !== $_POST['confirm_remove_credentials'] ) ) {
			$this->redirect( 'credential_removal_confirmation_required' );
		}
	}

	private function redirect( string $status ): never {
		$section = match ( true ) {
			str_starts_with( $status, 'checkout_' ) => 'checkout',
			str_starts_with( $status, 'credential' ), str_starts_with( $status, 'connection_' ) => 'connection',
			default => 'health',
		};
		wp_safe_redirect( AdminPage::url( $section, $status ) );
		exit;
	}

	private function is_uuid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value );
	}

	private function clear_secret( ?string &$secret ): void {
		if ( ! is_string( $secret ) ) {
			return;
		}

		if ( function_exists( 'sodium_memzero' ) ) {
			sodium_memzero( $secret );
			return;
		}

		$secret = str_repeat( "\0", strlen( $secret ) );
	}
}
