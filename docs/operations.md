# Operations and Recovery

## Checkout lifecycle

The browser renders a deterministic lifecycle: configuration error, loading,
unauthenticated, ready, submitting, external action required, pending,
completed, failed, cancelled, or expired. A provider redirect or return-page
result is never treated as payment proof.

The project session probe selects exactly one Discord or Telegram login action.
The callback exchange key is removed from the URL fragment immediately and
submitted once through a same-origin WordPress route. A timeout or server error
requires a fresh login; the one-time key is never replayed. WordPress encrypts
the resulting customer JWT and rolls it from the authoritative session read.
Logout revokes the login with BotSubscription and then removes the local
encrypted session. If BotSubscription cannot confirm the revocation, the
session stays so the visitor can try again.

Each logical submission has one UUID idempotency key. WordPress creates its
local operational attempt before calling BotSubscription. A duplicate browser
submission or uncertain network retry reuses that attempt and key. The plugin
never accepts a browser-supplied amount for a plan purchase.

An opaque, Secure, HttpOnly, SameSite=Lax cookie identifies the WordPress-side
customer session and binds attempt recovery to the browser that created it. The
attempt table stores only a one-way session hash and keyed customer hash.
Opening checkout shows the plans. Provider returns and explicit status links
select an attempt for that browser. Balance checks for open top-ups separately.

For a new hosted plan submission, WordPress marks a 400 or 422 validation
refusal with `data.hosted_plan_rejected` only after reading back a failed
attempt with no upstream ID. The next deliberate submission can then use a
new key. The marker does not apply to saved methods, replacement payments,
top-ups, replay or uncertain outcomes.

Reading a payment requires the browser session, the signed-in customer who
started it and the project it was created in. The browser cookie outlives a
login, so it never proves ownership alone. A new login carries over only that
customer's own attempts. Payments of another customer or of a previously
connected project stay hidden until retention removes them.

On multisite, version 1.0.2 adds the site ID to the checkout cookie and
browser tab storage names. Checkout ignores older shared retry keys and
sign-in return details. Clear cached checkout pages and scripts after
upgrading. Update cache exclusions that match the old cookie name. Allow active
checkouts to finish before upgrading. Existing buyers must sign in again
on each site and may be unable to resume a payment from the old session.
Webhook processing and scheduled reconciliation continue. Check the original
payment in BotSubscription before asking a buyer to try again.

Serve checkout and the WordPress REST API on the same origin. Keep the
checkout routes out of shared caches and preserve browser origin headers
at the reverse proxy. Browser changes require a session-derived CSRF value.
WordPress confirms the login with BotSubscription before showing a saved
payment. Both payment creation and interactive payment checks use the
customer's credentials. A denied status read does not mean the payment
failed. Check the original payment before starting another.

## Status convergence

The plugin does not expose the server-held customer JWT to JavaScript, so it
does not connect the browser to Socket.IO in this MVP. Status instead converges
through:

1. bounded browser polling for ten minutes, extended for crypto payment windows up to one hour;
2. verified terminal payment webhooks;
3. hourly scheduled reconciliation; and
4. the administrator's **Reconcile pending checkouts** action.

Polling uses increasing delays with jitter. WordPress returns the remaining
wait until its next read. **Check payment status** can request a fresh read of
an existing payment once every five seconds per browser session. Automatic
checks do not restart that cooldown. Both respect upstream retry hints.
Scheduled reconciliation reads only attempts and events of the connected
project. Failed reads move behind older unchecked payments in the queue.
If the service rate limits the project during a scheduled payment read,
the batch skips further project reads and queued notifications. Unresolved
payments in the batch can still recover using customer credentials.
Queued notifications remain eligible for their own jobs.
Manual checks use the customer's separate allowance.

When a buyer requests a new PayPal top-up and WordPress confirms the
stored retry key belongs to the earlier order, the buyer must press the
button again to start the replacement. The earlier link can still work.
Use only the new link to avoid funding the account twice.

When checkout creation times out or returns an unreadable success response
before an upstream ID is known, WordPress keeps
the exact request encrypted and replays it with the same idempotency key. After
nine minutes, automated replay stops. WordPress checks this deadline before
each replay, including retries through a different gateway. The next checkout
recovery or WP-Cron run deletes the encrypted request and flags the attempt for
manual reconciliation even if the service requested a longer retry delay.

## Webhook processing

Development sites with a loopback REST URL skip webhook registration and
repair. Use polling and scheduled reconciliation until a public HTTPS endpoint
is available.

A verified public connection without a registered webhook is a critical readiness
fault. The plugin stores the last registration time, safe result code, HTTP
status, request ID and retry delay. It schedules one repair attempt at a time
and waits at least fifteen minutes between automatic attempts. Longer delays
requested by the service apply for up to an hour, even if WordPress has to
rebuild the schedule after reactivation. A successful repair stores the protected
signing secret and clears the pending repair event. Deliberately removing a
webhook pauses automatic repair so credentials can be removed without the
webhook being recreated.

Webhook signatures cover the original body bytes and signed timestamp. The
plugin verifies the signature in constant time, confirms the configured project,
checks the four-day acceptance window, validates the `v1` envelope, and claims
the event UUID before acknowledging it.

Accepted work is scheduled immediately. Slow processing never runs before the
HTTP acknowledgement. Duplicate event IDs with the same payload hash receive a
successful duplicate response; the same ID with different bytes is rejected.
Terminal payment events trigger an authoritative payment-request read, so a
late or out-of-order event cannot downgrade a completed attempt.
Retries respect the service's requested delay up to one hour. If the site
changes projects, pending events wait for the original project to reconnect
and remain subject to normal retention.

## Retention and uninstall

Attempt retention defaults to seven days and webhook deduplication to fourteen
days. Both may be set from four to thirty days under **Data & privacy**, where
they appear as **Checkout records** and **Payment notifications**. Customer-session rows use the
authoritative JWT expiry. Confirmed upstream logout removes the row; a
transient logout failure retains it so the visitor can retry authoritative
revocation. Rows are also removed at credential removal or the next daily
cleanup after expiry. Cleanup runs in UTC.

Webhook bodies are discarded after verification. The event table stores a
payload hash and narrow operational metadata. Provider actions are encrypted at
rest while recovery needs them and are cleared at terminal state.

The twelve most recent upstream exchanges are kept in a separate non-autoloaded
option as bounded redacted diagnostics. Removing saved credentials clears this
trace. The opt-in destructive uninstall policy deletes it; the default
recoverable uninstall policy preserves it with the other plugin data.

Uninstall always removes plugin schedules and the dedicated capability. It
preserves configuration and operational tables by default so an accidental
removal is recoverable. Enabling **Delete plugin settings and operational
records when the plugin is uninstalled** also removes the attempts, webhook
events, and encrypted customer-session tables, settings, schema version, and
short-lived plugin transients during the next uninstall.
If WordPress cannot drop a table, the plugin reports the failure and keeps
the deletion preference for a retry. Ask your host to allow table deletion
before retrying. Other sites on the network still follow their own settings.

Before permanently deleting a multisite subsite, remove its webhook and
disconnect its credentials. Deleting a site does not run plugin uninstall.
Its attempts, events and customer-session tables can remain after the site
and its scheduled jobs are gone. A later uninstall cannot find them. Agree
with your host on which records must be kept and arrange cleanup of those
three tables for that site.

Scheduled retention runs only while the plugin is active. Records preserved by
a default uninstall do not age out until the plugin is reinstalled and its
cleanup runs; enable deletion before uninstall when continued preservation is
not appropriate.

## Support report

**Download redacted support report** returns JSON containing plugin/host
versions, WordPress home and selected checkout-page URLs, environment and
configuration state, aggregate attempt/event counts, customer-session storage
availability, scheduler state, the last connection result, and up to twelve
recent API exchanges. Each API
entry contains the exact upstream URL and method, redacted headers, a redacted
request and response when the bounded representation fits, HTTP status,
elapsed time, response byte count and SHA-256 hash, request ID, retry header,
and any bounded transport message. A larger redacted body is replaced by its
top-level fields and size.

The report can therefore contain the configured project ID inside an upstream
URL, the WordPress site URL, plugin configuration state, and public catalog
data. It does not contain authorization values, API keys, webhook secrets,
idempotency keys, email/customer identifiers, coupon values, arbitrary
metadata, payment URLs, QR data, payment addresses, cookies, signatures, or
raw webhook bodies.

**Report diagnostics to BotSubscription** requires a dedicated nonce,
administrator capability, and an explicitly labeled submission button placed
after the disclosure. Selecting that button confirms the disclosure and sends
the redacted snapshot, the administration-page URL, browser user agent, and the
five most recent redacted traces through a server-side authenticated
`POST /v2/projects/:project_id/reports` request with `target: "platform"`.
The traces are serialized into one readable JSON string in `console_logs`;
`metadata` remains the only object-valued diagnostic field.
The API key authorizes the project-scoped request, but its header value is
replaced with `[redacted]` before diagnostic recording and is never included in
the submitted body. Success and
failure retain the HTTP status, request ID, safe code, and report ID when
available. Download remains available whether or not submission succeeds.

If direct delivery fails, the plugin keeps the safe failure details and the
administrator can still download the same redacted report.

Debug logging is off by default. When enabled with both `WP_DEBUG` and `WP_DEBUG_LOG`, the
plugin logs bounded categories, request IDs, HTTP status, and sanitized error
codes through the same deterministic redactor.
