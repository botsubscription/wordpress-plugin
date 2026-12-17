<?php
/**
 * Public checkout mount template.
 *
 * @var string $instance_id Unique mount identifier.
 * @var bool   $configured  Whether required site configuration is present.
 * @var array  $attributes  Public presentation options.
 * @var array  $botsubscription_checkout_classes Checkout wrapper classes.
 * @var string $wrapper_attributes WordPress block-support attributes.
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

?>
<section
	<?php if ( '' !== $wrapper_attributes ) : ?>
		<?php echo $wrapper_attributes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Generated and escaped by get_block_wrapper_attributes(). ?>
	<?php else : ?>
	id="<?php echo esc_attr( $instance_id ); ?>"
	class="<?php echo esc_attr( implode( ' ', $botsubscription_checkout_classes ) ); ?>"
	data-botsubscription-checkout
	data-configured="<?php echo $configured ? 'true' : 'false'; ?>"
	aria-labelledby="<?php echo esc_attr( $instance_id ); ?>-title"
	<?php endif; ?>
>
	<div class="botsubscription-checkout__frame">
		<div class="botsubscription-checkout__heading">
			<a class="botsubscription-checkout__back" data-checkout-back rel="noreferrer" hidden>
				<span class="screen-reader-text"><?php esc_html_e( 'Back', 'botsubscription-checkout' ); ?></span>
			</a>
			<h2 id="<?php echo esc_attr( $instance_id ); ?>-title" class="botsubscription-checkout__title<?php echo $attributes['show_title'] ? '' : ' screen-reader-text'; ?>">
				<?php esc_html_e( 'Checkout', 'botsubscription-checkout' ); ?>
			</h2>
		</div>

		<div class="botsubscription-checkout__status" data-checkout-status role="status" aria-live="polite" aria-atomic="true">
			<?php if ( $configured ) : ?>
				<?php esc_html_e( 'Loading checkout…', 'botsubscription-checkout' ); ?>
			<?php else : ?>
				<?php esc_html_e( 'Checkout is not available because the site connection is incomplete.', 'botsubscription-checkout' ); ?>
			<?php endif; ?>
		</div>

		<div class="botsubscription-checkout__content" data-checkout-content></div>
	</div>
</section>
