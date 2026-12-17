<?php

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

global $wpdb;

$operation      = (string) ( $args[0] ?? '' );
$version_option = 'botsubscription_checkout_schema_version';
$attempts_table = $wpdb->prefix . 'botsubscription_checkout_attempts';
$sessions_table = $wpdb->prefix . 'botsubscription_checkout_customer_sessions';

if ( 'prepare' === $operation ) {
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE request_type = %s', $attempts_table, 'balance' ) );
	$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $attempts_table ) );

	if ( $count <= 0 ) {
		fwrite( STDERR, "Failed: upgrade fixture has no operational records.\n" );
		exit( 1 );
	}

	$snapshot = $wpdb->get_row( $wpdb->prepare( 'SELECT attempt_id, request_fingerprint, plan_id FROM %i WHERE request_fingerprint IS NOT NULL LIMIT 1', $attempts_table ), ARRAY_A );
	if ( ! is_array( $snapshot ) ) {
		fwrite( STDERR, "Failed: upgrade fixture has no fingerprinted attempt.\n" );
		exit( 1 );
	}
	update_option(
		'botsubscription_checkout_upgrade_fixture',
		array(
			'count'  => $count,
			'record' => $snapshot,
		),
		false
	);
	$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN request_type, DROP COLUMN replaces_attempt_id', $attempts_table ) );
	$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY COLUMN plan_id varchar(191) NOT NULL', $attempts_table ) );
	update_option( $version_option, '4', false );
	fwrite( STDOUT, "Upgrade migration prepared.\n" );
	exit( 0 );
}

if ( 'verify' === $operation ) {
	$count   = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $attempts_table ) );
	$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $attempts_table ) );
	$fixture = get_option( 'botsubscription_checkout_upgrade_fixture' );
	$record  = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE attempt_id = %s', $attempts_table, $fixture['record']['attempt_id'] ?? '' ), ARRAY_A );

	if ( ! is_plugin_active( 'botsubscription-checkout/botsubscription-checkout.php' )
		|| '6' !== get_option( $version_option )
		|| $count <= 0
		|| (int) ( $fixture['count'] ?? 0 ) !== $count
		|| ! in_array( 'request_payload', $columns, true )
		|| ! in_array( 'request_fingerprint', $columns, true )
		|| ! in_array( 'request_type', $columns, true )
		|| ! in_array( 'replaces_attempt_id', $columns, true )
		|| 0 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE request_type <> %s', $attempts_table, 'plan' ) )
		|| ! is_array( $record )
		|| $record['request_fingerprint'] !== $fixture['record']['request_fingerprint']
		|| $record['plan_id'] !== $fixture['record']['plan_id']
		|| ! in_array( 'customer_hash', $columns, true )
		|| $sessions_table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $sessions_table ) ) )
	) {
		fwrite( STDERR, "Failed: activation migration did not preserve operational data.\n" );
		exit( 1 );
	}

	$repository                 = new \BotSubscription\Checkout\Storage\AttemptRepository();
	$balance                    = $record;
	$balance['attempt_id']      = wp_generate_uuid4();
	$balance['idempotency_key'] = wp_generate_uuid4();
	$balance['request_type']    = 'balance';
	$balance['plan_id']         = null;
	$balance['poll_count']      = 17;
	$balance['last_error_code'] = 'SYNTHETIC_BALANCE_ERROR';
	$repository->create( array_reverse( $balance, true ) );
	$stored = $repository->find( $balance['attempt_id'] );
	if ( ! is_array( $stored ) || null !== $stored['plan_id'] || 'balance' !== $stored['request_type'] || 17 !== (int) $stored['poll_count'] || 'SYNTHETIC_BALANCE_ERROR' !== $stored['last_error_code'] ) {
		fwrite( STDERR, "Failed: balance attempts require a real NULL plan and order-independent field formats.\n" );
		exit( 1 );
	}
	foreach ( array( null, '', 'other' ) as $invalid_type ) {
		$invalid                    = $balance;
		$invalid['attempt_id']      = wp_generate_uuid4();
		$invalid['idempotency_key'] = wp_generate_uuid4();
		$invalid['request_type']    = $invalid_type;
		$rejected                   = false;
		try {
			$repository->create( $invalid );
		} catch ( RuntimeException $exception ) {
			$rejected = true;
		}
		if ( ! $rejected || null !== $repository->find( $invalid['attempt_id'] ) ) {
			fwrite( STDERR, "Failed: unknown request types must be rejected before storage.\n" );
			exit( 1 );
		}
	}
	delete_option( 'botsubscription_checkout_upgrade_fixture' );

	fwrite( STDOUT, "Activation migration preserved operational data.\n" );
	exit( 0 );
}

fwrite( STDERR, "Failed: unknown upgrade operation.\n" );
exit( 1 );
