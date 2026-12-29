=== BotSubscription ===
Contributors: botsubscription
Tags: memberships, telegram, discord, subscriptions, checkout
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell Telegram and Discord memberships on WordPress. Customers sign in with their chat account, choose a plan and join after payment.

== Description ==

[BotSubscription](https://botsubscription.com/) connects your WordPress site
to your paid Telegram or Discord community. A customer can buy a membership
and return to the same site later to find their chats, payment history and
saved payment methods. Customers do not need a WordPress account.

**Set up your storefront**

* Add checkout to an existing page with a block or shortcode.
* Use your theme's colors and typography. Hide the coupon field if you do not offer discounts.
* Give customers direct links to separate pages for memberships, payments and balance.
* Check the connection, verify your website and investigate payment issues in WordPress.

**From plan to chat**

1. Customers sign in with the Telegram or Discord account they want to use.
2. They compare plans and choose from the payment options available for that plan.
3. WordPress checks payment status automatically. Some providers open a separate payment page.
4. After confirmation, customers can open their invitations from Memberships.

**Service requirements**

You need a [BotSubscription account and project](https://dash.botsubscription.com/),
a connected bot and a payment provider for paid plans. Manage plans, providers
and chat permissions in the dashboard. Service and payment processing fees
may apply. See [BotSubscription pricing](https://botsubscription.com/#pricing).

= External services =

When you connect your project, WordPress sends the project ID and API key
to BotSubscription to check access. Website verification sends your hostname.
Webhook registration sends the notification URL. The service uses
https://api.botsubscription.com and https://api2.botsubscription.com for
eligible retries. Scheduled checks use the same service to reconcile payments
and maintain the webhook connection.

When checkout loads for a signed-out visitor, WordPress sends the project ID
to BotSubscription to find out which sign-in options are available.
WordPress sets an opaque browser cookie when checkout loads. It replaces
the cookie at sign-in. Each cookie lasts for the checkout record retention
period set at that time, from 4 to 30 days (7 days by default). On multisite,
each site uses separate names for its checkout cookie and tab storage.

At sign-in, the browser opens Telegram or Discord through BotSubscription.
WordPress exchanges a one-time code with BotSubscription using the site
origin and browser user agent. WordPress stores the resulting session
credentials encrypted on the server.

* Telegram [terms](https://telegram.org/tos) and [privacy policy](https://telegram.org/privacy)
* Discord [terms](https://discord.com/terms) and [privacy policy](https://discord.com/privacy)

When customers use checkout or their account, WordPress sends authenticated
requests for plans, memberships, payments, invitations and account details.
Requests can include plan, provider and currency choices, a coupon, a payment
network, a required billing email or billing changes the customer submits.
BotSubscription manages payments and access to chats.

Depending on the chosen method, the browser may open the provider's payment
or setup page, or load a QR image from the address supplied by the payment
service. The image host receives the browser's IP address and the requested
URL, which may contain a cryptocurrency payment address. Card details go
directly to the payment provider. Review the policies of your configured providers.

Only when an administrator confirms a support report does WordPress send
diagnostic details such as site settings, the admin URL, browser user agent
and selected redacted API exchanges to BotSubscription support.

[Terms of service](https://docs.botsubscription.com/policies/terms-of-service) |
[Privacy policy](https://docs.botsubscription.com/policies/privacy-policy) |
[Cookie policy](https://docs.botsubscription.com/policies/cookie-policy)

== Installation ==

1. Install and activate BotSubscription on WordPress 6.5 or newer with PHP 8.2
   or newer. Open the [dashboard](https://dash.botsubscription.com/) to set up
   your bot, plans, chats and payment provider. On multisite, activate the
   plugin separately on each site. Network activation is unsupported.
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
   The domain-root path `/.well-known/botsubscription-redirect-proof` must
   reach this site without redirects or caching. For a single site in a
   subdirectory, ask your host to route that path to WordPress. For a
   subsite on a shared domain, use a dedicated subdomain or mapped domain.
7. Verify webhook registration and delivery on a public HTTPS site. Local
   loopback sites use polling and scheduled payment checks instead.
8. Publish the checkout page. In Account pages, assign existing pages or
   select Publish missing account pages. Automatic site menus keep the
   checkout link. Customers see the account sections after signing in.
9. Complete a test login and purchase with a sandbox payment option.

Both credential fields become read-only after verification, which prevents
accidental changes to a working connection. To connect other credentials,
remove the webhook and confirm credential removal first.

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

= What happens if I leave the payment page? =

Leaving the payment page does not cancel the order. If you return from
the provider without paying, you can choose a plan again. When an earlier
order blocks your purchase, checkout checks its status automatically.
If an unpaid Stripe checkout is blocking the new order, WordPress asks
the provider to close it. Only a confirmed cancellation allows checkout
to retry your purchase.
If you already paid, open **Memberships** to find your chats.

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
and are cleaned daily while the plugin is active. On multisite, each site
keeps or removes its own data according to its uninstall setting.
Deleting a subsite does not run plugin uninstall. Check with your host
before deletion because the site's three checkout tables can remain.

== Screenshots ==

1. Compare membership plans and choose a payment provider at checkout.
2. Open included chats from the Memberships page.

== Changelog ==

= 1.0.3 =

* Show how long to wait after too many payment attempts and suggest another payment option when a provider cannot accept an order.
* Explain when a payment is still being prepared instead of reporting a failed status check.
* Keep the last website check visible in System health and let administrators save account pages after stopping a page load.
* Use one date format in account pages and correct plan duration, PayPal and card brand names.
* Improve text contrast and spacing on the BotSubscription admin screens.

= 1.0.2 =

* Confirm that the customer is still logged in before showing a saved payment or checking its status.
* Keep checkout details private to the website where the customer is paying.
* Preserve the complete return address after login or Paddle checkout and remove extra payment setup parameters before showing the page.
* Keep payment redirects on the assigned pages and identify recurring plans before payment.
* Keep draft page assignments and preserve existing page content when adding the checkout block.
* Respect WordPress page permissions, debug logging settings and each site's uninstall preference on multisite.
* Keep sign-ins and payment retries separate across multisite storefronts. Clear cached checkout pages and scripts after updating. Multisite buyers must sign in again and may be unable to resume open payments. Check each payment in BotSubscription before retrying.
* Explain what to do when WordPress cannot read the saved API key.
* Avoid duplicate checkouts in synced patterns and keep manual payment checks separate from the hourly schedule.
* Let buyers change an unavailable saved method before a new balance payment starts.
* Keep billing edits during short waits between saves and let buyers retry a confirmed hosted checkout rejection.
* Preserve the active installation when deleting another copy of the plugin.

= 1.0.1 =

* Show a payment only to the signed-in customer who started it, also after a logout or an expired login on a shared browser.
* Ask customers to log in again when their login expired during a payment, then return them to the same payment.
* Check the customer login, browser session or webhook signature before each REST request that needs it.
* Confirm that all database tables exist during activation and explain the problem if they could not be created.
* Load the checkout styles only on pages that show the checkout.

= 1.0.0 =

* Sell Telegram and Discord memberships with a checkout block or shortcode.
* Give customers separate pages for chat invitations, payments and balance.
* Verify your domain and monitor payment status in WordPress.
* Check the status of an earlier order when it blocks a new purchase.
