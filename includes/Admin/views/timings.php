<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

use BotSubscription\Checkout\Support\CheckoutTiming;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$botsubscription_checkout_timings = CheckoutTiming::recent();
$botsubscription_checkout_steps   = array(
	'startup'     => __( 'WordPress startup and request checks', 'botsubscription-checkout' ),
	'session'     => __( 'Customer session check', 'botsubscription-checkout' ),
	'identity'    => __( 'Validate and save session', 'botsubscription-checkout' ),
	'website'     => __( 'Website verification', 'botsubscription-checkout' ),
	'lookup'      => __( 'Check existing attempt', 'botsubscription-checkout' ),
	'catalog'     => __( 'Plans and providers', 'botsubscription-checkout' ),
	'environment' => __( 'Payment environment', 'botsubscription-checkout' ),
	'options'     => __( 'Payment method and requirements', 'botsubscription-checkout' ),
	'coupon'      => __( 'Discount check', 'botsubscription-checkout' ),
	'previous'    => __( 'Previous payment check', 'botsubscription-checkout' ),
	'save'        => __( 'Save checkout attempt', 'botsubscription-checkout' ),
	'payment'     => __( 'Request payment from BotSubscription', 'botsubscription-checkout' ),
	'result'      => __( 'Validate and save result', 'botsubscription-checkout' ),
);
?>
<section class="bs-admin-card bs-timings">
	<h2><?php esc_html_e( 'Checkout timings', 'botsubscription-checkout' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Up to 12 recent submissions from the last 24 hours. Visible only on this site.', 'botsubscription-checkout' ); ?></p>
	<p><?php esc_html_e( 'Expand a submission to see where WordPress spent time. The browser starts checking for a result after 35 seconds. HTTP status describes the submission, not whether the customer paid.', 'botsubscription-checkout' ); ?></p>
	<?php if ( ! $botsubscription_checkout_timings ) : ?>
		<p><?php esc_html_e( 'No checkout timings recorded in the last 24 hours.', 'botsubscription-checkout' ); ?></p>
	<?php endif; ?>
	<?php foreach ( $botsubscription_checkout_timings as $botsubscription_checkout_timing ) : ?>
		<details>
			<summary>
				<span class="dashicons dashicons-arrow-down-alt2" aria-hidden="true"></span>
				<strong><?php echo $botsubscription_checkout_timing['balance'] ? esc_html__( 'Balance top-up', 'botsubscription-checkout' ) : esc_html__( 'Membership', 'botsubscription-checkout' ); ?></strong>
				<time datetime="<?php echo esc_attr( gmdate( 'c', $botsubscription_checkout_timing['time'] ) ); ?>" title="<?php echo esc_attr( gmdate( 'Y-m-d H:i:s', $botsubscription_checkout_timing['time'] ) . ' UTC' ); ?>"><?php echo esc_html( $this->local_time( $botsubscription_checkout_timing['time'] ) ); ?></time>
				<span>HTTP <?php echo absint( $botsubscription_checkout_timing['status'] ); ?></span>
				<strong class="bs-duration<?php echo $botsubscription_checkout_timing['total'] >= 35000 ? ' is-slow' : ''; ?>"><?php echo esc_html( number_format_i18n( $botsubscription_checkout_timing['total'] / 1000, 2 ) ); ?> s</strong>
			</summary>
			<dl>
				<?php foreach ( $botsubscription_checkout_timing['steps'] as $botsubscription_checkout_step => $botsubscription_checkout_ms ) : ?>
					<dt><?php echo esc_html( $botsubscription_checkout_steps[ $botsubscription_checkout_step ] ); ?></dt>
					<dd>
						<progress aria-hidden="true" value="<?php echo absint( $botsubscription_checkout_ms ); ?>" max="<?php echo absint( max( 1, $botsubscription_checkout_timing['total'] ) ); ?>"></progress>
						<span><?php echo esc_html( number_format_i18n( $botsubscription_checkout_ms ) ); ?> ms</span>
					</dd>
				<?php endforeach; ?>
			</dl>
		</details>
	<?php endforeach; ?>
</section>
