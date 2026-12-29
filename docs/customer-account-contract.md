# Customer account contract

Revision 6 | account pagination and alias resolution.
Synthetic tests do not replace live acceptance.

## Authentication and transport

The buyer credential is a user JWT (`auth.type=user`), not a separate customer
token type. Existing customer-session terminology describes its checkout role.
Keep it server-side. Never substitute a project API key: privileged list callers
can receive all project rows. Never accept browser-supplied user selectors.
Account payloads must not enter shared caches, logs or persistent local storage.

Wire keys are snake_case; enum values retain their documented spelling.
Lists have a flat envelope with integer `total` and array `data`. Limit is
1–100 (default 10) and offset defaults to zero. Payment history, memberships
and balance activity omit both paging fields on empty and populated pages.
Use the requested bounds for those responses. If either field is present,
both must match the request. Documents require both paging fields.

## Documents

GET `/v2/projects/{project_id}/documents` with a user JWT and no parent filters
returns that user's subscription/payment-request documents, including federated
ownership. Privileged document readers can receive all project documents.
Do not pass parent or user filters.

Display fields: document_id, kind, filename, file_size, created_at (ISO-8601),
optional payment_request_id/invoice_id. Strip storage and raw parent metadata.

GET `/v2/projects/{project_id}/documents/{id}/download` returns JSON HTTP 200,
not a redirect. Ownership is checked before signing. data.download_url is
optional: signing failures return metadata without a link. Signed links expire
five minutes after signing; responses may be cached for 60 seconds and the
signer can reuse the same URL from its cache for up to five minutes. A repeat
request does not guarantee a new signature or five minutes of remaining validity. Some
storage backends do not support signing, so a document may have no link.
The destination host is deployment-defined. Apply the existing public HTTPS
URL policy to the backend-issued link; reject private hosts, credentials and
unsafe schemes. Never fetch document bytes into WordPress or log/store signed
URLs. The 180-second browser timer bounds display time only; it does not prove
remaining validity. If a cached link has expired, wait before requesting again.
An authoritative expiry field or cache-refresh guarantee remains needed for
an accurate countdown; do not infer undocumented signed-query semantics.

## Billing details

GET/PATCH `/v2/projects/{project_id}/users/invoicing` require a user JWT; project
keys receive 401. Explicit-user routes are admin-only. Preferences belong to
the project/user, not the central customer.

GET returns nullable name, email, address, city, region, postal, country,
state_code, vat_number. legal_consents may be null or absent. An unset profile
is not 404; an absent project user is.

PATCH rejects unknown keys and an empty object. Omitted keys remain unchanged;
explicit null clears. A country other than US, including null, clears state_code.
Errors: 422 VALIDATION_ERROR, 401 UNAUTHORIZED, 404 NOT_FOUND.

| Field | Non-null constraint |
| --- | --- |
| name | Trimmed string, 1–255 characters |
| email | Email, at most 255 characters, not trimmed |
| address | Trimmed string, 1–500 characters |
| city, region | Trimmed string, 1–100 characters |
| postal | Trimmed string, 1–20 characters |
| country | Uppercase ISO 3166-1 alpha-2 |
| state_code | US state or DC |
| vat_number | Trimmed string, 1–50 characters; no format rule |
| legal_consents | Terms/privacy version and accepted_at records; never infer consent |

There is no server-enforced collection toggle. Public alias resolution exposes
advisory invoice_details_allowed based on merchant company/invoice settings.
Public `POST /v2/projects/resolve-alias` is authorized solely for this visibility
lookup. Read canonical `checkout_link` from project-authenticated
`GET /v2/projects/{project_id}/aliases`, parse its hostname/path without fetching
the URL, then resolve that pair without a credential. Require the resolved
`project_id` to match the configured project and `invoice_details_allowed` to
be strictly true. Missing configuration, mismatched projects and unavailable or
malformed responses must not enable collection. Recheck before reads and writes.
The browser supplies neither the alias nor the project identifier.
For HTTPS checkout links the resolver accepts the bare hostname. For an HTTP
test checkout pass the parsed origin, including its scheme and any port, in
`hostname`. A bare hostname implies HTTPS and can return `404 NOT_FOUND` for
an HTTP deployment. The alias supplies metadata only. It cannot change the
configured API transport or initiate browser navigation.

## Memberships and access

GET `/v2/projects/{project_id}/memberships` defaults to the user JWT's rows.
Do not send user_id or all. Other-user selection requires permission.
Items: user_id, plan_id, membership_id, payment_request_id,
membership_start_date, nullable membership_end_date; optional user_name,
plan_name, plan_duration, subscription_id, subscription_status.
Membership dates may be Unix milliseconds or ISO-8601. WordPress returns ISO-8601
to the browser. A null end means lifetime. No membership status field exists.
Do not invent grace rules or use dates as authorization; retain the authoritative
entitlement endpoint for current access.

Checkout uses a separate purchase pre-check. Read the buyer's memberships in pages of 100. Ignore expired
rows and grants with an `access_token_id`. An absent or null token ID
represents a non-token grant. A null end date or a future end date blocks
a one-time purchase. For a recurring plan, the matching row must also have
`subscription_status` of `ACTIVE` or `PAUSED`. Only `plan_recurring` selects
the recurring rule. Never derive chat access from this pre-check.

The private WordPress POST route `/account/plan-availability` takes an empty
object and returns two lists of restricted plan UUIDs, `one_time` and
`recurring`. It accepts no owner or paging parameters. If a check fails or
exceeds five pages, display a warning and let the payment API decide. It
remains authoritative for renewals in progress, open orders and changes
after the customer loads checkout.

Completed payments activate or extend membership asynchronously. Duplicate
credited payments become wallet credit instead. Missing membership does not
prove failed payment, and payment completion does not prove issued access.
GET `/v2/projects/{project_id}/targets/{target_id}/join` rechecks entitlement,
returning link, expires_at, already_joined. Telegram links expire within 24 hours
or at membership end; Discord links within one hour. Already joined can omit
the link.

Target discovery uses the customer-readable project GET-plan operation, not
the administrative target list. The plan response supplies `plan_targets`
entries with `target_id`, `target_name` and `kind`. Only valid internal UUIDs and joinable kinds are
offered; an `external_id` is never substituted. Missing target UUIDs are
omitted, empty target arrays are valid, and an unreadable or missing plan
produces an unavailable state rather than inferred access.

`is_universal` determines plan scope.
For universal plans, `plan_targets` already contains all enabled assignable
destinations. An empty list means the project has no enabled assignable
destination. For explicit plans, check the selected targets in the plan
settings. The administrative target list requires separate permissions.

Before requesting an invitation, re-read the plan and require that it still
contains the selected target. This is presentation binding, not authorization:
the user-JWT join endpoint remains authoritative. Backend-issued links use the
existing public-HTTPS URL policy. A click on a join action opens a new tab
and sends the authorized invitation there after validation. Listing chats
never requests an invitation. Links are excluded from storage and diagnostics.

## Payment history

Settled purchases include wallet-funded orders.
Top-ups and refunds linked to completed payments and standalone adjustments
also appear. The separate balance ledger includes individual debits, so
Payment history alone cannot reconstruct a running balance. The sidebar uses
the current-user balance endpoint, including when its value is zero.

GET `/v2/projects/{project_id}/payment-history` without a user filter returns
the user JWT's settled rows; another user selector is forbidden. Project keys
can access wider data and must not be used. Pagination: limit/offset; optional
date_from/date_to are not required for a first page viewer.

Items: opaque id, item_type (paymentRequest or balanceTransaction), direction
(invoice, balanceTopUp, refund, adjustment, transfer), amount, currency,
performed_at (ISO-8601 UTC), user_id.
Normalize the wire direction `balance_top_up` to `balanceTopUp` for display.
Amounts are decimal strings in whole currency units, up to 18 fractional digits.
Only adjustment/transfer may be negative. Currency is 3–9 uppercase alphanumeric
characters. Refunds are separate positive balance-transaction rows. Pending
requests are absent. No document relationship is provided beyond the opaque ID.
Drop user_id from the public projection; never convert amounts to floats.

## Project wallet and top-up

GET `/v2/projects/{project_id}/balance` with a user JWT and no selector returns
`{"balance":"0","currency":"USD"}`, using decimal strings with up to 18 fractional
digits. It is distinct from the central wallet.

GET `/v2/projects/{project_id}/balance/transactions` uses the customer's JWT
with `limit=10` and a bounded offset. The confirmed project list fixture
returns a flat total and data array without echoing limit or offset. If present,
both pagination fields must match the request. Each row has a unique
`balance_txn_id` UUID and a string `user_id` matching the current session.
WordPress returns only the signed decimal amount, kind and creation timestamp.
Rows carry no currency. Do not infer one or expose references or metadata.

POST `/v2/projects/{project_id}/balance/topup` accepts decimal-string amount,
required merchant_account_id, optional expected_gross_amount, payment_method_id,
save_payment_method (default true), success_url, cancel_url, pay_currency,
pay_network. No currency selector: project default currency is authoritative.
Amount must be positive and at most 10,000; the project sets a minimum.
QUOTE_STALE is HTTP 409. Match the machine code, not its tax-oriented upstream
message. Render local checkout copy. The top-up form starts with saving
selected and sends the checkbox value explicitly. Using a saved method
always sends false.
Coupons fail with LOCAL_TOPUP_COUPON_UNSUPPORTED before side effects.
Return URLs require trusted HTTPS; test-instance HTTP permission is separate.

Use a stable UUID Idempotency-Key: 30-second in-flight reservation and ten-minute
successful response replay. Response includes payment_request_id, request_type
balance, amount, currency, status, provider, nullable payment_url and provider
action fields. Terminal states strip checkout artifacts. Status and resume use
the same project payment-request routes as plan checkout. Never redirect top-up
to the central wallet.

The WordPress top-up route includes `data.method_rejected_before_submission`
only when the local saved-method check definitively rejects a selection
before an attempt is recorded. A new submission can release its key and
offer a different method on HTTP 422 with that flag and the invalid-method
code. A restored key or an uncertain retry keeps its original payment details.

The same rule applies to `data.options_rejected_before_submission` for a
local currency or network rejection. Only a fresh submission with HTTP 422,
that flag and the matching currency or network error can release its key
and reload the available options. An upstream rejection alone is insufficient.

## Remaining implementation and acceptance gates

- Verify balance-transactions against a synthetic live project.
- Verify implemented chat invitation controls with real Telegram/Discord membership access.
- Verify project-matched billing visibility and profile updates in the target deployment.
- Hosted and saved-method top-up are implemented against the confirmed mutation
  contract with an explicit saving preference and typed idempotent recovery. Customers
  deliberately load usable merchant-bound methods and submit their selection;
  the server validates ownership. Frozen request bodies and UUID keys preserve
  uncertain recovery without silently switching to hosted payment. Existing
  account controls handle setup/removal. Quote/minimum discovery
  can improve its presentation but must not replace backend validation or be
  treated as a new prerequisite for the API itself.
- Verify one sanitized target-release response per enabled endpoint.

Confirmed contracts do not mean every feature is implemented.
