# BotSubscription for WordPress

[BotSubscription](https://botsubscription.com/) lets you sell memberships
to Telegram and Discord communities on your WordPress site. Customers sign in
with their chat account, choose a plan and open their invitations after payment.

Manage plans, payment providers and chat access in the
[BotSubscription Dashboard](https://dash.botsubscription.com/). Connect one
project per WordPress site and publish checkout and customer account pages
using your own theme.

> WordPress connects to `https://api.botsubscription.com` and uses
> `https://api2.botsubscription.com` for eligible retries.
> Use **BotSubscription → Website verification** to request owner approval for
> your HTTPS site and check login and payment returns.

## Capabilities

- Customer-owned saved methods: list, optional provider-hosted setup, removal
  with renewal warnings, and merchant-bound payment reuse. Setup requires a
  backend-trusted HTTPS return URL.
- One WordPress installation connected to one BotSubscription project.
- Pre-save project/API-key verification, including an unrestricted
  payment-reconciliation capability probe.
- Authenticated-encrypted, non-autoloaded project credentials with locked
  fields and a warned removal/reconnection flow.
- Mandatory Discord or Telegram login, selected by the project, without a
  WordPress user account.
- Single-use OAuth exchange mediated by PHP with exact Origin/User-Agent
  binding; uncertain exchanges are never retried.
- Encrypted server-side customer JWT sessions behind an opaque Secure,
  HttpOnly, SameSite cookie, with rolling renewal and retry-safe authoritative
  logout.
- Customer-authenticated plan loading and payment creation, with no
  caller-supplied buyer identifier.
- Dynamic Gutenberg checkout block, `[botsubscription_checkout]` shortcode,
  and automatic rendering on the selected page.
- WordPress-native design controls, responsive checkout styles, CSS variables,
  child-theme template overrides, and prefixed presentation hooks.
- Authoritative plan and provider-keyed merchant-account discovery with strict
  validation and capability-driven currency/network fields.
- Stable idempotency, encrypted uncertain-result recovery, hosted/Paddle/crypto
  provider actions, bounded polling, signed webhooks, and scheduled recovery.
- Automatic webhook registration, critical readiness diagnostics, bounded
  self-healing, and redacted downloadable or explicitly submitted support
  reports.
- Customer account history, saved payment methods, balance funding, billing
  details, documents, entitlement checks and temporary chat invitations.

The plugin folder and translation domain are `botsubscription`. The checkout
block, shortcode, REST routes and stored settings retain their identifiers
so existing pages and webhook registrations continue to work.

## Requirements

- WordPress 6.5 or newer. The release checks cover WordPress 6.5 and 7.2.
- PHP 8.2 or newer; automated checks cover PHP 8.2 and 8.4.
- A public HTTPS checkout page and an authorized return host in
  production. Exact loopback HTTP URLs are permitted only when WordPress is
  explicitly configured as a local or development environment.
- Sodium or OpenSSL with AES-256-GCM for project and customer-session secrets.
- Working WP-Cron, or an external scheduler that invokes WordPress cron.
- An unrestricted project API key able to read project payment requests.

See [Setup](docs/setup.md), [Operations](docs/operations.md), and
[Troubleshooting](docs/troubleshooting.md). Theme and block extension points
are documented in [Checkout Customization](docs/customization.md).

## Page placement

Select a checkout page under **BotSubscription > Checkout**. Checkout is
appended automatically unless that page already contains the **BotSubscription
Checkout** block or shortcode:

```text
[botsubscription_checkout]
[botsubscription_checkout compact="true" show_title="false"]
```

Project IDs and credentials are site settings, never block or shortcode
attributes.

## Development checks

```sh
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app \
  composer:2.11.4 install --no-interaction --prefer-dist
composer check:php
npm run check:js
npm run test:js
docker run --rm -v "$PWD":/app -w /app php:8.2-cli php tests/php/run.php
tests/integration/run-wordpress.sh
```

Full commands and the compatibility matrix are in [Testing](docs/testing.md).

## License

BotSubscription for WordPress is free software, released under the
[GNU General Public License v2.0 or later](https://www.gnu.org/licenses/gpl-2.0.html).
See [LICENSE](LICENSE) for the full text.

The license covers the code and documentation in this repository. It does not
grant permission to use the BotSubscription name or logo for other products or
services. Payment provider names identify the services the plugin connects to;
the plugin does not include their logos.

## Contributing

[Bug reports](https://github.com/botsubscription/wordpress-plugin/issues) and
[pull requests](https://github.com/botsubscription/wordpress-plugin/pulls) are welcome. Improvements
reach every BotSubscription site through the official plugin releases.

For a bug report, include the plugin, WordPress and PHP versions, the steps
to reproduce the problem, and the expected and actual results. Use synthetic
examples. Keep diagnostic exports, payment links and customer data out of
public issues and pull requests.

Keep pull requests focused on one change. Include a regression test for
behavior changes and describe the checks you ran from [Testing](docs/testing.md).
Report suspected security issues [privately](SECURITY.md).

## Release status

The release ZIP is reproducible through `scripts/build-release.sh`. See
[Release process](docs/releasing.md) for prerequisites, verification,
packaging, checksums, and ZIP installation checks.
