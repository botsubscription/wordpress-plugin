<?php

declare(strict_types=1);

namespace BotSubscription\Checkout;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Compatibility {
	public const MINIMUM_PHP       = '8.2.0';
	public const MINIMUM_WORDPRESS = '6.5';

	public function is_compatible(): bool {
		global $wp_version;

		return version_compare( PHP_VERSION, self::MINIMUM_PHP, '>=' )
			&& version_compare( (string) $wp_version, self::MINIMUM_WORDPRESS, '>=' );
	}

	public function register_notice(): void {
		add_action( 'admin_notices', array( $this, 'render_notice' ) );
	}

	public function render_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$message = sprintf(
			/* translators: 1: minimum WordPress version, 2: minimum PHP version. */
			esc_html__( 'BotSubscription requires WordPress %1$s or newer and PHP %2$s or newer.', 'botsubscription-checkout' ),
			esc_html( self::MINIMUM_WORDPRESS ),
			esc_html( self::MINIMUM_PHP )
		);

		printf( '<div class="notice notice-error"><p>%s</p></div>', $message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
