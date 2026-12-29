<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$botsubscription_checkout_can_check   = $has_api_key && $this->is_uuid( (string) $settings['project_id'] );
$botsubscription_checkout_login_check = null;
try {
	$botsubscription_checkout_can_login = $botsubscription_checkout_can_check && ! $login_status['blocked'] ? \BotSubscription\Checkout\Auth\OriginReadiness::local_status( $this->options ) : false;
	if ( false !== $botsubscription_checkout_can_login ) {
		$botsubscription_checkout_login_check = \BotSubscription\Checkout\Auth\OriginReadiness::last_check( $this->options );
		$botsubscription_checkout_can_login ??= $botsubscription_checkout_login_check['ready'] ?? null;
	}
} catch ( \RuntimeException ) {
	$botsubscription_checkout_can_login = false;
}
$botsubscription_checkout_updates = $webhook_registered
	? __( 'BotSubscription notifies this site when a payment changes.', 'botsubscription' )
	: __( 'This site checks payment status on a schedule.', 'botsubscription' );
?>
<section class="bs-admin-card">
	<h2 id="botsubscription-readiness"><?php esc_html_e( 'Readiness', 'botsubscription' ); ?></h2>
	<p><?php esc_html_e( 'A connection check verifies API access. Before going live, test sign-in, a sandbox payment, the return page and signed webhook delivery.', 'botsubscription' ); ?></p>
	<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'Traffic-triggered WordPress cron is disabled. This can be intentional, but your host must run scheduled tasks externally for payment recovery, webhook processing, and privacy cleanup. The presence of a scheduled task does not prove it is running.', 'botsubscription' ); ?></p></div>
	<?php endif; ?>
	<?php if ( $webhook_missing ) : ?>
		<div>
			<p><strong><?php esc_html_e( 'Webhook registration needs attention.', 'botsubscription' ); ?></strong></p>
			<p><?php esc_html_e( 'Polling remains a recovery fallback, but asynchronous payment confirmation and prompt event delivery are degraded until webhook registration succeeds.', 'botsubscription' ); ?></p>
			<?php if ( $webhook_auto_repair ) : ?>
				<p><?php esc_html_e( 'This site will retry registration automatically at a bounded interval; you can also retry immediately below.', 'botsubscription' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Automatic repair is paused because the webhook was deliberately removed. Register it again now, or continue with the warned credential-removal process.', 'botsubscription' ); ?></p>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<dl class="bs-admin-status bs-admin-checks">
		<div>
			<dt>
				<?php esc_html_e( 'Connection', 'botsubscription' ); ?>
				<?php if ( '' !== (string) $settings['last_health_check_at'] ) : ?>
					<span><?php esc_html_e( 'Last checked', 'botsubscription' ); ?> <?php echo esc_html( $this->local_time( (string) $settings['last_health_check_at'] ) ); ?></span>
				<?php endif; ?>
			</dt>
			<dd class="<?php echo $verified ? 'is-ok' : 'is-attention'; ?>"><?php echo $verified ? esc_html__( 'Verified', 'botsubscription' ) : esc_html__( 'Check connection', 'botsubscription' ); ?></dd>
		</div>
		<div>
			<dt>
				<?php esc_html_e( 'Customer sign-in', 'botsubscription' ); ?>
				<?php if ( null !== $botsubscription_checkout_login_check ) : ?>
					<span><?php esc_html_e( 'Last checked', 'botsubscription' ); ?> <?php echo esc_html( $this->local_time( $botsubscription_checkout_login_check['checked_at'] ) ); ?></span>
				<?php else : ?>
					<span><?php esc_html_e( 'Discord or Telegram sign-in on the checkout page.', 'botsubscription' ); ?></span>
				<?php endif; ?>
			</dt>
			<?php if ( null === $botsubscription_checkout_can_login ) : ?>
				<dd><a href="<?php echo esc_url( self::url( 'website' ) ); ?>"><?php esc_html_e( 'Check website status', 'botsubscription' ); ?></a></dd>
			<?php else : ?>
				<dd class="<?php echo $botsubscription_checkout_can_login ? 'is-ok' : 'is-attention'; ?>"><?php echo $botsubscription_checkout_can_login ? esc_html__( 'Enabled', 'botsubscription' ) : esc_html__( 'Unavailable', 'botsubscription' ); ?></dd>
			<?php endif; ?>
		</div>
		<div>
			<dt>
				<?php esc_html_e( 'Payment updates', 'botsubscription' ); ?>
				<span><?php echo esc_html( $botsubscription_checkout_updates ); ?></span>
			</dt>
			<dd class="<?php echo esc_attr( $payment_updates[0] ); ?>"><?php echo esc_html( $payment_updates[1] ); ?></dd>
		</div>
		<div>
			<dt>
				<?php esc_html_e( 'Payment recovery', 'botsubscription' ); ?>
				<span><?php esc_html_e( 'Rechecks unfinished payments in the background.', 'botsubscription' ); ?></span>
			</dt>
			<dd class="<?php echo 'scheduled' === $reconciliation_status ? 'is-ok' : 'is-attention'; ?>"><?php echo 'scheduled' === $reconciliation_status ? esc_html__( 'Scheduled', 'botsubscription' ) : esc_html__( 'Needs attention', 'botsubscription' ); ?></dd>
		</div>
		<div>
			<dt>
				<?php esc_html_e( 'Privacy cleanup', 'botsubscription' ); ?>
				<span><?php esc_html_e( 'Removes expired checkout records from WordPress.', 'botsubscription' ); ?></span>
			</dt>
			<dd class="<?php echo 'scheduled' === $cleanup_status ? 'is-ok' : 'is-attention'; ?>"><?php echo 'scheduled' === $cleanup_status ? esc_html__( 'Scheduled', 'botsubscription' ) : esc_html__( 'Needs attention', 'botsubscription' ); ?></dd>
		</div>
	</dl>
	<div class="bs-admin-actions">
		<?php if ( $botsubscription_checkout_can_check ) : ?>
			<?php $this->action_form( ConnectionController::CHECK_ACTION, __( 'Check connection', 'botsubscription' ), 'secondary' ); ?>
		<?php endif; ?>
		<?php $this->action_form( ConnectionController::RECONCILE_ACTION, __( 'Reconcile pending checkouts', 'botsubscription' ), 'secondary' ); ?>
		<?php if ( false === $reconciliation_at || false === $cleanup_at ) : ?>
			<?php $this->action_form( ConnectionController::RESTORE_SCHEDULES_ACTION, __( 'Restore missing schedules', 'botsubscription' ), 'secondary' ); ?>
			<p class="description"><?php esc_html_e( 'Restores missing local payment recovery and privacy cleanup schedules only. Existing tasks are preserved. Queuing a task does not confirm execution; overdue tasks require your host to check WordPress cron.', 'botsubscription' ); ?></p>
		<?php endif; ?>
		<?php if ( ! $has_webhook && $webhook_missing ) : ?>
			<?php $this->action_form( ConnectionController::REGISTER_WEBHOOK_ACTION, __( 'Retry webhook registration now', 'botsubscription' ), 'primary' ); ?>
		<?php endif; ?>
	</div>
</section>
<details class="bs-admin-card bs-admin-technical">
	<?php $this->technical_summary(); ?>
	<h3><?php esc_html_e( 'Customer login readiness', 'botsubscription' ); ?></h3>
	<?php if ( '' === $login_status['message'] && true === ( $botsubscription_checkout_login_check['ready'] ?? false ) ) : ?>
	<p><?php esc_html_e( 'BotSubscription accepted this website for customer login and payment returns at the last check.', 'botsubscription' ); ?></p>
	<?php else : ?>
	<p><?php echo esc_html( '' !== $login_status['message'] ? $login_status['message'] : __( 'Login return-host acceptance has not been verified. A successful API connection check does not prove that customers can log in.', 'botsubscription' ) ); ?></p>
	<?php endif; ?>
	<p><?php esc_html_e( 'Configured return URL:', 'botsubscription' ); ?> <code><?php echo esc_html( '' !== $login_readiness->return_url() ? $login_readiness->return_url() : __( 'No published checkout page selected', 'botsubscription' ) ); ?></code></p>
	<p><?php echo '' === $login_readiness->return_url() ? esc_html__( 'Select a published HTTPS page under Checkout, then check login and payment returns.', 'botsubscription' ) : esc_html__( 'Check login and payment returns after changing the checkout page or domain.', 'botsubscription' ); ?> <a href="<?php echo esc_url( self::url( 'website' ) ); ?>"><?php esc_html_e( 'Website verification', 'botsubscription' ); ?></a></p>
	<?php if ( 'LOGIN_INITIALIZATION_REJECTED' === $login_status['code'] ) : ?>
		<p><?php esc_html_e( 'The backend rejected login initialization with HTTP 400. Inspect the redacted API activity using the support reference for the underlying reason; this status alone does not prove an HTTPS or allowlist failure. Login is paused for two minutes, then a visitor can reload and try again. A changed return URL or API origin is checked immediately.', 'botsubscription' ); ?></p>
		<?php if ( '' !== $login_status['request_id'] ) : ?>
			<p><?php esc_html_e( 'Support reference:', 'botsubscription' ); ?> <code><?php echo esc_html( $login_status['request_id'] ); ?></code></p>
		<?php else : ?>
			<p><?php esc_html_e( 'No support reference is available. Inspect the latest login initialization entry in the redacted API activity.', 'botsubscription' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Payments and background tasks', 'botsubscription' ); ?></h3>
	<table class="widefat striped">
		<tbody>
			<tr>
				<th scope="row"><?php esc_html_e( 'Last connection check', 'botsubscription' ); ?></th>
				<td><?php echo esc_html( $this->local_time( (string) $settings['last_health_check_at'], __( 'Never', 'botsubscription' ) ) ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Connection result', 'botsubscription' ); ?></th>
				<td>
					<strong><?php echo esc_html( $this->connection_result_message( $settings ) ); ?></strong><br>
					<?php esc_html_e( 'Code:', 'botsubscription' ); ?> <code><?php echo esc_html( (string) ( $settings['last_health_check_code'] ? $settings['last_health_check_code'] : 'NOT_CHECKED' ) ); ?></code>
					<?php if ( '' !== (string) $settings['last_health_check_stage'] ) : ?>
						<br><?php esc_html_e( 'Stage:', 'botsubscription' ); ?> <code><?php echo esc_html( $this->stage_label( (string) $settings['last_health_check_stage'] ) ); ?></code>
					<?php endif; ?>
					<?php if ( '' !== (string) $settings['last_health_check_target'] ) : ?>
						<br><?php esc_html_e( 'Checked:', 'botsubscription' ); ?> <code><?php echo 'candidate' === (string) $settings['last_health_check_target'] ? esc_html__( 'proposed credentials', 'botsubscription' ) : esc_html__( 'saved connection', 'botsubscription' ); ?></code>
					<?php endif; ?>
					<?php if ( (int) $settings['last_health_check_http_status'] > 0 ) : ?>
						<br><?php esc_html_e( 'HTTP status:', 'botsubscription' ); ?> <code><?php echo esc_html( (string) (int) $settings['last_health_check_http_status'] ); ?></code>
					<?php endif; ?>
					<?php if ( '' !== (string) $settings['last_health_check_request_id'] ) : ?>
						<br><?php esc_html_e( 'BotSubscription request ID:', 'botsubscription' ); ?> <code><?php echo esc_html( (string) $settings['last_health_check_request_id'] ); ?></code>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Webhook endpoint', 'botsubscription' ); ?></th>
				<td>
					<code><?php echo esc_html( $webhook_url ); ?></code>
					<?php if ( $local_polling ) : ?>
						<br><span class="description"><?php esc_html_e( 'BotSubscription cannot deliver webhooks to a loopback address. Local checkout uses polling and scheduled payment checks. Use a public HTTPS endpoint to test event delivery.', 'botsubscription' ); ?></span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Webhook status', 'botsubscription' ); ?></th>
				<td>
					<?php if ( $webhook_registered ) : ?>
						<strong class="bs-admin-ok"><?php esc_html_e( 'Registered', 'botsubscription' ); ?></strong>
						<?php if ( '' === (string) $settings['last_webhook_at'] ) : ?>
							<br><span class="description"><?php esc_html_e( 'Delivery has not been observed. Registration alone does not prove the backend can reach this endpoint; send a webhook test below and verify receipt.', 'botsubscription' ); ?></span>
						<?php endif; ?>
					<?php elseif ( $local_polling && ! $has_webhook ) : ?>
						<strong><?php esc_html_e( 'Local polling only', 'botsubscription' ); ?></strong>
					<?php elseif ( $webhook_missing ) : ?>
						<strong class="bs-admin-bad"><?php esc_html_e( 'Error: not registered', 'botsubscription' ); ?></strong>
						<br><span class="description"><?php echo $webhook_auto_repair ? esc_html__( 'Automatic repair enabled', 'botsubscription' ) : esc_html__( 'Automatic repair paused after manual removal', 'botsubscription' ); ?></span>
					<?php elseif ( $has_webhook ) : ?>
						<strong class="bs-admin-bad"><?php esc_html_e( 'Error: saved webhook identifier is invalid', 'botsubscription' ); ?></strong>
					<?php else : ?>
						<?php esc_html_e( 'Not registered', 'botsubscription' ); ?>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Last registration attempt', 'botsubscription' ); ?></th>
				<td>
					<?php echo esc_html( $this->local_time( (string) $settings['last_webhook_registration_at'], __( 'Never', 'botsubscription' ) ) ); ?>
					<?php if ( '' !== (string) $settings['last_webhook_registration_code'] ) : ?>
						<br><?php esc_html_e( 'Code:', 'botsubscription' ); ?> <code><?php echo esc_html( (string) $settings['last_webhook_registration_code'] ); ?></code>
					<?php endif; ?>
					<?php if ( (int) $settings['last_webhook_registration_http_status'] > 0 ) : ?>
						<br><?php esc_html_e( 'HTTP status:', 'botsubscription' ); ?> <code><?php echo esc_html( (string) (int) $settings['last_webhook_registration_http_status'] ); ?></code>
					<?php endif; ?>
					<?php if ( '' !== (string) $settings['last_webhook_registration_request_id'] ) : ?>
						<br><?php esc_html_e( 'BotSubscription request ID:', 'botsubscription' ); ?> <code><?php echo esc_html( (string) $settings['last_webhook_registration_request_id'] ); ?></code>
					<?php endif; ?>
					<?php if ( $webhook_missing && $webhook_auto_repair && false !== $webhook_repair_at ) : ?>
						<br><?php esc_html_e( 'Next automatic retry:', 'botsubscription' ); ?> <?php echo esc_html( $this->local_time( (int) $webhook_repair_at ) ); ?>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Last verified webhook', 'botsubscription' ); ?></th>
				<td><?php echo esc_html( $this->local_time( (string) $settings['last_webhook_at'], __( 'Never', 'botsubscription' ) ) ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Last reconciliation', 'botsubscription' ); ?></th>
				<td><?php echo esc_html( $this->local_time( (string) $settings['last_reconciliation_at'], __( 'Never', 'botsubscription' ) ) ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Background payment recovery', 'botsubscription' ); ?></th>
				<td><?php $this->render_schedule( $reconciliation_at, $reconciliation_status ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Privacy cleanup', 'botsubscription' ); ?></th>
				<td><?php $this->render_schedule( $cleanup_at, $cleanup_status ); ?></td>
			</tr>
		</tbody>
	</table>
	<?php if ( $has_webhook ) : ?>
		<div class="bs-admin-actions">
			<?php $this->action_form( ConnectionController::TEST_WEBHOOK_ACTION, __( 'Send test webhook', 'botsubscription' ), 'secondary' ); ?>
			<?php $this->action_form( ConnectionController::UNREGISTER_WEBHOOK_ACTION, __( 'Remove webhook', 'botsubscription' ), 'delete' ); ?>
		</div>
	<?php endif; ?>
</details>
