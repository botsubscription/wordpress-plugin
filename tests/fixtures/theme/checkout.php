<?php
/**
 * Synthetic child-theme checkout override.
 *
 * @var string $instance_id Unique mount identifier.
 * @var bool   $configured  Whether required site configuration is present.
 * @var array  $botsubscription_checkout_classes Checkout wrapper classes.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section
	id="<?php echo esc_attr( $instance_id ); ?>"
	class="<?php echo esc_attr( implode( ' ', $botsubscription_checkout_classes ) ); ?>"
	data-botsubscription-checkout
	data-configured="<?php echo $configured ? 'true' : 'false'; ?>"
	data-template-override="true"
>
	<p><?php esc_html_e( 'Theme checkout override', 'botsubscription-checkout' ); ?></p>
	<div data-checkout-status role="status" aria-live="polite"></div>
	<div data-checkout-content></div>
</section>
