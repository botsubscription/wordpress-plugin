# ADR 0006: Mandatory Buyer Login

**Status:** Accepted\
**Date:** 2026-07-11

## Context

A project API key identifies the WordPress integration, not the customer who
will own a payment, subscription, entitlement, or chat-platform access result.
Anonymous local browser ownership is sufficient for retry safety but cannot
establish BotSubscription customer identity.

The backend contract confirms project-scoped Discord and Telegram OAuth,
single-use fragment exchange, customer JWT sessions, rolling renewal, logout,
customer-bound payment creation, and project-key reconciliation. It also
confirms that token exchange may be mediated by WordPress when PHP forwards
the exact redirect origin and end-user User-Agent.

## Decision

- Every customer-ready WordPress purchase requires a valid BotSubscription
  customer session before the purchase form is enabled.
- The project API key remains server-side and is never treated as buyer
  identity.
- WordPress never accepts a caller-supplied customer or platform user ID for
  payment attribution. BotSubscription must derive the customer from its
  validated session credential.
- The project determines which supported login option is displayed.
- The browser reads the one-time exchange key from the callback fragment,
  removes the fragment immediately, and submits the key only to a same-origin
  WordPress REST operation.
- PHP exchanges the key once while forwarding the exact WordPress redirect
  origin and browser User-Agent. A timeout or server failure never replays the
  key; the buyer starts a fresh login instead.
- Customer JWTs are encrypted server-side and bound to an opaque Secure,
  HttpOnly, SameSite=Lax WordPress cookie. JWTs never enter markup, browser
  storage, logs, analytics, or public REST responses.
- WordPress stores a keyed hash of the BotSubscription customer identifier so
  an uncertain payment request cannot be replayed under a different customer.
  It does not store the plaintext platform identifier or profile.
- Browser payment reads and creation use the verified customer JWT. Before
  serving a saved result, the handler checks the login with BotSubscription
  after local permission and rate checks. WordPress can repeat permission
  callbacks to generate response headers, so those checks stay local.
- The unrestricted project key remains server-side for integration operations
  and project-scoped background reconciliation.
- A setup probe reads a random, well-formed nonexistent payment-request ID:
  `404 NOT_FOUND` proves the key passed unrestricted authorization, while
  `403 FORBIDDEN` rejects a scoped key that cannot reconcile.
- Federation conflicts are terminal in the MVP and direct the buyer to the
  hosted account portal; WordPress does not implement account merging.

## Consequences

The authentication and payment credential contracts are sufficient for the
plugin implementation. Customer sessions require a small queryable table so
encrypted tokens can be loaded by opaque session hash, renewed, revoked, and
deleted promptly at expiry; options and transients do not provide an indexed
expiry lifecycle suitable for bearer credentials.

Public HTTPS sites can use the project redirect-origin verification flow.
Owner approval and ongoing domain control establish trust. Check both
readiness flags for the exact hostname. Separately provisioned sites and
local test addresses retain their own return policies.
