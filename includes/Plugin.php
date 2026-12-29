<?php

declare(strict_types=1);

namespace BotSubscription\Checkout;

use BotSubscription\Checkout\Admin\AdminPage;
use BotSubscription\Checkout\Admin\ConnectionController;
use BotSubscription\Checkout\Admin\ConnectionValidator;
use BotSubscription\Checkout\Admin\SupportController;
use BotSubscription\Checkout\Admin\WebsiteController;
use BotSubscription\Checkout\Api\Client;
use BotSubscription\Checkout\Auth\CustomerSessionService;
use BotSubscription\Checkout\Auth\OriginReadiness;
use BotSubscription\Checkout\Auth\WebsiteProof;
use BotSubscription\Checkout\Checkout\AttemptService;
use BotSubscription\Checkout\Checkout\CouponPreviewService;
use BotSubscription\Checkout\Checkout\EntitlementService;
use BotSubscription\Checkout\Checkout\AccountService;
use BotSubscription\Checkout\Checkout\BillingService;
use BotSubscription\Checkout\Checkout\BillingVisibilityService;
use BotSubscription\Checkout\Checkout\ChatAccessService;
use BotSubscription\Checkout\Checkout\PaymentMethodService;
use BotSubscription\Checkout\Checkout\StorefrontService;
use BotSubscription\Checkout\Frontend\PortalNavigation;
use BotSubscription\Checkout\Frontend\PortalPages;
use BotSubscription\Checkout\Frontend\Renderer;
use BotSubscription\Checkout\Http\PublicController;
use BotSubscription\Checkout\Http\ResponseHeaders;
use BotSubscription\Checkout\Http\WebhookController;
use BotSubscription\Checkout\Privacy\PrivacyPolicy;
use BotSubscription\Checkout\Scheduler\Scheduler;
use BotSubscription\Checkout\Security\PublicSession;
use BotSubscription\Checkout\Security\RateLimiter;
use BotSubscription\Checkout\Security\SecretProtector;
use BotSubscription\Checkout\Security\UrlPolicy;
use BotSubscription\Checkout\Storage\AttemptRepository;
use BotSubscription\Checkout\Storage\CustomerSessionRepository;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\Schema;
use BotSubscription\Checkout\Storage\WebhookEventRepository;
use BotSubscription\Checkout\Support\ApiTraceRecorder;
use BotSubscription\Checkout\Support\Diagnostics;
use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Support\Redactor;
use BotSubscription\Checkout\Webhooks\EventProcessor;
use BotSubscription\Checkout\Webhooks\WebhookRegistrationService;
use BotSubscription\Checkout\Webhooks\WebhookVerifier;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {
	public function register(): void {
		$options              = new OptionRepository();
		$protector            = new SecretProtector();
		$redactor             = new Redactor();
		$logger               = new Logger( $options, $redactor );
		$traces               = new ApiTraceRecorder( $redactor );
		$client               = new Client( $options, $protector, $logger, $traces );
		$session              = new PublicSession( $options );
		$storefront           = new StorefrontService( $client );
		$connection_validator = new ConnectionValidator( $client, $storefront );
		$attempt_repository   = new AttemptRepository();
		$customer_sessions    = new CustomerSessionRepository();
		$event_repository     = new WebhookEventRepository();
		$url_policy           = new UrlPolicy( $options );
		$payment_methods      = new PaymentMethodService( $client, $storefront, $url_policy );
		$auth                 = new CustomerSessionService(
			$options,
			$session,
			$customer_sessions,
			$attempt_repository,
			$protector,
			$client,
			$url_policy,
			$logger
		);
		$webhook_registration = new WebhookRegistrationService( $options, $protector, $client );
		$attempts             = new AttemptService(
			$attempt_repository,
			$storefront,
			$client,
			$options,
			$protector,
			$url_policy,
			$logger,
			$auth,
			$payment_methods
		);

		$options->initialize();
		$proof     = new WebsiteProof( $options, $protector );
		$readiness = new OriginReadiness( $client, $options );
		add_action( 'init', array( $proof, 'serve' ), 0 );
		( new WebsiteController( $options, $protector, $client, $proof, $readiness ) )->register();

		if ( ! Schema::ensure_current() ) {
			add_action( 'admin_notices', array( $this, 'render_storage_notice' ) );
		}

		( new AdminPage( $options, $protector, $connection_validator, $logger, $webhook_registration, $traces ) )->register();
		( new ConnectionController( $options, $protector, $client, $connection_validator, $logger, $traces, $webhook_registration, $customer_sessions ) )->register();
		( new SupportController( new Diagnostics( $options, $protector, $attempt_repository, $event_repository, $traces ), $redactor, $options, $client, $logger ) )->register();
		( new PublicController( $options, $session, new RateLimiter(), $storefront, $attempts, $logger, $auth, $payment_methods, new CouponPreviewService( $client, $storefront ), new EntitlementService( $client ), new AccountService( $client, $url_policy ), new ChatAccessService( $client, $url_policy ), new BillingService( $client ), new BillingVisibilityService( $client, $options ), $readiness ) )->register();
		( new WebhookController( $options, $protector, new WebhookVerifier(), $event_repository, $logger ) )->register();
		( new ResponseHeaders() )->register();
		( new PrivacyPolicy() )->register();

		$event_processor = new EventProcessor( $event_repository, $attempts, $options, $logger );
		$event_processor->register();

		( new Scheduler(
			$attempt_repository,
			$event_repository,
			$customer_sessions,
			$attempts,
			$event_processor,
			$options,
			$logger,
			$webhook_registration
		) )->register();

		( new PortalNavigation( new PortalPages( $options ) ) )->register();
		( new Renderer( $options ) )->register();
	}

	public function render_storage_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html__( 'BotSubscription could not update its database tables, so checkout may not work. The plugin tries again every few minutes. If this message stays, ask your host to check that WordPress can create and change tables.', 'botsubscription' )
		);
	}
}
