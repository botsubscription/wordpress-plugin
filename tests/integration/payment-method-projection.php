<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

use BotSubscription\Checkout\Checkout\PaymentMethodService;

$projection_fixture = array(
	'payment_method_id'   => 'a0000000-0000-4000-8000-000000000011',
	'merchant_account_id' => 'b0000000-0000-4000-8000-000000000011',
	'metadata'            => array(
		'brand'           => 'visa',
		'last4'           => '4242',
		'exp_month'       => 12,
		'exp_year'        => 2020,
		'paypal_payer_id' => 'synthetic-private-payer',
		'external_id'     => 'synthetic-private-token',
	),
);
$projection         = PaymentMethodService::project( $projection_fixture );
$assert( 12 === $projection['exp_month'] && 2020 === $projection['exp_year'], 'saved method expiry is projected as bounded display integers' );
$assert( 'Visa •••• 4242' === $projection['label'], 'card brands start with a capital letter' );
$assert( $projection['usable'], 'past card expiry does not override authoritative charge usability' );
$assert( array( 'id', 'merchant_account_id', 'label', 'exp_month', 'exp_year', 'usable' ) === array_keys( $projection ), 'saved method projection exposes no provider tokens or payer identifiers' );

foreach ( array( array( 0, 2030 ), array( 13, 2030 ), array( 1, 999 ), array( 1, 10000 ), array( '12', 2030 ), array( 12, '2030' ), array( 12.0, 2030 ), array( true, 2030 ), array( 12, null ), array( null, 2030 ) ) as $invalid_expiry ) {
	$invalid_fixture                          = $projection_fixture;
	$invalid_fixture['metadata']['exp_month'] = $invalid_expiry[0];
	$invalid_fixture['metadata']['exp_year']  = $invalid_expiry[1];
	$projection                               = PaymentMethodService::project( $invalid_fixture );
	$assert( null === $projection['exp_month'] && null === $projection['exp_year'], 'invalid or incomplete expiry is omitted without inventing a date' );
	$assert( $projection['usable'], 'malformed display expiry does not invent a payment restriction' );
}

foreach ( array( 'deactivated_at', 'provisional_hold_at' ) as $lifecycle_field ) {
	$inactive_fixture                                 = $projection_fixture;
	$inactive_fixture['metadata'][ $lifecycle_field ] = 1700000000000;
	$projection                                       = PaymentMethodService::project( $inactive_fixture );
	$assert( ! $projection['usable'] && ! array_key_exists( $lifecycle_field, $projection ), 'saved method lifecycle restrictions remain private and prevent charging' );
}

unset( $projection_fixture, $projection, $invalid_expiry, $invalid_fixture, $lifecycle_field, $inactive_fixture );
