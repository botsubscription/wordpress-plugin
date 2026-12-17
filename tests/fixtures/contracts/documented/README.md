# Documentation-Derived Contract Fixtures

These fixtures contain synthetic values in wire shapes that are fully shown in
the current BotSubscription integrator references or confirmed against the
backend contract. They support parser and schema test development without
storing credentials or customer data.

They are not captured sandbox responses. In particular, this directory intentionally contains no project
bootstrap, public plan, checkout-creation, checkout-status, join-result,
signed-webhook, or failure fixture whose complete shape is not yet confirmed.
The merchant-account fixture freezes only its confirmed provider-map envelope
and installed-account nesting, not every provider-specific capability field.

Rules for this fixture set:

- Every identifier and personal value is synthetic.
- Every monetary value is a decimal string.
- JSON fields use their documented on-wire `snake_case` form.
- Unknown or incompletely documented fields are not added for convenience.
- `manifest.json` records the source section and limitation for each fixture.
- Sandbox-captured fixtures, once supplied, belong in a separate `upstream/`
  fixture set and supersede these examples for contract tests.
