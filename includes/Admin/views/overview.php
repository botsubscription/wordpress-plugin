<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Config\ApiConfiguration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="bs-admin-hero">
	<div class="bs-admin-kicker"><?php esc_html_e( 'Portal overview', 'botsubscription-checkout' ); ?></div>
	<h2><?php echo esc_html( $verified ? ( isset( $links['checkout'] ) ? get_the_title( $page_id ) : __( 'Publish your checkout', 'botsubscription-checkout' ) ) : __( 'Connect your project', 'botsubscription-checkout' ) ); ?></h2>
	<?php if ( $verified ) : ?>
		<p><?php esc_html_e( 'Last connection check', 'botsubscription-checkout' ); ?> <span><?php echo esc_html( $this->local_time( (string) $settings['last_health_check_at'] ) ); ?></span></p>
	<?php else : ?>
		<p><?php esc_html_e( 'Verify your BotSubscription connection to load plans and payment providers.', 'botsubscription-checkout' ); ?></p>
	<?php endif; ?>
	<a class="button" href="<?php echo esc_url( self::url( $verified ? 'checkout' : 'connection' ) ); ?>">
		<?php echo $verified ? esc_html__( 'Manage checkout', 'botsubscription-checkout' ) : esc_html__( 'Review connection', 'botsubscription-checkout' ); ?>
		<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
	</a>
</section>
<div class="bs-admin-stats">
	<?php
	$botsubscription_checkout_metrics = array(
		array( 'tickets-alt', __( 'Plans at last check', 'botsubscription-checkout' ), $verified ? (int) $settings['last_health_check_plan_count'] : null ),
		array( 'money-alt', __( 'Payment options at last check', 'botsubscription-checkout' ), $verified ? (int) $settings['last_health_check_merchant_account_count'] : null ),
		array( 'admin-page', __( 'Published pages', 'botsubscription-checkout' ), count( $links ) ),
	);
	foreach ( $botsubscription_checkout_metrics as list( $botsubscription_checkout_icon, $botsubscription_checkout_label, $botsubscription_checkout_count ) ) :
		?>
		<div class="bs-admin-card bs-admin-stat">
			<span><?php echo esc_html( $botsubscription_checkout_label ); ?></span>
			<strong><?php echo null === $botsubscription_checkout_count ? esc_html__( 'Unknown', 'botsubscription-checkout' ) : esc_html( number_format_i18n( $botsubscription_checkout_count ) ); ?></strong>
			<span class="dashicons dashicons-<?php echo esc_attr( $botsubscription_checkout_icon ); ?>" aria-hidden="true"></span>
		</div>
	<?php endforeach; ?>
</div>
<div class="bs-admin-columns">
	<section class="bs-admin-card">
		<h2><?php esc_html_e( 'Manage your portal', 'botsubscription-checkout' ); ?></h2>
		<?php
		$botsubscription_checkout_shortcuts = array(
			'website'  => array(
				'admin-site-alt3',
				$has_api_key
					? __( 'Verify your domain for customer login and payment returns.', 'botsubscription-checkout' )
					: __( 'Connect your project first, then verify your domain for login and payment returns.', 'botsubscription-checkout' ),
			),
			'checkout' => array( 'cart', __( 'Choose a page, customize the design and manage coupons.', 'botsubscription-checkout' ) ),
			'pages'    => array( 'admin-page', __( 'Assign pages and share direct customer links.', 'botsubscription-checkout' ) ),
			'data'     => array( 'privacy', __( 'Set retention periods and control diagnostic logging.', 'botsubscription-checkout' ) ),
			'support'  => array( 'sos', __( 'Report a problem to BotSubscription or download a diagnostic report.', 'botsubscription-checkout' ) ),
		);
		?>
		<div class="bs-admin-shortcuts">
			<?php foreach ( $botsubscription_checkout_shortcuts as $botsubscription_checkout_key => list( $botsubscription_checkout_icon, $botsubscription_checkout_hint ) ) : ?>
				<a class="bs-admin-shortcut" href="<?php echo esc_url( self::url( $botsubscription_checkout_key ) ); ?>">
					<span class="dashicons dashicons-<?php echo esc_attr( $botsubscription_checkout_icon ); ?>" aria-hidden="true"></span>
					<span><strong><?php echo esc_html( $screens[ $botsubscription_checkout_key ] ); ?></strong><?php echo esc_html( $botsubscription_checkout_hint ); ?></span>
					<span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span>
				</a>
			<?php endforeach; ?>
			<a class="bs-admin-shortcut" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( ApiConfiguration::dashboard_url() ); ?>">
				<span class="dashicons dashicons-admin-settings" aria-hidden="true"></span>
				<span><strong><?php esc_html_e( 'BotSubscription Dashboard', 'botsubscription-checkout' ); ?></strong><?php esc_html_e( 'Manage plans, payment providers, and project settings in BotSubscription.', 'botsubscription-checkout' ); ?></span>
				<span class="dashicons dashicons-external" aria-hidden="true"></span>
			</a>
		</div>
	</section>
	<section class="bs-admin-card">
		<h2><?php esc_html_e( 'System status', 'botsubscription-checkout' ); ?></h2>
		<dl class="bs-admin-status">
			<div>
				<dt><?php esc_html_e( 'Connection', 'botsubscription-checkout' ); ?></dt>
				<dd class="<?php echo $verified ? 'is-ok' : 'is-attention'; ?>"><?php echo $verified ? esc_html__( 'Verified', 'botsubscription-checkout' ) : esc_html__( 'Check connection', 'botsubscription-checkout' ); ?></dd>
			</div>
			<div>
				<dt><?php esc_html_e( 'Checkout page', 'botsubscription-checkout' ); ?></dt>
				<dd class="<?php echo isset( $links['checkout'] ) ? 'is-ok' : 'is-attention'; ?>"><?php echo isset( $links['checkout'] ) ? esc_html__( 'Published', 'botsubscription-checkout' ) : esc_html__( 'Not published', 'botsubscription-checkout' ); ?></dd>
			</div>
			<div>
				<dt><?php esc_html_e( 'Payment updates', 'botsubscription-checkout' ); ?></dt>
				<dd class="<?php echo esc_attr( $payment_updates[0] ); ?>"><?php echo esc_html( $payment_updates[1] ); ?></dd>
			</div>
			<div>
				<dt><?php esc_html_e( 'Payment recovery', 'botsubscription-checkout' ); ?></dt>
				<dd class="<?php echo 'scheduled' === $reconciliation_status ? 'is-ok' : 'is-attention'; ?>"><?php echo 'scheduled' === $reconciliation_status ? esc_html__( 'Scheduled', 'botsubscription-checkout' ) : esc_html__( 'Needs attention', 'botsubscription-checkout' ); ?></dd>
			</div>
		</dl>
		<div class="bs-admin-card-actions">
			<a class="button" href="<?php echo esc_url( self::url( 'health' ) ); ?>"><?php esc_html_e( 'Review system health', 'botsubscription-checkout' ); ?></a>
			<a class="button" href="<?php echo esc_url( self::url( 'connection' ) ); ?>"><?php esc_html_e( 'Connection settings', 'botsubscription-checkout' ); ?></a>
		</div>
	</section>
</div>
