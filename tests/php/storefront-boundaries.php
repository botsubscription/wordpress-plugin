<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once dirname( __DIR__, 2 ) . '/includes/Api/ApiResponse.php';
require_once dirname( __DIR__, 2 ) . '/includes/Checkout/CheckoutException.php';
require_once dirname( __DIR__, 2 ) . '/includes/Checkout/MerchantRequirements.php';
require_once dirname( __DIR__, 2 ) . '/includes/Checkout/StorefrontService.php';

use BotSubscription\Checkout\Api\ApiResponse;
use BotSubscription\Checkout\Checkout\CheckoutException;
use BotSubscription\Checkout\Checkout\MerchantRequirements;
use BotSubscription\Checkout\Checkout\StorefrontService;

$storefront = ( new ReflectionClass( StorefrontService::class ) )->newInstanceWithoutConstructor();
$extract    = new ReflectionMethod( StorefrontService::class, 'extract_merchant_accounts' );

function expect_catalog_error( callable $operation, string $code ): void {
	try {
		$operation();
	} catch ( CheckoutException $exception ) {
		if ( $code === $exception->error_code() ) {
			return;
		}
		throw $exception;
	}
	throw new RuntimeException( 'An invalid catalog boundary was accepted.' );
}

foreach ( array( '', 'invalid', str_repeat( 'A', 64 ) ) as $invalid_hash ) {
	expect_catalog_error( static fn() => $storefront->bootstrap( 'synthetic-customer-token', $invalid_hash ), 'CUSTOMER_CONTEXT_INVALID' );
}
expect_catalog_error( static fn() => $storefront->bootstrap( '', str_repeat( 'a', 64 ) ), 'CUSTOMER_CONTEXT_INVALID' );

$provider = array(
	'installed_merchant_accounts'    => array( array( 'provider' => 'stripe' ) ),
	'supports_saved_payment_methods' => true,
);
foreach ( array( null, 'true', 1, array() ) as $invalid_capability ) {
	foreach ( array( 'supports_standalone_setup', 'supports_saved_payment_methods' ) as $capability ) {
		$invalid                = $provider;
		$invalid[ $capability ] = $invalid_capability;
		expect_catalog_error(
			static fn() => $extract->invoke( $storefront, new ApiResponse( 200, 'synthetic-request', array( 'data' => array( 'stripe' => $invalid ) ) ) ),
			'INVALID_MERCHANT_ACCOUNTS_RESPONSE'
		);
	}
}

$legacy = $extract->invoke( $storefront, new ApiResponse( 200, 'synthetic-request', array( 'data' => array( 'stripe' => $provider ) ) ) );
if ( true !== $legacy[0]['supports_standalone_setup'] ) {
	throw new RuntimeException( 'The documented legacy capability fallback was lost.' );
}
$provider['supports_standalone_setup'] = false;
$explicit                              = $extract->invoke( $storefront, new ApiResponse( 200, 'synthetic-request', array( 'data' => array( 'stripe' => $provider ) ) ) );
if ( false !== $explicit[0]['supports_standalone_setup'] ) {
	throw new RuntimeException( 'An explicit standalone setup denial was bypassed.' );
}

foreach ( array( null, 'false', 0, array() ) as $invalid_flag ) {
	expect_catalog_error(
		static fn() => MerchantRequirements::project(
			array(
				'has_requirements' => $invalid_flag,
				'requirements'     => array( 'fields' => array() ),
			)
		),
		'REQUIREMENTS_UNAVAILABLE'
	);
}
$empty_requirements = array(
	'email_required'        => false,
	'settlement_currencies' => null,
);
if ( MerchantRequirements::project( array( 'has_requirements' => false ) ) !== $empty_requirements ) {
	throw new RuntimeException( 'An account with no requirements was rejected.' );
}

echo "Storefront boundary checks passed.\n";
