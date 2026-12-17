# ADR 0002: Single-Project Scope and Compatibility Baseline

**Status:** Accepted\
**Date:** 2026-07-10

## Context

The first release should be small enough to configure and support reliably
while remaining usable on broadly deployed, currently maintainable WordPress
hosting.

## Decision

- One WordPress site connects to exactly one BotSubscription project.
- The project ID is configured once in administrator settings and is never a
  public block attribute or shortcode parameter.
- The same rendering core serves a dynamic Gutenberg block and a shortcode.
- Minimum WordPress version: 6.5.
- Minimum PHP version: 8.2.
- Browser code targets current evergreen Chrome, Edge, Firefox, and Safari,
  using features available in Safari 15.4 and later. No transpilation or
  frontend framework is required.
- Multisite network-wide administration is outside the MVP. Per-site
  activation remains safe, and each site keeps independent options and tables.
- The plugin is distributed as a reproducible GPL-2.0-or-later ZIP. Listing in
  the WordPress.org directory is a separate distribution decision.
- BotSubscription owns project, plan, price, policy, and provider facts.
  WordPress owns page placement, layout, accessible presentation, and local
  operational preferences.

## Consequences

The admin experience has no project selector or per-block project credential.
Supporting multiple projects later requires an explicit data-model and access
control change rather than widening public block attributes.

PHP 8.2 permits typed, namespaced implementation without a compatibility
polyfill dependency. Plain browser JavaScript keeps the release ZIP small and
avoids a runtime dependency supply chain.
