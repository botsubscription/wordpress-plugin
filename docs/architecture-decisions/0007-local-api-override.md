# ADR 0007: Explicit Loopback API Override

**Status:** Accepted\
**Date:** 2026-09-07

## Context

Developers may run a BotSubscription backend locally while working on the
plugin. A hosts entry cannot change the HTTPS port or provide a trusted
certificate. Local testing needs an explicit transport override without turning
the plugin into a general-purpose HTTP proxy.

## Decision

- A server-owned `BOTSUBSCRIPTION_CHECKOUT_DEV_API_ORIGIN` constant may select
  an HTTP or HTTPS origin on literal `127.0.0.1` or `[::1]`, with an optional
  valid port. No hostname resolution, user information, path, query, or fragment
  is accepted. A trailing slash is normalized.
- The override is active only when WordPress reports `local` or
  `development`. Production and staging sites ignore the constant and retain
  the configured HTTPS origin.
- Validation occurs before credential loading or any request. Invalid local
  configuration fails closed rather than falling back to a different backend.
- Only validated override requests use `wp_remote_request` with the private-IP
  check disabled. Default requests retain `wp_safe_remote_request`. Redirects
  remain disabled and TLS verification remains enabled for HTTPS.
- There is no browser, REST, block, or saved-settings control for this origin.
  The administrator sees the effective origin and a development warning.
- The override changes outbound API transport only, not OAuth callbacks,
  accepted return URLs, provider actions, or webhook destinations. It is for
  another route to the same backend and data, not switching billing systems.

## Consequences

Plain HTTP is confined to the local network namespace and requires explicit
server configuration. In a container, loopback refers to that container, not
the host computer. Remote IPs and container host aliases remain unsupported;
use a trusted HTTPS endpoint or an explicit local forwarding arrangement.
No credentials are sent to a public HTTP origin, and no global WordPress HTTP
safety filters are relaxed.
