<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Config\ApiConfiguration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="bs-admin-card">
	<h2><?php esc_html_e( 'Project connection', 'botsubscription-checkout' ); ?></h2>
	<dl class="bs-admin-status bs-admin-checks">
		<div>
			<dt><?php esc_html_e( 'Credential status', 'botsubscription-checkout' ); ?></dt>
			<?php if ( $verified ) : ?>
				<dd class="is-ok"><?php esc_html_e( 'API credentials passed the last connection check', 'botsubscription-checkout' ); ?></dd>
			<?php elseif ( $has_api_key ) : ?>
				<dd><?php esc_html_e( 'API key saved securely', 'botsubscription-checkout' ); ?></dd>
			<?php else : ?>
				<dd><?php esc_html_e( 'Not configured', 'botsubscription-checkout' ); ?></dd>
			<?php endif; ?>
		</div>
		<?php if ( '' !== (string) $settings['last_health_check_at'] ) : ?>
			<div>
				<dt><?php esc_html_e( 'Last checked', 'botsubscription-checkout' ); ?></dt>
				<dd class="is-plain"><?php echo esc_html( $this->local_time( (string) $settings['last_health_check_at'] ) ); ?></dd>
			</div>
		<?php endif; ?>
	</dl>
	<?php if ( $has_api_key && $this->is_uuid( (string) $settings['project_id'] ) ) : ?>
		<div class="bs-admin-actions">
			<?php $this->action_form( ConnectionController::CHECK_ACTION, __( 'Check connection', 'botsubscription-checkout' ), 'secondary' ); ?>
			<a class="button button-primary" href="<?php echo esc_url( self::url( 'website' ) ); ?>"><?php esc_html_e( 'Verify website', 'botsubscription-checkout' ); ?></a>
		</div>
	<?php endif; ?>
</section>
<form class="bs-admin-card botsubscription-checkout-settings" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
	<input type="hidden" name="settings_section" value="connection">
	<?php wp_nonce_field( self::SAVE_ACTION . '_connection' ); ?>
	<h2 id="botsubscription-connection"><?php esc_html_e( 'Credentials', 'botsubscription-checkout' ); ?></h2>
	<?php if ( ! $has_api_key ) : ?>
		<p><?php esc_html_e( 'Connect your BotSubscription project using an unrestricted project API key. After connecting, verify your website domain under Website verification.', 'botsubscription-checkout' ); ?></p>
	<?php endif; ?>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="botsubscription-project-id"><?php esc_html_e( 'Project ID', 'botsubscription-checkout' ); ?></label></th>
			<td>
				<input class="regular-text code" id="botsubscription-project-id" type="text" value="<?php echo esc_attr( (string) $settings['project_id'] ); ?>" autocomplete="off"
				<?php if ( $has_api_key ) : ?>
					disabled aria-disabled="true"
				<?php else : ?>
					name="project_id" required
				<?php endif; ?>>
				<?php if ( $has_api_key ) : ?>
					<p class="description"><?php esc_html_e( 'The project ID is locked while a verified credential is saved. Remove the saved credentials explicitly before connecting a different project.', 'botsubscription-checkout' ); ?></p>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'The UUID of the single BotSubscription project represented by this site. It is locked after the credentials are verified.', 'botsubscription-checkout' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="botsubscription-api-key"><?php esc_html_e( 'Project API key', 'botsubscription-checkout' ); ?></label></th>
			<td>
				<input class="regular-text code" id="botsubscription-api-key" type="password" value="" autocomplete="new-password" spellcheck="false" placeholder="<?php echo esc_attr( $has_api_key ? __( 'Saved securely. Remove credentials to change.', 'botsubscription-checkout' ) : __( 'Paste the project API key', 'botsubscription-checkout' ) ); ?>"
				<?php if ( $has_api_key ) : ?>
					disabled aria-disabled="true"
				<?php else : ?>
					name="api_key" required
				<?php endif; ?>>
				<?php if ( $has_api_key ) : ?>
					<p><strong class="bs-admin-ok"><?php esc_html_e( 'An API key is saved securely.', 'botsubscription-checkout' ); ?></strong></p>
				<?php endif; ?>
				<p class="description">
					<?php if ( $has_api_key ) : ?>
						<?php esc_html_e( 'The saved key is intentionally never displayed or editable. Use the separate removal process below before connecting replacement credentials.', 'botsubscription-checkout' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'The key is tested before it is protected and saved.', 'botsubscription-checkout' ); ?>
					<?php endif; ?>
				</p>
			</td>
		</tr>
	</table>
	<?php if ( ! $has_api_key ) : ?>
		<?php submit_button( __( 'Save and verify', 'botsubscription-checkout' ) ); ?>
	<?php endif; ?>
</form>
<details class="bs-admin-card bs-admin-technical">
	<?php $this->technical_summary(); ?>
	<?php if ( ApiConfiguration::has_local_override() ) : ?>
		<div class="notice notice-warning inline"><p><?php esc_html_e( 'Local API override enabled. Use this setting only for development. Check that login callbacks and webhooks can reach their destinations.', 'botsubscription-checkout' ); ?></p></div>
	<?php endif; ?>
	<table class="widefat striped">
		<tbody>
			<tr>
				<th scope="row"><?php esc_html_e( 'API environment', 'botsubscription-checkout' ); ?></th>
				<td><code><?php echo esc_html( ApiConfiguration::environment() ); ?></code></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'API origin', 'botsubscription-checkout' ); ?></th>
				<td>
					<code><?php echo esc_html( $api_origin ); ?></code>
					<?php
					try {
						$botsubscription_checkout_failover_origins = array_slice( ApiConfiguration::origins(), 1 );
					} catch ( \RuntimeException ) {
						$botsubscription_checkout_failover_origins = array();
					}
					if ( array() !== $botsubscription_checkout_failover_origins ) :
						?>
						<p class="description">
							<?php esc_html_e( 'Failover route:', 'botsubscription-checkout' ); ?>
							<?php foreach ( $botsubscription_checkout_failover_origins as $botsubscription_checkout_failover_origin ) : ?>
								<code><?php echo esc_html( $botsubscription_checkout_failover_origin ); ?></code>
							<?php endforeach; ?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
		</tbody>
	</table>
</details>
<?php if ( $has_api_key ) : ?>
	<details class="botsubscription-checkout-disconnect">
	<summary><?php esc_html_e( 'Remove saved credentials', 'botsubscription-checkout' ); ?></summary>
	<div class="notice notice-warning inline">
		<p><strong><?php esc_html_e( 'This immediately disables checkout and cannot reveal or recover the current API key.', 'botsubscription-checkout' ); ?></strong></p>
		<p><?php esc_html_e( 'Existing pending checkouts may stop reconciling until valid credentials are connected again. A registered webhook must be removed first so it is not orphaned upstream.', 'botsubscription-checkout' ); ?></p>
	</div>
	<?php if ( $has_webhook ) : ?>
		<p><?php esc_html_e( 'Remove the registered webhook in System health before removing the saved credentials.', 'botsubscription-checkout' ); ?></p>
	<?php else : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( ConnectionController::REMOVE_CREDENTIALS_ACTION ); ?>">
			<?php wp_nonce_field( ConnectionController::REMOVE_CREDENTIALS_ACTION ); ?>
			<p><label><input name="confirm_remove_credentials" type="checkbox" value="1" required> <?php esc_html_e( 'I understand that checkout will stop and the saved project/API credential will be permanently removed from this WordPress site.', 'botsubscription-checkout' ); ?></label></p>
			<?php submit_button( esc_html__( 'Remove saved credentials', 'botsubscription-checkout' ), 'delete', 'submit', false ); ?>
		</form>
	<?php endif; ?>
	</details>
<?php endif; ?>
