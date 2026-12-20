<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Support;

use BotSubscription\Checkout\Config\PluginConfiguration;
use Throwable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CheckoutTiming {
	private const PREFIX = 'botsubscription_checkout_timing_';

	private float $started;
	private float $last;
	private string $stage = 'session';

	/** @var array<string,int> */
	private array $durations = array();

	public function __construct() {
		$this->started              = floatval( $_SERVER['REQUEST_TIME_FLOAT'] ?? microtime( true ) );
		$this->last                 = microtime( true );
		$this->durations['startup'] = max( 0, (int) round( ( $this->last - $this->started ) * 1000 ) );
	}

	public function start( string $stage ): void {
		$now                             = microtime( true );
		$this->durations[ $this->stage ] = ( $this->durations[ $this->stage ] ?? 0 ) + max( 0, (int) round( ( $now - $this->last ) * 1000 ) );
		$this->stage                     = $stage;
		$this->last                      = $now;
	}

	public function finish( bool $balance, int $http_status ): void {
		try {
			$this->start( 'done' );
			// A separate non-autoloaded option per request prevents concurrent checkouts from overwriting one another.
			$name = self::PREFIX . sprintf( '%.6F', $this->last ) . '_' . wp_generate_uuid4();
			add_option(
				$name,
				array(
					'time'    => (int) $this->started,
					'balance' => $balance,
					'status'  => $http_status,
					'total'   => (int) round( ( $this->last - $this->started ) * 1000 ),
					'steps'   => $this->durations,
				),
				'',
				false
			);
			self::prune();
		} catch ( Throwable ) {
			// A diagnostics failure must never replace a payment response.
			return;
		}
	}

	/** @return string[] */
	private static function names(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The Options API cannot list timing keys added by concurrent requests.
		return $wpdb->get_col(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s ORDER BY option_name DESC',
				$wpdb->options,
				$wpdb->esc_like( self::PREFIX ) . '%'
			)
		);
	}

	public static function prune( bool $clear = false ): void {
		$cutoff = self::PREFIX . sprintf( '%.6F', time() - DAY_IN_SECONDS );
		foreach ( self::names() as $index => $name ) {
			if ( $clear || $index >= PluginConfiguration::MAX_DIAGNOSTIC_ENTRIES || $name < $cutoff ) {
				delete_option( $name );
			}
		}
	}

	/** @return list<array<string,mixed>> */
	public static function recent(): array {
		$rows   = array_map( 'get_option', array_slice( self::names(), 0, PluginConfiguration::MAX_DIAGNOSTIC_ENTRIES ) );
		$cutoff = time() - DAY_IN_SECONDS;
		return array_values( array_filter( $rows, static fn( $row ) => is_array( $row ) && ( $row['time'] ?? 0 ) > $cutoff ) );
	}
}
