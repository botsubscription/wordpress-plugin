#!/usr/bin/env bash

set -euo pipefail

root_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
run_id=$$
network="botsubscription-checkout-test-${run_id}"
container_db="botsubscription-checkout-db-${run_id}"
container_wp="botsubscription-checkout-wp-${run_id}"
port=${BOTSUBSCRIPTION_TEST_PORT:-18080}
tmp_dir=$(mktemp -d "${root_dir}/tests/.tmp-XXXXXXXX")
wordpress_image=${BOTSUBSCRIPTION_WP_IMAGE:-wordpress:6.5-php8.2-apache}
wordpress_cli_image=${BOTSUBSCRIPTION_WP_CLI_IMAGE:-wordpress:cli-php8.2}
mariadb_image=${BOTSUBSCRIPTION_DB_IMAGE:-mariadb:10.11}
release_zip=${BOTSUBSCRIPTION_RELEASE_ZIP:-}
test_path=/tests/integration

cleanup() {
	local result=$?
	if (( result != 0 )) && [[ -s "${tmp_dir}/wp-cli.log" ]]; then
		tail -n 40 "${tmp_dir}/wp-cli.log" >&2
	fi
	docker rm -f "${container_wp}" "${container_db}" >/dev/null 2>&1 || true
	docker network rm "${network}" >/dev/null 2>&1 || true
	rm -rf "${tmp_dir}"
}

# WP-CLI prints PHP notices to stderr, which the final check reads.
wp_cli() {
	docker run --rm --user 33:33 --volumes-from "${container_wp}" --network "${network}" \
		-e WORDPRESS_DEBUG=1 \
		-e WORDPRESS_DB_HOST="${container_db}" \
		-e WORDPRESS_DB_USER=wordpress \
		-e WORDPRESS_DB_PASSWORD \
		-e WORDPRESS_DB_NAME=wordpress \
		-e WORDPRESS_CONFIG_EXTRA="define('WP_ENVIRONMENT_TYPE', 'development'); ${network_config:-}" \
		"${wordpress_cli_image}" wp "$@" 2>>"${tmp_dir}/wp-cli.log"
}

trap cleanup EXIT
db_password=$(openssl rand -hex 24)
export WORDPRESS_DB_PASSWORD="${db_password}"
export MARIADB_PASSWORD="${db_password}"

docker network create "${network}" >/dev/null
docker run -d --name "${container_db}" --network "${network}" \
	-e MARIADB_DATABASE=wordpress \
	-e MARIADB_USER=wordpress \
	-e MARIADB_PASSWORD \
	-e MARIADB_RANDOM_ROOT_PASSWORD=1 \
	"${mariadb_image}" >/dev/null

for attempt in $(seq 1 60); do
	if docker exec "${container_db}" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
		break
	fi
	sleep 1
done

docker exec "${container_db}" healthcheck.sh --connect --innodb_initialized >/dev/null

wordpress_mounts=(
	-v "${root_dir}/tests/integration:/tests/integration:ro"
	-v "${root_dir}/tests/fixtures:/tests/fixtures:ro"
)

if [[ -n "${release_zip}" ]]; then
	if [[ ! -f "${release_zip}" ]]; then
		printf 'Release ZIP not found: %s\n' "${release_zip}" >&2
		exit 1
	fi

	cp "${release_zip}" "${tmp_dir}/plugin.zip"
	chmod 0644 "${tmp_dir}/plugin.zip"
	wordpress_mounts+=( -v "${tmp_dir}/plugin.zip:/release/plugin.zip:ro" )
else
	# Keep the checkout and its local configuration outside the web root.
	mkdir -m 0755 "${tmp_dir}/plugin"
	(
		cd "${root_dir}"
		find assets blocks includes templates -type f \
			\( -name '*.php' -o -name '*.css' -o -name '*.js' -o -name '*.svg' -o -name block.json \) \
			-exec cp --parents -t "${tmp_dir}/plugin/" -- {} +
		cp botsubscription.php uninstall.php "${tmp_dir}/plugin/"
		chmod -R a+rX "${tmp_dir}/plugin"
	)
	wordpress_mounts+=( -v "${tmp_dir}/plugin:/var/www/html/wp-content/plugins/botsubscription:ro" )
fi

docker run -d --name "${container_wp}" --network "${network}" -p "127.0.0.1:${port}:80" \
	-e WORDPRESS_DEBUG=1 \
	-e WORDPRESS_DB_HOST="${container_db}" \
	-e WORDPRESS_DB_USER=wordpress \
	-e WORDPRESS_DB_PASSWORD \
	-e WORDPRESS_DB_NAME=wordpress \
	-e WORDPRESS_CONFIG_EXTRA="define('WP_ENVIRONMENT_TYPE', 'development'); define('BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN', 'http://127.0.0.1:8000');" \
	"${wordpress_mounts[@]}" \
	"${wordpress_image}" >/dev/null

for attempt in $(seq 1 60); do
	if docker exec "${container_wp}" test -f /var/www/html/wp-config.php &&
		curl --silent --fail --max-time 2 --output /dev/null "http://127.0.0.1:${port}/wp-includes/js/jquery/jquery.min.js"; then
		break
	fi
	if (( attempt == 60 )); then
		printf '%s\n' 'WordPress did not become ready on the test port.' >&2
		exit 1
	fi
	sleep 1
done

admin_password=$(openssl rand -hex 24)
wp_cli core install \
	--url="http://127.0.0.1:${port}" \
	--title='BotSubscription Checkout Test' \
	--admin_user=admin \
	--admin_password="${admin_password}" \
	--admin_email=admin@example.invalid \
	--skip-email

# A deliberate notice proves that both logs would reveal one before the plugin is activated.
cli_notice='(fatal error|parse error|warning|notice|deprecated): .* in /.* on line [0-9]+'
web_notice='PHP (warning|notice|deprecated)'
wp_cli eval '_doing_it_wrong( "notice-probe", "notice-probe", "1.0" );'
rg -qi "${cli_notice}" "${tmp_dir}/wp-cli.log"
: >"${tmp_dir}/wp-cli.log"
docker exec "${container_wp}" sh -c \
	'echo "<?php require __DIR__ . \"/wp-load.php\"; _doing_it_wrong( \"notice-probe\", \"notice-probe\", \"1.0\" );" >/var/www/html/notice-probe.php'
curl --silent --output /dev/null "http://127.0.0.1:${port}/notice-probe.php"
docker exec "${container_wp}" rm /var/www/html/notice-probe.php
docker logs "${container_wp}" >"${tmp_dir}/probe.log" 2>&1
rg -qi "${web_notice}.*notice-probe" "${tmp_dir}/probe.log"

if [[ -n "${release_zip}" ]]; then
	wp_cli plugin install /release/plugin.zip --activate
else
	wp_cli plugin activate botsubscription
fi

test "$(wp_cli eval 'echo WP_DEBUG ? "on" : "off";')" = 'on'
wp_cli eval-file "${test_path}/foundation.php"
wp_cli eval-file "${test_path}/schema-flow.php"
wp_cli eval-file "${test_path}/website-flow.php"
wp_cli eval-file "${test_path}/local-api-flow.php"

status=$(curl --silent \
	--dump-header "${tmp_dir}/bootstrap.headers" \
	--output "${tmp_dir}/bootstrap.json" \
	--write-out '%{http_code}' \
	"http://127.0.0.1:${port}/?rest_route=/botsubscription-checkout/v1/bootstrap")

test "${status}" = '503'
jq -e '.code == "botsubscription_checkout_configuration_required"' "${tmp_dir}/bootstrap.json" >/dev/null
rg -qi '^cache-control:.*no-store' "${tmp_dir}/bootstrap.headers"
rg -qi '^x-content-type-options:[[:space:]]*nosniff' "${tmp_dir}/bootstrap.headers"

site_origin="http://127.0.0.1:${port}"
unrelated_id=$(wp_cli post create --post_type=page --post_status=publish --post_title=News --porcelain)
check_unrelated_page() {
	local query
	for query in 'botsubscription_attempt=40000000-0000-4000-8000-000000000001&botsubscription_result=success' 'botsubscription_method_return=success'; do
		test "$(curl --silent --dump-header "${tmp_dir}/unrelated.headers" --output /dev/null --write-out '%{http_code}' \
			"${site_origin}/?page_id=${unrelated_id}&${query}&token=example")" = '200'
		if rg -qi '^referrer-policy: no-referrer\s*$' "${tmp_dir}/unrelated.headers"; then exit 1; fi
	done
}
check_unrelated_page
checkout_rest="${site_origin}/?rest_route=/botsubscription-checkout/v1"
check_browser_response() {
	local expected=$1
	shift
	local actual
	actual=$(curl --silent --show-error --dump-header "${tmp_dir}/read.headers" \
		--output "${tmp_dir}/read.json" --write-out '%{http_code}' "$@")
	test "${actual}" = "${expected}"
	if rg -qi '^access-control-' "${tmp_dir}/read.headers"; then exit 1; fi
}

for route in bootstrap auth/context attempts/40000000-0000-4000-8000-000000000001; do
	for header in 'Origin: https://other.example.org' 'Origin: null' 'Sec-Fetch-Site: same-site' 'Referer: https://other.example.org/page'; do
		check_browser_response 403 -H "${header}" "${checkout_rest}/${route}"
		jq -e '.code == "botsubscription_checkout_origin_check_failed" and (.data | has("csrf_token") | not)' "${tmp_dir}/read.json" >/dev/null
	done
	check_browser_response 200 -X OPTIONS -H 'Origin: https://other.example.org' "${checkout_rest}/${route}"
	check_browser_response 400 "${checkout_rest}/${route}&_jsonp=cb"
	jq -e '.code == "rest_callback_disabled"' "${tmp_dir}/read.json" >/dev/null
done
curl --silent --fail -H 'Origin: https://other.example.org' --dump-header "${tmp_dir}/core.headers" \
	--output /dev/null "${site_origin}/?rest_route=/wp/v2/types"
rg -qi '^access-control-allow-origin: https://other.example.org' "${tmp_dir}/core.headers"

wp_cli eval-file "${test_path}/admin-flow.php" reset
wp_cli eval-file "${test_path}/admin-flow.php" verify_proof_routing
wp_cli --quiet eval-file "${test_path}/admin-flow.php" save_invalid
wp_cli eval-file "${test_path}/admin-flow.php" verify_invalid
wp_cli --quiet eval-file "${test_path}/admin-flow.php" save_scoped
wp_cli eval-file "${test_path}/admin-flow.php" verify_scoped_rejected
wp_cli --quiet eval-file "${test_path}/admin-flow.php" save_local_connection
wp_cli eval-file "${test_path}/admin-flow.php" verify_local_connection
wp_cli eval-file "${test_path}/admin-flow.php" reset
wp_cli --quiet eval-file "${test_path}/admin-flow.php" save_connection_webhook_failed
wp_cli eval-file "${test_path}/admin-flow.php" verify_auto_webhook_failure
wp_cli eval-file "${test_path}/admin-flow.php" reset
wp_cli --quiet eval-file "${test_path}/admin-flow.php" save_connection
wp_cli eval-file "${test_path}/admin-flow.php" verify_saved
wp_cli eval-file "${test_path}/admin-flow.php" verify_invalid_origin
check_browser_response 200 -H "Origin: ${site_origin}" -H 'Sec-Fetch-Site: same-origin' "${checkout_rest}/auth/context"
jq -e '.data.csrf_token | length > 0' "${tmp_dir}/read.json" >/dev/null
check_browser_response 200 "${checkout_rest}/auth/context"
jq -e '.data.csrf_token | length > 0' "${tmp_dir}/read.json" >/dev/null
wp_cli eval-file "${test_path}/admin-flow.php" verify_login_discovery_invalid
wp_cli eval-file "${test_path}/admin-flow.php" verify_login_discovery_unavailable
wp_cli --quiet eval-file "${test_path}/admin-flow.php" attempt_replace
wp_cli eval-file "${test_path}/admin-flow.php" verify_credentials_locked
wp_cli --quiet eval-file "${test_path}/admin-flow.php" check_forbidden
wp_cli eval-file "${test_path}/admin-flow.php" verify_forbidden
wp_cli --quiet eval-file "${test_path}/admin-flow.php" check_timeout
wp_cli eval-file "${test_path}/admin-flow.php" verify_timeout
wp_cli --quiet eval-file "${test_path}/admin-flow.php" check
wp_cli --quiet eval-file "${test_path}/admin-flow.php" submit_report_unconfirmed
wp_cli eval-file "${test_path}/admin-flow.php" verify_report_not_submitted
wp_cli --quiet eval-file "${test_path}/admin-flow.php" submit_report_failed
wp_cli eval-file "${test_path}/admin-flow.php" verify_report_failed
wp_cli --quiet eval-file "${test_path}/admin-flow.php" submit_report_minimal
wp_cli eval-file "${test_path}/admin-flow.php" verify_minimal_report_response
wp_cli --quiet eval-file "${test_path}/admin-flow.php" submit_report
wp_cli eval-file "${test_path}/admin-flow.php" verify_report_submitted
wp_cli --quiet eval-file "${test_path}/admin-flow.php" create_page
wp_cli --quiet eval-file "${test_path}/admin-flow.php" change_project
wp_cli eval-file "${test_path}/admin-flow.php" verify_registered
wp_cli --quiet eval-file "${test_path}/admin-flow.php" remove_credentials_with_webhook
wp_cli eval-file "${test_path}/admin-flow.php" verify_credential_removal_blocked
wp_cli --quiet eval-file "${test_path}/admin-flow.php" test_webhook
wp_cli --quiet eval-file "${test_path}/admin-flow.php" unregister_webhook
wp_cli eval-file "${test_path}/admin-flow.php" verify_removed
wp_cli --quiet eval-file "${test_path}/admin-flow.php" register_webhook
wp_cli eval-file "${test_path}/admin-flow.php" verify_registered
wp_cli --quiet eval-file "${test_path}/admin-flow.php" unregister_webhook
wp_cli eval-file "${test_path}/admin-flow.php" verify_removed
wp_cli --quiet eval-file "${test_path}/admin-flow.php" reconcile
wp_cli eval-file "${test_path}/admin-flow.php" verify_reconcile_scheduled
wp_cli eval-file "${test_path}/rendering-flow.php"
wp_cli eval 'query_posts( array( "page_id" => get_option( "botsubscription_checkout_settings" )["checkout_page_id"] ) ); the_post(); get_the_excerpt(); if ( 1 !== substr_count( apply_filters( "the_content", get_the_content() ), "data-botsubscription-checkout" ) ) { WP_CLI::error( "Excerpt consumed automatic checkout." ); }'
wp_cli eval-file "${test_path}/synced-pattern.php"
wp_cli --quiet eval-file "${test_path}/admin-flow.php" prepare_design
wp_cli --quiet eval-file "${test_path}/admin-flow.php" prepare_design
wp_cli eval-file "${test_path}/admin-flow.php" verify_design_prepared

block_page_id=$(wp_cli eval 'echo (int) get_option("botsubscription_checkout_settings")["checkout_page_id"];')
wp_cli post update "${unrelated_id}" --post_title="${block_page_id}"
check_unrelated_page
return_url="http://127.0.0.1:${port}/?page_id=${block_page_id}&botsubscription_attempt=40000000-0000-4000-8000-000000000001&botsubscription_result=success"
return_status=$(curl --silent --dump-header "${tmp_dir}/return.headers" --output /dev/null --write-out '%{http_code}' "${return_url}&token=example&PayerID=buyer")
test "${return_status}" = '303'
rg -qi '^referrer-policy: no-referrer' "${tmp_dir}/return.headers"
rg -qi '^location: .*botsubscription_attempt=40000000-0000-4000-8000-000000000001&botsubscription_result=success' "${tmp_dir}/return.headers"
if rg -qi '^location: .*(token=|payerid=)' "${tmp_dir}/return.headers"; then exit 1; fi
test "$(curl --silent --output /dev/null --write-out '%{http_code}' "${return_url}")" = '200'
for malformed in "${return_url}%20" "${return_url/40000000/4000000x}"; do
	test "$(curl --silent --output /dev/null --write-out '%{http_code}' "${malformed}&token=example")" = '200'
done

check_method_return() {
	local clean="$1bs_page=payment-methods&botsubscription_method_return=success"
	local result
	result=$(curl --silent --show-error --output /dev/null --write-out '%{http_code} %{redirect_url}' "${clean}&token=extra%26value")
	test "${result}" = "303 ${clean}"
	test "$(curl --silent --output /dev/null --write-out '%{http_code}' "${clean}")" = '200'
}

check_method_return "${site_origin}/?page_id=${block_page_id}&"
wp_cli rewrite structure '/index.php/%postname%/'
pretty_page=$(wp_cli eval 'echo get_permalink( (int) get_option("botsubscription_checkout_settings")["checkout_page_id"] );')
check_method_return "${pretty_page}?"
wp_cli option update permalink_structure ''

shortcode_page_id=$(wp_cli option get botsubscription_checkout_test_shortcode_page_id)
styled_page_id=$(wp_cli option get botsubscription_checkout_test_styled_page_id)
block_status=$(curl --silent --output "${tmp_dir}/block-page.html" --write-out '%{http_code}' "http://127.0.0.1:${port}/?page_id=${block_page_id}")
shortcode_status=$(curl --silent --output "${tmp_dir}/shortcode-page.html" --write-out '%{http_code}' "http://127.0.0.1:${port}/?page_id=${shortcode_page_id}")
styled_status=$(curl --silent --output "${tmp_dir}/styled-page.html" --write-out '%{http_code}' "http://127.0.0.1:${port}/?page_id=${styled_page_id}")
curl --silent --output "${tmp_dir}/home-page.html" "http://127.0.0.1:${port}/"

test "${block_status}" = '200'
test "${shortcode_status}" = '200'
test "${styled_status}" = '200'
rg -q 'data-botsubscription-checkout' "${tmp_dir}/block-page.html"
rg -q 'Selected checkout page content' "${tmp_dir}/block-page.html"
rg -q 'assets/js/checkout.js' "${tmp_dir}/block-page.html"
rg -q 'assets/css/checkout.css' "${tmp_dir}/block-page.html"
rg -q 'botsubscription-checkout--compact' "${tmp_dir}/shortcode-page.html"
rg -q 'botsubscription-checkout__title screen-reader-text' "${tmp_dir}/shortcode-page.html"
! rg -q 'BotSubscription checkout' "${tmp_dir}/shortcode-page.html"
rg -q 'wp-block-botsubscription-checkout' "${tmp_dir}/styled-page.html"
rg -q 'designer-checkout' "${tmp_dir}/styled-page.html"
rg -q 'has-black-background-color' "${tmp_dir}/styled-page.html"
rg -q 'has-white-color' "${tmp_dir}/styled-page.html"
rg -q 'border-radius:23px' "${tmp_dir}/styled-page.html"
! rg -q 'assets/js/checkout.js' "${tmp_dir}/home-page.html"
! rg -q 'synthetic-project-api-key|40000000-0000-4000-8000-000000000001|Authorization' "${tmp_dir}/block-page.html" "${tmp_dir}/shortcode-page.html" "${tmp_dir}/styled-page.html"

wp_cli eval-file "${test_path}/checkout-flow.php"
wp_cli eval-file "${test_path}/webhook-flow.php"
wp_cli eval-file "${test_path}/failure-flow.php"
wp_cli eval-file "${test_path}/retention-flow.php"
wp_cli --quiet eval-file "${test_path}/admin-flow.php" remove_credentials_unconfirmed
wp_cli eval-file "${test_path}/admin-flow.php" verify_credential_removal_blocked
wp_cli --quiet eval-file "${test_path}/admin-flow.php" remove_credentials
wp_cli eval-file "${test_path}/admin-flow.php" verify_credentials_removed
wp_cli eval-file "${test_path}/uninstall-duplicate.php"

wp_cli plugin deactivate botsubscription
wp_cli eval-file "${test_path}/deactivation.php"
wp_cli eval-file "${test_path}/uninstall-preserve.php"

wp_cli eval-file "${test_path}/upgrade-flow.php" prepare
wp_cli plugin activate botsubscription
wp_cli eval-file "${test_path}/upgrade-flow.php" verify
wp_cli plugin deactivate botsubscription
wp_cli eval-file "${test_path}/uninstall-delete.php"

wp_cli core multisite-convert --base=/ --skip-config
export TEST_NETWORK="127.0.0.1:${port}"
network_config="define('MULTISITE', true); define('SUBDOMAIN_INSTALL', false); define('DOMAIN_CURRENT_SITE', '${TEST_NETWORK}'); define('PATH_CURRENT_SITE', '/'); define('SITE_ID_CURRENT_SITE', 1); define('BLOG_ID_CURRENT_SITE', 1);"
wp_cli site create --slug=store --email=admin@example.invalid
store_url=$(wp_cli site list --field=url | grep /store/)
wp_cli plugin activate botsubscription
# The WP-CLI activation command deactivates the local copy before calling WordPress.
if wp_cli eval 'activate_plugin( "botsubscription/botsubscription.php", "", true );'; then exit 1; fi
rg -q 'Network activation is not supported' "${tmp_dir}/wp-cli.log"
wp_cli eval 'if ( ! in_array( "botsubscription/botsubscription.php", get_option( "active_plugins" ), true ) || is_plugin_active_for_network( "botsubscription/botsubscription.php" ) || ! wp_next_scheduled( "botsubscription_checkout_reconcile" ) ) { WP_CLI::error( "Network activation changed per-site state." ); }'
wp_cli --url="${store_url}" plugin activate botsubscription
wp_cli --url="${store_url}" eval-file "${test_path}/multisite-sessions.php"
wp_cli --url="${store_url}" eval-file "${test_path}/admin-flow.php" verify_proof_routing
wp_cli --url="${store_url}" plugin deactivate botsubscription
wp_cli plugin deactivate botsubscription
wp_cli eval-file "${test_path}/uninstall-multisite.php"

docker logs "${container_wp}" 2>&1 | rg -v 'notice-probe' >"${tmp_dir}/wordpress.log"

if rg -i "fatal error|uncaught|parse error|wordpress database error|${web_notice}" "${tmp_dir}/wordpress.log"; then
	exit 1
fi

if rg -i "${cli_notice}" "${tmp_dir}/wp-cli.log"; then
	exit 1
fi

printf 'WordPress integration checks passed (%s).\n' "${wordpress_image}"
