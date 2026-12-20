# Merchant checkout requirements

Contract revision 2.

This document defines the supported integration boundary, not a claim that all
fields below are implemented.

## Discovery

Read the selected account through:

```text
GET /v2/projects/{project_id}/merchant-accounts/{merchant_account_id}?expand=requirements&expand=requirements.enabled
```

The `expand[]` array syntax is also accepted. The project account endpoint
requires authentication and `merchant-accounts:read`. Site credentials stay
server-side; only an allowlisted customer-facing projection may reach the
browser. Do not expose the account response or its configuration wholesale.

`requirements` supplies field metadata. `requirements.enabled` supplies runtime
choices. `requirements.available` supplies configuration-time choices and is
not needed for checkout. `has_requirements` indicates declared fields;
`configuration_editable` indicates that at least one field permits admin edits.
Neither flag identifies which individual fields belong to checkout.

## Field shape

An account's `requirements.fields` is a list. Field IDs and property names use
snake_case on the wire.

| Property | Contract |
| --- | --- |
| `id` | Payment input or configuration key; classification is required before use |
| `type` | `text`, `email`, `phone`, `enum`, `number`, `integer`, `boolean`, or `url` |
| `label`, `description` | Untrusted display text, never executable markup |
| `required` | Whether the value must be collected at checkout for a customer-facing field |
| `is_editable` | Whether the field may be set through merchant configuration PATCH |
| `selection` | Enum `mode`, `min`, `max`, and `allow_empty` constraints |
| `options.enabled` | Runtime list of `{value, label}` choices |
| `options.available` | Configuration-time choices; not a checkout fallback |
| `options.allow_custom` | Whether enum input may include custom values |
| `options.refreshable` | Whether the gateway supports refreshing dynamic choices |
| `autofill` | Optional hint such as `{ "source": "user.invoicing.email" }` |
| `persist` | Upstream profile-persistence hint, not permission to store a WordPress profile |
| `placeholder`, `helper_text` | Optional untrusted display hints |

The backend supports more field types than this checkout currently needs.
Declaring a type does not authorize accepting arbitrary field IDs, URLs, arrays,
or custom values at the WordPress payment boundary.

## Checkout and configuration separation

There is no explicit checkout/configuration discriminator. Do not spread a
browser-supplied requirements object into a payment request. Collect required
customer fields only, and map confirmed IDs through an explicit allowlist.

| Provider | Required customer field | Payment body key |
| --- | --- | --- |
| NowPayments | Single-choice settlement currency from enabled options | `pay_currency` |
| Creem | Billing email | `email` |
| FastSpring | Billing email | `email` |
| Paddle | Billing email | `email` |
| Flutterwave | Billing email | `email` |

Email is checkout input even when `is_editable: true`. Conversely, Paddle's
`paddle_dpl_hosting`, `compliance_page_enabled`, `compliance_business_name`,
`compliance_support_contact`, and `compliance_business_address` are merchant
configuration, never payment-request inputs. Configuration changes use the
project merchant-account PATCH route under `configuration`; this checkout does
not make those changes automatically.

Providers such as Stripe, PayPal, Razorpay, Revolut, Paystack, and Binance
currently have no requirements block. `has_requirements: false` does not mean
that every payment input is unnecessary: endpoint-specific rules still apply.
For a plan checkout, collect email only when the selected account declares it
required. Stripe can collect email on its hosted page. Razorpay accepts `payment_type`
(`standard` or `upi`) on payment creation despite not exposing it through
requirements. Crypto gateways accept the optional `pay_network` hint outside
requirements; the expansion does not supply a network option list.

Unknown required customer fields or unsupported enum cardinality must produce
an unavailable-payment-option state, not silent omission or unvalidated
passthrough. Known merchant configuration fields must not enter that customer
validation path.

## Currency semantics and failure handling

NowPayments returns required `pay_currency` as a non-editable, single-choice
enum, with `allow_empty: false` and `options.allow_custom: false`. Dynamic
enabled choices may be absent when gateway initialization fails. An empty list
means checkout is unavailable for that option; do not substitute configured
choices, plan currencies, or a free-text currency input.

The gateway can advertise more codes than the payment endpoint accepts.
Submit only enabled uppercase alphanumeric codes of 3 through 20 characters,
including network-specific codes. Exclude out-of-range options without losing
other valid options. Reject duplicate values and malformed option objects.
The API client bounds response bytes before projection.

The merchant list reports `environment` as `sandbox` or `production`. An
HTTP 422 `ENVIRONMENT_MISMATCH` from payment creation means the merchant and
project environments differ. Never switch payment methods automatically
after a rejection.

Crypto settlement currencies are gateway-scoped. They must not be intersected
with `plan_additional_currencies`. The plan's primary pricing currency is still
subject to the gateway's base-currency support check. For fiat alternatives,
Stripe and PayPal require membership in the plan's additional currencies;
other fiat gateways reject non-primary currencies. The backend remains
authoritative for pricing and final acceptance.

Fetch requirements for the selected account rather than every account during
readiness. Reset incompatible values on selection changes, ignore late responses
for an old selection, and disable submission while required options are loading
or unavailable. Revalidate submitted values server-side against the selected
account. A failed read must not be treated as an account with no requirements.
Retries before payment creation must respect upstream delays; uncertain payment
creation continues to use the existing stable idempotency key.

## Public route boundaries

The shared, unauthenticated `POST /v2/oauth/exchange` is an accepted exception to
the project-route convention for unscoped login keys. Scoped keys use
`POST /v2/projects/{project_id}/oauth/exchange`. Neither route receives the
site API key.

Paddle's public HTML relay has a project identifier in a different position:
`GET /v2/paddle-checkout/{project_id}/{merchant_account_id}`. It loads Paddle.js
and accepts `_ptxn` plus optional `successUrl`; it is not an operator-management
API or a JSON account response. Do not inject its HTML into WordPress, treat a
Paddle `payment_url` as an ordinary hosted redirect, or consider a browser return
proof of payment. Authorization to extend relay behavior remains separate from
requirements discovery.
