# Saved payment methods contract

Contract revision 2.

## Confirmed behavior

GET, POST and DELETE require a customer JWT; project credentials are forbidden.
POST accepts `merchant_account_id`, optional `label`, `success_url`, and
`cancel_url`. It does not accept `provider` or customer-selected internal
`source_context`. This supersedes the optional-provider API reference entry.

GET returns an `ok: true` envelope with a `data` list. Opt-in pagination uses
`limit` (maximum 100) and `offset`, returning `total`, `limit`, and `offset`.
Each method has UUID `payment_method_id`, UUID `merchant_account_id`, platform
string `user_id`, optional `label`, and display `metadata`. Provider is derived
from the merchant; no reusable charge token is returned.

Display metadata includes card brand, last4, exp_month, exp_year, country, type,
billing_country; paypal_email and paypal_payer_id; paystack_email. Lifecycle
metadata deactivated_at and provisional_hold_at make a method unavailable for
charge. Expiry is display-only; the server enforces usability. The plugin must
project only needed display fields, excluding payer identifiers and tokens.

Provider entries in the merchant-accounts map expose runtime
`supports_saved_payment_methods` and `supports_standalone_setup` flags. There
is no corresponding single-account GET flag. Account-specific gateway checks
can still reject setup. These flags do not gate reuse of existing methods.

Setup returns `data.setup_url`. It accepts an `Idempotency-Key` and replays
the response for that key. Use a fresh UUID per confirmed setup. After a
timeout or server error, re-list methods and require a deliberate new action.
Provider links require HTTPS. Return pages require a trusted HTTPS origin.
A local BotSubscription API also accepts explicitly authorized HTTP loopback returns when
WordPress uses the local API override in a local or development environment.
PayPal requires vaulting on the app. Provider confirmation is asynchronous.
Both returns open the payment methods page and refresh the list.

Saving the same PayPal account again for the same customer and merchant
can update the existing method in place. The method count and identifier
can both stay unchanged. Neither alone establishes the outcome of setup.

DELETE enforces ownership, returns empty HTTP 204 on success, 404 when absent
or not owned, and 409 for concurrent deletion/ownership races. Project deletion
has no last-method debt guard. Removal does not cancel subscriptions, but can
break their renewals. Explicitly warn and confirm before deletion.

Payment creation accepts `payment_method_id` using customer JWT only. Its
merchant is fixed; any accompanying merchant ID must match. Unknown,
cross-customer and cross-merchant choices produce `PAYMENT_METHOD_INVALID`.
Reuse the same purchase UUID idempotency key within the ten-minute replay
window. Off-session additional-authentication failures have no standard redirect
action; offer hosted checkout only after a definitive failure and deliberate
customer submission, never as an automatic second charge.

Standalone save is explicit consent. Existing recurring-plan saving and mandate
policy remains authoritative; do not silently change purchase save defaults.
Keep list/display data only in request/page memory. Do not persist or log method
lists, setup URLs, or customer display metadata.

## Confirmed surface

The API reference documents these project-scoped routes:

- `GET /v2/projects/:project_id/payment-methods` lists the authenticated
  customer's saved methods. Customer JWT authentication is required; project
  keys cannot substitute for customer identity.
- `POST /v2/projects/:project_id/payment-methods` starts provider-hosted setup.
  It requires a customer JWT and `merchant_account_id`; provider is inferred.
- `DELETE /v2/projects/:project_id/payment-methods/:payment_method_id` removes
  a method identified by UUID. Authentication is required.
- Payment creation accepts `payment_method_id` for a customer-authorized saved
  method charge. Project-key callers cannot use this funding source.

The confirmed behavior above supplements the route reference. Synthetic tests
verify the plugin's mapping and failure handling, not live provider acceptance.

## WordPress boundaries

Customer credentials remain server-side. All operations must use the existing
customer session and CSRF protection; no customer identifier from the browser
may select another customer's methods. Method data must not enter shared
caches, operational logs or persistent browser storage. Render only an
allowlisted display projection; do not proxy raw payment credentials.

Setup returns are not proof that a method was saved. Re-read the authoritative
customer method list after return. Removal requires an explicit customer
confirmation. Saved-method charges require deliberate customer submission and
the existing stable attempt idempotency protections.

No new display-data retention is introduced. Saved-method UUIDs occur only in
the existing encrypted, expiring purchase-recovery projection and its keyed
input fingerprint; diagnostic output redacts them.
