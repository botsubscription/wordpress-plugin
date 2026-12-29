# BotSubscription WordPress Checkout Contract

**Status:** Confirmed-subset MVP implementation contract\
**API reference date:** 2026-06-08\
**Envelope version:** `v1` for outbound webhooks

This document records only behavior explicitly described by the current
BotSubscription integrator references. It is intentionally narrower than the
full BotSubscription API. Behavior that is not documented here must not be
filled by inference.

## Wire conventions

- API authentication uses `Authorization: Bearer <token>`.
- Browser/customer authentication and project integration keys are distinct
  credential types.
- JSON response keys are `snake_case`. Requests accept either snake case or
  camel case, but this integration sends snake case consistently.
- Normal JSON responses use an envelope containing request metadata, a status
  code, and either `data`, `error`, or `errors`. The exact required envelope
  fields still need sanitized fixtures because examples are not fully
  consistent.
- External identifiers are strings. Monetary amounts are decimal strings, not
  JSON numbers.
- The primary API origin is `https://api.botsubscription.com`, with
  `https://api2.botsubscription.com` as an allowlisted failover origin defined
  in one plugin configuration class. Safe reads (all `GET` routes, coupon
  preview, and alias resolution) and replay-safe mutations backed by a stable
  UUID `Idempotency-Key` (`POST /payment-requests`, `POST /balance/topup`,
  `POST /payment-methods`, `DELETE /payment-methods/:id`,
  `PATCH /users/invoicing`, `POST /oauth/redirect-origin/verify`,
  `POST /reports`, `DELETE /integrations/webhooks/:id`, and
  `POST /integrations/webhooks/:id/test`) rotate across both origins on
  transport failures or transient gateway errors (`502`, `503`, `504`, `520`-`526`)
  within a bounded attempt and wall-clock budget, reusing the exact same
  `Idempotency-Key` and body and promoting the healthy origin temporarily.
  Non-replayable operations (`POST /oauth/exchange`, `PUT /oauth/redirect-origin`,
  `POST /integrations/webhooks`, and `DELETE /oauth/session`) never auto-retry
  across origins; on a transport or gateway failure they rotate the preferred
  origin for subsequent requests. Browser-facing URLs (such as the Paddle
  checkout relay) stay on `https://api.botsubscription.com`.
- An explicit local-development override may point at the same API over an
  HTTP or HTTPS loopback IP origin. Routes and credential domains do not change;
  see [ADR 0007](architecture-decisions/0007-local-api-override.md). This does not
  imply local OAuth callback or webhook compatibility.
- `GET /v2/ping` returns the standard successful envelope and is the health
  route.
- The default rate limit is 60 requests per 60 seconds per authenticated
  subject, or per client IP for unauthenticated routes. Route-specific limits
  override it. Exceeding a limit returns HTTP 429.

## Authentication domains

### Project integration key

A human project administrator creates a project key with
`POST /v2/projects/:project_id/integrations/api-keys`. The plaintext key is
returned on creation or regeneration and is otherwise treated as a
server-side credential.

The upstream reference registers these checkout-related scopes:

- `plans:read`
- `merchant-accounts:read`
- `memberships:read`
- `subscriptions:read`
- `payment-history:read`
- `payment-requests:add`
- `webhooks:create`
- `webhooks:delete`

Scoped keys are rejected from routes that do not declare a matching scope.
Project keys cannot create, regenerate, or revoke other keys. The plugin must
never expose this key in HTML, JavaScript, block attributes, logs, analytics,
or public REST responses.

The documented scope registry does not include `settings:read`,
`webhooks:read`, or `webhooks:test`. Scope provisioning and permission-registry
changes are upstream administrative concerns for this MVP. The plugin calls
only fixed operations and reports authorization failures without exposing or
broadening its credential.

The project key identifies the site integration; it is never treated as buyer
identity and cannot create a buyer-bound payment request. The plugin requires
an unrestricted project key because the project-scoped payment-request read
declares no restricted-key scope. During connection setup, a `GET` for a
random, well-formed nonexistent payment-request UUID must return `404`; `403`
means the key is scoped and unsuitable for reconciliation.

### Customer session

BotSubscription customer sessions are Bearer JWTs. The upstream authentication
surface does not use cookies.

Confirmed login flow:

1. The browser requests a project-scoped Discord or Telegram initialization
   endpoint with an HTTPS `redirect_url` in production.
2. BotSubscription performs the provider callback and redirects to the
   requested URL with an exchange key or error in the URL fragment.
3. The browser removes the fragment and sends the 43-character exchange key to
   a same-origin WordPress REST operation, including `project_id` only when
   the callback supplies `projectId`.
4. WordPress PHP sends the key once to the exchange endpoint with `Origin`
   exactly matching the redirect origin and the end-user User-Agent forwarded
   verbatim.
5. A successful exchange returns a Bearer JWT and `expires_at`; WordPress
   encrypts the JWT server-side behind an opaque HttpOnly cookie.

The canonical routes are:

- `GET /v2/oauth/config`
- `GET /v2/projects/:project_id/oauth/discord/init`
- `GET /v2/projects/:project_id/oauth/telegram/init`
- `POST /v2/oauth/exchange`
- `POST /v2/projects/:project_id/oauth/exchange` for logins admitted by a verified project hostname
- `GET /v2/projects/:project_id/oauth/session`
- `DELETE /v2/projects/:project_id/oauth/session`

Initialization is public and must omit `Authorization`; a valid customer token
at initialization returns `409 CONFLICT`. The callback preserves the complete
HTTPS redirect path and query and appends camel-case fragment fields:
`exchange`, `projectId`, `error`, `message`, `federationHandle`, and `federationReason`.
WordPress never displays the raw fragment message.

Exchange keys expire after 60 seconds and are consumed atomically. A timeout
or 5xx after submission is not safely retryable because the backend may have
minted a JWT before the response was lost. The buyer must restart from init.
Initialization is limited to five requests per minute and exchange to ten per
minute; HTTP 429 includes `Retry-After`.

Customer JWTs default to a two-day lifetime and have no separate refresh
token. The session read rolls the JWT after more than half of its lifetime has
elapsed. A non-null response `token` replaces the encrypted stored token;
otherwise the current token remains valid. Older unexpired JWTs are not
invalidated by rolling. Missing authentication returns `authenticated: false`;
an invalid, expired, or revoked token returns HTTP 401. Logout revokes the
current session immediately and returns `revoked: false` without error when it
was already absent.

Project-scoped session data limits `allowed_platforms` to the project's
platform. Both Discord OAuth and Telegram OpenID Connect with PKCE are
documented. Telegram Mini App authentication is a separate optional flow.

The API rejects an unapproved third-party `Origin` with HTTP 403
`CORS policy violation`. The project `custom_hostname` can add a CORS origin,
but setting it directly does not establish ownership for OAuth.

### Redirect origin onboarding (v2)

The callback determines the exchange route. A single `projectId` matching
the configured project selects the project route. Reject invalid, repeated
or mismatched identifiers before exchange. Without `projectId`, use the
global route even when a local proof exists. Both routes receive only the
JSON key field, original Origin and User-Agent without authorization.
Never retry a key on a second route.

Use the project key or a dedicated `oauth:redirect-origin` project key with
`/v2/projects/{project_id}/oauth/redirect-origin`. GET reports the current
`hostname`, `verified`, `verified_until`, `pending`, `login_ready`,
`payment_returns_ready` and `reasons`. Both readiness flags must apply to the
exact checkout hostname. Treat `UNAVAILABLE` as a failed read.

PUT with a bare `hostname` requests owner approval through Telegram, Discord
or email. Protect the one-time `secret` and retain `pending_id` and
`well_known_path`. At HTTPS GET `/.well-known/botsubscription-redirect-proof`
return JSON with `signature` equal to the hexadecimal HMAC-SHA256 of the nonce
using the literal 43-character base64url secret without decoding it.
The nonce is also 43 base64url characters. The timestamp query parameter
only prevents cache hits. Keep the endpoint active for periodic checks.
The response echoes the hostname and includes `owner_notified` and
`expires_at`. An active proposal lasts 24 hours. The pending status includes
`pending_id`, `hostname` (null for removal), `confirmed` and `expires_at`.
Never send a new proposal while another is pending. A new PUT supersedes
the previous approval and secret.

Replacing a different existing `hostname` (verified or unverified) requires
both a key with `settings:write` and `"replace_existing": true` in the PUT
body after explicit administrator confirmation naming both hostnames. Without
both, PUT returns HTTP `409 CONFLICT` with `error.reason` equal to
`HOSTNAME_REPLACEMENT_REQUIRES_CONFIRMATION` and
`error.details[0].current_hostname`; restricted `oauth:redirect-origin` keys
receive the same `409` even with `replace_existing: true`. PUT honors
`Idempotency-Key` in non-replaying mode (caller `4xx` responses are retained
for one hour and body changes return `422`), so a confirmed replacement uses a
fresh operation UUID instead of reusing a refused key. If the hostname is
cleared mid-request, PUT returns `409 CONFLICT` with no reason and the plugin
re-checks status rather than retrying in a loop.

While a replacement proposal is pending, GET fields (`hostname`, `verified`,
`login_ready`, `payment_returns_ready`, `reasons`, and `verified_until`)
continue to describe the active hostname until activation; `reasons` may be
empty when the active hostname is healthy, so readiness is gated on `hostname`
matching this WordPress site. The owner approval message names both hostnames
and the backend immediately attempts one proof check on approval. Conflicts can
carry a machine-readable `error.reason` in addition to `error.error_code`.
POST to the same API path with suffix `/verify` and the stored `pending_id`
retries a confirmed proposal, including while the previous hostname remains
active; a `404` response triggers a fresh GET in case activation already
completed. Neither a proposal nor a successful retry establishes readiness
without another GET. The setup scope grants no checkout, reconciliation,
replacement, or removal privileges.

The project-scoped session probe without Authorization is authoritative for
`allowed_platforms` and returns exactly the project's Discord or Telegram
platform. An authenticated response supplies the customer identity needed to
derive a keyed local customer hash; plaintext platform identifiers and profile
fields are not retained by WordPress.

The validated session's optional
`user.display_name` and `user.username` supply the signed-in menu label.
Only the first usable label is included in the private customer projection.
If both are absent the portal shows the platform alone.

## Read-only storefront

### Plans

`GET /v2/projects/:project_id/plans` is publicly browsable. Authentication is
optional. If a Bearer token is present but invalid, expired, or revoked, the
endpoint returns HTTP 401 rather than falling back to an anonymous response.

Pagination contract:

- `limit` defaults to 10 and is constrained to 1 through 100.
- `offset` defaults to 0.
- Results are ordered by `plan_sort` descending, then `plan_name`, then
  `plan_id`.
- `total` is the eligible count before pagination.
- An unauthenticated response may include `auth_restricted_total`, the number
  of additional plans that authentication could reveal. It is omitted for
  authenticated callers and when zero.
- Ineligible, hidden, capacity-blocked, access-token-only, or otherwise
  unavailable plans are omitted.

Documented plan values include identifiers, name, decimal price, currency,
formatted price, duration, target references, description, recurrence,
one-time status, trial, setup fee, additional currencies, allowed merchant
accounts, eligibility flags, and a thank-you message. A complete public plan
response schema and sanitized fixtures are still required before a DTO can be
frozen.

### Project and presentation settings

`GET /projects/:project_id` is documented as an authenticated project detail
read, but its response schema is not documented.

Project settings are read with
`GET /v2/projects/:project_id/settings` or the corresponding keyed route and
require `settings:read`. Relevant documented settings include sales channel,
subscription intake, collect-email behavior, subscription messages, and
policies. The settings surface is not currently reachable with the registered
least-privilege checkout key scopes.

No complete, confirmed storefront bootstrap schema currently combines project
active state, display name, platform, branding, policies, and cache metadata.

### Payment options

`GET /v2/projects/:project_id/merchant-accounts` lists project payment
providers and requires authentication plus `merchant-accounts:read`.
`GET /v2/projects/:project_id/payment-methods` lists the authenticated
customer's saved payment methods.

The [saved-method contract](saved-payment-methods-contract.md) defines the
customer-JWT-only setup/removal surface, merchant binding, response projections,
and saved-method charges. It supersedes the older optional-provider setup field.

For `GET /v2/projects/:project_id/merchant-accounts?installed=true&active=true`,
the response envelope's `data` is a strict object keyed by provider, not a flat
account list. Each provider value contains an `installed_merchant_accounts`
list. With `installed=true`, only providers containing at least one installed
account are present. The plugin flattens those nested lists for checkout and
validates that each account's `provider` matches its containing key.

The envelope `total` is the number of provider keys and must not be used as the
number of installed accounts. Readiness and storefront counts use the number of
successfully normalized entries matching the project payment environment
across all `installed_merchant_accounts` lists. Confirmed account fields include `merchant_account_id`, `provider`,
`active`, and `environment`; a synthetic three-provider fixture freezes the
nesting and count semantics.

The [merchant checkout requirements contract](merchant-requirements-contract.md)
defines selected-account expansion, runtime enum choices, the billing-email
exception, and the separation between customer input and merchant configuration.
The complete customer-visible capability DTO and network-option schema remain
incomplete; requirements expansion does not supply `pay_network` choices.

The checkout treats `supported_networks` as an explicit capability list when
an installed account supplies it. The Network control is hidden and disabled
when the selected account omits the list or returns it empty, and the local
REST boundary rejects a caller-supplied network in that state. No provider name
is used to infer blockchain support.

### Coupons

`POST /v2/projects/:project_id/coupons/validate` is a user-authenticated project-scoped
preview endpoint. Both preview and purchase-time validation require the user JWT;
no project credential is substituted. It accepts either a coupon ID or code plus the authoritative
purchase context and returns eligibility, reasons, original amount, applied
amount, final amount, and currency.

For plan purchases, the browser and WordPress must not compute or submit a
discounted plan amount. Checkout sends `plan_id` and optional `coupon_id`; the
server applies the coupon against its authoritative plan price.

The [plan preview boundary](coupon-preview-contract.md) provides an explicit
customer preview without accepting browser-supplied prices or customer IDs.
The [entitlement boundary](entitlement-contract.md) separately supports an
authoritative customer-owned active-plan snapshot.

## Checkout attempts

### Creation

The plugin uses a customer JWT for
`POST /v2/projects/:project_id/payment-requests`. The backend derives the buyer
from that JWT and ignores a body `user_id` for customer-authenticated requests.
The current backend also supports project/API-key creation on behalf of a
specified `user_id`, but that is not this plugin's mandatory-login flow. Such
admin-created checkouts cannot debit the customer's balance or charge a saved
method. WordPress must not substitute that capability for buyer authentication.

Documented request fields:

- `plan_id` (required)
- `merchant_account_id` (required except for an internal-balance payment)
- `coupon_id`
- `pay_currency`
- `pay_network`
- `payment_type`
- `email`
- `cancel_url`
- `success_url`
- `provider` (`internal` selects customer balance)
- `payment_method_id`

The optional `amount` field must be omitted for plan purchases. The server
charges its authoritative plan price and ignores a valid supplied amount.

Every logical WordPress checkout attempt must send a UUID in the
`Idempotency-Key` header. BotSubscription retains the associated result for ten
minutes. Replaying the same key returns the cached response with
`reused: true`. A malformed key returns HTTP 422. A collision while the first
request is still preparing returns HTTP 409 with code
`SUBSCRIPTION_IN_PROGRESS`, reason `PREPARING`, and
`error.retry_after_seconds`; the retry must reuse the same key.

The client routes a successful create response in this order:

1. A terminal `status` (`completed`, `failed`, `cancelled`, or `expired`) needs
   no provider action.
2. `provider: internal` needs no redirect.
3. A present `payment_url` is a hosted checkout redirect.
4. A present `qr_code` or `pay_address` is rendered as a crypto payment action.

`display_hint` refines crypto presentation but is not an action discriminator.
`reused: true` means the existing artifacts must be reused.

Paddle is an exception: the documented public relay route is
`GET /v2/paddle-checkout/:project_id/:merchant_account_id` with `_ptxn` and an
optional success URL. A Paddle `payment_url` must not be treated as a hosted
redirect.

The public payment-creation contract requires HTTPS for both return URLs and
checks each origin before creating payment state. A project-scoped request may
use a platform-trusted origin or the project's configured `custom_hostname`.
Rejection returns `422 PAYMENT_RETURN_URL_NOT_ALLOWED` with `error.reason`
identifying the rejected field. This is separate from OAuth redirect-host
authorization and CORS. Project settings can change `custom_hostname` with
`settings:write`; the plugin must not overwrite project host configuration
automatically. Test instances can accept HTTP returns to an explicitly
trusted development origin. The scheme, hostname and port must all match.
WordPress local mode alone cannot grant this trust.

The project-authorized read
`GET /v2/projects/:project_id/settings/environment`. A successful response
has the shape `{"code":200,"data":{"environment":"sandbox"}}`. Only
`sandbox` and `production` are valid. The API resolves the default when no
setting was written. WordPress must not infer the mode from the API host,
the site's development status or a single installed merchant.

The merchant's `environment` must match the project. A sandbox merchant
under a production project returns HTTP 422 `ENVIRONMENT_MISMATCH` before
provider checkout. The same guard applies to balance top-ups and saved method
setup. Read the setting with the server credential and filter the cached
merchant list for each checkout. Never write project settings.
See the [merchant contract](merchant-requirements-contract.md)
for settlement currency and environment handling.

`setup_status: complete` describes installation. It does
not verify that gateway credentials can be loaded. Payment creation can
return HTTP 400 `BAD_REQUEST` with `error.message` equal to
`Paystack secret key not found` or `fastspring_username is required`
before the gateway creates a payment. Map only those exact failures to a
local unavailable-option error. Never send provider diagnostics to the
buyer. An HTTP 408 leaves the result unknown and requires recovery with
the original body and idempotency key.

### Status

`POST /v2/projects/:project_id/payment-requests/:payment_request_id/cancel`
uses the owning customer token and full idempotent replay. A provider must
support closing a pending session or synchronously voiding an authorized hold.
WordPress sends no automatic transport retries for cancellation.
Success returns the cancelled resource (HTTP 200). On HTTP 409 `CONFLICT`,
the API reports a status in `error.details[0].status`. WordPress uses a
customer-authenticated GET of the full payment as the authoritative result.
See [hosted checkout recovery](checkout-resume-contract.md) for conflict handling.

`GET /v2/projects/:project_id/payment-requests/:payment_request_id` requires
authentication and returns the local project payment request. An unrestricted
project key may read any request in its own project and is the WordPress
reconciliation credential. A restricted key receives HTTP 403. A customer JWT
may read only its own requests; another customer's ID returns 401 and an
unknown ID returns 404. The central non-project route does not accept project
keys.

WordPress verifies the customer session before an interactive lookup or status
read and checks the browser, project and keyed customer hash. A due status
read uses the current customer JWT, including any token renewed during that
check. On a payment 401, WordPress rechecks the login once. A revoked login
requires authentication again. A valid login with a denied payment gets the
same local 404 as a missing payment. A failed session check returns its error
without a saved payment action. These outcomes leave the payment available
for background reconciliation.

The documented statuses are

- `pending`
- `authorized`
- `completed`
- `cancelled`
- `failed`
- `expired`

The local response includes payment request ID, merchant account ID, amount,
currency, status, request type, provider, user ID, optional plan ID/name,
timestamps, nullable settlement and failure fields, and a closed, sanitized
`payment_request_data` projection. Local project responses never emit
`gross_amount`.

Terminal status reads remove stale payment URLs and QR artifacts. Sanitized
backend-confirmed creation, recovery, and authentication fixtures are stored
with the contract tests. The upstream retention period remains open; the local
polling policy is bounded independently.

The WordPress attempt status route reports the remaining delay as
`poll_after` in seconds. A manual GET with `X-BotSubscription-Refresh: 1`
can read a known upstream payment early, once per five seconds per browser
session. The header stays local to WordPress. It cannot accelerate unresolved
creation or override an upstream error delay.

## Live updates

BotSubscription uses Socket.IO v4 semantics rather than plain WebSocket
framing.

The detailed protocol defines project scope in handshake auth. A high-level API
summary separately shows a path ending in `/{project_id}`; that conflicting
summary is not adopted without a connection fixture.

Connection contract:

- Namespace: `/v2/live-updates`
- Engine path: `/v2/live-updates/socket.io/`
- Transports: `websocket`, then Socket.IO `polling` fallback
- Handshake auth: `{ token, project_id }`

Only a customer JWT containing a session ID claim is accepted. Project keys
are rejected. A revoked session emits `session.revoked` and is disconnected.

After the `ready` system message, the client subscribes to one payment request:

```json
{
  "action": "subscribe",
  "channel": "payment-requests",
  "payment_request_id": "00000000-0000-4000-8000-000000000000"
}
```

The server authorizes the resource and replies with `subscribed` or an error.
The relevant named broadcasts are:

- `payment-request.updated`
- `subscription.closed`
- `session.revoked`

All payload keys are `snake_case`; channel values are kebab case. Every
broadcast includes a UUID `event_id` and millisecond `emitted_at`. Event IDs
deduplicate one emission but are not stable across a later re-emission.
`emitted_at` is not a causal ordering signal across nodes.

`subscription.closed` carries every terminal status and tells the client to
remove the active subscription. A completion may produce both
`payment-request.updated` and `subscription.closed`. A live event is treated as
a notification; the plugin performs an authenticated status read before
presenting an authoritative terminal result.

The live API origin and cross-origin Socket.IO policy are not yet confirmed.
Because the live protocol rejects project keys, browser live updates are
explicitly deferred. The MVP converges through bounded polling, signed
webhooks, and scheduled reconciliation.

## Outbound webhooks

### Registration

`POST /v2/projects/:project_id/integrations/webhooks` registers a project URL
and requires `webhooks:create`. Each project supports at most ten unique URLs.
The create response includes a webhook UUID, URL, and a 64-character hex
secret. The secret must be captured as a credential and never logged or
returned publicly.

Deletion uses
`DELETE /v2/projects/:project_id/integrations/webhooks/:webhook_id` and requires
`webhooks:delete`. The list/test permission and secret-return behavior are
inconsistent between the current references and require confirmation.

### Delivery and verification

BotSubscription sends UTF-8 JSON with HTTP POST and a ten-second request
timeout. Relevant headers are:

- `X-Webhook-Signature: v1=<lowercase_hex_hmac>,t=<unix_seconds>`
- `X-Project-ID: <project_id>`

The signature is HMAC-SHA256 over the exact bytes:

```text
<t>.<raw_request_body>
```

The endpoint secret is returned as a 64-character hexadecimal string.
Verification must read the unmodified body, parse the signature header
strictly, compute the expected MAC, and compare it in constant time before
trusting any header or body field. A signed test vector is still required to
confirm whether the hexadecimal text or its decoded bytes are used as the HMAC
key. The plugin uses the returned hexadecimal text directly, which is the
literal-key interpretation of the documented algorithm.

The signed timestamp is fixed on the initial delivery and remains unchanged
across retries. Retries span approximately 72 hours, so a narrow clock-skew
window would reject legitimate deliveries. Replay control therefore uses the
event envelope UUID as the durable deduplication key, with retention longer
than the retry window. The MVP accepts a maximum age of four days, permits five
minutes of future clock skew, and retains deduplication records for fourteen
days by default.

Envelope fields are:

- `id` (UUID v4, stable across retries)
- `event` (`domain.action`)
- `created_at` (UTC ISO 8601)
- `schema_version` (currently `v1`)
- `data` (event-specific object)
- optional `meta`

Delivery is at least once and not ordered. A 2xx response acknowledges the
event. HTTP 408, 429, 404, 5xx, connection errors, and timeouts are retried.
Other documented 4xx statuses are permanent failures. Backoff starts at 30
seconds, doubles to an eight-hour cap with shortening jitter, and makes about
19 attempts across roughly three days. `Retry-After` is not honored.

Detailed payloads are documented for payment completion, failure,
cancellation, and expiry, plus membership, subscription, and invoice lifecycle
events. The MVP acts only on the four payment-request terminal events and
`webhook.test`. Other correctly signed `v1` events are retained as ignored so
additive upstream events do not cause delivery retries or unintended effects.

Webhook processing in WordPress must claim the event ID idempotently before
side effects, acknowledge accepted events quickly, and reconcile the payment
request through an authenticated state read. It must retain only the event
metadata, payload hash, and narrowly allowlisted operational fields.

## Administrator support reports

The current API reference documents authenticated report creation at
`POST /v2/projects/:project_id/reports` and `POST /v2/reports`. The global route
is intended for errors on pages without a project-scoped report context. The
listed body fields are `title`, `description`, `stacktrace`, `console_logs`,
`url`, `user_agent`, and `metadata`; the response contains `id`, `title`, and
`created_at`. On the wire, `console_logs` is one optional string of at most 1 MB
and `stacktrace` is one optional string of at most 500 KB. `metadata` is the
only object-valued diagnostic field.

The global route does not accept project API keys. WordPress administrator
diagnostics therefore use `POST /v2/projects/:project_id/reports` with
`target: "platform"`, which sends the report to BotSubscription support with
project attribution and project-level rate limiting.

The plugin sends the fixed target, a bounded title and description, up to five
recent structured redacted API traces serialized together as one formatted
JSON `console_logs` string, the administration-page `url`, the administrator
browser `user_agent`, and the remaining redacted diagnostic snapshot as
`metadata`. An accepted HTTP success response is authoritative even when the
project-to-platform delivery path omits the optional report resource
projection. The plugin retains a bounded report `id` or `report_id` when one is
present, plus the request ID, HTTP status, safe result code, and attempt time.

Submission requires the plugin administrator capability, a dedicated nonce,
and an explicitly labeled report button after text describing the site URL,
browser user agent, and API trace disclosure. Selecting that button is the
deliberate submission action. The project key is used only in the
Authorization header and is redacted before the exchange is recorded. The
download path remains available and does not transmit data.

The reference still does not define upstream field length limits, rate limits,
retention duration, or the complete validation-error schema. The client applies
its own conservative bounds and surfaces safe submission failures.

## Fulfilment and access

`GET /v2/projects/:project_id/memberships/:membership_id` permits the owning
customer to read their membership and returns membership, user, plan, payment,
subscription, and membership-window identifiers when present.

`GET /v2/projects/:project_id/targets/:target_id/join` requires a customer JWT
and derives the user from that token. Access is granted only for a free target
or an active membership whose plan covers the target.

Telegram responses return a short-lived invite link and expiry. Discord
responses either return a guild invite with `already_joined: false`, or
`already_joined: true` without a link when the buyer is already present. The
endpoint returns HTTP 403 when the buyer lacks access, HTTP 404 for an unknown
or non-joinable target, and HTTP 503 for a retryable platform failure.

The API uses the snake-case invitation fields described in
the [customer account contract](customer-account-contract.md). Membership
records identify the plan. Read its customer-visible `plan_targets` and use
the internal target UUID for join requests. Universal plans already include
the full enabled set. An empty list is valid, including on a universal plan.
Do not substitute the administrative target listing.

## Versioning and compatibility

REST routes use versioned surfaces, predominantly `/v2`. The upstream
reference states that the version prefix may change, but it does not define a
deprecation window or a machine-readable API version header.

The outbound webhook envelope is explicitly `schema_version: v1`. Live-update
references describe a current hard cutover to kebab-case channel values and
snake-case payload fields, without backward compatibility.

Contract tests must use sanitized upstream responses for every endpoint and
event consumed by the plugin. Documentation examples alone do not satisfy the
fixture requirement where the complete response schema is absent.
