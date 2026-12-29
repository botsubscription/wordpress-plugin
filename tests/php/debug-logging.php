<?php

declare(strict_types=1);

use BotSubscription\Checkout\Support\Logger;
use BotSubscription\Checkout\Support\Redactor;
use BotSubscription\Checkout\Storage\OptionRepository;

require_once __DIR__ . '/bootstrap.php';
require_once dirname( __DIR__, 2 ) . '/includes/Storage/OptionRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Support/Logger.php';

define( 'WP_DEBUG', '1' === $argv[1] );
define( 'WP_DEBUG_LOG', '1' === $argv[2] ? 'custom.log' : false );

$logger = new Logger( new OptionRepository(), new Redactor() );
$logger->debug( 'test' );

function get_option(): array {
	global $argv;
	return array( 'debug_enabled' => '1' === $argv[3] );
}

function sanitize_key( string $key ): string {
	return $key;
}

function wp_json_encode( array $value, int $flags ): string {
	return json_encode( $value, $flags | JSON_THROW_ON_ERROR );
}
