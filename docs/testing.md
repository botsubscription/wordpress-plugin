# Testing

Checkout recovery tests simulate a browser deadline and a late saved
result. They check a single creation, unchanged lookup fields, ownership,
CSRF, rate-limit backoff, teardown and timeout exhaustion. The WordPress
suite also checks that lookup makes no upstream payment call and that
Support shows the step durations without customer details.

The payment access cases exercise upstream revocation, login renewal,
blocked accounts, ambiguous payment denials and recovery after a denied
creation retry. HTTP checks cover checkout CORS and JSONP, core REST
headers, requests with no referrer and payment returns on plain and pretty
permalinks. The OAuth and Paddle checks parse the outer query and compare
the complete nested return URL.


## Website verification

The integration suite uses synthetic WordPress HTTP responses to check
project binding, approval, explicit domain replacement confirmation,
restricted-key replacement refusal, fresh operation keys after replacement
conflicts, pending replacement polling while a healthy prior domain remains
active, proof signing, unavailable reads, portal conflicts and the two
readiness flags. For sandbox acceptance use a disposable project and a public
HTTPS WordPress site. Check the owner notification, approval, proof retry,
explicit replacement confirmation and activation. Verify that replacing an
existing portal requires explicit confirmation with `settings:write` and that
a second owner approval is never sent by automatic polling. Check the proof
again after WordPress restarts. No purchase is required.

## Administration and plan availability

Open the BotSubscription sidebar menu and check each submenu on desktop
and mobile. Each screen should fill the content area, keep labels on the
center line of their fields and show a focus ring only when reached by
keyboard. System health, Connection and Support should open on a plain
status summary; codes, request IDs and endpoints belong under **Technical
details**. Support lists **Recent API errors** first, outside that disclosure,
so a failed checkout is visible without opening it. `admin-styling.test.js`
guards those rules structurally. Times use the site's date format, time format
and timezone; check them after changing **Settings → General**.
Save the coupon preference, save Data & privacy, then verify the checkout
preference and connection remain intact. Restore the original preference.
The WordPress suite also verifies section nonce isolation, expected connection
probes and the selected fields visible in Support.

Sign in as a buyer with an active paid membership and another available plan.
Verify that the active plan is listed last, marked Active, cannot be selected,
focused or clicked, and that only available plans have purchase controls. Cover expired access, gift grants, paused subscriptions,
multiple pages of results, unavailable membership reads and a fully owned
catalog in the account and browser suites.

## Checkout presentation checks

Use the published sandbox checkout and a signed-in test buyer. Compare
the editor preview and the published block at wide and narrow widths.
Switch between merchants using the arrow keys. Confirm that only required
email inputs appear and that a single currency is submitted without a
selector. With multiple currencies, verify that the buyer can select one.

Open **Add a code** and press Enter in the field. Only a preview request
should start. Verify that **Hide coupon entry at checkout** removes the
prompt. Follow each link under **Share customer page links**. Check the URL,
title, selected navigation item, reload, browser Back and Forward, and the
compact menu. Open **Memberships** in a signed-out tab and verify that login
restores that page. Confirm account pages do not start a payment or invitation.

Publish missing account pages, confirm seven entries in **Pages**, and rename
one permalink. Check that the corresponding menu item and an older
`?bs_page=` link both reach the new address. Save an existing assignment and
confirm that its content survives. A draft must stay unpublished.

Check a single plan, then several plans on desktop and a phone. Compare prices,
currencies and durations. Click a provider, then navigate choices with the
arrow keys. Keyboard focus should outline the entire card. Check Memberships
with zero and multiple entries, refresh the list and follow the Back link.

Check the automatic WordPress Page List and classic page menu as a guest
and a signed-in visitor. Checkout and ordinary pages should remain visible.
The seven account pages should appear in Pages. Check that the signed-in
menu shows the buyer label and balance, including zero. Open activity from
Balance. Documents and Billing details are direct-link pages. Opening an
account permalink as a guest should show the login prompt.

Verify that a success callback alone leaves a pending payment on checkout.
After confirmation, a plan payment should open Memberships and a top-up
should stay in the wallet flow. Verify that only the first chat list loads
automatically. Test one-click joining, blocked tabs, stale responses,
temporary link expiry and already-joined results.

Submit a sandbox plan and confirm the provider opens without a second click.
Cancel before approval. Verify that cancellation, reload and returning from
Documents show plans without submitting or reopening an order. Submit again
and check that the new request has a fresh key. On an open order conflict,
check that only the explicit status link opens the matching payment. Test a
closed order and a payment completed before return. Cancel an unpaid top-up and verify that checkout
still offers plans. Review the previous order in Balance and verify the
double-payment warning before opening a new top-up. The previous request must remain recoverable after a conflict.
A buyer who already owns the plan should see a Memberships link.

On **Payment methods**, verify the list loads without a click. Refresh, open
setup with an eligible sandbox provider, then cancel. Confirm the return
restores the list without provider query parameters. For an approved test
agreement, verify the saved method through the list. An approved return URL
alone cannot confirm that a provider finished setup.

The browser tests cover frozen plan submissions during uncertain responses,
missing session storage, rate-limit cooldowns, payment-type mismatches,
post-payment membership discovery and re-entry after a signed-out return.
The WordPress suite checks the separate payment status allowance, block border
styles, local polling without webhook registration and public registration
recovery. HTTP mocks exercise both registration outcomes.

`tests/integration/chat-access-flow.php` covers customer-authenticated target
discovery and invitation requests, plan binding, malformed and unsafe links,
upstream failures, private responses and diagnostic exclusions.
`tests/integration/billing-service-flow.php` covers the current-user billing
service, nullable partial updates, validation, empty acknowledgements and
uncertain mutation outcomes. The billing editor and visibility integration are
implemented; final combined verification remains pending. Cover the gate before
each read/write, exact project matching, no authorization on public alias lookup,
canonical checkout-link parsing without fetching, user-JWT-only profile calls,
partial/null changes, uncertain-save reload and no automatic mutation retry.
Assert no billing data enters traces, shared caches or persistent local storage.

Saved-method coverage is part of `tests/integration/checkout-flow.php`, through
`payment-method-flow.php`: customer authorization, CSRF, display projection,
unusable/cross-merchant rejection, idempotent charge replay, HTTP 204 removal,
setup URL validation, uncertain setup without retries, and diagnostic exclusion.
Browser runtime tests cover merchant filtering, removal consent, setup retry
suppression, and submission guards while method operations are in progress.
These synthetic checks do not establish live gateway or return-host acceptance.

The checkout integration suite also loads `coupon-preview-flow.php` and
`entitlement-flow.php`. They verify server-derived customer identity and plan
amounts, CSRF, private response projections, malformed upstream values and
uncertain reads. Entitlement request paths and bodies must not enter diagnostic
traces. Preview cannot override a purchase amount or create a payment.
Browser tests cover explicit loading, stale responses and selected-plan text.
`admin-schedule-readiness.php` covers queue grace boundaries; admin integration
checks prove rendering missing and overdue schedules does not repair them or
claim successful execution. Explicit repair coverage verifies capability and
nonce enforcement, missing one or both tasks, repeat repair, preserved overdue
timestamps and absence of upstream calls. Styling checks are structural; real browser,
keyboard and assistive-technology acceptance remain separate.

Provider recovery coverage includes `razorpay-flow.php`, `resume-flow.php`,
`purchase-recovery.php` and `attempt-concurrency.php`. Test a blocked plan
purchase with a pending Stripe checkout, an authorization, a concurrent
capture, an unsupported provider, a timeout and a repeated refusal. Confirm
that only a verified cancellation permits a single identical retry.
Exercise optional standard/UPI mapping and replay
conflicts, owned existing-request actions, authoritative status reads,
uncertain responses without automatic mutation retries, and atomic updates
that retain completion when a stale response arrives. Browser tests cover
provider-specific controls, currency filtering, the manual cooldown across
automatic polls and removal of crypto instructions at the earlier address or
QR deadline. Only an authoritative payment status determines the outcome.

Run both the fast checks and disposable WordPress integration suite after the
final change. The existence of these tests does not establish that a particular
working tree passed them, nor replace real provider interaction.

No automated check contacts the production BotSubscription environment.

## Read-only account acceptance

Revision 6 of the [account contract](customer-account-contract.md) supports the
implemented account views. Final local checks and the WordPress 6.5/PHP 8.2 and
WordPress 7.0/PHP 8.4 integration suites passed. Coverage exercises user-JWT-only
requests without customer or parent selectors, CSRF/session enforcement,
pagination bounds, omitted paging metadata, inconsistent envelopes, strict display projections,
exact decimal amounts including negative adjustment/transfer rows, lifetime
memberships with no end date, and empty project accounts. Test expiry and logout
without reusing stale page state. Confirm account routes and responses do not
enter diagnostics, persistent storage or shared caches.

Document metadata must not imply a working download link, membership history
must not imply current entitlement, and a displayed balance must not imply
available transaction history. Fresh document-download mediation uses
the public-HTTPS URL policy, not a fixed CDN host. Cover missing optional links,
unsafe URLs and no byte proxy, persistence or trace exposure. Browser coverage
must verify the 180-second display limit and Unicode-character limits. The
display limit is not a signed-link validity guarantee: the signer may return a
cached URL. An accurate expiry countdown requires an authoritative contract.
Balance activity checks cover missing pagination echoes, invalid rows, signed
amounts, duplicate IDs and mismatched ownership. Live billing visibility, chat
invitations, populated wallet activity and target-release fixtures remain
separate from synthetic verification.

## Project top-up acceptance

`tests/integration/topup-flow.php` exercises hosted and saved-method top-up and
typed attempt recovery. Verify schema-5 migration preserves existing plan
attempts while allowing balance attempts with no plan identifier. Cover positive
decimal-string amounts through 10,000 with at most 18 fractional digits, invalid
and excessive values, saving selected by default and cleared manually, customer ownership, UUID replay
and changed-input conflicts. Reject coupons, currency selectors, email and
payment-type overrides; project currency and minimum remain backend-owned.

Test hosted actions, uncertain responses, refresh/recovery and completion without
entitlement claims. Saved-method cases verify automatic listing, usable
merchant-bound selection and explicit charge submission. Check exact
18-fractional-digit amounts, retained UUID keys and false saving consent, no
hosted requirements on saved-method charges, one-charge replay, changed-method
HTTP 409 and cross-merchant HTTP 422. Frozen bodies must survive uncertain
recovery without a silent hosted fallback. Quote/minimum discovery
is optional interface work and not a prerequisite to these tests. Run final
combined checks after all edits; live top-up acceptance remains separate.

Both WordPress compatibility suites exercise top-up recovery, provider
terminal states and schema-5 upgrades. Coupon preview and purchase-time validation
require a user JWT and must never fall back to another credential after HTTP
401.

## Requirements

- Node.js 20 or newer for browser-state tests and JavaScript syntax checks.
- Composer 2.11.4, or the pinned Composer container command below, for locked
  PHP development tools.
- Docker with the ability to pull the pinned PHP, WordPress, MariaDB, and
  WP-CLI images used below.
- `jq`, `curl`, and `rg` for fixture and integration assertions. The Docker
  runner also uses GNU `cp` and OpenSSL for disposable test credentials.

The plugin has no runtime package or Composer dependencies. Node, Composer,
PHP_CodeSniffer, and WordPress Coding Standards are development-only and are
not included in the release ZIP.

Install from `composer.lock`; the development coding-standard tools require
the patched WPCS 3.4.1 line or newer within the approved major version. Run
`composer audit --locked` before a release. Development tools are excluded from
the runtime ZIP, but their security updates still apply to contributor systems.

## Fast checks

`bash scripts/verify-local.sh` runs JavaScript syntax/tests, PHP unit checks, and
the vendored coding-standard check with locally installed Node.js and PHP.
The separate `tests/integration/run-wordpress.sh` script requires Docker and
creates disposable WordPress/MariaDB containers. A Docker socket grants broad
host authority; review that script before running it and prefer a rootless
daemon. Allow several minutes for the integration suite.

Login-readiness regression cases cover frontend warning versus disabled states,
rejection references, the disabled button after initialization rejection,
cross-request bootstrap diagnostics, cooldown expiry, and unpublished return
pages. Run the JavaScript suite and WordPress integration suite after modifying
this behavior; these cases do not verify a live backend’s callback policy.

Merchant-requirements cases cover required editable email, configuration-field
exclusion, unknown fields, malformed metadata, empty runtime choices, stale
selection responses, delayed retries, and optional networks. WordPress checks
exercise the authenticated requirements projection and reject missing email or
disabled settlement currencies before payment creation. A mocked USD plan with
BTC settlement verifies that pricing and settlement currencies stay separate.
These fixtures do not replace live gateway acceptance.

Retry-conflict checks reuse a completed attempt after recovery-payload cleanup:
equivalent normalized input returns that attempt, while changed plan, merchant,
email, currency, network or coupon input returns HTTP 409 without another
upstream payment. Legacy null fingerprints reject creation replay but preserve
owned status reads. Upgrade tests recreate the schema-3 column layout and verify
the additive schema-4 migration preserves records without fabricating hashes.

`tests/integration/schema-flow.php` refuses one table during an update and
during activation. It checks the unrecorded version, the retry delay, the
notice and the later repair. `tests/integration/shared-browser.php` switches
customers on one browser after a logout and after an expired login, then
changes the connected project. Run both after changing ownership checks,
login, storage or permission callbacks.

The PHP suite covers local API origin validation and environment gating. The
WordPress `local-api-flow.php` test exercises both HTTP client branches with
transport mocks, including private-IP validation, disabled redirects, and TLS
verification. These tests do not prove reachability of a backend running in a
different host or container network namespace.

Install the locked PHP development tools and run WordPress Coding Standards:

```sh
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app \
  composer:2.11.4 install --no-interaction --prefer-dist
docker run --rm -v "$PWD":/app -w /app php:8.2-cli \
  php vendor/bin/phpcs --standard=phpcs.xml.dist
```

Run JavaScript syntax, state-machine, public-asset safety, localization, block
metadata, and accessibility-primitive tests:

```sh
npm run check:js
npm run test:js
```

`checkout-runtime.test.js` executes the checkout controller with deterministic
DOM and transport doubles. It covers response-body deadlines, removal aborts,
malformed JSON, invalid recovery IDs, bootstrap validation, manual retry,
support references, rate-limit delays, and error envelopes received under HTTP
200. These are behavior tests, not a substitute for real-browser visual and
keyboard verification. The editor preview must also be checked in WordPress.

Run PHP security and state checks at the minimum PHP version:

```sh
docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/php/run.php
```

Lint every PHP file:

```sh
docker run --rm -v "$PWD":/app -w /app php:8.2-cli \
  sh -lc 'find . -type f -name "*.php" -not -path "./vendor/*" -print0 | xargs -0 -n1 php -l'
```

Validate JSON metadata and fixtures:

```sh
jq -e . blocks/checkout/block.json tests/fixtures/contracts/documented/*.json \
  tests/fixtures/contracts/confirmed/*.json >/dev/null
```

## Clean WordPress integration check

The runner binds the site to IPv4 loopback and generates fresh database and
administrator passwords for each run. It mounts a read-only copy of the
plugin runtime or the selected ZIP. Test fixtures and integration scripts
are mounted separately outside the web root.

The integration script creates disposable WordPress 6.5/PHP 8.2 and MariaDB
10.11 containers, installs WordPress, activates the bind-mounted plugin, and
verifies lifecycle, migration/storage, capabilities, administrator nonces and
workflows, pre-save credential rejection/acceptance, locked-field tamper
rejection, confirmed credential removal, staged connection diagnostics,
automatic initial webhook success/failure, critical readiness presentation,
bounded self-healing, and manual retry,
bounded API traces, project-scoped platform support-report
consent/success/rate-limit/minimal-success-response handling,
saved-key rendering, no-store headers, privacy integration, rate limiting,
restricted-key rejection, provider-keyed merchant-account flattening with
provider/account count separation, mandatory unauthenticated gating, public
Discord initialization, exact Origin/User-Agent exchange binding, one-time
exchange no-retry behavior, opaque-session rotation, encrypted customer JWT
storage and rolling replacement, customer-authenticated plans/payment creation,
project-key reconciliation, logout/revocation failure and retry,
cross-session ownership,
conditional network rejection, automatic selected-page rendering, editable
block preparation without content loss, theme/block/shortcode rendering,
child-theme template and hook
extension points, conditional assets, checkout provider actions,
idempotency, encrypted recovery, webhook signatures/replay/order, polling,
manual and scheduled reconciliation, retention, deactivation, and both
uninstall policies. The final step converts the disposable installation to
multisite and checks that rejecting network activation leaves the local
installation active. With both sites active, rotating the checkout cookie
on either site must preserve the other site's session. One site retains
its data on uninstall while the other removes it.
Both sites must lose the plugin capability and scheduled events.

The suite also simulates a failed table drop followed by a successful retry,
a late creation error after recovery, a webhook retry deadline, a project
switch and a stale account page form. The JavaScript tests cover focus
during polling, corrected funding choices and balance refresh after recovery.
It also checks registration when WordPress refuses a settings update,
interrupted project checks, a failed payment lookup and a short webhook
retry while the original callback is still queued.

```sh
tests/integration/run-wordpress.sh
```

`WP_DEBUG` is on for the whole run. Any PHP warning, notice or deprecation from
the web server or WP-CLI fails the suite, including during activation.

Run the same suite on the current compatibility target:

```sh
BOTSUBSCRIPTION_WP_IMAGE=wordpress:7.2-php8.4-apache \
  BOTSUBSCRIPTION_WP_CLI_IMAGE=wordpress:cli-php8.4 \
  BOTSUBSCRIPTION_TEST_PORT=18081 \
  tests/integration/run-wordpress.sh
```

`BOTSUBSCRIPTION_WP_IMAGE`, `BOTSUBSCRIPTION_WP_CLI_IMAGE`, and
`BOTSUBSCRIPTION_DB_IMAGE` can select additional matrix targets. Set
`BOTSUBSCRIPTION_TEST_PORT` when port 18080 is unavailable. Containers,
network, and temporary repository-local files are removed on exit.

## Contract fixtures

`tests/fixtures/contracts/documented/` contains synthetic examples derived from
the current integrator references. These are parser aids, not proof of sandbox
behavior. Sanitized upstream observations belong in
`tests/fixtures/contracts/upstream/` and must identify the operation, auth type,
status/event, contract release, and intentional optional-field presence.

`tests/fixtures/contracts/confirmed/` contains the backend-confirmed OAuth,
customer-session, payment-creation, and recovery shapes frozen for this MVP.
Its manifest records the security invariants applied by the implementation.

## Sandbox verification

The API health endpoint is safe to verify without credentials:

```sh
curl --fail-with-body --silent --show-error https://api.botsubscription.com/v2/ping
```

End-to-end catalog, merchant-account, login, checkout, status, webhook,
provider, and access checks require a synthetic development project and an
unrestricted test key.
Never place that key in the repository, shell history, fixtures, test output,
or command arguments. Enter it through the plugin's write-only administrator
setting and use only synthetic buyer/payment data.

Ask BotSubscription support to authorize the WordPress login and payment
return origins separately. Use HTTPS for public sites. Local loopback tests
require explicit development support at both ends.

For Telegram, verify the [public provider callback](troubleshooting.md#telegram-opens-but-cannot-complete-login)
even when WordPress reaches the API over loopback. Start login from checkout,
cancel at the provider, and check that the return fragment disappears and the
login button is available. Start again and approve login with a test account.
Verify that checkout shows the expected plans, then complete a sandbox
purchase and open the resulting membership. Record these outcomes separately
from the deterministic integration suite.

Check that a PayPal return clears the order and payer query parameters and
that a success return never grants access before the authoritative read.
Verify the settled payment in history and the current entitlement. For a
universal plan, enable a group, channel or role in the project before
requesting an invitation. With an empty target list, Check connection
reports the affected plan count and the membership view explains how to
contact the site owner. A chat added to a universal plan can be checked
again from the existing membership without another purchase.
