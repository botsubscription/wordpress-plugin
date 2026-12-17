<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once dirname( __DIR__, 2 ) . '/includes/Admin/ScheduleReadiness.php';

use BotSubscription\Checkout\Admin\ScheduleReadiness;

$now   = 1800000000;
$cases = array(
	array( false, 3600, 'missing' ),
	array( 0, 3600, 'missing' ),
	array( -1, 3600, 'missing' ),
	array( $now + 60, 3600, 'scheduled' ),
	array( $now, 3600, 'scheduled' ),
	array( $now - 3600, 3600, 'scheduled' ),
	array( $now - 3601, 3600, 'overdue' ),
	array( $now - 3601, 86400, 'scheduled' ),
	array( $now - 86401, 86400, 'overdue' ),
	array( $now - 1, -1, 'overdue' ),
);

foreach ( $cases as $case ) {
	if ( ScheduleReadiness::status( $case[0], $now, $case[1] ) !== $case[2] ) {
		throw new RuntimeException( 'Scheduled task readiness did not preserve missing, grace-period, and overdue boundaries.' );
	}
}

echo "Admin schedule readiness checks passed.\n";
