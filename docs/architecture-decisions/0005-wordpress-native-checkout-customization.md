# ADR 0005: WordPress-Native Checkout Customization

**Status:** Accepted\
**Date:** 2026-07-11

## Context

Administrators need useful visual controls and theme designers need a stable
place to change checkout presentation. Storing arbitrary HTML, CSS, or
JavaScript in plugin options would create a second page-building system and a
persistent code-execution boundary inside a payment flow.

## Decision

- The Gutenberg block exposes core WordPress color, background, gradient,
  spacing, typography, border, width, and additional-class controls.
- The settings screen detects whether the selected page is auto-injected,
  shortcode-based, or block-based. An explicit action can append one editable
  checkout block to an auto-injected page while preserving its existing
  content, then open the normal WordPress block editor.
- The default renderer inherits theme typography and uses
  `wp-element-button`, semantic classes, and documented CSS variables.
- A child theme may override `botsubscription-checkout/checkout.php` while
  retaining the required mount and accessibility primitives.
- Trusted theme/plugin code may select the template and render before or after
  it through prefixed WordPress hooks.
- The plugin does not store arbitrary executable JavaScript or HTML. Custom
  code is enqueued from a reviewed theme or plugin using normal WordPress APIs.
- Provider behavior, checkout state, request construction, and authoritative
  completion are not template responsibilities.

## Consequences

Non-technical administrators receive familiar editor controls, while a
designer can work entirely in a child theme without patching plugin files.
Updates preserve those customizations. Advanced JavaScript remains possible
through normal WordPress development, but is visible in source control and
does not become an opaque database setting in the checkout security boundary.
