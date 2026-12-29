# Checkout Integration Threat Model

**Status:** Implemented for customer-authenticated checkout against the
production API origin. The residual decisions below remain open.

## Security objectives

- Keep the project integration key and webhook secret server-side.
- Prevent one buyer, project, site, or checkout attempt from reading or
  mutating another's state.
- Prevent duplicate charges across double clicks, retries, redirects, refreshes,
  multiple tabs, and network uncertainty.
- Accept only authentic, fresh-enough, idempotent webhook events.
- Treat payment completion as authoritative only after an authenticated status
  read or a verified event reconciled against BotSubscription.
- Prevent open redirects, server-side request forgery, cross-site request
  forgery, cross-site scripting, and cache-based customer data leakage.
- Minimize customer, payment, and operational data stored in WordPress.

## Trust boundaries

### Browser and public WordPress page

The page, theme, plugins, extensions, analytics scripts, browser storage, and
all remote project content are untrusted. Public HTML is session-neutral and
contains no long-lived credential or customer-specific state. Private state is
loaded after mount through no-store endpoints.

The browser holds only an opaque Secure, HttpOnly, SameSite WordPress cookie.
It reads the one-time OAuth exchange key from the callback fragment, removes
the fragment immediately, and sends the key to WordPress once. It never holds
the customer JWT, project integration key, or webhook secret.

### WordPress server

WordPress mediates fixed, allowlisted upstream operations and owns
configuration, secret protection, request correlation, webhook receipt,
bounded operational records, reconciliation, and redacted diagnostics. It is
not a generic proxy and is not a billing or entitlement authority.

Other WordPress administrators, plugins, database readers, backups, debug
logs, and support exports are relevant threats. Stored credentials therefore
need a documented at-rest strategy, write-only locked settings UI, explicit
removal/reconnection path, and deterministic redaction.

### BotSubscription

BotSubscription is authoritative for projects, plans, customers, payments,
subscriptions, memberships, entitlements, and chat access. Every response is
untrusted until its transport, status, and required schema are validated.
Unknown fields are ignored; missing required fields fail closed without
inventing a customer state.

### Payment and chat providers

The browser follows only provider actions returned through the confirmed
BotSubscription contract. Raw payment credentials and card data never pass
through WordPress. A provider redirect or success page is not proof of payment.
Chat invite URLs grant only the access described by BotSubscription and are
displayed with safe URL validation and link attributes.

## Primary threats and required controls

### Project credential disclosure

**Threats:** page source, public REST responses, block attributes, database
autoload, logs, support bundles, backups, exception traces, or another plugin.

**Controls:** server-only storage; non-autoloaded options; write-only locked
admin fields; server-side rejection of replacement values; dedicated capability
and nonce; no read-back API; versioned authenticated encryption using Sodium or
AES-256-GCM; warned and confirmed removal that requires webhook cleanup before
reconnection; central redactor covering headers, known keys, structured fields,
and token-like values; redaction tests for every diagnostic path.

### Customer token theft

**Threats:** XSS, URL query/fragment persistence, analytics, referrers, console
logging, local storage, malicious extensions, or cross-site messages.

**Controls:** recognize only the confirmed camel-case callback fragment fields;
discard the raw upstream message; remove the complete fragment before any
network work; validate the exchange key as exactly 43 base64url characters;
submit it only to a same-origin, CSRF-protected, rate-limited WordPress route;
forward the exact HTTPS return origin and bounded browser User-Agent; never
retry an exchange after timeout or 5xx; rotate the opaque local session after
success; encrypt the JWT server-side; replace it only with an authenticated
rolling-session response; delete the local row only after confirmed logout or
confirmed-invalid authorization, retaining transient failures for revocation
retry; delete on expiry or credential removal; redact token, exchange,
customer, and authorization fields before
diagnostic persistence.

### Cross-project or cross-customer access

**Threats:** changing a project, plan, payment request, membership, or target ID;
using a site key as buyer identity; subscribing to another buyer's live room;
reading a payment left open by an earlier customer of a shared browser.

**Controls:** one configured project boundary; strict UUID/string validation;
fixed upstream routes; customer JWT required for customer-visible plans,
payment creation and interactive status checks; project key limited to integration operations and
project-scoped reconciliation; setup rejection of project keys that cannot
reconcile; no caller-supplied user identity; local attempts bound to one-way
opaque-session and keyed customer hashes; constant-time ownership comparisons;
status reads and login carry-over limited to the signed-in customer and the
connected project; REST permission callbacks that check the browser session,
CSRF token, customer login or webhook signature before a handler runs, with
handlers verifying the current login upstream before lookup or status,
including cached and terminal results; uncertain creation cannot replay under another
customer; upstream response project, plan, merchant-account, and
payment-request identifiers checked before use.

### Duplicate payment

**Threats:** double click, browser retry, PHP retry, provider return, refresh,
second tab, timeout with unknown upstream outcome, or a short upstream dedup
window.

**Controls:** create one opaque local attempt and one UUID idempotency key before
submission; persist only the narrow encrypted replay projection needed during
an uncertain result; reuse the key and identical request for the same logical
attempt; serialize concurrent creation through the unique database key; lock
the UI; stop automated replay before the upstream idempotency window ends;
never silently rotate a key; retain the opaque attempt identity for support and
authoritative status recovery.

### Forged or replayed webhook

**Threats:** unsigned request, modified JSON, spoofed project header, stale
event, repeated valid event, out-of-order state, or signature timing leak.

**Controls:** preserve raw bytes; strict `v1` header parsing; HMAC-SHA256 over
`<timestamp>.<raw_body>`; constant-time comparison; verify configured project;
validate `schema_version` and event allowlist; claim the event UUID under a
unique database key before work; retain dedup records longer than the upstream
retry budget; acknowledge duplicates; reconcile authoritative status rather
than apply arrival order. The accepted signature age is four days so it
includes the documented three-day delivery retry window; deduplication records
default to fourteen days.

### Open redirect and hostile remote URL

**Threats:** malicious success/cancel URL, payment URL, QR image, policy link,
branding asset, Paddle relay argument, or chat invite.

**Controls:** construct return URLs server-side from the configured WordPress
origin; require HTTPS in production; permit HTTP only for an exact loopback
host under an explicit WordPress local/development environment; accept only public HTTPS provider URLs on
the default port; reject credentials, control characters, unsafe schemes,
private hosts, non-default ports, and protocol-relative URLs; escape every
rendered URL; apply safe link attributes; never render remote HTML. A narrower
provider-origin allowlist remains pending a confirmed upstream matrix.

### Server-side request forgery

**Threats:** administrator-controlled API origin or upstream URL directs the
WordPress HTTP client to loopback, link-local, private, metadata, or rebinding
targets.

**Controls:** production API origin selected from a compiled allowlist, not a
free-text setting; HTTPS and WordPress safe HTTP APIs by default; no API
redirects; never fetch arbitrary branding or provider URLs server-side.
The server-owned development override in ADR 0007 accepts only literal
`127.0.0.1` or `[::1]` origins and valid ports, avoiding DNS rebinding. It is
ignored outside explicit WordPress local/development environments. Only this
validated branch relaxes private-IP rejection; HTTPS still verifies its
certificate. Plain HTTP on loopback is an explicit development trust decision,
not permission to send credentials over a private LAN or public HTTP endpoint.

### CSRF and session fixation

**Threats:** forced settings changes, checkout mutation from another origin,
reused OAuth state, fixed local attempt cookie, or cross-tab attempt takeover.

**Controls:** dedicated admin capability plus WordPress nonces; upstream OAuth
state and PKCE; full HTTPS return-page preservation; exact Origin/User-Agent
exchange binding; same-origin public mutation policy; non-guessable attempt IDs;
SameSite, Secure, HttpOnly cookies for any WordPress-owned opaque session
identifier; bind attempts to the opaque local session and configured project;
limit each session to ten creation requests per ten-minute window.

Browser reads of checkout, login context and payment status reject foreign
origins and cross-origin Fetch Metadata, including same-site subdomains.
When Origin is absent, a supplied Referer must match the site. Same-origin
GET requests can omit both headers. The checkout REST namespace disables
JSONP and removes WordPress CORS headers on ordinary responses, errors and
preflight requests. Other namespaces retain their normal behavior.

### XSS and unsafe content

**Threats:** project names, plan descriptions, policies, localized errors,
provider labels, URLs, or diagnostic values contain markup or scripts.

**Controls:** validate response shapes; treat text as text; escape at render;
use a small explicit allowlist only where formatted content is contractually
required; do not inject remote HTML; sanitize block attributes and shortcode
values; keep administrator diagnostics text-only and redacted.

### Cache leakage

**Threats:** full-page cache, CDN, REST cache, browser back-forward cache, or
service worker serves one buyer's data to another.

**Controls:** session-neutral server-rendered mount; private data fetched after
load; `Cache-Control: no-store, private` on auth, attempt, and status routes;
`Vary` only where safe; no customer data in localized script objects; clear
private state on logout and terminal teardown; document cache exclusions.

### Excess data retention

**Threats:** full webhook bodies, payment payloads, emails, platform IDs,
customer profiles, tokens, or provider artifacts accumulate in options,
tables, logs, and backups.

**Controls:** store opaque attempt/event IDs, state, hashes, timestamps, retry
metadata, sanitized error categories, an encrypted customer JWT with its
authoritative expiry, and only the encrypted request/action projections
required for bounded recovery; clear customer sessions on logout, credential
removal, and expiry cleanup; clear uncertain request projections
on authoritative creation, hard failure, or the first recovery/cron run after
the nine-minute replay limit; never store raw webhook bodies after verification;
bounded cleanup schedule; conservative documented uninstall; WordPress privacy
policy disclosure; no account exporter/eraser because operational attempts are
not mapped to WordPress users or a searchable customer identifier.

### Diagnostic-report disclosure

**Threats:** an administrator accidentally sends secrets, personal checkout
inputs, provider actions, or unbounded responses; a support action is forged;
diagnostic storage affects normal page performance; or a credential is exposed
while authorizing the report.

**Controls:** keep twelve bounded exchanges in a separate non-autoloaded option;
redact authorization, secrets, idempotency keys, personal/customer fields,
coupons, arbitrary metadata, and provider actions before persistence; replace
oversized bodies with structural summaries; require the administrator
capability, a dedicated nonce, and an explicitly labeled submission button
after the disclosure before server-side
`POST /v2/projects/:project_id/reports` with the fixed `platform` target; send
no API key in the report body; retain safe submission identifiers only; clear
traces on credential removal; keep download
available without transmission.

## Data classification

| Data | Classification | Intended location |
|---|---|---|
| Project integration key | Secret | Protected, non-autoloaded server storage |
| Webhook signing secret | Secret | Protected, non-autoloaded server storage |
| Customer JWT | Secret | Authenticated-encrypted customer-session table only |
| OAuth exchange key | One-time secret, 60-second lifetime | Callback fragment briefly, then one same-origin request and redacted upstream exchange; never stored |
| Attempt/idempotency ID | Sensitive opaque identifier | Bounded operational table and browser recovery state |
| Webhook event ID and payload hash | Operational | Bounded deduplication table |
| Plan/project presentation fields | Public after validation | Short-lived cache or response only |
| Payment URL/QR/address | Sensitive action artifact | Browser and bounded attempt recovery only if required |
| Email | Personal data | Optional upstream field; encrypted only during uncertain creation, never replayed after nine minutes, and cleared by the next recovery or WP-Cron run |
| Platform user ID | Personal data | Used transiently to derive a keyed hash; plaintext is not stored |
| Recent API diagnostic trace | Operational, may include project/resource and site URLs | Bounded non-autoloaded option; redacted before storage |
| Submitted support report | Administrator-authorized operational disclosure | BotSubscription after explicit consent; API key remains header-only |

## Residual decisions

The production security case still requires the following:

- Socket.IO live-update origin and cross-origin policy;
- continued ownership of the verified HTTPS return host;
- production redirect registration and provider URL allowlists;
- least-privilege storefront/settings scope;
- exact response and event schemas;
- post-purchase access mapping;
- signed webhook vector confirming HMAC key interpretation.
