# Setup

On multisite, activate BotSubscription on each site separately. Avoid
network activation, including the WP-CLI network activation command, which
can deactivate an existing site installation before WordPress checks
whether the plugin supports network activation.

## Direct local API for development

When the backend runs on the same machine or network namespace as WordPress,
add these settings in `wp-config.php` before WordPress is loaded:

```php
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN', 'http://127.0.0.1:8000' );
```

If `WP_ENVIRONMENT_TYPE` is already defined as `local` or `development`, keep
that definition instead of defining it twice. Install the updated plugin,
check the effective **API origin** under **BotSubscription > Connection >
Technical details**, then
run **Check connection** and retry checkout. Use the actual local backend port;
do not include `/v2` in the origin.

Only literal `127.0.0.1` and `[::1]` origins are accepted. Hostnames, credentials
inside URLs, paths, queries, and fragments are rejected. Staging and production
sites ignore this override. The plugin does not follow API redirects or disable
certificate verification.

Point the override at the same backend and data the site already uses, not a
different project or billing deployment with existing attempts. The override
does not change Discord/Telegram callbacks, provider URLs, or webhook
reachability. Local API success alone does not prove those flows work.

If WordPress is containerized, `127.0.0.1` refers to the WordPress container,
not the computer running it. Provide a loopback forwarding endpoint in that
namespace or use trusted HTTPS; arbitrary private-network origins are not
supported. Remove the override to return to the configured HTTPS origin.

## Host requirements

BotSubscription requires WordPress 6.5, PHP 8.2, and either Sodium or
OpenSSL with AES-256-GCM. Public checkout requires an HTTPS WordPress home URL.
HTTP is accepted only for an exact loopback host when WordPress reports a
`local` or `development` environment.

WP-Cron must run for webhook processing, hourly reconciliation, and daily
retention cleanup. A host that disables request-driven WP-Cron should invoke
`wp-cron.php` from its normal scheduler.

## Connect one project

1. Install and activate the plugin.
2. Open **BotSubscription > Connection** in the WordPress sidebar.
3. Enter the BotSubscription project UUID represented by this site.
4. Paste a project API key and select **Save and verify**.

Before accepting either value, the plugin calls the API health route, the
project's plan list, active installed merchant accounts, login platform,
payment environment and a payment-request capability probe. The probe reads a random well-formed
nonexistent ID: HTTP 404 confirms unrestricted project reconciliation access,
while HTTP 403 rejects a restricted key. Only a pair that passes every stage is
protected and saved. The key becomes write-only
afterward; **API credentials passed the last connection check** and **An API key is saved securely**
confirm its state without displaying it. Both credential fields are then
read-only, and the settings handler rejects replacement values even if a request
bypasses the disabled controls.

To rotate a key or connect another project, remove any registered webhook, open
**Remove saved credentials**, acknowledge the checkout and reconciliation
warning, and confirm removal. Checkout becomes unavailable immediately and the
old key cannot be recovered. Enter the new project/key pair and run **Save and
verify** again. Reinstalling the plugin is not required.

Keep the website proof when rotating a key. To change projects, first
review the hostname in BotSubscription. After disconnecting, use **Website
verification → Remove local website proof** before connecting the new project.
Removing the proof does not remove a remote hostname.

## Create the checkout page

Open **BotSubscription > Checkout** to select a page and save its settings.
For visual editing, use **Checkout design > Add editable checkout block and
open editor** after selecting the page. This preserves existing page content,
appends one dynamic checkout block, and opens the normal WordPress block
editor. Once the block is present, the settings screen links directly to its
design editor. A shortcode page continues to work but must be converted
manually to the block before WordPress visual controls are available.

Select an existing page or use **Create draft checkout page**. Checkout is
appended automatically to the selected page. If the page already contains the
dynamic block or shortcode, it is not duplicated. A generated page contains
the block and remains a draft until reviewed.

The same renderer is available to Classic Editor and page builders:

```text
[botsubscription_checkout]
[botsubscription_checkout compact="true" show_title="false"]
```

Only `compact` and `show_title` are public presentation settings. Project and
credential settings cannot be supplied by page content.

When the page contains the Gutenberg block, its normal WordPress sidebar
offers color, background, spacing, typography, border, width, and additional
CSS-class controls. Child-theme CSS and structural overrides are described in
[Checkout Customization](customization.md). The plugin does not store arbitrary
HTML or JavaScript in settings.

## Verify the payment environment

Run **Check connection** and confirm the project payment environment and
matching payment option count. The API address does not determine the payment
mode. For testing, use a sandbox project with sandbox merchants.
In BotSubscription, check **Settings → Environment** for the project itself.
WordPress reads this setting when loading checkout and rechecks it before
creating new payments. A merchant in a different environment is unavailable.

## Verify your website

Open **BotSubscription → Website verification** in the HTTPS WordPress
admin area. The plugin checks the current site domain against your project.
If the project already uses another domain, WordPress warns that replacing it
moves customer login and payment returns to this site and requires explicit
confirmation before requesting owner approval. Replacing an existing domain
requires an unrestricted project key (`settings:write`) or the BotSubscription
dashboard; a restricted `oauth:redirect-origin` key cannot replace another
domain. The previous domain remains active until the owner approves and
verification completes.

1. Connect your project under **BotSubscription → Connection** first so website
   verification uses your saved connection automatically. For advanced setups
   before connecting checkout, expand **Verify with a separate one-time key
   (advanced)** and enter a project ID with an `oauth:redirect-origin` or
   unrestricted key. That form does not save the key and cannot replace the
   payment recovery credential.
2. Select **Check status**, then **Request owner approval** (or confirm the
   warning and select **Replace domain and request approval** when switching
   from another domain). The project owner approves in Telegram, Discord or by
   email. Email links expire in 30 minutes. Opening a link alone does not
   approve the request.
3. Keep the screen open for automatic checks or return and select **Check
   status**. If the owner approved but the proof failed, correct routing
   and select **Retry website proof**. A failed status check never resends
   the approval request.
4. Confirm that **Customer login** and **Payment returns** both show
   **Ready** for the selected site before testing a purchase.

Route HTTPS GET requests for `/.well-known/botsubscription-redirect-proof`
at the domain root to this WordPress installation. Preserve the query
string, bypass caches and avoid redirects. This is especially important
for subdirectory installs and hosts that block dot directories. On path-based
multisite, requests to the shared domain root usually reach the main site.
Each site stores its own proof. Give the subsite a dedicated subdomain or
mapped domain so it can answer verification requests directly. The URL
must remain reachable for future checks. A request without a nonce returns
404. An `UNAVAILABLE` status is a failed read and never establishes readiness.
Contact support if it persists.

## Customer login requirements

Public installations need a stable HTTPS login return URL. An exact
`localhost`, `*.localhost`, `127.0.0.0/8`, or `::1` URL may use HTTP only when
WordPress explicitly reports the `local` or `development` environment. The
BotSubscription API must separately allow that exact loopback host and port; the plugin sends the initialization request and surfaces any upstream
rejection.

Checkout requires the Discord or Telegram platform configured for the project.
The buyer does not need a WordPress account. BotSubscription returns to the
selected checkout page after provider login, so production sites need a stable
public HTTPS URL and local testing needs a stable exact loopback URL.

Payment return authorization alone does not enable customer login. A successful
connection check verifies the project's platform. Test a real login separately.

After verification, open the published page in a private browser window. The
page displays exactly one **Log in with Discord** or **Log in with Telegram**
action according to the project. A successful return removes the exchange
fragment immediately and displays the catalog. The customer JWT stays
encrypted in WordPress and is never visible in page source or browser storage.

## Customer controls

Publish the checkout page first. Under **BotSubscription → Account
pages**, select an existing page for each section and save, or choose **Publish
missing account pages**. This creates a separate WordPress page for each
unassigned section using the selections submitted with the form. To leave a
section on the checkout page, choose **Use checkout page** and **Save account
pages**. Publishing missing pages creates a new page for that selection.
Existing pages keep their content and status. The WordPress posts page is
an archive and cannot serve as a checkout or account page.
Automatic WordPress page lists show checkout and omit the assigned account
pages. Signed-in customers can see Memberships, Payment methods, Payment
history and Balance in the portal menu. Balance links to the full balance
activity. Documents and Billing details remain available by direct link.
Links added manually in the Site Editor or a custom menu remain visible.
If you previously added account links there, remove them from that menu
to keep the site header focused on checkout.
Use **Pages → All Pages** to edit the pages, titles and permalinks. If you
unassign a page with a checkout block, remove the block or unpublish the page
if you no longer want a checkout there.

Use **Checkout page → Share customer page links** to copy published links.
Older links such as `?bs_page=memberships` open the assigned page. Unpublished
or unassigned sections still open on checkout. Each visitor sees their own
account after signing in. The browser remembers the section during sign-in
when tab storage is available.

Checkout opens on plan selection. Submitting a hosted plan payment takes
the buyer directly to the provider. Cancelling there returns the buyer to
the form unless the payment has already completed. BotSubscription decides
whether a new submission can replace an earlier order. If an open payment
blocks the purchase, use **Check payment status** when available or choose
another plan. Check **Payment history** and **Memberships** before trying
again if a payment may have completed.

Pending top-ups appear on **Balance** and do not block membership checkout.
After leaving PayPal, use **View previous top-up** to return to the original
order. **Start a new top-up** opens a separate form. If you choose a new
top-up, use only its payment link. Both orders could still be payable.

After login, checkout shows the plan price, duration and trial terms. The
selected provider determines whether a billing email is required. A single
currency is selected automatically. Customers can choose a currency when
more than one is available.

**Add a code** opens coupon entry. **Check code** asks BotSubscription for
an eligibility and amount estimate. Checkout validates the code again before
payment. To remove the prompt, enable **Hide coupon entry at checkout** in
**BotSubscription → Checkout** and save settings. This
changes the presentation only. Manage coupon eligibility in BotSubscription.

Checkout checks the signed-in buyer’s memberships before presenting plans.
Plans that already have a matching paid membership or subscription appear
after the purchasable plans, marked **Active**, with no purchase control.
When every plan is active, checkout links to **Memberships**. A gift code alone
does not block a purchase. If the check is unavailable, the payment API
still checks eligibility when the buyer continues.

After BotSubscription confirms a plan payment, checkout opens **Memberships**.
Access may take a moment to appear. Use **Refresh** to update the list.
The first membership shows its chats automatically. Choose **Show chats** on
another membership to see its communities. Joining opens an invitation in
a new tab. If the browser blocks it, use **Open invitation**. The arrow beside the
page title returns to the previous account page when available. Direct
visits return to checkout, or to Balance from Balance activity.

Checkout and **Balance → Add funds** automatically look up saved methods.
New payments remain the default. For new balance payments, saving the method
is selected by default where supported. Clear the checkbox to add funds
without saving it. The button changes to reflect the selection.
**Payment methods** loads the full list and
provides a manual refresh. Where supported, **Save a payment method** opens
the provider for approval. Returning from the provider refreshes the list.
If setup is still processing, wait and refresh before starting another setup.
Saved methods show available expiry information for identification only.
BotSubscription remains responsible for deciding whether a method can be
charged. Removing a method does not cancel a subscription and can interrupt
future renewals; customers must confirm removal explicitly.

## Webhook registration

After a new project/key pair passes verification and is saved, the plugin
registers its WordPress REST webhook automatically and protects the returned
signing secret. If that step fails, the verified credentials remain saved and
**BotSubscription > System health** displays **Retry webhook registration now**. **Send test webhook**
requests a synthetic upstream delivery after registration succeeds.

The webhook URL must be publicly reachable for end-to-end event delivery.
On a loopback WordPress site in local or development mode, the plugin skips
registration and uses bounded polling and scheduled reconciliation. This
does not verify webhook delivery. Public sites require HTTPS and treat
missing registration as a critical error. The plugin records safe failure details and
retries automatically no more than once per fifteen minutes while the verified
connection remains active. Reverse proxies and security plugins must allow
POST requests to:

```text
/wp-json/botsubscription-checkout/v1/webhooks
```

The query-style equivalent using `rest_route` is also a standard WordPress REST
entry point.

## Cache configuration

The server-rendered checkout mount contains no customer state and may be page
cached. Do not cache responses below the REST namespace:

```text
/wp-json/botsubscription-checkout/v1/
```

The plugin sends `Cache-Control: no-store, private, max-age=0`, `Pragma:
no-cache`, and `X-Content-Type-Options: nosniff` for every response in that
namespace, including errors. Configure a CDN or REST-cache plugin to respect
those headers or exclude the namespace explicitly.

## Verify before launch

The plugin connects to `https://api.botsubscription.com`, centralized in
`includes/Config/ApiConfiguration.php`. Using a sandbox project, verify a
complete checkout, provider return, delayed status, webhook, duplicate
delivery, and recovery before sharing the page. Never use real customer or
payment data for testing.
