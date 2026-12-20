=== BotSubscription ===
Tags: checkout, payments, subscriptions, discord, telegram
Requires at least: 6.5
Tested up to: 7.0
Requires PHP: 8.2
Stable tag: 0.7.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WordPress to BotSubscription, with native customer-authenticated checkout as the first module.

== Description ==

BotSubscription connects one WordPress site to one BotSubscription project.
Checkout is its first module. It loads authoritative customer-visible plans and
payment options, requires the project's Discord or Telegram login, creates
idempotent customer-bound payment requests, renders supported provider actions,
and recovers status through polling and signed webhooks.

Long-lived project credentials and customer JWTs remain encrypted server-side.
The browser receives only an opaque HttpOnly session cookie; raw card data,
wallet credentials, customer profiles, and full webhook payloads are not stored
by WordPress.

The plugin connects to the BotSubscription API at https://api.botsubscription.com.
Use Website verification to request approval of the WordPress HTTPS domain
and check customer login and payment returns.

Checkout supports hosted payment pages, saved payment methods, the Paddle
relay and crypto payment instructions. Customers can review memberships,
request chat invitations, access billing documents and fund a project balance.

== Installation ==

1. Install and activate the plugin ZIP on WordPress 6.5 or newer with PHP 8.2
   or newer.
2. Open BotSubscription > Connection.
3. Enter the UUID of the single BotSubscription project represented by this
   site and an unrestricted project API key.
4. Select Save and verify. The plugin checks API health, customer-visible
   plans, active merchant accounts, and project payment-reconciliation access
   before storing either credential.
5. In BotSubscription > Checkout, select an existing HTTPS page or create a draft.
   Use Checkout design > Add editable checkout block and open editor when you
   want WordPress visual controls for the actual checkout.
6. Open **BotSubscription > Website verification**. Request owner approval
   and confirm that customer login and payment returns are both ready.
7. Verify webhook registration and delivery on a public HTTPS site. Local
   loopback sites use polling and scheduled payment checks instead.
8. Publish the checkout page. In Account pages, assign existing pages or
   select Publish missing account pages. Automatic site menus keep the
   checkout link. Customers see the account sections after signing in.
9. Complete a test login and purchase with a sandbox payment option.

Both credential fields are locked after verification. Replacing them requires
explicitly removing the webhook and confirming credential removal.

Public checkout requires HTTPS. HTTP is allowed only for an exact loopback URL
when WordPress explicitly runs as a local or development environment, and the
BotSubscription API must allow that exact host and port. The host
must provide Sodium or OpenSSL AES-256-GCM.

== Frequently Asked Questions ==

= Does WordPress process card details? =

No. WordPress sends identifiers and contract-approved checkout inputs to
BotSubscription. Payment credentials go only to the provider flow returned by
BotSubscription.

= Does a buyer need a WordPress account? =

No. The buyer must log in through the Discord or Telegram platform configured
for the BotSubscription project, but no WordPress account is required.

= How do I join a chat after payment? =

Confirmed plan payments take you to **Memberships**. The first membership
shows its chats automatically. Use **Show chats** for another membership.
Choose **Join channel**, **Join group** or **Join Discord**. BotSubscription
checks access before opening a temporary invitation in a new tab.

= How is customer login protected? =

The browser receives a single-use exchange key in the callback fragment, clears
the fragment immediately, and sends the key to WordPress. PHP exchanges it once
with the exact return origin and browser User-Agent. The customer JWT is
encrypted server-side and never enters HTML, JavaScript storage, logs, or public
REST responses. A timeout during exchange requires starting login again.

= Why is the API key field empty after saving? =

The key is write-only and is never rendered back into the page. The Connection
screen shows the result of the last credential check. The key and
project fields stay disabled until you remove the registered webhook and
complete the warned Remove saved credentials process.

= How do I add checkout without Gutenberg? =

Selecting a checkout page adds the default renderer automatically. You may also
use `[botsubscription_checkout]`; `compact` and `show_title` accept `true` or
`false`.

= Can I change the checkout design? =

Yes. Under **BotSubscription > Checkout**, use **Add editable checkout block
and open editor** for a selected page that currently uses automatic injection.
The existing page content is preserved and the checkout becomes a normal
dynamic block with WordPress color, spacing, typography, border, width, and
display controls.
Checkout also inherits the theme font and provides documented CSS
variables, semantic classes, child-theme template overrides, and before/after
hooks. Arbitrary JavaScript is kept in reviewed theme or plugin code instead of
a settings textarea.

= Can I inspect a payment error? =

Find the customer’s support reference under **BotSubscription > Support**.
Each recent API error shows its error message, with email addresses and
credential-like values removed. Expand the error to see selected request and
response fields, and use **Copy details** to paste them into a support
message. The plugin keeps up to 12 eligible API traces, including successful
calls. It does not store unfiltered HTTP exchanges.

= Can I send diagnostics directly to BotSubscription? =

Yes. Report diagnostics to BotSubscription sends an explicitly confirmed,
redacted report through the project-scoped platform-support route. Download is
available separately when direct delivery is unavailable.

= What data is removed on uninstall? =

Schedules and the plugin capability are always removed. Configuration,
encrypted customer sessions, and operational tables are preserved by default.
Enable the explicit uninstall deletion setting before uninstalling to remove
those records as well. Expired customer sessions cannot authenticate upstream
and are cleaned daily while the plugin is active.

== Changelog ==

= 0.7.1 =

* Make payment choices easier to scan and search large currency lists by code.
* Separate manual payment checks from automatic polling and hide expired crypto instructions.
* Identify the signed-in account and login service more clearly.

= 0.7.0 =
* Check the original membership payment or top-up automatically after a lost response.
* Show checkout step timings under BotSubscription > Support.
* Verify an HTTPS website with owner approval and check login and payment returns separately.
* Connect to the production BotSubscription API.
* Show a generic payment icon for every provider instead of bundled provider logos.
* License the plugin under GPL-2.0-or-later.

= 0.6.9 =
* Show the error message for recent API errors at the top of Support, with a Copy details button.
* Show administration times in the site's date and time format and timezone.

= 0.6.8 =
* Show a spinner on buttons while a payment, login or status request is in progress.

= 0.6.7 =
* Show an unfinished payment as a clear card with its plan, provider, price and one Continue to payment button.

= 0.6.6 =
* Reopen the buyer's open payment when they leave the provider page and buy the same plan again.

= 0.6.5 =
* Use plain language and the hosted checkout's terms in customer payment and recovery messages.
* Keep customer-facing errors free of the BotSubscription name.

= 0.6.4 =
* Show plans the buyer already has as Active cards that cannot be selected again.

= 0.6.3 =
* Match the checkout and account pages to the blue palette of the administration screens.

= 0.6.2 =
* Show the BotSubscription logo and brand colors in the WordPress admin area.
* Summarize system health, connection and support in plain language, with reference values under Technical details.

= 0.6.1 =
* Use the full width of the WordPress admin area and align icons, labels, fields and buttons across every BotSubscription screen.
* Show a focus ring for keyboard navigation only.

= 0.6.0 =
* Manage checkout from the BotSubscription sidebar menu and review recent API errors in Support.
* Link existing members to their memberships when the plan cannot be purchased again.

= 0.5.5 =
* Direct existing members to their chats when a plan is already active.
* Show clearer errors with support references and recent API errors in settings.
* Improve navigation and payment method confirmations. New balance payments now default to saving the method where supported.

= 0.5.4 =

* Highlight pending payments and take buyers to Memberships after confirmation.
* Show included chats and open invitations in a new tab with one click.
* Show the buyer's display name and current balance in a shorter account menu.

= 0.5.3 =

* Compare plans in a responsive grid with prices and currencies on each card.
* Highlight the full choice when navigating plans and providers by keyboard.
* Simplify Memberships and add a Back link to account and payment headings.

= 0.5.2 =

* Open checkout on the plan selector and return there after leaving a hosted payment.
* Go directly to the provider when a plan requires payment there.
* Offer a separate status link when an earlier order blocks a new purchase.

= 0.5.1 =

* Keep account pages out of automatic WordPress page lists while preserving direct links.

= 0.5.0 =

* Publish editable WordPress pages for every account section and keep older links working.
* Keep account navigation available during payment and after a provider return.
* Review payment choices after leaving PayPal and check the prior order before continuing.

= 0.4.0 =

* Open memberships, payments, billing, documents and wallet activity from shareable links.
* Load saved methods automatically and manage them on the Payment methods page.
* Support provider setup returns on approved loopback development sites.

= 0.3.5 =

* Group order details, payment choices and account actions by task.
* Hide unnecessary email and currency inputs and let site owners hide coupon entry.

= 0.3.4 =

* Clear PayPal return parameters and wait for confirmation before showing payment success.
* Warn site owners when plans have no enabled chats.

= 0.3.3 =

* Keep hosted payment links available through pending status checks and page reloads.
* Offer a replacement for unpaid PayPal plan checkouts that have lost their link.
* Hide unsupported payment recovery and cancellation controls.

= 0.3.2 =

* Keep payment requests recoverable after HTTP timeouts.
* Explain when a payment option is unavailable and let the buyer choose another.

= 0.3.1 =

* Improve payment history, membership lists and development billing lookups.
* Label sandbox options and explain checkout configuration errors.

= 0.3.0 =
* Added customer memberships, chat invitations, account history and billing controls.
* Added saved methods, coupon previews, balance funding and payment recovery.
* Updated the responsive checkout design and local polling diagnostics.

= 0.2.4 =
* Load required payment fields and enabled settlement currencies for the selected provider.
* Prevent changed checkout details from silently reusing a previous payment attempt.
* Improve login readiness and redacted support diagnostics.

= 0.2.3 =

* Added an explicit loopback-only API origin override for local development.
* Kept production HTTPS checks, redirect restrictions, and credential isolation intact.
* Documented activation and removal of the local override in docs/setup.md.

= 0.2.2 =

* Fixed misleading login errors when an upstream failure is served with HTTP 200.
* Added validated checkout loading, safe support references, and a retry action.
* Fixed stalled-response timeouts and invalid recovery-link handling.
* Added customer-login platform readiness checks and sample checkout editor previews.

= 0.2.1 =

* Add an explicit editable-checkout-block workflow for selected pages.
* Accept successful project report responses without requiring optional
  resource fields, and correct previously misclassified 2xx results.
* Flag missing webhooks as critical and retry registration automatically at a
  bounded interval.
* Permit HTTP only for exact loopback URLs in explicit local/development
  environments while retaining public HTTPS enforcement.

= 0.2.0 =

* Present the package as BotSubscription, with Checkout as its first module.
* Add mandatory project-selected Discord or Telegram login with single-use PHP
  exchange mediation and immediate callback-fragment cleanup.
* Store rolling customer JWTs encrypted server-side behind an opaque HttpOnly
  cookie; add upstream revocation and retain transient logout failures for a
  safe revocation retry.
* Use customer authentication for plans and payment creation while retaining
  the unrestricted project key for merchant discovery and reconciliation.
* Reject restricted project keys during setup, bind attempts to a one-way
  customer identifier, and clear customer sessions on credential removal.
* Add schema migration, retention, privacy, redaction, failure, and full
  login-to-payment integration coverage.

= 0.1.4 =

* Add WordPress-native checkout design controls and extension points.
* Make Network capability-driven, automate initial webhook registration, and
  serialize support logs according to the project report contract.

= 0.1.3 =

* Parse provider-keyed merchant accounts, lock both credentials, and submit
  diagnostics through the project-scoped support route.

= 0.1.2 =

* Add warned credential removal, automatic selected-page rendering, bounded API
  traces, and direct consented support reports.

= 0.1.1 =

* Validate credentials before storage and add actionable connection
  diagnostics.

= 0.1.0 =

* Initial development checkout MVP with block/shortcode rendering, idempotent
  attempts, provider actions, polling, webhooks, recovery, and diagnostics.
