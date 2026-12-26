<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Lifecycle;

use BotSubscription\Checkout\Config\PluginConfiguration;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Deactivator {
	public static function deactivate(): void {
		// Webhook and expiry jobs carry record IDs, which wp_clear_scheduled_hook() would need to match.
		wp_unschedule_hook( PluginConfiguration::CLEANUP_HOOK );
		wp_unschedule_hook( PluginConfiguration::RECONCILIATION_HOOK );
		wp_unschedule_hook( PluginConfiguration::REPAIR_WEBHOOK_HOOK );
		wp_unschedule_hook( PluginConfiguration::PROCESS_WEBHOOK_HOOK );
		wp_unschedule_hook( PluginConfiguration::EXPIRE_REQUEST_HOOK );
	}
}
