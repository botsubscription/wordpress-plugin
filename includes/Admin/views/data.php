<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<form class="bs-admin-card botsubscription-checkout-settings" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
	<input type="hidden" name="settings_section" value="data">
	<input type="hidden" name="data_snapshot" value="<?php echo esc_attr( self::data_snapshot( $settings ) ); ?>">
	<?php wp_nonce_field( self::SAVE_ACTION . '_data' ); ?>
	<h2 id="botsubscription-data"><?php esc_html_e( 'Data and diagnostics', 'botsubscription' ); ?></h2>
	<p><?php esc_html_e( 'Choose how long WordPress keeps checkout records. These settings do not change your BotSubscription account.', 'botsubscription' ); ?></p>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="botsubscription-attempt-retention"><?php esc_html_e( 'Checkout records', 'botsubscription' ); ?></label></th>
			<td>
				<div><input id="botsubscription-attempt-retention" name="attempt_retention_days" type="number" min="4" max="30" value="<?php echo esc_attr( (string) $settings['attempt_retention_days'] ); ?>"> <?php esc_html_e( 'days', 'botsubscription' ); ?></div>
				<p class="description"><?php esc_html_e( 'How long WordPress keeps finished and abandoned checkout attempts.', 'botsubscription' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="botsubscription-webhook-retention"><?php esc_html_e( 'Payment notifications', 'botsubscription' ); ?></label></th>
			<td>
				<div><input id="botsubscription-webhook-retention" name="webhook_retention_days" type="number" min="4" max="30" value="<?php echo esc_attr( (string) $settings['webhook_retention_days'] ); ?>"> <?php esc_html_e( 'days', 'botsubscription' ); ?></div>
				<p class="description"><?php esc_html_e( 'How long WordPress remembers received payment notifications so duplicates are ignored.', 'botsubscription' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Debug logging', 'botsubscription' ); ?></th>
			<td>
				<label><input name="debug_enabled" type="checkbox" value="1" <?php checked( (bool) $settings['debug_enabled'] ); ?>> <?php esc_html_e( 'Write redacted diagnostics to the WordPress debug log', 'botsubscription' ); ?></label>
				<p class="description"><?php esc_html_e( 'Logging requires both WP_DEBUG and WP_DEBUG_LOG to be enabled.', 'botsubscription' ); ?></p>
				<p class="description"><?php esc_html_e( 'Leave off unless you are investigating a problem.', 'botsubscription' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Uninstall', 'botsubscription' ); ?></th>
			<td><label><input name="delete_on_uninstall" type="checkbox" value="1" <?php checked( (bool) $settings['delete_on_uninstall'] ); ?>> <?php esc_html_e( 'Delete plugin settings and operational records when the plugin is uninstalled.', 'botsubscription' ); ?></label></td>
		</tr>
	</table>
	<?php submit_button( __( 'Save data settings', 'botsubscription' ) ); ?>
</form>
