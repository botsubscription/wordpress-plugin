<?php

declare(strict_types=1);

namespace BotSubscription\Checkout\Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PluginConfiguration {
	public const REST_NAMESPACE              = 'botsubscription-checkout/v1';
	public const ADMIN_CAPABILITY            = 'manage_botsubscription_checkout';
	public const SETTINGS_OPTION             = 'botsubscription_checkout_settings';
	public const API_DIAGNOSTICS_OPTION      = 'botsubscription_checkout_api_diagnostics';
	public const SCHEMA_VERSION_OPTION       = 'botsubscription_checkout_schema_version';
	public const SCHEMA_VERSION              = '7';
	public const SCHEMA_RETRY_TRANSIENT      = 'botsubscription_checkout_schema_retry';
	public const CLEANUP_HOOK                = 'botsubscription_checkout_cleanup';
	public const RECONCILIATION_HOOK         = 'botsubscription_checkout_reconcile';
	public const PROCESS_WEBHOOK_HOOK        = 'botsubscription_checkout_process_webhook';
	public const REPAIR_WEBHOOK_HOOK         = 'botsubscription_checkout_repair_webhook';
	public const EXPIRE_REQUEST_HOOK         = 'botsubscription_checkout_expire_request_payload';
	public const ATTEMPT_RETENTION_DAYS      = 7;
	public const WEBHOOK_RETENTION_DAYS      = 14;
	public const MAX_RESPONSE_BYTES          = 1048576;
	public const MAX_PUBLIC_REQUEST_BYTES    = 16384;
	public const MAX_AUTH_REQUEST_BYTES      = 1024;
	public const MAX_DIAGNOSTIC_BODY_BYTES   = 4096;
	public const MAX_DIAGNOSTIC_ENTRIES      = 12;
	public const MAX_REPORT_CONSOLE_BYTES    = 1048576;
	public const API_TIMEOUT_SECONDS         = 15;
	public const WEBHOOK_MAX_AGE_SECONDS     = 345600;
	public const PUBLIC_ATTEMPT_LIMIT        = 10;
	public const PUBLIC_ATTEMPT_WINDOW       = 600;
	public const AUTH_INIT_LIMIT             = 5;
	public const AUTH_EXCHANGE_LIMIT         = 10;
	public const AUTH_RATE_WINDOW            = 60;
	public const REQUEST_PAYLOAD_TTL_SECONDS = 540;
	public const WEBHOOK_REPAIR_INTERVAL     = 900;

	public const COMPLETED_RECOVERY_TTL_SECONDS      = 180;
	public const COMPLETED_RECOVERY_TRANSIENT_PREFIX = 'botsubscription_checkout_completed_recovery_';
}
