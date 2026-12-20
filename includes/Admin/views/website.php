<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Auth\WebsiteProof;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$botsubscription_checkout_host = WebsiteProof::hostname( home_url( '/' ) );
?>
<div class="bs-admin-columns bs-website">
	<section class="bs-admin-card">
		<h2><?php echo $has_api_key ? esc_html__( 'Connect your website', 'botsubscription-checkout' ) : esc_html__( 'Connect your project first', 'botsubscription-checkout' ); ?></h2>
		<?php if ( '' === $botsubscription_checkout_host || ! is_ssl() ) : ?>
			<p><?php esc_html_e( 'Open WordPress over HTTPS on a public domain to verify your website. Local test sites still require a separately authorized return address.', 'botsubscription-checkout' ); ?></p>
		<?php elseif ( isset( $links['checkout'] ) && WebsiteProof::hostname( $links['checkout'] ) !== $botsubscription_checkout_host ) : ?>
			<p><?php esc_html_e( 'Select a published checkout page on this website’s HTTPS domain before verifying.', 'botsubscription-checkout' ); ?></p>
		<?php else : ?>
			<?php if ( ! $has_api_key ) : ?>
				<p><?php esc_html_e( 'Enter your Project ID and API key under Connection first. Website verification then uses your saved project connection automatically.', 'botsubscription-checkout' ); ?></p>
				<div class="bs-admin-actions">
					<a class="button button-primary" href="<?php echo esc_url( self::url( 'connection' ) ); ?>"><?php esc_html_e( 'Connect project', 'botsubscription-checkout' ); ?></a>
				</div>
				<details class="bs-website-advanced">
					<summary><?php esc_html_e( 'Verify with a separate one-time key (advanced)', 'botsubscription-checkout' ); ?></summary>
					<p class="bs-website-host"><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span><?php echo esc_html( $botsubscription_checkout_host ); ?></p>
					<p><?php esc_html_e( 'Use a key with oauth:redirect-origin or an unrestricted project key. This form does not save the key. Connect checkout separately under Connection to accept payments.', 'botsubscription-checkout' ); ?></p>
			<?php else : ?>
				<p class="bs-website-host"><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span><?php echo esc_html( $botsubscription_checkout_host ); ?></p>
				<p><?php esc_html_e( 'Verify this domain so customers can return here after signing in or paying. Checking status makes no changes to your project.', 'botsubscription-checkout' ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" data-bs-website data-failure="<?php esc_attr_e( 'Could not check the website. Refresh the status before trying again.', 'botsubscription-checkout' ); ?>" data-checking="<?php esc_attr_e( 'Checking your website…', 'botsubscription-checkout' ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( WebsiteController::ACTION ); ?>">
				<?php wp_nonce_field( WebsiteController::ACTION, '_wpnonce', false ); ?>
				<?php if ( ! $has_api_key ) : ?>
					<label><?php esc_html_e( 'Project ID', 'botsubscription-checkout' ); ?><input type="text" name="project" autocomplete="off" required maxlength="36"></label>
					<label><?php esc_html_e( 'Website verification key', 'botsubscription-checkout' ); ?><input type="password" name="key" autocomplete="new-password" spellcheck="false" required maxlength="512"></label>
				<?php endif; ?>
				<p role="status" aria-live="polite" class="bs-website-message"><?php esc_html_e( 'Check status to see the next step.', 'botsubscription-checkout' ); ?></p>
				<p class="description bs-website-reference" data-bs-reference data-label="<?php esc_attr_e( 'Support reference:', 'botsubscription-checkout' ); ?>" hidden></p>
				<div class="bs-website-replace" data-bs-replace hidden>
					<label class="bs-website-confirm">
						<input type="checkbox" name="confirm_replace" value="1">
						<span><?php esc_html_e( 'I understand that replacing the current domain moves customer login and payment returns to this site.', 'botsubscription-checkout' ); ?></span>
					</label>
				</div>
				<div class="bs-admin-actions">
					<button type="submit" class="button" value="status"><?php esc_html_e( 'Check status', 'botsubscription-checkout' ); ?></button>
					<button type="submit" class="button button-primary" value="propose" hidden><?php esc_html_e( 'Request owner approval', 'botsubscription-checkout' ); ?></button>
					<button type="submit" class="button button-primary" value="replace" hidden disabled><?php esc_html_e( 'Replace domain and request approval', 'botsubscription-checkout' ); ?></button>
					<button type="submit" class="button button-primary" value="verify" hidden><?php esc_html_e( 'Retry website proof', 'botsubscription-checkout' ); ?></button>
				</div>
				<noscript><?php esc_html_e( 'Enable JavaScript to check and verify your website.', 'botsubscription-checkout' ); ?></noscript>
			</form>
			<?php if ( ! $has_api_key ) : ?>
				</details>
			<?php endif; ?>
		<?php endif; ?>
	</section>
	<section class="bs-admin-card">
		<h2><?php esc_html_e( 'Checkout readiness', 'botsubscription-checkout' ); ?></h2>
		<dl class="bs-admin-status bs-admin-checks">
			<div><dt><?php esc_html_e( 'Project connection', 'botsubscription-checkout' ); ?></dt><dd class="<?php echo $verified ? 'is-ok' : 'is-attention'; ?>"><?php echo $verified ? esc_html__( 'Connected', 'botsubscription-checkout' ) : esc_html__( 'Check connection', 'botsubscription-checkout' ); ?></dd></div>
			<div><dt><?php esc_html_e( 'Checkout page', 'botsubscription-checkout' ); ?></dt><dd class="<?php echo isset( $links['checkout'] ) ? 'is-ok' : 'is-attention'; ?>"><?php echo isset( $links['checkout'] ) ? esc_html__( 'Published', 'botsubscription-checkout' ) : esc_html__( 'Not published', 'botsubscription-checkout' ); ?></dd></div>
			<?php
			$botsubscription_checkout_checks = array(
				'login'   => __( 'Customer login', 'botsubscription-checkout' ),
				'payment' => __( 'Payment returns', 'botsubscription-checkout' ),
			);
			foreach ( $botsubscription_checkout_checks as $botsubscription_checkout_flag => $botsubscription_checkout_label ) :
				?>
				<div><dt><?php echo esc_html( $botsubscription_checkout_label ); ?></dt><dd data-check="<?php echo esc_attr( $botsubscription_checkout_flag ); ?>" class="is-plain" data-ready="<?php esc_attr_e( 'Ready', 'botsubscription-checkout' ); ?>" data-waiting="<?php esc_attr_e( 'Waiting', 'botsubscription-checkout' ); ?>"><?php esc_html_e( 'Not checked', 'botsubscription-checkout' ); ?></dd></div>
			<?php endforeach; ?>
		</dl>
		<?php if ( ! $verified || ! isset( $links['checkout'] ) ) : ?>
			<a class="button" href="<?php echo esc_url( self::url( $verified ? 'checkout' : 'connection' ) ); ?>"><?php echo $verified ? esc_html__( 'Set up checkout', 'botsubscription-checkout' ) : esc_html__( 'Connect project', 'botsubscription-checkout' ); ?></a>
		<?php else : ?>
			<a class="button button-primary" data-bs-launch href="<?php echo esc_url( $links['checkout'] ); ?>" target="_blank" rel="noopener noreferrer" hidden><?php esc_html_e( 'Open verified checkout', 'botsubscription-checkout' ); ?></a>
		<?php endif; ?>
		<p><?php esc_html_e( 'The owner can approve in Telegram, Discord or the email we send. Email links expire in 30 minutes. Keep the verification URL accessible for future checks.', 'botsubscription-checkout' ); ?></p>
		<code><?php echo esc_html( WebsiteProof::PATH ); ?></code>
	</section>
</div>
<?php
$botsubscription_checkout_record = get_option( WebsiteProof::OPTION );
if ( ! $has_api_key && isset( $botsubscription_checkout_record['pending_id'] ) ) :
	?>
	<details class="botsubscription-checkout-disconnect">
		<summary><?php esc_html_e( 'Remove local website proof', 'botsubscription-checkout' ); ?></summary>
		<p><?php esc_html_e( 'Keep the proof when rotating your API key. Removing it stops future ownership checks and may interrupt login. This does not remove a hostname from BotSubscription.', 'botsubscription-checkout' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( WebsiteController::ACTION . '_forget' ); ?>">
			<?php wp_nonce_field( WebsiteController::ACTION . '_forget_' . $botsubscription_checkout_record['pending_id'] ); ?>
			<label><input name="confirm_forget" type="checkbox" value="1" required> <?php esc_html_e( 'I understand that the proof cannot be recovered.', 'botsubscription-checkout' ); ?></label>
			<?php submit_button( __( 'Remove local proof', 'botsubscription-checkout' ), 'delete' ); ?>
		</form>
	</details>
<?php endif; ?>
