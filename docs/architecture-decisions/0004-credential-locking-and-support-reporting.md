# ADR 0004: Credential Locking and Support Reporting

**Status:** Accepted\
**Date:** 2026-07-10

## Context

A verified WordPress installation represents one BotSubscription project.
Allowing a project ID or API key to be edited in the normal settings form makes
an accidental reconnection disproportionately disruptive: checkout may stop,
pending attempts may lose reconciliation, and a registered webhook may become
orphaned. Administrators also need enough HTTP context to diagnose failures and
an efficient way to send that context to BotSubscription.

The API reference provides project-scoped and global report routes. The global
`POST /v2/reports` route does not accept project API keys, so a WordPress
integration must use the project-scoped route and explicitly address
BotSubscription support.

## Decision

- After the project/key pair passes health, plan, and merchant-account checks,
  both credential fields are locked. The settings handler rejects replacement
  values even if a caller bypasses the rendered controls.
- Reconnection requires a separate capability- and nonce-protected removal
  action with an explicit impact acknowledgement. A registered webhook must be
  removed first. Removal clears the project, protected key, webhook secret,
  readiness result, storefront cache, and recent API diagnostics; it preserves
  the selected page and operational checkout records.
- Reinstalling the plugin is unnecessary. After removal, a new pair follows the
  same pre-save validation as an initial installation.
- The client records up to twelve recent API exchanges in a separate
  non-autoloaded option. Each entry includes the exact API URL/method, redacted
  headers and bounded bodies, status, timing, size/hash, request ID, retry
  header, and classified transport detail. Oversized bodies become structural
  summaries. For OAuth, payment requests, webhook management and support
  reports, only selected fields survive body projection. Non-JSON response
  text is discarded. Apply these restrictions to older traces on read too.
  The admin error viewer excludes the expected reconciliation probe result.
- Authorization values, project keys, webhook secrets, idempotency keys,
  emails, customer identifiers, coupon values, arbitrary metadata, provider
  payment actions, cookies, signatures, and webhook bodies are redacted before
  diagnostic persistence.
- Download remains a local administrator action. Direct submission additionally
  requires a dedicated nonce and an explicitly labeled report button after the
  administration URL, browser user-agent, and trace disclosure. Selecting that
  button is the deliberate submission action. WordPress sends the redacted
  snapshot and up to five traces to
  `POST /v2/projects/:project_id/reports` with `target: "platform"`; the
  project key remains in the Authorization header only.

## Consequences

Credential rotation takes an intentional remove-and-reconnect sequence, but an
ordinary settings save cannot change the integration identity. Webhook cleanup
is enforced before the site gives up the credential needed to perform it.

Support reports are materially more useful and can be sent in one administrator
workflow. They may deliberately disclose the WordPress/site URL and project or
resource identifiers embedded in exact API URLs, so the UI and privacy text
state that before submission. Diagnostic storage is bounded, non-autoloaded,
cleared with credentials, and never contains the long-lived credential. If
direct delivery fails, the administrator can still download the same report.
