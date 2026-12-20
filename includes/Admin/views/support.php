<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$botsubscription_checkout_reported = '' !== (string) $settings['last_support_report_at'];
?>
<section class="bs-admin-card">
	<?php $this->recent_errors(); ?>
</section>
<?php require __DIR__ . '/timings.php'; ?>
<section class="bs-admin-card">
	<h2><?php esc_html_e( 'Report a problem', 'botsubscription-checkout' ); ?></h2>
	<p><?php esc_html_e( 'If checkout is not working as expected, send a diagnostic report to the BotSubscription team. When a customer gives you a support reference, include it in your message.', 'botsubscription-checkout' ); ?></p>
	<?php if ( $has_api_key ) : ?>
		<p><?php esc_html_e( 'Selecting the report button sends your redacted site diagnostics, WordPress admin page URL, browser user agent and up to five recent API traces to BotSubscription support. The project API key authorizes delivery and stays out of the report.', 'botsubscription-checkout' ); ?></p>
	<?php endif; ?>
	<div class="bs-admin-actions">
		<?php if ( $has_api_key ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( SupportController::SUBMIT_ACTION ); ?>">
				<?php wp_nonce_field( SupportController::SUBMIT_ACTION ); ?>
				<button class="button button-primary" name="confirm_support_report" type="submit" value="1"><?php esc_html_e( 'Report diagnostics to BotSubscription', 'botsubscription-checkout' ); ?></button>
			</form>
		<?php endif; ?>
		<?php $this->action_form( SupportController::DOWNLOAD_ACTION, __( 'Download redacted support report', 'botsubscription-checkout' ), 'secondary' ); ?>
	</div>
	<?php if ( $botsubscription_checkout_reported ) : ?>
		<dl class="bs-admin-status bs-admin-checks">
			<div>
				<dt>
					<?php esc_html_e( 'Last report', 'botsubscription-checkout' ); ?>
					<span><?php echo esc_html( $this->local_time( (string) $settings['last_support_report_at'] ) ); ?></span>
				</dt>
				<?php if ( 'OK' === (string) $settings['last_support_report_code'] ) : ?>
					<dd class="is-ok"><?php esc_html_e( 'Delivered', 'botsubscription-checkout' ); ?></dd>
				<?php else : ?>
					<dd class="is-attention"><?php esc_html_e( 'Not delivered', 'botsubscription-checkout' ); ?></dd>
				<?php endif; ?>
			</div>
		</dl>
	<?php endif; ?>
</section>
<details class="bs-admin-card bs-admin-technical">
	<?php $this->technical_summary(); ?>
	<h3><?php esc_html_e( 'Diagnostic report', 'botsubscription-checkout' ); ?></h3>
	<p><?php esc_html_e( 'Download a local copy to investigate a problem. It includes plugin and host details, checkout status and up to 12 recent API calls, including successful ones.', 'botsubscription-checkout' ); ?></p>
	<p><?php esc_html_e( 'Each trace includes the API URL, HTTP status, timing, request ID and response hash when available. Only selected request and response data is saved. Credentials, customer identifiers and payment links are excluded.', 'botsubscription-checkout' ); ?></p>
	<?php if ( $botsubscription_checkout_reported ) : ?>
		<p>
			<?php esc_html_e( 'Last report attempt:', 'botsubscription-checkout' ); ?> <?php echo esc_html( $this->local_time( (string) $settings['last_support_report_at'] ) ); ?><br>
			<?php esc_html_e( 'Result:', 'botsubscription-checkout' ); ?> <code><?php echo esc_html( (string) $settings['last_support_report_code'] ); ?></code>
			<?php if ( (int) $settings['last_support_report_http_status'] > 0 ) : ?>
				<br><?php esc_html_e( 'HTTP status:', 'botsubscription-checkout' ); ?> <code><?php echo esc_html( (string) (int) $settings['last_support_report_http_status'] ); ?></code>
			<?php endif; ?>
			<?php if ( '' !== (string) $settings['last_support_report_request_id'] ) : ?>
				<br><?php esc_html_e( 'BotSubscription request ID:', 'botsubscription-checkout' ); ?> <code><?php echo esc_html( (string) $settings['last_support_report_request_id'] ); ?></code>
			<?php endif; ?>
			<?php if ( '' !== (string) $settings['last_support_report_id'] ) : ?>
				<br><?php esc_html_e( 'Report ID:', 'botsubscription-checkout' ); ?> <code><?php echo esc_html( (string) $settings['last_support_report_id'] ); ?></code>
			<?php endif; ?>
		</p>
	<?php endif; ?>
</details>
