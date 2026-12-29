#!/usr/bin/env bash

set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

node --check assets/js/checkout-state.js
node --check assets/js/checkout.js
node --check assets/js/admin.js
node --check blocks/checkout/editor.js
for test_file in tests/js/*.test.js; do
	node "$test_file"
done
php tests/php/run.php
check_debug_log() {
	local output
	output=$(php -d error_log= tests/php/debug-logging.php "$@" 2>&1)
	if [[ "$*" == "1 1 1" ]]; then
		grep -q '"category":"test"' <<<"$output"
	else
		test -z "$output"
	fi
}
check_debug_log 0 1 1
check_debug_log 1 0 1
check_debug_log 1 1 0
check_debug_log 1 1 1
php tests/php/admin-schedule-readiness.php
php tests/php/storefront-boundaries.php
php vendor/bin/phpcs --standard=phpcs.xml.dist
