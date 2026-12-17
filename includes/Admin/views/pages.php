<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<section class="bs-admin-card">
	<?php if ( isset( $links['checkout'] ) ) : ?>
		<?php $this->account_pages_form( $portal ); ?>
	<?php else : ?>
		<p><?php esc_html_e( 'Publish and select a checkout page before assigning account pages.', 'botsubscription-checkout' ); ?></p>
		<a class="button button-primary" href="<?php echo esc_url( self::url( 'checkout' ) ); ?>"><?php esc_html_e( 'Set up checkout', 'botsubscription-checkout' ); ?></a>
	<?php endif; ?>
</section>
