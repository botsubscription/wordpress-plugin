<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Frontend;

use BotSubscription\Checkout\Config\ApiConfiguration;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Security\UrlPolicy;
use BotSubscription\Checkout\Storage\OptionRepository;
use WP_Post;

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
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_page_style' ) );
		add_action( 'template_redirect', array( $this, 'clean_payment_return' ), 1 );
		add_shortcode( 'botsubscription_checkout', array( $this, 'shortcode' ) );
		add_filter( 'the_content', array( $this, 'append_to_selected_page' ), 8 );
	}

	public function clean_payment_return(): void {
		$page_id = get_queried_object_id();
		if ( ! is_page() || $page_id <= 0 ) {
			return;
		}

		// Remove provider parameters before the theme and analytics can read them.
		if ( ! filter_has_var( INPUT_GET, 'botsubscription_method_return' ) && ! filter_has_var( INPUT_GET, 'botsubscription_attempt' ) ) {
			return;
		}
		$method = filter_input( INPUT_GET, 'botsubscription_method_return', FILTER_SANITIZE_ENCODED );
		$ids    = ( new PortalPages( $this->options ) )->assigned();
		if ( in_array( $method, array( 'success', 'cancelled' ), true )
			&& in_array( $page_id, array( $ids['checkout'], $ids['payment-methods'] ?? 0 ), true ) ) {
			nocache_headers();
			header( 'Referrer-Policy: no-referrer' );
			$base = ( new UrlPolicy( $this->options ) )->method_return_page();
			if ( null !== $base ) {
				$clean = add_query_arg( 'botsubscription_method_return', rawurlencode( $method ), $base );
				// Compare encoded copies so percent escapes and permalink separators remain significant.
				$query    = filter_var( wp_unslash( $_SERVER['QUERY_STRING'] ?? '' ), FILTER_SANITIZE_ENCODED );
				$expected = filter_var( wp_parse_url( $clean, PHP_URL_QUERY ), FILTER_SANITIZE_ENCODED );
				if ( $expected !== $query || wp_parse_url( $clean, PHP_URL_PATH ) !== wp_parse_url( (string) get_permalink(), PHP_URL_PATH ) ) {
					wp_safe_redirect( $clean, 303 );
					exit;
				}
			}
			return;
		}
		$attempt = filter_input( INPUT_GET, 'botsubscription_attempt', FILTER_SANITIZE_ENCODED );
		$result  = filter_input( INPUT_GET, 'botsubscription_result', FILTER_SANITIZE_ENCODED );
		if ( ! is_string( $attempt ) || ! wp_is_uuid( $attempt, 4 )
			|| ! in_array( $result, array( 'success', 'cancelled' ), true )
			|| $page_id !== $ids['checkout'] ) {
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

		wp_set_script_translations( 'botsubscription-checkout-editor', 'botsubscription' );

		register_block_type(
			BOTSUBSCRIPTION_CHECKOUT_DIR . 'blocks/checkout',
			array( 'render_callback' => array( $this, 'block' ) )
		);
	}

	/**
	 * Prints the styles in the page head when the page itself holds the checkout.
	 *
	 * Block metadata names them only for the editor, because classic themes load the front-end styles of every
	 * registered block on every page. Checkouts placed elsewhere load them while rendering.
	 */
	public function enqueue_page_style(): void {
		$page = is_singular() ? get_queried_object() : null;

		if ( $page instanceof WP_Post
			&& ! post_password_required( $page )
			&& ( null !== self::checkout_format( $page->post_content )
				|| ( new PortalPages( $this->options ) )->is_assigned( $page->ID ) )
		) {
			wp_enqueue_style( self::STYLE_HANDLE );
		}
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

	public static function checkout_format( string $content ): ?string {
		$pending = array( $content );
		$visited = array();
		while ( $pending ) {
			$source = array_pop( $pending );
			if ( has_block( 'botsubscription/checkout', $source ) ) {
				return 'block';
			}
			if ( str_contains( $source, '[botsubscription_checkout' ) ) {
				$visible = str_contains( $source, '<!--' ) ? preg_replace( '/<!--.*?(?:-->|$)/s', ' ', $source ) : $source;
				preg_match_all( '/' . get_shortcode_regex( array( 'botsubscription_checkout' ) ) . '/', $visible ?? $source, $matches, PREG_SET_ORDER );
				foreach ( $matches as $match ) {
					// WordPress displays a shortcode with both escape brackets as literal text.
					if ( '[' !== $match[1] || ']' !== $match[6] ) {
						return 'shortcode';
					}
				}
			}
			if ( ! has_block( 'core/block', $source ) ) {
				continue;
			}

			// Synced patterns can contain nested groups and reference each other.
			$blocks = parse_blocks( $source );
			while ( $blocks ) {
				$block = array_pop( $blocks );
				foreach ( $block['innerBlocks'] as $child ) {
					$blocks[] = $child;
				}
				if ( 'core/block' !== $block['blockName'] || empty( $block['attrs']['ref'] ) ) {
					continue;
				}
				$id = (int) $block['attrs']['ref'];
				if ( $id <= 0 || isset( $visited[ $id ] ) ) {
					continue;
				}
				$visited[ $id ] = true;
				$pattern        = get_post( $id );
				if ( $pattern && 'wp_block' === $pattern->post_type && 'publish' === $pattern->post_status && '' === $pattern->post_password ) {
					$pending[] = $pattern->post_content;
				}
			}
		}
		return null;
	}

	public function append_to_selected_page( string $content ): string {
		$page_id = get_queried_object_id();

		if ( $this->auto_rendered
			|| is_admin()
			|| doing_filter( 'get_the_excerpt' )
			|| $page_id <= 0
			|| ! is_singular( 'page' )
			|| ! ( new PortalPages( $this->options ) )->is_assigned( $page_id )
			|| post_password_required( $page_id )
			|| get_the_ID() !== $page_id
			|| ! in_the_loop()
		) {
			return $content;
		}

		if ( null !== self::checkout_format( $content ) ) {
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
		return array( 'checkout' => __( 'Checkout', 'botsubscription' ) ) + PortalPages::sections();
	}

	private function configure_script(): void {
		if ( $this->configured_script ) {
			return;
		}

		$portal   = new PortalPages( $this->options );
		$assigned = $portal->assigned();
		$role     = array_search( get_queried_object_id(), $assigned, true );
		$config   = array(
			'pageRole'   => $role ? $role : 'checkout',
			'pageUrls'   => $portal->permalinks( $assigned ),
			'pages'      => self::portal_pages(),
			'permalink'  => is_singular() ? esc_url_raw( (string) get_permalink() ) : '',
			'restUrl'    => esc_url_raw( rest_url( PluginConfiguration::REST_NAMESPACE ) ),
			'locale'     => determine_locale(),
			'localApi'   => ApiConfiguration::has_local_override(),
			'hideCoupon' => (bool) $this->options->all()['hide_coupon_field'],
			'messages'   => array(
				'methodCancelled'      => __( 'Setup cancelled. You can try again when you’re ready.', 'botsubscription' ),
				'methodPending'        => __( 'Check the list below. If the new method hasn’t appeared yet, refresh in a moment.', 'botsubscription' ),
				'openingProvider'      => __( 'Opening your payment provider…', 'botsubscription' ),
				'setupHint'            => __( 'Your provider will ask you to approve saving a method for future payments.', 'botsubscription' ),
				'savedMethod'          => __( 'Saved payment method', 'botsubscription' ),
				'methodsUnavailable'   => __( 'Saved methods could not be loaded. Please try again.', 'botsubscription' ),
				'membershipPass'       => __( 'Membership', 'botsubscription' ),
				'availableBalance'     => __( 'Available balance', 'botsubscription' ),
				'refreshPage'          => __( 'Refresh', 'botsubscription' ),
				'wallet'               => __( 'Wallet', 'botsubscription' ),
				'payments'             => __( 'Payments', 'botsubscription' ),
				'myAccount'            => __( 'My account', 'botsubscription' ),
				'accountMenu'          => __( 'Account menu', 'botsubscription' ),
				'savedMethods'         => __( 'Saved payment methods', 'botsubscription' ),
				'paySavedMethod'       => __( 'Pay now with saved method', 'botsubscription' ),
				'savedChargeFailed'    => __( 'Your saved payment method could not be charged.', 'botsubscription' ),
				'methodsHelp'          => __( 'Manage the payment methods you can reuse at checkout.', 'botsubscription' ),
				'savedMethodChoice'    => __( 'Pay with', 'botsubscription' ),
				'hostedMethod'         => __( 'Use another card or account', 'botsubscription' ),
				/* translators: %s: Saved payment method description, such as a card or account name. */
				'savedOption'          => __( 'Saved · %s', 'botsubscription' ),
				'manageMethods'        => __( 'Manage methods', 'botsubscription' ),
				'connectedAccount'     => __( 'Connected account', 'botsubscription' ),
				'refreshMethods'       => __( 'Refresh saved methods', 'botsubscription' ),
				'saveMethod'           => __( 'Save a payment method', 'botsubscription' ),
				'saveMethodConsent'    => __( 'Your payment provider will ask you to approve saving a method for future payments. This step won’t purchase a plan.', 'botsubscription' ),
				'confirmSetup'         => __( 'Continue to provider', 'botsubscription' ),
				'cancelDialog'         => __( 'Cancel', 'botsubscription' ),
				'activeMembership'     => __( 'Membership already active', 'botsubscription' ),
				'checkingPlans'        => __( 'Checking your memberships…', 'botsubscription' ),
				'planCheckUnavailable' => __( 'We couldn’t check your memberships. Your plan will be verified when you continue.', 'botsubscription' ),
				'ownedPlan'            => __( 'Active', 'botsubscription' ),
				'ownedPlanHint'        => __( 'You already have this plan', 'botsubscription' ),
				'allPlansActive'       => __( 'You already have every plan offered here. Your chats are in Memberships.', 'botsubscription' ),
				'renewingPlan'         => __( 'Renewal in progress', 'botsubscription' ),
				'openOrder'            => __( 'Payment already in progress', 'botsubscription' ),
				'checkoutIssue'        => __( 'Checkout needs attention', 'botsubscription' ),
				'methodIssue'          => __( 'Payment method unavailable', 'botsubscription' ),
				'copyReference'        => __( 'Copy reference', 'botsubscription' ),
				'referenceCopied'      => __( 'Copied', 'botsubscription' ),
				'copyManually'         => __( 'Select the reference to copy it.', 'botsubscription' ),
				'removeMethod'         => __( 'Remove', 'botsubscription' ),
				'removeMethodWarning'  => __( 'Remove this saved payment method? Your subscriptions stay active, but renewals that use this method may fail.', 'botsubscription' ),
				'methodUnavailable'    => __( 'Unavailable for payment', 'botsubscription' ),
				/* translators: %s: Payment method expiry month and year. */
				'methodExpiry'         => __( 'Expires %s', 'botsubscription' ),
				'noMethods'            => __( 'You haven’t saved any payment methods yet.', 'botsubscription' ),
				'methodRemoved'        => __( 'Payment method removed.', 'botsubscription' ),
				'methodsUncertain'     => __( 'We couldn’t confirm the change. Refresh the list before trying again.', 'botsubscription' ),
				'checkingCoupon'       => __( 'Checking code…', 'botsubscription' ),
				'loading'              => __( 'Loading checkout…', 'botsubscription' ),
				'checkoutTitle'        => __( 'Checkout', 'botsubscription' ),
				'orderOverview'        => __( 'Order overview', 'botsubscription' ),
				'planPrice'            => __( 'Plan price', 'botsubscription' ),
				'recurringPlan'        => __( 'Recurring plan', 'botsubscription' ),
				'choosePayment'        => __( 'Payment method', 'botsubscription' ),
				'addCode'              => __( 'Add a code', 'botsubscription' ),
				'codeEntered'          => __( 'Code entered', 'botsubscription' ),
				'connectTitle'         => __( 'Connect your account', 'botsubscription' ),
				'paymentTitle'         => __( 'Your payment', 'botsubscription' ),
				'actionTitle'          => __( 'Complete your payment', 'botsubscription' ),
				'pendingTitle'         => __( 'Payment pending', 'botsubscription' ),
				'completeTitle'        => __( 'Payment received', 'botsubscription' ),
				'errorTitle'           => __( 'Checkout unavailable', 'botsubscription' ),
				'loadingTitle'         => __( 'Opening checkout', 'botsubscription' ),
				'openMemberships'      => __( 'Open Memberships', 'botsubscription' ),
				'accessSteps'          => __( 'Taking you to your memberships…', 'botsubscription' ),
				'membershipReceipt'    => __( 'Payment received. If your membership hasn’t updated yet, refresh in a moment.', 'botsubscription' ),
				/* translators: %s: Destination page title. */
				'backTo'               => __( 'Back to %s', 'botsubscription' ),
				'checkingPayment'      => __( 'This is taking longer than usual. We’re checking your original payment. Keep this page open.', 'botsubscription' ),
				'paymentUncertain'     => __( 'We couldn’t confirm whether your payment started. Trying again resubmits the same request and may start the payment if it hasn’t started yet.', 'botsubscription' ),
				'paymentLoginLost'     => __( 'We couldn’t confirm whether your payment started. Sign in and check your memberships or balance before paying again.', 'botsubscription' ),
				'retryPayment'         => __( 'Try again', 'botsubscription' ),
				'billingDetails'       => __( 'Billing details', 'botsubscription' ),
				'billingName'          => __( 'Billing name', 'botsubscription' ),
				'billingEmail'         => __( 'Billing email', 'botsubscription' ),
				'billingInvalid'       => __( 'Billing details were not saved. Check your email and two-letter country code, such as GB for the United Kingdom. For US addresses, check the two-letter state code.', 'botsubscription' ),
				'billingAddress'       => __( 'Street address', 'botsubscription' ),
				'billingCity'          => __( 'City', 'botsubscription' ),
				'billingRegion'        => __( 'Region', 'botsubscription' ),
				'billingPostal'        => __( 'Postal code', 'botsubscription' ),
				'billingCountry'       => __( 'Country code (two letters)', 'botsubscription' ),
				'billingState'         => __( 'US state code', 'botsubscription' ),
				'billingVat'           => __( 'VAT number', 'botsubscription' ),
				'saveBilling'          => __( 'Save billing details', 'botsubscription' ),
				'reloadBilling'        => __( 'Reload billing details', 'botsubscription' ),
				'billingDisabled'      => __( 'Billing details collection is not available on this site.', 'botsubscription' ),
				'billingUnavailable'   => __( 'Billing details could not be loaded. Please try again later.', 'botsubscription' ),
				'billingPrivacyNotice' => __( 'Clearing a field removes its saved value from this account.', 'botsubscription' ),
				'billingUnchanged'     => __( 'No billing details have changed.', 'botsubscription' ),
				'billingSaved'         => __( 'Billing details saved.', 'botsubscription' ),
				'billingUncertain'     => __( 'Saving could not be confirmed and may have succeeded. Reload billing details before making another change.', 'botsubscription' ),
				'projectBalance'       => __( 'View balance', 'botsubscription' ),
				'balanceChange'        => __( 'Balance change', 'botsubscription' ),
				'addFunds'             => __( 'Add funds', 'botsubscription' ),
				'addFundsAndSave'      => __( 'Add funds and save method', 'botsubscription' ),
				'fundingAmount'        => __( 'Amount to add', 'botsubscription' ),
				'fundingConsent'       => __( 'Save this payment method for future payments', 'botsubscription' ),
				'fundSavedMethod'      => __( 'Add funds and charge saved method', 'botsubscription' ),
				'fundMethodChoose'     => __( 'Your saved payment method is no longer available. Choose another one, or reload the payment options to pay a different way.', 'botsubscription' ),
				'fundSavedWarning'     => __( 'Your saved payment method will be charged right away. If the charge fails, you can choose another way to pay.', 'botsubscription' ),
				'newTopup'             => __( 'Start a new top-up', 'botsubscription' ),
				'viewTopup'            => __( 'View previous top-up', 'botsubscription' ),
				'reviewTopup'          => __( 'Review top-up options', 'botsubscription' ),
				'topupPending'         => __( 'Your previous top-up is awaiting confirmation. Check its status before adding funds again.', 'botsubscription' ),
				'topupWarning'         => __( 'Your earlier PayPal link may still work. If you start a new top-up, use only the new link. Paying both will add funds twice.', 'botsubscription' ),
				'leftTopup'            => __( 'You left PayPal. Review the previous top-up or start a new one from Balance.', 'botsubscription' ),
				'fundingNotice'        => __( 'Funds will be added to your balance for this project.', 'botsubscription' ),
				'fundingBillingNotice' => __( 'This payment provider may use the billing details saved in your account.', 'botsubscription' ),
				'fundingInvalidAmount' => __( 'Enter an amount above 0 and up to 10,000, such as 25.50, without a currency symbol.', 'botsubscription' ),
				'secureRandomError'    => __( 'This browser can’t start a secure payment. Please update your browser or try another one.', 'botsubscription' ),
				'fundingUncertain'     => __( 'We couldn’t confirm whether your top-up started. Trying again resubmits the same amount and payment option and may start the top-up if it hasn’t started yet.', 'botsubscription' ),
				'fundingMethodLost'    => __( 'This saved method is no longer available. We couldn’t confirm the earlier payment. Check Balance or contact the site owner before paying again.', 'botsubscription' ),
				'balanceCompleted'     => __( 'Funds added. Open your balance to see the updated amount.', 'botsubscription' ),
				'previousPage'         => __( 'Previous page', 'botsubscription' ),
				'nextPage'             => __( 'Next page', 'botsubscription' ),
				'accountLoading'       => __( 'Loading account details…', 'botsubscription' ),
				'accountEmpty'         => __( 'Nothing here yet.', 'botsubscription' ),
				'emptyMemberships'     => __( 'No memberships yet', 'botsubscription' ),
				'membershipEmptyHint'  => __( 'When you join a plan, your membership details and chat invitations will appear here.', 'botsubscription' ),
				'emptyHistory'         => __( 'No completed payments yet.', 'botsubscription' ),
				'emptyDocuments'       => __( 'You have no documents yet.', 'botsubscription' ),
				'emptyActivity'        => __( 'Your balance hasn’t changed yet.', 'botsubscription' ),
				'activityHint'         => __( 'Review changes to your balance over time.', 'botsubscription' ),
				'billingHint'          => __( 'Manage the contact and address details used for billing.', 'botsubscription' ),
				'balanceHint'          => __( 'These funds are available for this project.', 'botsubscription' ),
				'historySettledOnly'   => __( 'Only completed payments appear here. To check a pending payment, use its return or status link if available. Check Balance for pending top-ups.', 'botsubscription' ),
				'subscriptionActive'   => __( 'Active', 'botsubscription' ),
				'subscriptionPaused'   => __( 'Paused', 'botsubscription' ),
				'statusCancelled'      => __( 'Cancelled', 'botsubscription' ),
				'documentInvoice'      => __( 'Invoice', 'botsubscription' ),
				'membershipNotice'     => __( 'Choose a chat to open it in a new tab.', 'botsubscription' ),
				'documentListNotice'   => __( 'Request a temporary link to download a document.', 'botsubscription' ),
				'getDocumentLink'      => __( 'Get download link', 'botsubscription' ),
				'openDocument'         => __( 'Open document', 'botsubscription' ),
				'documentUnavailable'  => __( 'A download link is not available right now. Try requesting it again later.', 'botsubscription' ),
				'documentLinkExpiry'   => __( 'This download link works for a short time. If it stops working, wait a few minutes and get a new link.', 'botsubscription' ),
				'documentLinkExpired'  => __( 'This download link has expired. Get a new download link to open the document.', 'botsubscription' ),
				'documentBytes'        => __( 'bytes', 'botsubscription' ),
				'historyInvoice'       => __( 'Invoice payment', 'botsubscription' ),
				'historyTopUp'         => __( 'Balance top-up', 'botsubscription' ),
				'historyRefund'        => __( 'Refund', 'botsubscription' ),
				'historyAdjustment'    => __( 'Adjustment', 'botsubscription' ),
				'historyTransfer'      => __( 'Transfer', 'botsubscription' ),
				'membershipPlan'       => __( 'Plan membership', 'botsubscription' ),
				'showAccess'           => __( 'Show chats', 'botsubscription' ),
				'hideChats'            => __( 'Hide chats', 'botsubscription' ),
				'accessDestination'    => __( 'Member community', 'botsubscription' ),
				'channel'              => __( 'Channel', 'botsubscription' ),
				'group'                => __( 'Group', 'botsubscription' ),
				'discordRole'          => __( 'Discord role', 'botsubscription' ),
				'joinChannel'          => __( 'Join channel', 'botsubscription' ),
				'joinGroup'            => __( 'Join group', 'botsubscription' ),
				'joinDiscord'          => __( 'Join Discord', 'botsubscription' ),
				'openingChat'          => __( 'Opening invitation…', 'botsubscription' ),
				'newTab'               => __( 'Opens in a new tab', 'botsubscription' ),
				'openInvitation'       => __( 'Open invitation', 'botsubscription' ),
				'accessUnavailable'    => __( 'We couldn’t confirm access to this chat. Please try again later.', 'botsubscription' ),
				'noAccessOptions'      => __( 'No chats are available for this plan right now. If you expected an invitation, contact the site owner. You don’t need to pay again.', 'botsubscription' ),
				'alreadyJoined'        => __( 'Already joined', 'botsubscription' ),
				'invitationExpired'    => __( 'Request a new invitation to continue.', 'botsubscription' ),
				'membershipLifetime'   => __( 'Lifetime', 'botsubscription' ),
				'configurationError'   => __( 'Checkout is not available because the site connection is incomplete.', 'botsubscription' ),
				'genericError'         => __( 'Checkout could not be loaded. Please try again.', 'botsubscription' ),
				'invalidBootstrap'     => __( 'Checkout couldn’t load. Try again, and if it keeps happening, please contact the site owner.', 'botsubscription' ),
				'retryLoading'         => __( 'Retry loading checkout', 'botsubscription' ),
				'retryWaiting'         => __( 'Please wait. Retry will become available after the requested delay.', 'botsubscription' ),
				'supportReference'     => __( 'Support reference:', 'botsubscription' ),
				'websitePending'       => __( 'Checkout is waiting for website verification. Please try again later.', 'botsubscription' ),
				'noPlans'              => __( 'No plans are currently available.', 'botsubscription' ),
				'authRestrictedPlans'  => __( 'Some plans are unavailable for this account.', 'botsubscription' ),
				'loginRequired'        => __( 'Use the account you want to join with. You can then choose a plan or open your existing memberships.', 'botsubscription' ),
				'paymentLogin'         => __( 'Log in to check your payment. If you already paid, please don’t pay again.', 'botsubscription' ),
				'localMode'            => __( 'Local test site. Login requires an approved return address.', 'botsubscription' ),
				'loginWithDiscord'     => __( 'Log in with Discord', 'botsubscription' ),
				'loginWithTelegram'    => __( 'Log in with Telegram', 'botsubscription' ),
				'loginStarting'        => __( 'Opening secure login…', 'botsubscription' ),
				'loginRetryReady'      => __( 'You can try logging in again now. If the configuration has not been corrected, login may still fail.', 'botsubscription' ),
				'loginExpired'         => __( 'This login link expired or was already used. Start login again.', 'botsubscription' ),
				'loginCancelled'       => __( 'Login cancelled. You can log in again when you’re ready.', 'botsubscription' ),
				'loginUnavailable'     => __( 'Customer login is temporarily unavailable. Please try again.', 'botsubscription' ),
				'accountLinkRequired'  => __( 'Your account needs attention before you can check out. Please contact the site owner.', 'botsubscription' ),
				'loggedInDiscord'      => __( 'Signed in with Discord', 'botsubscription' ),
				'loggedInTelegram'     => __( 'Signed in with Telegram', 'botsubscription' ),
				'logout'               => __( 'Log out', 'botsubscription' ),
				'loggingOut'           => __( 'Logging out…', 'botsubscription' ),
				'noPaymentOptions'     => __( 'No payment options are currently available.', 'botsubscription' ),
				'loadingRequirements'  => __( 'Loading payment options…', 'botsubscription' ),
				'reqUnavailable'       => __( 'This payment option isn’t loading right now. Choose another one or try again later.', 'botsubscription' ),
				'ready'                => __( 'Review your plan and choose how to pay.', 'botsubscription' ),
				'choosePlan'           => __( 'Choose a plan', 'botsubscription' ),
				'trialPrefix'          => __( 'Trial:', 'botsubscription' ),
				'selectedPlan'         => __( 'Your selected plan', 'botsubscription' ),
				'planPriceNotice'      => __( 'The final amount is confirmed when you pay.', 'botsubscription' ),
				'paymentMethod'        => __( 'Payment method', 'botsubscription' ),
				'sandboxMethod'        => __( 'Test', 'botsubscription' ),
				'liveMethod'           => __( 'Live payments', 'botsubscription' ),
				'currency'             => __( 'Currency', 'botsubscription' ),
				'searchCurrency'       => __( 'Search by currency code', 'botsubscription' ),
				'chooseCurrency'       => __( 'Choose a currency to continue.', 'botsubscription' ),
				'noCurrencies'         => __( 'No matching currencies.', 'botsubscription' ),
				/* translators: %s: Selected settlement currency code. */
				'selectedCurrency'     => __( 'Pay in %s', 'botsubscription' ),
				'network'              => __( 'Network', 'botsubscription' ),
				'paymentType'          => __( 'Razorpay payment type (optional)', 'botsubscription' ),
				'paymentTypeStandard'  => __( 'Standard', 'botsubscription' ),
				'paymentTypeUpi'       => __( 'UPI', 'botsubscription' ),
				'paymentExpires'       => __( 'Payment expires:', 'botsubscription' ),
				'paymentExpiryNotice'  => __( 'Check the amount and network in your wallet before sending. Don’t send funds after this time.', 'botsubscription' ),
				'paymentWindowClosed'  => __( 'The payment window has closed. Don’t send funds to this address. If you already paid, check the status below.', 'botsubscription' ),
				'cryptoAmount'         => __( 'Amount to send', 'botsubscription' ),
				'copyAmount'           => __( 'Copy amount', 'botsubscription' ),
				'copyAddress'          => __( 'Copy address', 'botsubscription' ),
				'copyValueManually'    => __( 'Select and copy the value manually.', 'botsubscription' ),
				'emailRequired'        => __( 'Billing email (required)', 'botsubscription' ),
				'recoverCheckout'      => __( 'Check payment status', 'botsubscription' ),
				'coupon'               => __( 'Coupon code', 'botsubscription' ),
				'previewCoupon'        => __( 'Check code', 'botsubscription' ),
				'enterCoupon'          => __( 'Enter a coupon code to check it.', 'botsubscription' ),
				'couponEligible'       => __( 'This coupon can be used for the selected plan.', 'botsubscription' ),
				'couponIneligible'     => __( 'This coupon can’t be used for the selected plan.', 'botsubscription' ),
				'couponRejected'       => __( 'We couldn’t apply this code. Check the spelling or clear the field to continue without it.', 'botsubscription' ),
				'couponEstimate'       => __( 'Estimated total:', 'botsubscription' ),
				'couponRevalidated'    => __( 'The coupon is checked again when you continue to payment.', 'botsubscription' ),
				'couponUnavailable'    => __( 'We couldn’t check this code right now. Try again.', 'botsubscription' ),
				'accountUnavailable'   => __( 'We could not load your account details. Please try again.', 'botsubscription' ),
				'submit'               => __( 'Continue to payment', 'botsubscription' ),
				'submitting'           => __( 'Starting checkout…', 'botsubscription' ),
				'action_required'      => __( 'Your payment isn’t finished yet.', 'botsubscription' ),
				/* translators: %s: payment provider name, such as PayPal. */
				'redirectPrompt'       => __( 'You’ll complete your payment with %s.', 'botsubscription' ),
				'redirectGeneric'      => __( 'You’ll complete your payment with the payment provider.', 'botsubscription' ),
				'redirecting'          => __( 'Redirecting…', 'botsubscription' ),
				'pending'              => __( 'Waiting for payment…', 'botsubscription' ),
				'confirmingReturn'     => __( 'We’re checking your payment with the provider. Please don’t pay again while confirmation is pending.', 'botsubscription' ),
				'completed'            => __( 'Payment completed successfully.', 'botsubscription' ),
				'failed'               => __( 'Payment failed. You can try again with a new payment.', 'botsubscription' ),
				'cancelled'            => __( 'Payment was cancelled.', 'botsubscription' ),
				'expired'              => __( 'This payment request expired.', 'botsubscription' ),
				'continuePayment'      => __( 'Continue to payment', 'botsubscription' ),
				'paymentQrAlt'         => __( 'Payment QR code', 'botsubscription' ),
				'paymentQrData'        => __( 'Payment request', 'botsubscription' ),
				'paymentAddress'       => __( 'Payment address', 'botsubscription' ),
				'tryAgain'             => __( 'Start a new payment', 'botsubscription' ),
				'pollingPaused'        => __( 'Still waiting for this payment. Use Check payment status below. Don’t start a new payment, or you may be charged twice.', 'botsubscription' ),
				'checkPaymentStatus'   => __( 'Check payment status', 'botsubscription' ),
				'checkingStatus'       => __( 'Checking status…', 'botsubscription' ),
				/* translators: %s: Seconds until another payment attempt is allowed. */
				'retryInSeconds'       => __( 'You can try again in %s s.', 'botsubscription' ),
				/* translators: %s: Minutes until another payment attempt is allowed. */
				'retryInMinutes'       => __( 'You can try again in about %s min.', 'botsubscription' ),
				/* translators: %s: Seconds until another manual check is available. */
				'checkAgain'           => __( 'Check again in %s s', 'botsubscription' ),
				/* translators: %s: Seconds until the next automatic payment check. */
				'nextAutomaticCheck'   => __( 'Next automatic check in %s s', 'botsubscription' ),
				'paymentStillPending'  => __( 'Payment hasn’t been confirmed yet.', 'botsubscription' ),
				'paymentPreparing'     => __( 'Your payment is being prepared. This can take up to a minute.', 'botsubscription' ),
				'statusRefreshDelayed' => __( 'Payment status could not be refreshed. We will try again.', 'botsubscription' ),
				'selectOption'         => __( 'Select an option', 'botsubscription' ),
			),
		);

		if ( is_multisite() ) {
			$config['siteId'] = get_current_blog_id();
		}
		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.BotSubscriptionCheckoutConfig = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';',
			'before'
		);

		$this->configured_script = true;
	}
}
