# Troubleshooting

## Investigate a payment error

Expand **Support reference** on the checkout notice. Use **Copy reference**
or select the reference manually. In **BotSubscription → Support**, match it
against **Recent API errors** at the top of the screen. Each entry shows the
time in the site's date format and timezone, the HTTP status, the error code
and the BotSubscription error message from the last 12 eligible API traces.
Successful requests also count toward that limit. Expand an error to inspect
the request method, selected fields, response code, elapsed time and response
hash when available, then use **Copy details** to paste the entry, with its
support reference and UTC time, into a support message. Error messages are
limited to 300 characters with email addresses and credential-like values
removed. This view excludes raw headers, other response text and private
account routes. A connection check tests payment lookup using an
unused payment ID. Its expected 404 appears as `PROBE_NOT_FOUND` in the
downloadable report and stays out of the error list.

If the reference is missing, give BotSubscription support the reference
and approximate time. Never send credentials or payment links.

HTTP 409 with `DUPLICATE_ACTIVE_MEMBERSHIP` means a one-time plan is already
active. `DUPLICATE_ACTIVE_SUBSCRIPTION` indicates an existing subscription.
Open **Memberships** to use the current access or choose another plan.

## Login readiness and return URLs

Diagnostic report version 5 includes a `login_readiness` section with the code,
blocked state, support reference and remaining retry delay. The selected page's
URL and publication status are reported separately under `checkout_page`.
`UNVERIFIED` describes local URL readiness, not proof of a successful login.

API connectivity and customer login readiness are separate checks. Discovering
the project’s chat platform does not prove that its OAuth initializer accepts
the selected checkout page. The administrator readiness notice shows that
page’s return URL. Check **Website verification** for the project's current status.

A missing or unpublished checkout page, or an unsupported return URL, disables
login. Explicit local/development HTTP loopback URLs show a warning before
login: they still require backend permission. An HTTP API origin override does
not grant permission for an HTTP login return URL.

When the project-scoped initializer returns HTTP 400, the plugin temporarily
disables login and shows a safe support reference on checkout and in admin.
Consult the redacted API activity for the underlying reason; HTTP 400 alone
does not identify an HTTPS, allowlist, or platform configuration error. After
fixing the backend configuration, wait for the login button to become available
again, then click it to start a fresh login. Reloading after two minutes also
allows a retry. Changing
the selected return URL, API origin, project, or WordPress environment bypasses
the old configuration’s rejection. No automatic OAuth initialization probes
are made on page load, because initialization creates authorization state and
is rate limited. A successful login initialization is not proof of a completed
login or purchase.

## Checkout is not configured

Confirm that both a valid project UUID and an API key are saved under
**BotSubscription > Connection**. The key is intentionally never shown
after save. **API credentials passed the last connection check** and **An API key is saved securely**
confirm that the write-only value exists. Both fields stay read-only until the
administrator removes any registered webhook and completes **Remove saved
credentials** with the required acknowledgement.

## Database tables could not be created or updated

The database user in `wp-config.php` needs permission to create and alter
tables. Ask your host to check it, then activate the plugin again. On a site
where the plugin is already active, WordPress tries again every few minutes
and the notice disappears after a successful update.

## Secret protection is unavailable

The host must provide Sodium or OpenSSL with AES-256-GCM and the normal
WordPress authentication keys in `wp-config.php`. The plugin does not fall back
to plaintext storage. Correct the host configuration before saving a key.

Protected envelopes are bound to the current multisite blog and WordPress
authentication keys. Before a planned key rotation, remove the registered
webhook and then disconnect the project. After rotation, reconnect the
project so WordPress can protect the new credentials and webhook secret.

If WordPress can no longer read the saved API key, testing and removing a
webhook stop without changing its registration. Restore the original key
configuration if available. If the project key was revoked or cannot be
recovered, contact BotSubscription support. Disconnecting remains blocked
while the webhook is registered in WordPress.

## HTTPS is required

Set the WordPress home URL to its public HTTPS origin and ensure reverse-proxy
HTTPS detection is configured correctly. HTTP checkout and login return URLs
are allowed only for an exact loopback host (`localhost`, `*.localhost`,
`127.0.0.0/8`, or `::1`) when WordPress explicitly reports the `local` or
`development` environment. Private-network and arbitrary HTTP hosts remain
blocked. The BotSubscription API must also allow the exact
loopback host and port.

## Readiness returns UNAUTHORIZED or FORBIDDEN

Confirm that the key belongs to the configured project and permits the required
plan, merchant-account, payment-request, and webhook operations. To rotate it,
remove the webhook and saved credentials before connecting the replacement.
Never place a key in a support report, URL, log, or issue.

The readiness table identifies whether failure occurred during API health,
project plans, merchant-account validation, or unrestricted payment
reconciliation. It also shows the safe machine
code, HTTP status, and BotSubscription request ID. `UNAUTHORIZED` normally means
the key was rejected; `FORBIDDEN` means the key was recognized but lacks the
permission required by the displayed stage. A failed candidate is not saved and
does not replace an existing connection.

## Readiness reports a transport failure

`UPSTREAM_TIMEOUT`, `UPSTREAM_DNS_FAILURE`, `UPSTREAM_TLS_FAILURE`, and
`UPSTREAM_CONNECTION_FAILED` distinguish common host networking problems.
Check outbound HTTPS, DNS, the system certificate store, firewall, and proxy
rules according to the displayed category. `UPSTREAM_UNAVAILABLE` is the safe
fallback when the transport cannot be classified without exposing raw details.

## Plans or payment options are empty

The plugin shows only plans returned for the authenticated BotSubscription
customer and active installed merchant accounts. Check project configuration
and customer eligibility upstream. The plan catalog is intentionally withheld
until Discord or Telegram login succeeds.

The merchant-account endpoint returns a provider-keyed object whose
`installed_merchant_accounts` lists contain the actual checkout options. Its
envelope `total` counts providers, not accounts. Version 0.1.3 and later parse
that shape directly; an older build can reject a valid HTTP 200 response with
`INVALID_MERCHANT_ACCOUNTS_RESPONSE`.

## Discord or Telegram login does not start

Loading the WordPress page successfully does not prove that checkout can reach
BotSubscription. The page loads a separate same-origin
`/wp-json/botsubscription-checkout/v1/bootstrap` request to discover customer
login. Inspect that request's HTTP status and JSON error code, not just the page
status. An incomplete or cached bootstrap response is rejected visibly rather
than displayed as an empty login gate.

For a temporary loading failure, use **Retry loading checkout**. A backend retry
delay temporarily disables the button. When shown, the support reference is a
request correlation ID, not a credential. Share that reference and the redacted
admin diagnostics; never share cookies, customer tokens, or OAuth callback URLs.

Nonstandard upstream error statuses, such as 530, are mapped to a supported
WordPress error status such as 502. The original upstream status remains in
the bounded API diagnostics. This prevents WordPress from accidentally serving
an error body with an HTTP 200 status. If the API origin itself is unavailable,
restoring the WordPress page or replacing saved keys will not resolve it.

The selected checkout page must resolve to a public HTTPS URL, or to an exact
loopback URL under the explicit local/development exception. Confirm both
login and payment returns under **Website verification**. Loopback sites
still need separate authorization for their host and port. A locally unsuitable return
URL produces `LOGIN_RETURN_URL_UNAVAILABLE`. A rejected upstream initialization
produces `LOGIN_INITIALIZATION_REJECTED`; use its diagnostic reference to find
the cause instead of assuming every HTTP 400 means a missing return host.

**Check connection** includes anonymous project-login platform discovery. It
does not perform a real Discord/Telegram login or prove that the return host is
authorized. A complete login remains a separate sandbox acceptance check.

Confirm that REST caching, a firewall, Basic Auth, or a security plugin is not
blocking `/wp-json/botsubscription-checkout/v1/auth/`. Login initialization is
rate-limited to five attempts per minute per opaque browser session.

## Telegram opens but cannot complete login

Telegram sends the browser to the BotSubscription API before it returns to
WordPress. Confirm that the checkout page's host is authorized as a login
return host, then ask BotSubscription support to check the Telegram login
configuration with the support reference. Start a new login from checkout
after the configuration is corrected.

## Telegram login works but an active membership has no chats

The buyer does not need to pay again. In WordPress, run **Check connection**
and look for **Plans without chat access**. In BotSubscription, check that
the channel is enabled and included in the purchased plan. A universal plan
includes all enabled channels and groups automatically.

If the channel is missing from BotSubscription, check the project's bot in
Telegram under **Administrators**. For a channel, it needs permission to post
messages and add subscribers. Allow it to ban users if it should remove
subscribers when access expires.

If the bot says only authorized project administrators can add it, check
which Telegram account promoted it. That account must own the BotSubscription
project or have the project's `targets:add` permission. A Telegram channel
owner can manage the channel without having this project permission. Use
an authorized account to add the bot as an administrator again.

If the project bot already has the required permissions, ask
BotSubscription support to check the bot's Telegram configuration. Keep bot tokens out of WordPress and support
reports. Once the
channel appears in the plan, open
**Memberships** and refresh the chat list to retry with the existing purchase.

## Login returns to checkout but does not complete

The callback exchange key lasts 60 seconds and can be used once. A timeout or
server error after exchange is deliberately not retried; select the login
button again. The plugin removes recognized callback fragments immediately and
does not display the raw upstream callback message.

If the account has a federation conflict, the customer is asked to contact the
site owner. Complete the required account work in the BotSubscription account
portal and then start login again. Rotating
WordPress authentication salts invalidates encrypted customer sessions; the
visitor must log in again.

## Payment option uses a different environment

If the API returns `ENVIRONMENT_MISMATCH`, compare the project payment
environment with the selected merchant account. Check the deployment that
received the request using the support reference. Changing the WordPress API
address does not switch a merchant between live and sandbox payments.
Run **Check connection** to see the project payment environment and number
of matching merchants. Checkout excludes accounts in other environments.
The local API override labels live options.
Only submit test payments through a sandbox merchant.

## No settlement currencies are available

A crypto account can be active even when the gateway has no enabled
currencies. Check the merchant credentials and currency whitelist in
BotSubscription. WordPress keeps payment disabled until the gateway returns
usable choices. The plan's pricing currency cannot replace a settlement code.

## Checkout takes longer than expected

Open **BotSubscription > Support > Checkout timings**. Expand a submission
to compare WordPress startup, customer session validation, website verification,
catalog and provider checks, local storage and payment creation. The total runs
from the start of the PHP request through preparation of the checkout result.
It excludes network transit to the browser. The browser's Performance panel
records **BotSubscription checkout** from submission through any automatic
recovery checks. An HTTP 201 means WordPress returned an attempt. Only the
confirmed payment status establishes whether the buyer paid.

After 35 seconds without a response, the browser checks WordPress for the
same submission. Keep the tab open. If the result arrives, checkout continues
automatically. If it is still missing after up to 100 more seconds, use the
retry button in the same form. Closing the page ends the automatic lookup.
A PHP worker terminated before returning may leave no timing record.

## Checkout remains pending

Leave the attempt intact. A timeout is deliberately recoverable and retries use
the same idempotency key. Verify that WP-Cron runs, that the webhook URL is
reachable, and that the configured key can read payment-request status. Run
**Reconcile pending checkouts** and download the redacted support report.

The page shows the time to the next automatic check. **Check payment status**
refreshes the order and starts a five-second cooldown. A longer countdown can
appear when the service asks WordPress to wait. Automatic checks normally
pause after ten minutes. For crypto payments they can continue until a minute
after the payment window closes, up to one hour. The QR code and address
disappear when the window closes. If you already paid, check the status
before taking any further action.

Reopening checkout shows plans. An attempt without an upstream ID
stops automated replay after nine minutes to avoid crossing the upstream
idempotency window with invented state. Its encrypted replay payload is deleted
on the next checkout recovery or WP-Cron run; low-traffic sites should use a
real cron runner so scheduled cleanup is timely.

## Webhook registration or testing fails

The WordPress REST URL must be public and use HTTPS. Local loopback sites skip
registration and use polling. On public sites, confirm
that a firewall, maintenance mode, Basic Auth, or security plugin is not
blocking the webhook path. Some upstream permission registry details remain
contract-dependent; an authorization failure is reported without exposing the
key.

## Webhooks are rejected

The settings screen treats a missing webhook on a verified connection as a
critical readiness error. It records the last registration attempt and retries
at a bounded fifteen-minute interval. Use **Retry webhook registration now**
for an immediate attempt; repeated failure usually means the endpoint is
unreachable, rejected, or the project key lacks the required permission.

Confirm that the stored webhook belongs to the current project. Changing the
project is blocked while a webhook remains registered. If secrets were rotated
upstream, remove the webhook and use **Retry webhook registration now**.

The plugin uses the returned 64-character hexadecimal secret as the literal
HMAC key.

Credential removal is blocked while a webhook ID remains stored. Remove the
webhook through the plugin first so it is not orphaned upstream.

## The selected page does not show checkout

Saving a valid WordPress page in **Checkout page** now appends checkout to that
page automatically. A block or `[botsubscription_checkout]` already present in
the page content takes precedence and is not duplicated. Confirm that the page
is published and that the theme or page builder applies WordPress's normal
`the_content` pipeline. Purge any full-page cache after changing the selection.
The support report records the selected page URL/status and whether its stored
content contains the block or shortcode.

## A page cache shows stale checkout state

The page mount is intentionally public and session-neutral, but all plugin REST
responses must bypass caches. Exclude `/wp-json/botsubscription-checkout/v1/`
from the CDN or REST cache and confirm the `Cache-Control: no-store` response
header is preserved.

## Safe error categories

Common public categories include `CONFIGURATION_REQUIRED`, `HTTPS_REQUIRED`,
`CSRF_CHECK_FAILED`, `AUTHENTICATION_REQUIRED`, `LOGIN_EXPIRED`,
`LOGIN_RESTART_REQUIRED`, `PLAN_NOT_AVAILABLE`,
`MERCHANT_ACCOUNT_NOT_AVAILABLE`, `RATE_LIMITED`, `UPSTREAM_UNAVAILABLE`, and
`ATTEMPT_NOT_FOUND`. Public messages
are intentionally generic. Use the request ID and support report for diagnosis;
do not enable unredacted HTTP logging.

Administrator connection failures always retain one bounded redacted result.
The non-autoloaded diagnostic trace keeps the twelve most recent eligible exchanges with
the exact upstream URL/method, redacted headers and bounded bodies, HTTP status,
elapsed time, response size/hash, request ID, retry information, and bounded
transport message. Exact URLs can contain the configured project or resource
identifier; downloaded and submitted reports explain that disclosure. Secrets,
authorization values, personal checkout inputs, and provider payment actions
remain redacted. Login, payment, webhook and reporting bodies retain only
selected identifiers, payment options and error categories. Non-JSON
response text is discarded. Unfiltered requests and responses are unavailable.

When **Debug logging**, `WP_DEBUG` and `WP_DEBUG_LOG` are enabled, the WordPress debug
log also receives compact categories, safe transport codes, HTTP status,
request IDs, and identifier-redacted paths. Use the diagnostic download for the
larger bounded exchange record. A failed **Report diagnostics to
BotSubscription** attempt remains visible with its safe code, status, and
request ID, and does not prevent downloading the same report.

Direct reporting uses the project-scoped report path with the fixed platform
support target. If that request fails, download the report and give
BotSubscription support its request ID.
