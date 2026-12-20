<?php
/**
 * Plugin Name: BotSubscription
 * Plugin URI: https://github.com/botsubscription/wordpress-plugin
 * Description: Connect WordPress to BotSubscription, with native checkout as the first module.
 * Version: 0.7.1
 * Requires at least: 6.5
 * Requires PHP: 8.2
 * Author: BotSubscription
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: botsubscription-checkout
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BOTSUBSCRIPTION_CHECKOUT_VERSION', '0.7.1' );
define( 'BOTSUBSCRIPTION_CHECKOUT_FILE', __FILE__ );
define( 'BOTSUBSCRIPTION_CHECKOUT_DIR', plugin_dir_path( __FILE__ ) );
define( 'BOTSUBSCRIPTION_CHECKOUT_URL', plugin_dir_url( __FILE__ ) );

require_once BOTSUBSCRIPTION_CHECKOUT_DIR . 'includes/Autoloader.php';

BotSubscription\Checkout\Autoloader::register();

register_activation_hook(
	__FILE__,
	array( BotSubscription\Checkout\Lifecycle\Activator::class, 'activate' )
);

register_deactivation_hook(
	__FILE__,
	array( BotSubscription\Checkout\Lifecycle\Deactivator::class, 'deactivate' )
);

add_action(
	'plugins_loaded',
	static function (): void {
		$compatibility = new BotSubscription\Checkout\Compatibility();

		if ( ! $compatibility->is_compatible() ) {
			$compatibility->register_notice();
			return;
		}

		$plugin = new BotSubscription\Checkout\Plugin();
		$plugin->register();
	}
);
