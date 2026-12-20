<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Frontend;

use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\UrlPolicy;
use BotSubscription\Checkout\Storage\OptionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Renderer {
	private const SCRIPT_HANDLE     = 'botsubscription-checkout';
	private const STYLE_HANDLE      = 'botsubscription-checkout';
	private bool $configured_script = false;
	private bool $auto_rendered     = false;

	public function __construct( private readonly OptionRepository $options ) {
	}

	public function register(): void {
		add_action( 'init', array( $this, 'register_assets_and_block' ) );
		add_action( 'template_redirect', array( $this, 'clean_payment_return' ), 1 );
		add_shortcode( 'botsubscription_checkout', array( $this, 'shortcode' ) );
		add_filter( 'the_content', array( $this, 'append_to_selected_page' ), 8 );
	}

	public function clean_payment_return(): void {
		// Remove provider parameters before the theme and analytics can read them.
		$method = filter_input( INPUT_GET, 'botsubscription_method_return', FILTER_UNSAFE_RAW );
		$ids    = ( new PortalPages( $this->options ) )->assigned();
		if ( in_array( $method, array( 'success', 'cancelled' ), true )
			&& is_page( array_filter( array( $ids['checkout'], $ids['payment-methods'] ?? 0 ) ) ) ) {
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
			$base = ( new UrlPolicy( $this->options ) )->method_return_page();
			if ( null !== $base ) {
				$clean = add_query_arg( 'botsubscription_method_return', $method, $base );
				$query = filter_input( INPUT_SERVER, 'QUERY_STRING', FILTER_UNSAFE_RAW );
				if ( is_string( $query ) && ( wp_parse_url( $clean, PHP_URL_QUERY ) !== $query
					|| wp_parse_url( $clean, PHP_URL_PATH ) !== wp_parse_url( (string) get_permalink(), PHP_URL_PATH ) ) ) {
					wp_safe_redirect( $clean, 303 );
					exit;
				}
			}
			return;
		}
		$attempt = filter_input( INPUT_GET, 'botsubscription_attempt', FILTER_UNSAFE_RAW );
		$result  = filter_input( INPUT_GET, 'botsubscription_result', FILTER_UNSAFE_RAW );
		if ( ! is_string( $attempt ) || ! wp_is_uuid( $attempt, 4 )
			|| ! in_array( $result, array( 'success', 'cancelled' ), true )
			|| ! is_page( (int) $this->options->all()['checkout_page_id'] ) ) {
			return;
		}

		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		if ( filter_has_var( INPUT_GET, 'token' ) || filter_has_var( INPUT_GET, 'PayerID' ) ) {
			wp_safe_redirect( ( new UrlPolicy( $this->options ) )->return_url( $attempt, $result ), 303 );
			exit;
		}
	}

	public function register_assets_and_block(): void {
		wp_register_script(
			'botsubscription-checkout-state',
			BOTSUBSCRIPTION_CHECKOUT_URL . 'assets/js/checkout-state.js',
			array(),
			BOTSUBSCRIPTION_CHECKOUT_VERSION,
			true
		);

		wp_register_script(
			self::SCRIPT_HANDLE,
			BOTSUBSCRIPTION_CHECKOUT_URL . 'assets/js/checkout.js',
			array( 'botsubscription-checkout-state' ),
			BOTSUBSCRIPTION_CHECKOUT_VERSION,
			true
		);

		wp_register_style(
			self::STYLE_HANDLE,
			BOTSUBSCRIPTION_CHECKOUT_URL . 'assets/css/checkout.css',
			array(),
			BOTSUBSCRIPTION_CHECKOUT_VERSION
		);

		wp_register_script(
			'botsubscription-checkout-editor',
			BOTSUBSCRIPTION_CHECKOUT_URL . 'blocks/checkout/editor.js',
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ),
			BOTSUBSCRIPTION_CHECKOUT_VERSION,
			true
		);

		register_block_type(
			BOTSUBSCRIPTION_CHECKOUT_DIR . 'blocks/checkout',
			array( 'render_callback' => array( $this, 'block' ) )
		);
	}

	/**
	 * @param array<string, mixed> $attributes Block attributes.
	 */
	public function block( array $attributes = array() ): string {
		return $this->render(
			array(
				'compact'    => ! empty( $attributes['compact'] ),
				'show_title' => ! isset( $attributes['showTitle'] ) || (bool) $attributes['showTitle'],
			),
			true
		);
	}

	/**
	 * @param array<string, mixed> $attributes Shortcode attributes.
	 */
	public function shortcode( array $attributes = array() ): string {
		$attributes = shortcode_atts(
			array(
				'compact'    => 'false',
				'show_title' => 'true',
			),
			$attributes,
			'botsubscription_checkout'
		);

		return $this->render(
			array(
				'compact'    => filter_var( $attributes['compact'], FILTER_VALIDATE_BOOLEAN ),
				'show_title' => filter_var( $attributes['show_title'], FILTER_VALIDATE_BOOLEAN ),
			)
		);
	}

	public function append_to_selected_page( string $content ): string {
		$page_id = get_queried_object_id();

		if ( $this->auto_rendered
			|| is_admin()
			|| $page_id <= 0
			|| ! is_singular( 'page' )
			|| ! in_array( $page_id, ( new PortalPages( $this->options ) )->assigned(), true )
			|| get_the_ID() !== $page_id
			|| ! in_the_loop()
		) {
			return $content;
		}

		if ( has_block( 'botsubscription/checkout', $content ) || has_shortcode( $content, 'botsubscription_checkout' ) ) {
			$this->auto_rendered = true;
			return $content;
		}

		$this->auto_rendered = true;

		return $content . "\n[botsubscription_checkout]";
	}

	/**
	 * @param array{compact: bool, show_title: bool} $attributes Public presentation options.
	 */
	private function render( array $attributes, bool $use_block_wrapper = false ): string {
		wp_enqueue_script( self::SCRIPT_HANDLE );
		wp_enqueue_style( self::STYLE_HANDLE );
		$this->configure_script();

		$instance_id                      = wp_unique_id( 'botsubscription-checkout-' );
		$configured                       = $this->options->has_api_key() && '' !== $this->options->project_id();
		$botsubscription_checkout_classes = array( 'botsubscription-checkout' );

		if ( $attributes['compact'] ) {
			$botsubscription_checkout_classes[] = 'botsubscription-checkout--compact';
		}

		$wrapper_attributes = '';

		if ( $use_block_wrapper ) {
			$wrapper_attributes = get_block_wrapper_attributes(
				array(
					'id'                            => $instance_id,
					'class'                         => implode( ' ', $botsubscription_checkout_classes ),
					'data-botsubscription-checkout' => '',
					'data-configured'               => $configured ? 'true' : 'false',
					'aria-labelledby'               => $instance_id . '-title',
				)
			);
		}

		$template_path = locate_template( 'botsubscription-checkout/checkout.php', false, false );

		if ( ! is_string( $template_path ) || '' === $template_path ) {
			$template_path = BOTSUBSCRIPTION_CHECKOUT_DIR . 'templates/checkout.php';
		}

		$template_path = apply_filters( 'botsubscription_checkout_template_path', $template_path, $attributes );

		if ( ! is_string( $template_path ) || ! is_readable( $template_path ) ) {
			$template_path = BOTSUBSCRIPTION_CHECKOUT_DIR . 'templates/checkout.php';
		}

		ob_start();
		do_action( 'botsubscription_checkout_before', $attributes, $instance_id );
		include $template_path;
		do_action( 'botsubscription_checkout_after', $attributes, $instance_id );

		return (string) ob_get_clean();
	}

	/** @return array<string, string> */
	public static function portal_pages(): array {
		return array( 'checkout' => __( 'Checkout', 'botsubscription-checkout' ) ) + PortalPages::sections();
	}

	private function configure_script(): void {
		if ( $this->configured_script ) {
			return;
		}

		$portal = new PortalPages( $this->options );
		$role   = array_search( get_queried_object_id(), $portal->assigned(), true );
		$config = array(
			'pageRole'   => $role ? $role : 'checkout',
			'pageUrls'   => $portal->permalinks(),
			'pages'      => self::portal_pages(),
			'permalink'  => is_singular() ? esc_url_raw( (string) get_permalink() ) : '',
			'restUrl'    => esc_url_raw( rest_url( PluginConfiguration::REST_NAMESPACE ) ),
			'locale'     => determine_locale(),
			'localApi'   => ApiConfiguration::has_local_override(),
			'hideCoupon' => (bool) $this->options->all()['hide_coupon_field'],
			'messages'   => array(
				'methodCancelled'      => __( 'Setup cancelled. You can try again when you’re ready.', 'botsubscription-checkout' ),
				'methodPending'        => __( 'Check the list below. If the new method hasn’t appeared yet, refresh in a moment.', 'botsubscription-checkout' ),
				'openingProvider'      => __( 'Opening your payment provider…', 'botsubscription-checkout' ),
				'setupHint'            => __( 'Your provider will ask you to approve saving a method for future payments.', 'botsubscription-checkout' ),
				'savedMethod'          => __( 'Saved payment method', 'botsubscription-checkout' ),
				'methodsUnavailable'   => __( 'Saved methods could not be loaded. Please try again.', 'botsubscription-checkout' ),
				'membershipPass'       => __( 'Membership', 'botsubscription-checkout' ),
				'availableBalance'     => __( 'Available balance', 'botsubscription-checkout' ),
				'refreshPage'          => __( 'Refresh', 'botsubscription-checkout' ),
				'wallet'               => __( 'Wallet', 'botsubscription-checkout' ),
				'payments'             => __( 'Payments', 'botsubscription-checkout' ),
				'myAccount'            => __( 'My account', 'botsubscription-checkout' ),
				'accountMenu'          => __( 'Account menu', 'botsubscription-checkout' ),
				'savedMethods'         => __( 'Saved payment methods', 'botsubscription-checkout' ),
				'paySavedMethod'       => __( 'Pay now with saved method', 'botsubscription-checkout' ),
				'savedChargeFailed'    => __( 'Your saved payment method could not be charged.', 'botsubscription-checkout' ),
				'methodsHelp'          => __( 'Manage the payment methods you can reuse at checkout.', 'botsubscription-checkout' ),
				'savedMethodChoice'    => __( 'Pay with', 'botsubscription-checkout' ),
				'hostedMethod'         => __( 'Use another card or account', 'botsubscription-checkout' ),
				/* translators: %s: Saved payment method description, such as a card or account name. */
				'savedOption'          => __( 'Saved · %s', 'botsubscription-checkout' ),
				'manageMethods'        => __( 'Manage methods', 'botsubscription-checkout' ),
				'connectedAccount'     => __( 'Connected account', 'botsubscription-checkout' ),
				'refreshMethods'       => __( 'Refresh saved methods', 'botsubscription-checkout' ),
				'saveMethod'           => __( 'Save a payment method', 'botsubscription-checkout' ),
				'saveMethodConsent'    => __( 'Your payment provider will ask you to approve saving a method for future payments. This step won’t purchase a plan.', 'botsubscription-checkout' ),
				'confirmSetup'         => __( 'Continue to provider', 'botsubscription-checkout' ),
				'cancelDialog'         => __( 'Cancel', 'botsubscription-checkout' ),
				'activeMembership'     => __( 'Membership already active', 'botsubscription-checkout' ),
				'checkingPlans'        => __( 'Checking your memberships…', 'botsubscription-checkout' ),
				'planCheckUnavailable' => __( 'We couldn’t check your memberships. Your plan will be verified when you continue.', 'botsubscription-checkout' ),
				'ownedPlan'            => __( 'Active', 'botsubscription-checkout' ),
				'ownedPlanHint'        => __( 'You already have this plan', 'botsubscription-checkout' ),
				'allPlansActive'       => __( 'You already have every plan offered here. Your chats are in Memberships.', 'botsubscription-checkout' ),
				'renewingPlan'         => __( 'Renewal in progress', 'botsubscription-checkout' ),
				'openOrder'            => __( 'Payment already in progress', 'botsubscription-checkout' ),
				'checkoutIssue'        => __( 'Checkout needs attention', 'botsubscription-checkout' ),
				'methodIssue'          => __( 'Payment method unavailable', 'botsubscription-checkout' ),
				'copyReference'        => __( 'Copy reference', 'botsubscription-checkout' ),
				'referenceCopied'      => __( 'Copied', 'botsubscription-checkout' ),
				'copyManually'         => __( 'Select the reference to copy it.', 'botsubscription-checkout' ),
				'removeMethod'         => __( 'Remove', 'botsubscription-checkout' ),
				'removeMethodWarning'  => __( 'Remove this saved payment method? Your subscriptions stay active, but renewals that use this method may fail.', 'botsubscription-checkout' ),
				'methodUnavailable'    => __( 'Unavailable for payment', 'botsubscription-checkout' ),
				/* translators: %s: Payment method expiry month and year. */
				'methodExpiry'         => __( 'Expires %s', 'botsubscription-checkout' ),
				'noMethods'            => __( 'You haven’t saved any payment methods yet.', 'botsubscription-checkout' ),
				'methodsUncertain'     => __( 'We couldn’t confirm the change. Refresh the list before trying again.', 'botsubscription-checkout' ),
				'loading'              => __( 'Loading checkout…', 'botsubscription-checkout' ),
				'checkoutTitle'        => __( 'Checkout', 'botsubscription-checkout' ),
				'orderOverview'        => __( 'Order overview', 'botsubscription-checkout' ),
				'planPrice'            => __( 'Plan price', 'botsubscription-checkout' ),
				'choosePayment'        => __( 'Payment method', 'botsubscription-checkout' ),
				'addCode'              => __( 'Add a code', 'botsubscription-checkout' ),
				'codeEntered'          => __( 'Code entered', 'botsubscription-checkout' ),
				'connectTitle'         => __( 'Connect your account', 'botsubscription-checkout' ),
				'paymentTitle'         => __( 'Your payment', 'botsubscription-checkout' ),
				'actionTitle'          => __( 'Complete your payment', 'botsubscription-checkout' ),
				'pendingTitle'         => __( 'Payment pending', 'botsubscription-checkout' ),
				'completeTitle'        => __( 'Payment received', 'botsubscription-checkout' ),
				'errorTitle'           => __( 'Checkout unavailable', 'botsubscription-checkout' ),
				'loadingTitle'         => __( 'Opening checkout', 'botsubscription-checkout' ),
				'openMemberships'      => __( 'Open Memberships', 'botsubscription-checkout' ),
				'accessSteps'          => __( 'Taking you to your memberships…', 'botsubscription-checkout' ),
				'membershipReceipt'    => __( 'Payment received. If your membership hasn’t updated yet, refresh in a moment.', 'botsubscription-checkout' ),
				/* translators: %s: Destination page title. */
				'backTo'               => __( 'Back to %s', 'botsubscription-checkout' ),
				'checkingPayment'      => __( 'This is taking longer than usual. We’re checking your original payment. Keep this page open.', 'botsubscription-checkout' ),
				'paymentUncertain'     => __( 'We couldn’t confirm whether your payment started. Press Try again to check. This checks the same payment instead of starting a new one.', 'botsubscription-checkout' ),
				'retryPayment'         => __( 'Try again', 'botsubscription-checkout' ),
				'billingDetails'       => __( 'Billing details', 'botsubscription-checkout' ),
				'billingName'          => __( 'Billing name', 'botsubscription-checkout' ),
				'billingEmail'         => __( 'Billing email', 'botsubscription-checkout' ),
				'billingInvalid'       => __( 'The billing details were not saved. Correct the highlighted or reported fields and submit again.', 'botsubscription-checkout' ),
				'billingAddress'       => __( 'Street address', 'botsubscription-checkout' ),
				'billingCity'          => __( 'City', 'botsubscription-checkout' ),
				'billingRegion'        => __( 'Region', 'botsubscription-checkout' ),
				'billingPostal'        => __( 'Postal code', 'botsubscription-checkout' ),
				'billingCountry'       => __( 'Country code (two letters)', 'botsubscription-checkout' ),
				'billingState'         => __( 'US state code', 'botsubscription-checkout' ),
				'billingVat'           => __( 'VAT number', 'botsubscription-checkout' ),
				'saveBilling'          => __( 'Save billing details', 'botsubscription-checkout' ),
				'reloadBilling'        => __( 'Reload billing details', 'botsubscription-checkout' ),
				'billingDisabled'      => __( 'Billing details collection is not available on this site.', 'botsubscription-checkout' ),
				'billingUnavailable'   => __( 'Billing details could not be loaded. Please try again later.', 'botsubscription-checkout' ),
				'billingPrivacyNotice' => __( 'Clearing a field removes its saved value from this account.', 'botsubscription-checkout' ),
				'billingUnchanged'     => __( 'No billing details have changed.', 'botsubscription-checkout' ),
				'billingSaved'         => __( 'Billing details saved.', 'botsubscription-checkout' ),
				'billingUncertain'     => __( 'Saving could not be confirmed and may have succeeded. Reload billing details before making another change.', 'botsubscription-checkout' ),
				'projectBalance'       => __( 'View balance', 'botsubscription-checkout' ),
				'balanceChange'        => __( 'Balance change', 'botsubscription-checkout' ),
				'addFunds'             => __( 'Add funds', 'botsubscription-checkout' ),
				'addFundsAndSave'      => __( 'Add funds and save method', 'botsubscription-checkout' ),
				'fundingAmount'        => __( 'Amount to add', 'botsubscription-checkout' ),
				'fundingConsent'       => __( 'Save this payment method for future payments', 'botsubscription-checkout' ),
				'fundSavedMethod'      => __( 'Add funds and charge saved method', 'botsubscription-checkout' ),
				'fundMethodChoose'     => __( 'Your saved payment method is no longer available. Choose another one, or reload the payment options to pay a different way.', 'botsubscription-checkout' ),
				'fundSavedWarning'     => __( 'Your saved payment method will be charged right away. If the charge fails, you can choose another way to pay.', 'botsubscription-checkout' ),
				'newTopup'             => __( 'Start a new top-up', 'botsubscription-checkout' ),
				'viewTopup'            => __( 'View previous top-up', 'botsubscription-checkout' ),
				'reviewTopup'          => __( 'Review top-up options', 'botsubscription-checkout' ),
				'topupPending'         => __( 'Your previous top-up is awaiting confirmation. Check its status before adding funds again.', 'botsubscription-checkout' ),
				'topupWarning'         => __( 'Your earlier PayPal link may still work. If you start a new top-up, use only the new link. Paying both will add funds twice.', 'botsubscription-checkout' ),
				'leftTopup'            => __( 'You left PayPal. Review the previous top-up or start a new one from Balance.', 'botsubscription-checkout' ),
				'fundingNotice'        => __( 'Funds will be added to your balance for this project.', 'botsubscription-checkout' ),
				'fundingBillingNotice' => __( 'This payment provider may use the billing details saved in your account.', 'botsubscription-checkout' ),
				'fundingInvalidAmount' => __( 'Enter an amount above 0 and up to 10,000, such as 25.50, without a currency symbol.', 'botsubscription-checkout' ),
				'secureRandomError'    => __( 'This browser can’t start a secure payment. Please update your browser or try another one.', 'botsubscription-checkout' ),
				'fundingUncertain'     => __( 'We couldn’t confirm whether your top-up started. Press the same button again to check it. The amount and payment option stay the same, so you won’t be charged twice.', 'botsubscription-checkout' ),
				'balanceCompleted'     => __( 'Funds added. Open your balance to see the updated amount.', 'botsubscription-checkout' ),
				'previousPage'         => __( 'Previous page', 'botsubscription-checkout' ),
				'nextPage'             => __( 'Next page', 'botsubscription-checkout' ),
				'accountLoading'       => __( 'Loading account details…', 'botsubscription-checkout' ),
				'accountEmpty'         => __( 'Nothing here yet.', 'botsubscription-checkout' ),
				'emptyMemberships'     => __( 'No memberships yet', 'botsubscription-checkout' ),
				'membershipEmptyHint'  => __( 'When you join a plan, your membership details and chat invitations will appear here.', 'botsubscription-checkout' ),
				'emptyHistory'         => __( 'No completed payments yet.', 'botsubscription-checkout' ),
				'emptyDocuments'       => __( 'You have no documents yet.', 'botsubscription-checkout' ),
				'emptyActivity'        => __( 'Your balance hasn’t changed yet.', 'botsubscription-checkout' ),
				'activityHint'         => __( 'Review changes to your balance over time.', 'botsubscription-checkout' ),
				'billingHint'          => __( 'Manage the contact and address details used for billing.', 'botsubscription-checkout' ),
				'balanceHint'          => __( 'These funds are available for this project.', 'botsubscription-checkout' ),
				'historySettledOnly'   => __( 'Only completed payments appear here. Payments that are still in progress are shown on the checkout page.', 'botsubscription-checkout' ),
				'membershipNotice'     => __( 'Choose a chat to open it in a new tab.', 'botsubscription-checkout' ),
				'documentListNotice'   => __( 'Request a temporary link to download a document.', 'botsubscription-checkout' ),
				'getDocumentLink'      => __( 'Get download link', 'botsubscription-checkout' ),
				'openDocument'         => __( 'Open document', 'botsubscription-checkout' ),
				'documentUnavailable'  => __( 'A download link is not available right now. Try requesting it again later.', 'botsubscription-checkout' ),
				'documentLinkExpiry'   => __( 'This download link works for a short time. If it stops working, wait a few minutes and get a new link.', 'botsubscription-checkout' ),
				'documentLinkExpired'  => __( 'This download link has expired. Get a new download link to open the document.', 'botsubscription-checkout' ),
				'documentBytes'        => __( 'bytes', 'botsubscription-checkout' ),
				'historyInvoice'       => __( 'Invoice payment', 'botsubscription-checkout' ),
				'historyTopUp'         => __( 'Balance top-up', 'botsubscription-checkout' ),
				'historyRefund'        => __( 'Refund', 'botsubscription-checkout' ),
				'historyAdjustment'    => __( 'Adjustment', 'botsubscription-checkout' ),
				'historyTransfer'      => __( 'Transfer', 'botsubscription-checkout' ),
				'membershipPlan'       => __( 'Plan membership', 'botsubscription-checkout' ),
				'showAccess'           => __( 'Show chats', 'botsubscription-checkout' ),
				'hideChats'            => __( 'Hide chats', 'botsubscription-checkout' ),
				'accessDestination'    => __( 'Member community', 'botsubscription-checkout' ),
				'channel'              => __( 'Channel', 'botsubscription-checkout' ),
				'group'                => __( 'Group', 'botsubscription-checkout' ),
				'discordRole'          => __( 'Discord role', 'botsubscription-checkout' ),
				'joinChannel'          => __( 'Join channel', 'botsubscription-checkout' ),
				'joinGroup'            => __( 'Join group', 'botsubscription-checkout' ),
				'joinDiscord'          => __( 'Join Discord', 'botsubscription-checkout' ),
				'openingChat'          => __( 'Opening invitation…', 'botsubscription-checkout' ),
				'newTab'               => __( 'Opens in a new tab', 'botsubscription-checkout' ),
				'openInvitation'       => __( 'Open invitation', 'botsubscription-checkout' ),
				'accessUnavailable'    => __( 'We couldn’t confirm access to this chat. Please try again later.', 'botsubscription-checkout' ),
				'noAccessOptions'      => __( 'No chats are available for this plan right now. If you expected an invitation, contact the site owner. You don’t need to pay again.', 'botsubscription-checkout' ),
				'alreadyJoined'        => __( 'Already joined', 'botsubscription-checkout' ),
				'invitationExpired'    => __( 'Request a new invitation to continue.', 'botsubscription-checkout' ),
				'membershipLifetime'   => __( 'Lifetime', 'botsubscription-checkout' ),
				'configurationError'   => __( 'Checkout is not available because the site connection is incomplete.', 'botsubscription-checkout' ),
				'genericError'         => __( 'Checkout could not be loaded. Please try again.', 'botsubscription-checkout' ),
				'invalidBootstrap'     => __( 'Checkout couldn’t load. Try again, and if it keeps happening, please contact the site owner.', 'botsubscription-checkout' ),
				'retryLoading'         => __( 'Retry loading checkout', 'botsubscription-checkout' ),
				'retryWaiting'         => __( 'Please wait. Retry will become available after the requested delay.', 'botsubscription-checkout' ),
				'supportReference'     => __( 'Support reference:', 'botsubscription-checkout' ),
				'websitePending'       => __( 'Checkout is waiting for website verification. Please try again later.', 'botsubscription-checkout' ),
				'noPlans'              => __( 'No plans are currently available.', 'botsubscription-checkout' ),
				'authRestrictedPlans'  => __( 'Some plans are unavailable for this account.', 'botsubscription-checkout' ),
				'loginRequired'        => __( 'Use the account you want to join with. You can then choose a plan or open your existing memberships.', 'botsubscription-checkout' ),
				'localMode'            => __( 'Local test site. Login requires an approved return address.', 'botsubscription-checkout' ),
				'loginWithDiscord'     => __( 'Log in with Discord', 'botsubscription-checkout' ),
				'loginWithTelegram'    => __( 'Log in with Telegram', 'botsubscription-checkout' ),
				'loginStarting'        => __( 'Opening secure login…', 'botsubscription-checkout' ),
				'loginRetryReady'      => __( 'You can try logging in again now. If the configuration has not been corrected, login may still fail.', 'botsubscription-checkout' ),
				'loginExpired'         => __( 'This login link expired or was already used. Start login again.', 'botsubscription-checkout' ),
				'loginCancelled'       => __( 'Login cancelled. You can log in again when you’re ready.', 'botsubscription-checkout' ),
				'loginUnavailable'     => __( 'Customer login is temporarily unavailable. Please try again.', 'botsubscription-checkout' ),
				'accountLinkRequired'  => __( 'Your account needs attention before you can check out. Please contact the site owner.', 'botsubscription-checkout' ),
				'loggedInDiscord'      => __( 'Signed in with Discord', 'botsubscription-checkout' ),
				'loggedInTelegram'     => __( 'Signed in with Telegram', 'botsubscription-checkout' ),
				'logout'               => __( 'Log out', 'botsubscription-checkout' ),
				'loggingOut'           => __( 'Logging out…', 'botsubscription-checkout' ),
				'noPaymentOptions'     => __( 'No payment options are currently available.', 'botsubscription-checkout' ),
				'loadingRequirements'  => __( 'Loading payment options…', 'botsubscription-checkout' ),
				'reqUnavailable'       => __( 'This payment option isn’t loading right now. Choose another one or try again later.', 'botsubscription-checkout' ),
				'ready'                => __( 'Review your plan and choose how to pay.', 'botsubscription-checkout' ),
				'choosePlan'           => __( 'Choose a plan', 'botsubscription-checkout' ),
				'trialPrefix'          => __( 'Trial:', 'botsubscription-checkout' ),
				'selectedPlan'         => __( 'Your selected plan', 'botsubscription-checkout' ),
				'planPriceNotice'      => __( 'The final amount is confirmed when you pay.', 'botsubscription-checkout' ),
				'paymentMethod'        => __( 'Payment method', 'botsubscription-checkout' ),
				'sandboxMethod'        => __( 'Test', 'botsubscription-checkout' ),
				'liveMethod'           => __( 'Live payments', 'botsubscription-checkout' ),
				'currency'             => __( 'Currency', 'botsubscription-checkout' ),
				'searchCurrency'       => __( 'Search by currency code', 'botsubscription-checkout' ),
				'chooseCurrency'       => __( 'Choose a currency to continue.', 'botsubscription-checkout' ),
				'noCurrencies'         => __( 'No matching currencies.', 'botsubscription-checkout' ),
				/* translators: %s: Selected settlement currency code. */
				'selectedCurrency'     => __( 'Pay in %s', 'botsubscription-checkout' ),
				'network'              => __( 'Network', 'botsubscription-checkout' ),
				'paymentType'          => __( 'Razorpay payment type (optional)', 'botsubscription-checkout' ),
				'paymentTypeStandard'  => __( 'Standard', 'botsubscription-checkout' ),
				'paymentTypeUpi'       => __( 'UPI', 'botsubscription-checkout' ),
				'paymentExpires'       => __( 'Payment expires:', 'botsubscription-checkout' ),
				'paymentExpiryNotice'  => __( 'Check the amount and network in your wallet before sending. Don’t send funds after this time.', 'botsubscription-checkout' ),
				'paymentWindowClosed'  => __( 'The payment window has closed. Don’t send funds to this address. If you already paid, check the status below.', 'botsubscription-checkout' ),
				'cryptoAmount'         => __( 'Amount to send', 'botsubscription-checkout' ),
				'copyAmount'           => __( 'Copy amount', 'botsubscription-checkout' ),
				'copyAddress'          => __( 'Copy address', 'botsubscription-checkout' ),
				'copyValueManually'    => __( 'Select and copy the value manually.', 'botsubscription-checkout' ),
				'emailRequired'        => __( 'Billing email (required)', 'botsubscription-checkout' ),
				'recoverCheckout'      => __( 'Check payment status', 'botsubscription-checkout' ),
				'coupon'               => __( 'Coupon code', 'botsubscription-checkout' ),
				'previewCoupon'        => __( 'Check code', 'botsubscription-checkout' ),
				'enterCoupon'          => __( 'Enter a coupon code to check it.', 'botsubscription-checkout' ),
				'couponEligible'       => __( 'This coupon can be used for the selected plan.', 'botsubscription-checkout' ),
				'couponIneligible'     => __( 'This coupon can’t be used for the selected plan.', 'botsubscription-checkout' ),
				'couponRejected'       => __( 'We couldn’t apply this code. Check the spelling or clear the field to continue without it.', 'botsubscription-checkout' ),
				'couponEstimate'       => __( 'Estimated total:', 'botsubscription-checkout' ),
				'couponRevalidated'    => __( 'The coupon is checked again when you continue to payment.', 'botsubscription-checkout' ),
				'couponUnavailable'    => __( 'We couldn’t check this code right now. Try again. No payment has been started.', 'botsubscription-checkout' ),
				'accountUnavailable'   => __( 'We could not load your account details. Please try again.', 'botsubscription-checkout' ),
				'submit'               => __( 'Continue to payment', 'botsubscription-checkout' ),
				'submitting'           => __( 'Starting checkout…', 'botsubscription-checkout' ),
				'action_required'      => __( 'Your payment isn’t finished yet.', 'botsubscription-checkout' ),
				/* translators: %s: payment provider name, such as PayPal. */
				'redirectPrompt'       => __( 'You’ll complete your payment with %s.', 'botsubscription-checkout' ),
				'redirectGeneric'      => __( 'You’ll complete your payment with the payment provider.', 'botsubscription-checkout' ),
				'redirecting'          => __( 'Redirecting…', 'botsubscription-checkout' ),
				'pending'              => __( 'Waiting for payment…', 'botsubscription-checkout' ),
				'confirmingReturn'     => __( 'We’re checking your payment with the provider. Please don’t pay again while confirmation is pending.', 'botsubscription-checkout' ),
				'completed'            => __( 'Payment completed successfully.', 'botsubscription-checkout' ),
				'failed'               => __( 'Payment failed. You can try again with a new payment.', 'botsubscription-checkout' ),
				'cancelled'            => __( 'Payment was cancelled.', 'botsubscription-checkout' ),
				'expired'              => __( 'This payment request expired.', 'botsubscription-checkout' ),
				'continuePayment'      => __( 'Continue to payment', 'botsubscription-checkout' ),
				'paymentQrAlt'         => __( 'Payment QR code', 'botsubscription-checkout' ),
				'paymentQrData'        => __( 'Payment request', 'botsubscription-checkout' ),
				'paymentAddress'       => __( 'Payment address', 'botsubscription-checkout' ),
				'tryAgain'             => __( 'Start a new payment', 'botsubscription-checkout' ),
				'pollingPaused'        => __( 'Still waiting for this payment. Use Check payment status below. Don’t start a new payment, or you may be charged twice.', 'botsubscription-checkout' ),
				'checkPaymentStatus'   => __( 'Check payment status', 'botsubscription-checkout' ),
				'checkingStatus'       => __( 'Checking status…', 'botsubscription-checkout' ),
				/* translators: %s: Seconds until another manual check is available. */
				'checkAgain'           => __( 'Check again in %s s', 'botsubscription-checkout' ),
				/* translators: %s: Seconds until the next automatic payment check. */
				'nextAutomaticCheck'   => __( 'Next automatic check in %s s', 'botsubscription-checkout' ),
				'paymentStillPending'  => __( 'Payment hasn’t been confirmed yet.', 'botsubscription-checkout' ),
				'cancelPayment'        => __( 'Cancel this payment', 'botsubscription-checkout' ),
				'cancelPaymentWarning' => __( 'Cancel this payment? If you have already paid, this won’t refund you, and it won’t cancel a subscription you already have.', 'botsubscription-checkout' ),
				'cancelPaymentFailed'  => __( 'We couldn’t confirm the cancellation. Check payment status before you do anything else.', 'botsubscription-checkout' ),
				'statusRefreshDelayed' => __( 'Payment status could not be refreshed. We will try again.', 'botsubscription-checkout' ),
				'selectOption'         => __( 'Select an option', 'botsubscription-checkout' ),
			),
		);

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.BotSubscriptionCheckoutConfig = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
			'before'
		);

		$this->configured_script = true;
	}
}
