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
php tests/php/admin-schedule-readiness.php
php tests/php/storefront-boundaries.php
php vendor/bin/phpcs --standard=phpcs.xml.dist
