<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Lifecycle;

use BotSubscription\Checkout\Compatibility;
use BotSubscription\Checkout\Config\PluginConfiguration;
use BotSubscription\Checkout\Storage\OptionRepository;
use BotSubscription\Checkout\Storage\Schema;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Activator {
	public static function activate( bool $network_wide = false ): void {
		$compatibility = new Compatibility();

		if ( ! $compatibility->is_compatible() ) {
			deactivate_plugins( plugin_basename( BOTSUBSCRIPTION_CHECKOUT_FILE ) );
			wp_die(
				esc_html__( 'BotSubscription cannot be activated because this site does not meet its WordPress or PHP requirements.', 'botsubscription' ),
				esc_html__( 'Plugin activation failed', 'botsubscription' ),
				array( 'back_link' => true )
			);
		}

		if ( $network_wide && is_multisite() ) {
			deactivate_plugins( plugin_basename( BOTSUBSCRIPTION_CHECKOUT_FILE ) );
			wp_die(
				esc_html__( 'Network activation is not supported. Activate BotSubscription separately on each site.', 'botsubscription' ),
				esc_html__( 'Plugin activation failed', 'botsubscription' ),
				array( 'back_link' => true )
			);
		}

		( new OptionRepository() )->initialize();

		try {
			Schema::migrate();
		} catch ( RuntimeException ) {
			deactivate_plugins( plugin_basename( BOTSUBSCRIPTION_CHECKOUT_FILE ) );
			wp_die(
				esc_html__( 'BotSubscription could not create its database tables. Ask your host to check that WordPress can create and change tables, then activate the plugin again.', 'botsubscription' ),
				esc_html__( 'Plugin activation failed', 'botsubscription' ),
				array( 'back_link' => true )
			);
		}

		self::add_capability();
		self::schedule_events();
	}

	private static function add_capability(): void {
		$role = get_role( 'administrator' );

		if ( null !== $role ) {
			$role->add_cap( PluginConfiguration::ADMIN_CAPABILITY );
		}
	}

	private static function schedule_events(): void {
		if ( ! wp_next_scheduled( PluginConfiguration::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', PluginConfiguration::CLEANUP_HOOK );
		}

		if ( ! wp_next_scheduled( PluginConfiguration::RECONCILIATION_HOOK ) ) {
			wp_schedule_event( time() + ( 15 * MINUTE_IN_SECONDS ), 'hourly', PluginConfiguration::RECONCILIATION_HOOK );
		}
	}
}
