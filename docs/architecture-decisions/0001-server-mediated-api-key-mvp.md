# ADR 0001: Server-Mediated API-Key MVP

**Status:** Accepted for site integration; buyer-credential decisions superseded by ADR 0006\
**Date:** 2026-07-10

## Context

BotSubscription supports project-scoped API keys intended for external
integrations. The MVP must provide a usable site-owned checkout without
exposing a project credential to the browser or treating that credential as a
customer identity. ADR 0006 later froze the separate customer-session contract.

## Decision

- WordPress stores one project API key server-side and mediates a fixed set of
  BotSubscription operations.
- The browser never receives the API key, webhook secret, authorization
  header, or unrestricted upstream response.
- The project key is used for integration health, merchant-account, webhook,
  report, and project-scoped payment-status operations supported by the
  upstream API. Setup requires an unrestricted key so recovery cannot be
  stranded.
- The project key identifies the WordPress integration, not the buyer. The
  plugin does not invent a BotSubscription customer identity or send a
  caller-supplied user identifier.
- Browser recovery is bound to a WordPress-owned opaque session in a
  Secure, HttpOnly, SameSite=Lax cookie. That session authorizes only the local
  attempts it created.
- Public mutations require a same-origin request and a CSRF token derived from
  the opaque session.
- Buyer Telegram or Discord authentication and customer-authenticated plan and
  payment operations follow ADR 0006. The customer JWT never substitutes for
  the site integration key or vice versa.
- Because Socket.IO accepts only a customer JWT, this MVP uses verified
  webhooks plus bounded status polling and scheduled reconciliation. It does
  not expose the project key to obtain browser live updates.
- If BotSubscription rejects either credential domain, the plugin returns a
  safe, actionable state. It never retries under a different identity or
  silently changes the purchase.
- The minimum provider-action matrix accepts synchronous terminal results,
  hosted redirects through `payment_url`, crypto QR/address actions, and the
  documented Paddle relay. Saved payment methods, customer balance, and other
  identity-bound features remain outside the checkout MVP pending separate
  customer-visible contracts.
- Coupons are optional input. WordPress asks BotSubscription to validate a code
  and uses the returned coupon ID; it never calculates or submits a discounted
  amount.

## Consequences

The plugin preserves separate site and customer credential domains.
Real-time updates continue to converge through polling and webhooks because the
server-held customer JWT is not exposed to browser Socket.IO.
