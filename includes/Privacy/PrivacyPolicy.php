<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PrivacyPolicy {
	public function register(): void {
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
	}

	public function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content  = '<p>' . esc_html__(
			'BotSubscription Checkout sends the selected plan, payment option, billing email when required by the payment option, optional coupon code, currency, network, and site-generated return URLs to BotSubscription when a visitor starts checkout. BotSubscription and the selected payment provider process the transaction; raw card or wallet credentials do not pass through WordPress.',
			'botsubscription'
		) . '</p>';
		$content .= '<p>' . esc_html__(
			'When checkout loads, this site sets an opaque browser cookie. At sign-in, WordPress sends the one-time exchange key, site origin and browser user agent to BotSubscription and replaces the cookie. Each cookie expires after the configured checkout record retention period of 4 to 30 days (7 days by default). After login, this site stores an encrypted BotSubscription customer-session token, a one-way customer identifier, and the selected chat platform. A successful logout revokes the upstream token before removing the local row. A transient logout failure retains the encrypted row so revocation can be retried safely. The row is also removed on credential removal or the next cleanup after the upstream session expires. The plugin stores opaque checkout identifiers, one-way browser and customer hashes, status, timestamps, and encrypted provider action data for recovery. The checkout email address is retained only inside an encrypted retry payload while the result of checkout creation is uncertain. That payload is never replayed after nine minutes and is deleted by the next checkout recovery or WP-Cron run. Verified webhook bodies are not retained; only event identifiers, status metadata, and a payload hash are stored.',
			'botsubscription'
		) . '</p>';
		$content .= '<p>' . esc_html__(
			'While the plugin is active, operational checkout records are retained for the period selected by the site administrator, from four to thirty days. The default uninstall policy preserves those records and encrypted customer-session rows until the plugin is reinstalled unless deletion was enabled before uninstall; an expired or revoked customer token cannot authenticate upstream. The records are not linked to WordPress user accounts and therefore are not included in WordPress account export or erasure tools. BotSubscription remains responsible for customer, billing, subscription, entitlement, and chat-access records held in its service.',
			'botsubscription'
		) . '</p>';
		$content .= '<p>' . esc_html__(
			'The plugin keeps a non-autoloaded diagnostic ring containing up to twelve recent BotSubscription API exchanges. It may include this site and checkout-page URLs, project or resource identifiers inside API URLs, public catalog fields, status and timing data, response hashes, and redacted request or response projections. Authorization values, API and webhook secrets, idempotency keys, email and customer identifiers, coupon values, provider payment actions, cookies, signatures, arbitrary metadata, and webhook bodies are removed. Removing saved credentials clears this ring.',
			'botsubscription'
		) . '</p>';
		$content .= '<p>' . esc_html__(
			'If a site administrator explicitly consents to report diagnostics, WordPress sends BotSubscription a redacted configuration snapshot, the administration-page URL, browser user agent, and up to five recent redacted API exchanges. The server-held project key authorizes that request but is not included in the report. Downloading the diagnostic report does not transmit it.',
			'botsubscription'
		) . '</p>';

		$content .= '<p>' . esc_html__(
			'When customers view or edit billing details, this site retrieves their billing profile from BotSubscription and sends any changes, including names, addresses and tax numbers, to BotSubscription.',
			'botsubscription'
		) . '</p>';
		$content .= '<p>' . esc_html__(
			'If a payment uses a hosted QR image, the browser requests it directly from the image host. The host receives the visitor’s IP address and the requested URL, which may contain a cryptocurrency payment address.',
			'botsubscription'
		) . '</p>';

		wp_add_privacy_policy_content(
			esc_html__( 'BotSubscription', 'botsubscription' ),
			wp_kses_post( $content )
		);
	}
}
