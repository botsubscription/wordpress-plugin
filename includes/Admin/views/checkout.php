<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Frontend\Renderer;
use BotSubscription\Checkout\Security\LocalDevelopment;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<form class="bs-admin-card botsubscription-checkout-settings" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>">
	<input type="hidden" name="settings_section" value="checkout">
	<?php wp_nonce_field( self::SAVE_ACTION . '_checkout' ); ?>
	<h2 id="botsubscription-page"><?php esc_html_e( 'Checkout page', 'botsubscription-checkout' ); ?></h2>
	<table class="form-table" role="presentation">
		<tr>
			<th scope="row"><label for="botsubscription-checkout-page"><?php esc_html_e( 'Page', 'botsubscription-checkout' ); ?></label></th>
			<td>
				<?php
				wp_dropdown_pages(
					array(
						'id'                => 'botsubscription-checkout-page',
						'name'              => 'checkout_page_id',
						'selected'          => (int) $settings['checkout_page_id'],
						'show_option_none'  => esc_html__( 'Select a page', 'botsubscription-checkout' ),
						'option_none_value' => '0',
					)
				);
				?>
				<p class="description"><?php esc_html_e( 'The checkout is added automatically to the selected page. An existing BotSubscription Checkout block or shortcode is detected and will not be duplicated.', 'botsubscription-checkout' ); ?></p>
				<?php if ( $page_is_valid ) : ?>
					<p><a href="<?php echo esc_url( (string) get_edit_post_link( $page_id, '' ) ); ?>"><?php esc_html_e( 'Edit page content', 'botsubscription-checkout' ); ?></a></p>
				<?php endif; ?>
				<?php if ( $page_is_valid && 'publish' === get_post_status( $page_id ) ) : ?>
					<details>
						<summary><?php esc_html_e( 'Share customer page links', 'botsubscription-checkout' ); ?></summary>
						<p class="description"><?php esc_html_e( 'Copy a link to send customers directly to that section. Each customer signs in to their own account.', 'botsubscription-checkout' ); ?></p>
						<ul>
							<?php foreach ( Renderer::portal_pages() as $botsubscription_checkout_slug => $botsubscription_checkout_label ) : ?>
								<li><a href="<?php echo esc_url( $links[ $botsubscription_checkout_slug ] ?? add_query_arg( 'bs_page', $botsubscription_checkout_slug, $page_url ) ); ?>"><?php echo esc_html( $botsubscription_checkout_label ); ?></a></li>
							<?php endforeach; ?>
						</ul>
					</details>
					<?php if ( ! LocalDevelopment::is_loopback_url( $page_url ) ) : ?>
						<p class="description"><?php esc_html_e( 'Before customers can sign in with Discord or Telegram, BotSubscription must allow this site as a sign-in return address.', 'botsubscription-checkout' ); ?></p>
					<?php endif; ?>
					<details>
						<summary><?php esc_html_e( 'Customer sign-in details', 'botsubscription-checkout' ); ?></summary>
						<p><strong><?php esc_html_e( 'Customer login return URL:', 'botsubscription-checkout' ); ?></strong> <code><?php echo esc_html( $page_url ); ?></code></p>
						<?php if ( LocalDevelopment::is_loopback_url( $page_url ) ) : ?>
							<p class="description"><strong><?php esc_html_e( 'Local testing mode:', 'botsubscription-checkout' ); ?></strong> <?php esc_html_e( 'This loopback HTTP return URL is allowed only because WordPress is explicitly running as a local or development environment. The BotSubscription development API must also allow this exact host and port.', 'botsubscription-checkout' ); ?></p>
						<?php else : ?>
							<p class="description"><?php esc_html_e( 'Public customer login uses OAuth redirects and one-time customer credentials, so BotSubscription must provision this HTTPS host as an allowed return host before Discord or Telegram login can complete.', 'botsubscription-checkout' ); ?></p>
						<?php endif; ?>
						<?php if ( ! LocalDevelopment::is_https_or_loopback( $page_url ) ) : ?>
							<p class="description"><?php esc_html_e( 'Customer login requires public HTTPS. Only an exact loopback URL in an explicitly local or development WordPress environment may use HTTP for testing.', 'botsubscription-checkout' ); ?></p>
						<?php endif; ?>
					</details>
				<?php endif; ?>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Coupon codes', 'botsubscription-checkout' ); ?></th>
			<td>
				<label><input name="hide_coupon_field" type="checkbox" value="1" <?php checked( $settings['hide_coupon_field'] ); ?>> <?php esc_html_e( 'Hide coupon entry at checkout', 'botsubscription-checkout' ); ?></label>
				<p class="description"><?php esc_html_e( 'Leave unchecked to show a small “Add a code” link. BotSubscription still controls coupon eligibility.', 'botsubscription-checkout' ); ?></p>
			</td>
		</tr>
	</table>
	<?php submit_button( __( 'Save checkout settings', 'botsubscription-checkout' ) ); ?>
</form>
<?php if ( ! $page_is_valid ) : ?>
	<?php $this->action_form( ConnectionController::CREATE_PAGE_ACTION, __( 'Create draft checkout page', 'botsubscription-checkout' ), 'secondary' ); ?>
<?php endif; ?>
<section class="bs-admin-card">
	<h2 id="botsubscription-design"><?php esc_html_e( 'Checkout design', 'botsubscription-checkout' ); ?></h2>
	<?php if ( ! $page_is_valid ) : ?>
		<p><?php esc_html_e( 'Select or create a checkout page before editing its design.', 'botsubscription-checkout' ); ?></p>
	<?php elseif ( $has_checkout_block ) : ?>
		<div class="notice notice-success inline">
			<p><strong><?php esc_html_e( 'The selected page contains an editable BotSubscription Checkout block.', 'botsubscription-checkout' ); ?></strong></p>
			<p><?php esc_html_e( 'Open the block editor, select the checkout block, and use the block sidebar and Styles controls for color, background, spacing, typography, border, width, compact layout, title visibility, and additional CSS classes.', 'botsubscription-checkout' ); ?></p>
		</div>
		<p><a class="button button-primary" href="<?php echo esc_url( (string) get_edit_post_link( $page_id, '' ) ); ?>"><?php esc_html_e( 'Open checkout design editor', 'botsubscription-checkout' ); ?></a></p>
	<?php elseif ( $has_checkout_shortcode ) : ?>
		<div class="notice notice-warning inline">
			<p><strong><?php esc_html_e( 'This page uses the checkout shortcode.', 'botsubscription-checkout' ); ?></strong></p>
			<p><?php esc_html_e( 'Shortcodes support compact and title options but do not expose the visual block controls. Replace the shortcode with the BotSubscription Checkout block in the page editor to customize the visual design.', 'botsubscription-checkout' ); ?></p>
		</div>
		<p><a class="button button-secondary" href="<?php echo esc_url( (string) get_edit_post_link( $page_id, '' ) ); ?>"><?php esc_html_e( 'Open page editor', 'botsubscription-checkout' ); ?></a></p>
	<?php else : ?>
		<div class="notice notice-info inline">
			<p><strong><?php esc_html_e( 'The checkout is currently injected automatically, so it is not visible as an editable block in the page editor.', 'botsubscription-checkout' ); ?></strong></p>
			<p><?php esc_html_e( 'Use the action below to append one BotSubscription Checkout block without replacing the page’s existing content, then open it in the WordPress block editor.', 'botsubscription-checkout' ); ?></p>
		</div>
		<p><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', ConnectionController::PREPARE_DESIGN_ACTION, admin_url( 'admin-post.php' ) ), ConnectionController::PREPARE_DESIGN_ACTION ) ); ?>"><?php esc_html_e( 'Add editable checkout block and open editor', 'botsubscription-checkout' ); ?></a></p>
	<?php endif; ?>
	<details>
		<summary><?php esc_html_e( 'Designer and developer extension points', 'botsubscription-checkout' ); ?></summary>
		<p><?php esc_html_e( 'Theme designers can customize the documented CSS variables and classes or copy the checkout template to botsubscription-checkout/checkout.php in a child theme. Executable JavaScript is intentionally managed as theme or plugin code rather than saved in an administrator text field.', 'botsubscription-checkout' ); ?></p>
		<p><?php esc_html_e( 'CSS can target .botsubscription-checkout and its prefixed child classes. Stable variables include --botsubscription-checkout-accent, --botsubscription-checkout-surface, --botsubscription-checkout-text, --botsubscription-checkout-border, --botsubscription-checkout-radius, --botsubscription-checkout-space, and --botsubscription-checkout-shadow.', 'botsubscription-checkout' ); ?></p>
		<p><?php esc_html_e( 'For structural markup, copy templates/checkout.php from the plugin into a child theme at botsubscription-checkout/checkout.php. Custom JavaScript should be reviewed and enqueued from the child theme or a site-owned plugin so it remains versioned and cannot expose payment or authentication data through an opaque settings field.', 'botsubscription-checkout' ); ?></p>
	</details>
</section>
