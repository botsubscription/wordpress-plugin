# Privacy and Data Handling

The plugin contributes suggested text to WordPress's Privacy Policy Guide. Site
owners should adapt that text to their jurisdiction, BotSubscription agreement,
payment providers, and actual retention settings.

WordPress first coordinates the project's Discord or Telegram login. The
browser callback supplies a one-time exchange key, which is cleared from the
URL immediately and submitted only to a same-origin WordPress route. WordPress
forwards it once to BotSubscription with the site origin and browser user
agent. It stores the resulting customer JWT in an
authenticated-encryption envelope. The JWT never enters page markup,
JavaScript storage, analytics, diagnostics, or public REST responses.
The signed-in menu uses the session display name or username when provided.
The name and balance stay in the current view. WordPress does not save them
in the customer session table. After a confirmed purchase, a timestamp in
tab storage lets Memberships show a one-time notice for up to one minute.
When a payment response is lost after a confirmed conflict recovery, WordPress
temporarily links the two local checkout UUIDs on the server for up to three
minutes. This link contains no payment details or credentials and is not sent
to the browser.

For checkout, WordPress sends BotSubscription the selected plan and merchant
account, currency and any applicable coupon or network choice. The checkout
form requests billing email only when the payment provider requires it. The customer
is derived by BotSubscription from the JWT; WordPress never accepts a
caller-supplied customer or platform user ID. Raw card details and wallet
credentials do not pass through WordPress.

Support displays up to 12 recent checkout timing records from the last
24 hours. They contain the start time, operation type, HTTP status and
durations only. They are stored locally, excluded from support reports
and cleared on disconnect. Older records are pruned on new submissions
and during daily cleanup. The browser measures submission duration locally.
During recovery it sends the unchanged checkout form to the same WordPress
site to match the original attempt. Lookup never forwards it to a provider.

Read-only customer account views are implemented under the confirmed account
contract. Their privacy boundary permits payment-history display, document
metadata, membership dates and project balance only for the current user JWT.
Requests do not accept another user or parent selector. Account responses must
remain transient in server memory and the current page: no local account tables,
browser persistence, shared caches or diagnostic traces. Monetary values retain
their exact decimal-string representation. Explicit document download requests
obtain an optional signed URL, validated by the existing public-HTTPS URL
policy. Signed links are not stored or logged and document bytes are not proxied
through WordPress. The browser hides signed links after 180 seconds; this is
not a validity guarantee because upstream may reuse a cached link.
Chat invitations are explicitly requested with the server-held user JWT using
internal target UUIDs from a customer-visible plan. The backend authorizes
access; WordPress does not infer it from payment completion or membership dates.
Invitation responses are private and non-cacheable; their links are neither
persisted nor traced. The first chat list loads automatically. The customer's
join action opens an isolated tab with no referrer. If the browser blocks the
tab, a fallback link expires from the page after 180 seconds or sooner if the
provider specifies an earlier expiry. Already-joined results expose no link.
Account views do not change upstream retention or ownership. Balance activity
checks each row against the signed-in customer and omits transaction IDs,
customer IDs, references and metadata from the response.

The billing editor reads and updates the current user's invoicing profile using
only the server-held user JWT. Before each operation, WordPress parses the
project's canonical checkout link and performs a credential-free public alias
lookup solely for invoice-details visibility, requiring a matching project.
It does not fetch that checkout link. Billing fields remain out of persistent
WordPress storage, shared caches and diagnostic traces. Explicit partial updates
leave omitted fields unchanged; selected null values clear fields. An uncertain
save requires reloading the profile rather than automatically repeating it.

Project-balance top-up sends the amount as an exact decimal string and the
selected merchant account using the customer JWT. Saving a payment method is
selected by default for new top-up methods. Customers can clear the checkbox
before submitting. The funding button reflects their choice. Saved methods
load automatically and customers can choose a usable method bound to
the selected merchant before submitting a charge. Ownership is checked
server-side; saved-method display data remains page-local. Hosted and saved-method
payment keep raw card data outside WordPress. Uncertain recovery retains the
same request and idempotency key without silently changing the funding source.
After a top-up conflict, the tab can keep the opaque attempt ID alongside
the retry key in session storage. This lets a confirmed final status clear
the matching key after a provider redirect. The association grants no
access to payment data and is removed with the key or at logout.
Schema 5 stores a typed balance
attempt without a plan identifier in the existing operational ledger; existing
encryption, expiry and deletion rules apply. No local wallet ledger is created,
and a completed top-up is not treated as a membership or entitlement grant.

Schema 6 can link a new top-up to the opaque identifier of the earlier
attempt. Both records retain their own expiry. Provider returns and explicit
status links carry a session-bound attempt identifier. Checkout removes it
from the address bar. Only the customer who started a payment can read its
status, so an expired login must be renewed first. When a customer chooses to
log in for that check, the attempt identifier and the return result stay in
tab storage until the next page load.

On multisite, each site uses separate names for the checkout cookie and
tab storage entries. Sites on the same origin still share the browser's
storage area. The opaque checkout cookie uses the attempt retention period
in effect when it is issued, bounded to 4–30 days. BotSubscription can expire or revoke login
independently. Payment status reads have a separate allowance of 60 requests
per minute per browser session.

The customer-session table contains an opaque browser-session hash, project ID,
one-way keyed customer hash, platform name, encrypted JWT, and timestamps. It
does not contain the customer's plaintext Discord/Telegram identifier or
profile. A successful logout revokes the upstream token before deleting the
local row. A transient upstream logout failure keeps the encrypted row so the
visitor can retry revocation safely. A session is also deleted on credential
removal, expiry cleanup, or opt-in destructive uninstall. The default uninstall policy preserves its
encrypted row, but an upstream-expired or revoked JWT cannot authenticate.

Local operational records contain opaque attempt/event identifiers, one-way
browser and customer hashes, project/plan/merchant identifiers, state,
timestamps, retry metadata, sanitized error categories, and a webhook payload
hash. The checkout email address exists only inside an encrypted uncertain-request replay
payload. The payload becomes ineligible for replay after nine minutes and is
deleted by the next checkout recovery or WP-Cron run. On a site without a real
cron runner, deletion can be delayed until WordPress receives another request.
Encrypted payment action data is cleared at terminal state or retention expiry.
Scheduled deletion requires the plugin to remain active and WP-Cron to run.
The default uninstall policy preserves operational records until the plugin is
reinstalled; sites that do not need recovery should enable deletion before
uninstalling.

Permanently deleting a multisite subsite can leave its checkout attempts,
webhook events and encrypted customer sessions in three database tables.
Scheduled cleanup stops and a later plugin uninstall cannot find that site.
Review retention requirements with your host before deleting a subsite.

Website verification sends the site's HTTPS hostname to BotSubscription.
The owner may receive a confirmation request through a bot or email.
WordPress stores the hostname, API origin, project and proposal IDs, proof
path and encrypted proof secret in a non-autoloaded option. The proof
endpoint returns only a signature. The proof survives key rotation. After
disconnecting, remove it separately under **Website verification** when
retiring the site. Opt-in uninstall deletion also clears it. Verification requests
are excluded from API diagnostics. The separate verification key is used
only while the setup form is open and is never saved as a checkout key.

The plugin also keeps a non-autoloaded ring of the twelve most recent
eligible BotSubscription API exchanges for administrator diagnostics. It may contain the
site and selected-page URLs, exact BotSubscription URLs with project/resource
identifiers, public catalog fields, status codes, timings, response hashes, and
redacted request/response projections. The plugin discards non-JSON response
text and limits login, payment, webhook and reporting bodies to selected
fields. Those fields include the upstream error message, shortened to 300
characters after email addresses and credential-like values are replaced.
Membership checks and buyer browser user agents are excluded. Authorization
values, API and webhook secrets, idempotency keys, emails, customer identifiers, coupon values,
provider payment actions, cookies, signatures, arbitrary metadata, and webhook
bodies are removed. The ring is overwritten as requests occur and is cleared
when credentials are removed. The default uninstall policy preserves it; the
opt-in deletion policy removes it.

If a database permission prevents table deletion, records in the affected
table remain until deletion succeeds. The plugin clears saved credentials
and retains the deletion preference so an administrator can retry.

When an administrator explicitly consents to **Report diagnostics to
BotSubscription**, WordPress sends a redacted configuration snapshot, the
administration-page URL, browser user agent, and up to five recent redacted
exchanges to BotSubscription. The project API key authorizes that server-side
request but is not part of the submitted report. Downloading the report does
not transmit it.

The records are not mapped to a WordPress account, indexed by email, or
searchable by a plaintext buyer identity. The keyed customer hash cannot be
used as an exporter lookup value without the upstream identifier that WordPress
does not retain. The plugin therefore does not register WordPress account
exporter or eraser callbacks. A visitor can end the active local and upstream
session with the checkout's **Log out** action. BotSubscription remains
responsible for its customer, billing, subscription, entitlement, and
platform-access records.
