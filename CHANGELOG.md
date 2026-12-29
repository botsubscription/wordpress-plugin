# Changelog

All notable changes to BotSubscription for WordPress are recorded here. Releases use
semantic version numbers; unreleased changes are collected under an
`Unreleased` heading before the next version is cut.

## 1.0.3

- Keep the last website check in System health after the storefront cache expires, and record checks made under Website verification.
- Tell buyers when they can retry after reaching the payment attempt limit, and suggest another payment option when the provider rejects the order details.
- Describe a payment that BotSubscription is still preparing instead of reporting a failed status check.
- Allow account pages to be saved again when a page load is stopped while publishing.
- Use one date format across memberships, payment history, documents, balance activity and payment deadlines.
- Show a singular unit for a single billing period and correct the capitalization of PayPal and card brands.
- Raise the contrast of status descriptions, separate the verified checkout button from the readiness list and remove a nested banner landmark in the admin screens.

## 1.0.2

- Keep payment recovery available after an unreadable success response and preserve recovered payments when a delayed error arrives.
- Honor webhook retry delays, preserve settings edited during connection checks and report incomplete data removal.
- Respect WordPress page passwords, avoid unnecessary account page lookups and preserve keyboard focus during payment checks.
- Refresh the balance after a completed top-up and omit unconfirmed amounts from hosted payment instructions.

- Verify the customer's login with BotSubscription before returning any saved payment details. Use the customer's own credentials to check payment status from the browser.
- Stop payment recovery when the account becomes unavailable. Keep uncertain payments available for reconciliation if a retry is denied.
- Restrict browser reads of checkout data to the site's origin and disable CORS and JSONP for the checkout REST routes.
- Validate payment return parameters and preserve the full checkout URL through sign-in and Paddle redirects.
- Limit payment return handling to assigned pages and identify recurring plans before payment.
- Let buyers change a saved method rejected locally before a new top-up starts. Keep uncertain retries tied to the original payment.
- Preserve draft assignments, synced patterns and existing page content when configuring checkout. Check page permissions and exclude the WordPress posts page.
- Apply account page changes when publishing missing pages and schedule manual payment checks independently of the hourly task.
- Explain how to handle an unreadable API key when testing or removing a webhook.
- Preserve local activation when rejecting network activation. Honor each site's uninstall preference on multisite.
- Use separate checkout cookies and tab storage names for each multisite storefront. Existing multisite buyers must sign in again and may need help checking payments started before the update.
- Require WordPress debug logging for diagnostic log entries and clarify cookie lifetime and sign-in service terms.
- Protect an active installation when deleting another copy of the plugin. Keep checkout visible when a theme shows an excerpt first.
- Keep billing edits during a local rate limit and allow a fresh hosted plan submission after a confirmed validation failure.
- Localize subscription and invoice labels and report synced checkout patterns in diagnostics.
- Keep the top-up button disabled during the retry delay. Treat escaped shortcode examples as text when detecting checkout content.
- Preserve ordinary page anchors during sign-in and release the matching top-up key after a recovered payment reaches a confirmed terminal state.
- Send signed-in customers back to Balance after a failed, cancelled or expired top-up.
- Show sign-in as unavailable without project credentials and track webhook delivery separately for each registration.

## 1.0.1

- Show a payment only to the signed-in customer who started it. Logging out, an expired login or another customer on the same browser no longer reveals an open payment.
- Ask buyers to log in when their login expired during payment, then return them to the same payment.
- Check the browser session, customer login or webhook signature in the REST permission callbacks.
- Confirm that every database table and column exists before recording a completed setup. Activation explains a failure, and active sites show a notice and try again.
- Confirm that the local login is removed before reporting a successful logout, and keep a page load in another tab from restoring it.
- Load the checkout styles only on pages that show the checkout, including in classic themes.
- Limit scheduled payment checks to the connected project.
- Remove the scheduled jobs of individual payments and webhook events on deactivation and uninstall.
- Load the WordPress page list once for all account page selectors and keep child pages of the checkout available for assignment.

## 1.0.0

- Automatically close a pending Stripe checkout that blocks a new plan purchase and retry once after confirmed cancellation.
- Use `botsubscription` for the plugin folder and translations. Existing page assignments, settings, blocks and webhook paths are unchanged.
- Require exact confirmation for sensitive administrator actions and validate website verification requests before processing them.
- Delete expired and active local checkout cache entries in batches on opt-in uninstall.

## 0.8.0

- Explain how to sell Telegram and Discord memberships, connect a project and manage plans from the BotSubscription Dashboard.
- Document external services, payment redirects, QR images and optional support reports in the WordPress listing.
- Use WordPress language packs for translations and update the compatibility checks for WordPress 7.2.

## 0.7.1

- Give payment providers more room, show the signed-in service clearly and make long lists of settlement currencies searchable.
- Show the amount, network, payment address and QR code together. Hide expired instructions without deciding the payment outcome.
- Let buyers check payment status between automatic checks, display the next check and keep polling through longer crypto payment windows.

## 0.7.0

- Check the original payment or top-up after a browser timeout or lost response without submitting another payment.
- Show per-step checkout timings on the Support screen, including requests that ran longer than the browser deadline.
- Add website verification with owner approval, explicit domain replacement confirmation, automatic status checks and a persistent HTTPS ownership proof.
- Rotate outbound API reads and replay-safe idempotent mutations automatically between `api.botsubscription.com` and `api2.botsubscription.com` on transport timeouts or transient gateway failures, reusing stable UUID `Idempotency-Key`s within bounded per-attempt and total timeouts.
- Remove the unused `POST .../resume` checkout action; unpaid payments resume via `GET /payment-requests/:id` (`payment_url`) and hosted cancellation remains disabled by default until supported by the API.
- Guide disconnected administrators to **Connection** first on the Website verification screen, moving separate one-time key verification behind an advanced disclosure.
- Add direct **BotSubscription Dashboard** (`https://dash.botsubscription.com`) links to the WordPress admin sidebar submenu, plugin header bar, and Overview screen, and display the installed plugin version in the admin header bar.
- Connect to the production API at `https://api.botsubscription.com`. A loopback API override remains available on sites that WordPress reports as local or development.
- Remove compatibility with pre-release builds: the old settings-page redirect, the first encrypted-secret format and a stored report-status repair. Sites that ran those builds must save their credentials again.
- Buyer messages refer to "this site" instead of the project.
- Show a generic payment icon for every provider instead of bundled provider logos. Sites can add official artwork with the `--bs-logo` CSS variable.
- License the plugin under GPL-2.0-or-later.

## 0.6.9

- Show the BotSubscription error message in Support traces and in each Recent API errors row, limited to 300 characters with email addresses and credential-like values removed. Previously only the error code was kept.
- Move Recent API errors to the top of the Support screen instead of the Technical details disclosure.
- Add a Copy details button to each error. The copied text starts with the support reference and UTC time.
- Show administration times in the site's date format, time format and timezone instead of raw UTC or ISO 8601 values.

## 0.6.8

- Show a spinner on payment, login, status and recovery buttons while their request is in progress, and on "Continue to payment" while the provider page opens. Buttons waiting out a retry delay stay disabled without a spinner.

## 0.6.7

- Redesign the unfinished payment page as a payment card showing the plan, provider logo, price and a "Waiting for payment" badge, with one full-width "Continue to payment" button and a note naming the provider. The page title now reads "Complete your payment", as on the hosted checkout.
- Show "Redirecting…" while the browser opens the provider page, and remove the focus box drawn around the status text.
- Include the plan and payment option identifiers in the public attempt view so the page can label the payment from the existing catalog.

## 0.6.6

- When a buyer leaves the provider page and buys the same plan again with the same details, reopen their open payment instead of showing "Payment already in progress". A payment that completed in the meantime is shown as completed.
- Explain the remaining open-payment conflict in plain language and stop linking it to Payment history, which lists completed payments only.

## 0.6.5

- Rewrite customer payment, recovery, top-up, coupon and document messages in plain language, using the same terms as the hosted checkout: "Use another card or account", "Saved", "Test", "Waiting for payment", "Check payment status" and "Continue to payment".
- Warn buyers not to start a new payment while one is still waiting, so they are not charged twice.
- Only say a saved payment method could not be charged when the charge was actually rejected.
- Remove the BotSubscription name from customer-facing errors and the hidden checkout heading.

## 0.6.4

- Show plans the buyer already has as plain Active cards after the purchasable plans, with a "You already have this plan" line, instead of a link that looked like another plan choice.
- Explain the final-amount notice and the all-plans-active message in plain language.

## 0.6.3

- Give the customer checkout and account pages the same blue palette as the administration screens, including the dark sign-in, plan, membership, balance and completion panels.
- Recolor the shared ribbon artwork to the brand blues instead of filtering it in the admin.
- Keep green for active memberships, receipts and joined chats, amber for pending payments and red for errors.

## 0.6.2

- Use the BotSubscription logo in the admin header and sidebar menu, and the brand blues across administration screens.
- Summarize System health, Connection and Support in plain language. Codes, request IDs, endpoints and recent API errors move under a Technical details section on each screen.
- Stop showing the standing customer login caution. Login problems that block customers still appear as critical issues, and the return URL detail stays under Technical details.
- Describe retention settings by what they keep.

## 0.6.1

- Let administration screens fill the WordPress content area and space their sections evenly.
- Center button icons, form labels and overview metrics on shared lines, and span System status actions across the card.
- Draw the focus ring for keyboard navigation only, with room around portal shortcuts.
- Mark each System status value with a state indicator.

## 0.6.0

- Add a WordPress sidebar menu with a portal overview and separate configuration, recovery and support screens.
- Check the buyer’s existing memberships before offering a plan for purchase.
- Show selected redacted request and response fields for recent API errors.
- Exclude expected payment lookup probes from errors and discard non-JSON response text from diagnostic traces.

## 0.5.5

- Explain active membership conflicts and link to Memberships for one-time and recurring plans.
- Show payment errors with a copyable reference and recent error codes in the admin Support section.
- Keep account navigation steady when selecting a page and confirm method setup and removal inside the portal.
- Select saving by default for new balance payment methods and show the choice in the funding button.

## 0.5.4

- Distinguish pending payments visually and open Memberships after a confirmed plan payment.
- Load the first membership's chats and open authorized invitations in a separate tab.
- Show the signed-in account name and balance. Keep balance activity inside Balance and preserve direct billing and document links.

## 0.5.3

- Present multiple plans in responsive cards and retain the single-plan pass.
- Move keyboard focus to the full plan or provider choice and remove redundant theme outlines on pointer selection.
- Consolidate Memberships into a single list and move back navigation into the page heading.

## 0.5.2

- Start membership checkout at plan selection even when another order is open.
- Send a submitted hosted plan payment directly to the provider and return to the ordinary form on cancellation.
- Let BotSubscription handle order replacement. Offer a status link for a matching payment only when a new purchase conflicts with it.

## 0.5.1

- Keep account pages out of the default WordPress Page List block and classic page menus. Direct links and manually configured navigation remain available.

## 0.5.0

- Publish or assign seven WordPress account pages and use their permalinks in checkout, login recovery and saved-method returns.
- Keep the account menu available during checkout recovery and payment confirmation.
- Offer payment review after leaving PayPal, recover open orders and explain existing subscription and open checkout conflicts.
- Separate plan and balance recovery and warn when a second top-up could fund the balance twice.
- Track replacement relationships in schema 6 so earlier orders remain reconcilable without taking over checkout.

## 0.4.0

- Give each account section a direct link, a dedicated view and responsive navigation.
- Add shareable customer links to checkout settings and restore account destinations after login.
- Load saved methods automatically while keeping new payments selected by default.
- Support approved local development returns for standalone setup and require HTTPS for provider links.

## 0.3.5

- Separate order review, payment selection and membership management.
- Ask for billing email only when required. Show a currency selector only
  when the buyer can choose between currencies.
- Collapse saved methods and coupon entry. Site owners can hide coupon
  entry from the checkout page settings.

## 0.3.4

- Remove PayPal return parameters before rendering the checkout page.
- Show a confirmation message instead of another payment link while a
  successful provider return awaits an authoritative status update.
- Identify plans without enabled chat destinations during connection checks.

## 0.3.3

- Retain the encrypted payment link through pending reads for the same provider.
- Recheck customer ownership and payment status before replacing a pending
  PayPal plan checkout that has lost its link.
- Disable hosted resume and cancellation on API versions without those routes.

## 0.3.2

- Preserve the original payment request and idempotency key on HTTP 408.
- Let buyers change payment options after confirmed Paystack and FastSpring
  setup failures without exposing provider diagnostics.

## 0.3.1

- Load memberships and payment history when the API omits pagination fields.
- Preserve the HTTP origin for development billing lookups.
- Check the project payment environment before offering merchants and show
  the last verified mode with the matching payment option count in settings.
- Label sandbox merchants, show payment configuration errors with a support
  reference and accept network-specific settlement codes up to 20 characters.

## 0.3.0

- Show customer-owned project balance activity with exact signed amounts.
- Distinguish cancelled logins, temporary provider failures and account
  conflicts when a buyer returns to checkout.
- Add section links and a checkout shortcut to WordPress settings. Separate
  credential removal from routine configuration.
- Guide buyers from account login through payment to membership invitations.
  Keep account actions available after payment and preserve the original
  payment details across uncertain retries.
- Apply editor border settings and improve keyboard and mobile layouts.
- Skip webhook registration on local loopback installations. Schedule public
  registration recovery immediately after a failed attempt.

- Add a project-gated billing editor with explicit partial updates and field
  clearing, private customer authentication and reload-required uncertain saves.
  Keep profile data out of local storage, shared caches and diagnostic traces.

- Add explicit Telegram/Discord invitation actions from customer-visible plan
  targets, with backend-authorized access, safe temporary links and an
  already-joined state. Invitations are never issued automatically.
- Add hosted project-balance top-up with exact decimal amounts, explicit saving
  consent and schema-5 typed attempts in the existing idempotent recovery ledger.
  Keep balance completion separate from membership and entitlement decisions.
- Add deliberate saved-method funding with usable merchant-bound choices,
  explicit charge submission and frozen replay inputs without silent fallback.
- Authenticate coupon preview and purchase-time validation with the user JWT.
- Add explicit document downloads with public-HTTPS validation and a
  bounded browser link lifetime, without proxying bytes or storing signed URLs.
- Apply display limits by Unicode character count.

- Add read-only customer history, document
  metadata, membership and project-balance views with user-bound requests,
  exact decimal amounts and no persistent account-data copies.

- Add a selected-plan summary, explicit coupon eligibility and amount preview,
  and a customer-owned active-plan snapshot. Keep final pricing and access
  decisions authoritative in BotSubscription.
- Display saved-card expiry without imposing local charge rules. Improve
  checkbox sizing, wrapping, keyboard focus, forced colors and editor previews.
- Flag missing or overdue recovery and cleanup schedules. Distinguish verified
  API credentials, scheduled jobs and observed webhook delivery in readiness.
- Add an explicit administrator action to restore missing local recovery and
  cleanup schedules without resetting existing or overdue tasks.
- Support the optional Razorpay standard/UPI override and display returned
  crypto network and expiry information without inferring payment completion.
- Add deliberate recovery and cancellation of an existing customer-owned
  payment request, preserving uncertain outcomes without automatic retries.
- Protect payment status updates atomically so stale pending or cancellation
  responses cannot overwrite confirmed completion.

- Isolate concurrent browser requests so catalog refreshes cannot cancel payment
  method operations. Add status-only payment recovery controls, validate recovered
  attempt identity, and remove stale provider actions when an attempt is absent.

- Add customer-owned saved payment method listing, provider-hosted setup,
  confirmed removal with renewal warnings, and merchant-bound checkout reuse.
  Exclude saved-method data from diagnostics and preserve purchase idempotency.

- Surface critical configuration and readiness errors at the top of the admin
  settings page, with links to their controls; retain ordinary warnings in place.

## 0.2.4 | 2026-09-07

- Reject changed checkout details under an existing idempotency key, retaining
  only a keyed input fingerprint after temporary recovery data is cleared.
- Preserve legacy attempt status recovery through an additive storage migration.

- Load selected payment-option requirements, enforce required billing email,
  and validate crypto settlement choices independently of plan currencies.
- Block payment submission while required choices are loading or unavailable,
  ignore stale selection responses, and offer a bounded deliberate retry.

- Include machine-readable login readiness in support reports and exclude
  development-only files from release archives.

- Show customer login readiness separately from API connectivity, including
  return-page validation and advance warnings for local HTTP callbacks.
- Pause login after a confirmed initialization rejection and enable a deliberate
  retry after the cooldown without automatically creating OAuth state.
- Preserve specific login errors alongside readiness guidance and clean up the
  rejection cache during opt-in uninstall.

## 0.2.3 | 2026-09-07

- Add an explicit server-configured loopback API override for local and
  development sites without changing the default HTTPS origin.
- Limit the exception to literal loopback IPs and valid ports; reject URL
  credentials, paths, queries, fragments, and non-loopback destinations.
- Keep redirects disabled and HTTPS certificate checks enabled, and display
  the effective origin with a development warning in settings.
- Document local connectivity and callback limitations.

## 0.2.2 | 2026-09-07

- Normalize nonstandard upstream failures to WordPress-supported HTTP errors
  and recognize error envelopes even if their HTTP status is incorrectly 200.
- Validate checkout bootstrap data and offer a manual retry with bounded
  backend delays and safe support references.
- Keep request timeouts active through response-body parsing and ignore
  malformed recovery IDs instead of leaving checkout stuck loading.
- Check anonymous project login-platform discovery during connection validation
  and stop mislabeling every OAuth initialization HTTP 400 as a return-URL error.
- Add sample login, plan-selection, and pending-payment previews in the block
  editor, with explicit documentation of the template customization boundary.
- Extend behavior and integration regression coverage and document packaged
  installation verification.
- Update development-only coding-standard tools to patched releases and add
  a locked-dependency security audit to release verification.

## 0.2.1 | 2026-07-11

- Added a settings-guided workflow that preserves an existing selected page,
  appends one editable checkout block, and opens the WordPress design editor.
- Treat successful project support-report responses as accepted even when the
  platform-delivery path omits optional report resource fields, and repair
  previously misclassified successful 2xx results.
- Made a missing webhook a critical readiness fault with persisted safe
  diagnostics, an immediate retry, and bounded automatic self-healing that
  pauses after deliberate removal.
- Allowed HTTP checkout/login/webhook URLs only for exact loopback hosts under
  an explicit WordPress local/development environment; public sites continue
  to require HTTPS.

## 0.2.0 | 2026-07-11

- Reframed the public plugin and administrator surface as BotSubscription,
  with a WordPress-native Checkout module and compatibility-preserving internal
  identifiers.
- Added mandatory project-selected Discord or Telegram login through the
  canonical public initialization routes and single-use PHP-mediated exchange.
- Remove recognized callback fragments immediately, ignore raw upstream
  messages, and require a fresh login after an uncertain exchange instead of
  replaying the one-time key.
- Added encrypted server-side customer JWT storage behind an opaque Secure,
  HttpOnly, SameSite cookie, rolling token replacement, upstream revocation,
  local logout, expiry cleanup, and credential-removal cleanup. Transient
  logout failures retain the encrypted session so authoritative revocation can
  be retried instead of losing the only token copy.
- Load customer-visible plans and create payment requests with the customer
  JWT; retain the unrestricted project key for merchant discovery, webhooks,
  reports, and project-scoped payment reconciliation.
- Bind local attempts to a keyed customer hash and reject uncertain replay
  under a different customer without retaining platform identifiers.
- Reject restricted project keys during initial verification with a
  well-formed nonexistent payment-request capability probe.
- Added schema version 3, the customer-session table, privacy and diagnostic
  disclosures, confirmed OAuth/payment fixtures, and full login, timeout,
  rotation, logout, failure, migration, retention, and uninstall coverage.

## 0.1.4 | 2026-07-11

- Added WordPress-native color, spacing, typography, border, width, and class
  controls to the checkout block, plus theme button styles, CSS variables,
  child-theme template overrides, and prefixed presentation hooks.
- Fixed the provider Network control so it remains hidden and disabled unless
  the selected account explicitly declares supported networks, and reject
  injected network values for accounts without that capability.
- Register the webhook automatically after the initial verified connection;
  preserve the connection and expose a retry action when registration fails.
- Serialize structured API traces into the report endpoint's single
  `console_logs` text field while keeping only `metadata` object-valued.

## 0.1.3 | 2026-07-10

- Flatten the project merchant-account response from its provider-keyed map and
  count installed accounts independently from the provider-count `total`.
- Disable the saved project ID in the settings interface alongside the API key;
  both values remain protected by server-side tamper rejection and the warned
  credential-removal flow.
- Submit administrator diagnostics to the project-scoped report route with the
  fixed platform support target, which accepts project API keys.
- Add three-provider merchant-account contract coverage, including a case where
  the account count differs from the envelope provider total.

## 0.1.2 | 2026-07-10

- Locked the saved project ID and API key against editing or replacement until
  an administrator completes the warned, nonce-protected credential-removal
  flow; registered webhooks must be removed first.
- Made the selected checkout page render checkout automatically without
  duplicating an existing block or shortcode.
- Added explicit administrator submission of redacted diagnostics through the
  authenticated global `/v2/reports` endpoint while retaining JSON download.
- Added a bounded, non-autoloaded API trace containing exact upstream URLs,
  status, timing, request IDs, redacted request/response projections, response
  sizes and hashes, and classified transport details.
- Clear recent API traces when saved credentials are removed and delete them
  under the opt-in uninstall policy.

## 0.1.1 | 2026-07-10

- Added pre-save project/API-key validation against health, plans, and active
  merchant-account reads.
- Preserved the existing connection when proposed credentials fail validation.
- Added explicit saved-key and verified-connection indicators with a safe key
  rotation path.
- Added actionable connection stages, HTTP status, transport categories, and
  BotSubscription request IDs to the admin UI, debug log, and support report.
- Redacted project and resource identifiers from structured API log paths.

## 0.1.0 | 2026-07-10

- Added single-project administrator configuration with protected, write-only
  API and webhook secrets.
- Added connection checks, webhook registration/testing/removal, draft checkout
  page creation, manual reconciliation, and redacted support reports.
- Added a dynamic Gutenberg block and shortcode renderer with accessible,
  responsive vanilla JavaScript checkout UI.
- Added authoritative plans, merchant accounts, coupon validation, stable
  idempotency, hosted redirect, Paddle, crypto, and synchronous response paths.
- Added anonymous session ownership, CSRF/origin checks, public mutation rate
  limiting, no-store REST responses, strict URL and response validation, and
  encrypted uncertain-request recovery.
- Added signed, replay-resistant webhook ingestion, asynchronous terminal-state
  reconciliation, polling fallback, scheduled recovery, and bounded cleanup.
- Added WordPress privacy-policy content, conservative uninstall behavior,
  coding-standard checks, deterministic fixtures, and a disposable compatibility
  test matrix.
