# Hosted checkout recovery

Contract revision 3. Payment creation returns the hosted URL. Status reads omit it. WordPress keeps the
encrypted redirect for the same payment and provider while the status remains
pending. Authorization or a terminal state removes the previous redirect.

The current API does not register resume or cancel actions for hosted
payments. Leave the `botsubscription_checkout_hosted_actions`
filter at its default of false unless both routes are confirmed on the
deployed API. The optional contracts below are covered by synthetic tests.

Ordinary checkout visits start at plan selection. Only an explicit submission
can navigate directly to a hosted payment. Status reads never redirect.
On a cancellation return WordPress checks the named attempt. Confirmed
completion takes precedence. Otherwise a signed-in buyer returns to the
ordinary plan form. Each new purchase uses a fresh idempotency key. Retries
of an uncertain submission retain its original key and request body.

BotSubscription decides whether to reuse, reject or supersede an order.
The form sends no replacement identifier. The local `replace_attempt_id`
remains supported for older clients and reviewed top-ups.

For a one-time plan the API reserves the buyer and plan for 30 minutes once
a hosted link is issued. A new key or callback address does not match the
original request. While the order remains open, another submission can
return `409 PURCHASE_IN_PROGRESS` even after the initial reservation expires.
Leaving the provider page with its cancel link does not close the order.

When the refused submission matches an active attempt in the same session,
project and customer account, and its request fingerprint is identical,
WordPress reads that order with the customer credential. If the order is
still payable, the submission returns the existing attempt and the browser
opens its provider link again. If it has completed, the completed attempt is
returned. No second order is requested and the refused key is never resent.
Different details, such as another provider, currency or coupon, keep the
conflict and offer an explicit status link instead, so the buyer is never sent
to an order with a different price or provider. The form stays available. A
closed order may be superseded. A different plan has its own checkout. An active paid
membership with an active subscription can produce
`409 DUPLICATE_ACTIVE_SUBSCRIPTION`. A one-time plan with an active paid
membership can return `409 DUPLICATE_ACTIVE_MEMBERSHIP`. Both membership
conflicts link to Memberships and release the rejected key. Replaying a
rejected key returns the conflict without another provider request.

Top-ups use a separate recovery path on Balance. A new idempotency key
creates an independent payment. Both orders can remain payable. Require an
explicit new hosted checkout and warn the buyer before submitting. Track
the earlier order for reconciliation even when it no longer opens by default.

## Optional hosted resume

`POST /v2/projects/{project_id}/payment-requests/{payment_request_id}/resume`
accepts an empty body and query. Customer authentication is restricted to the
payment request owner. The plugin always uses the server-held customer token;
the project credential is not substituted.

A payable response contains the original `payment_request_id`, `payment_url`
and `reused: true`. The backend checks provider state before returning a link.
Paid or expired requests instead return their reconciled terminal state.
This operation does not create another payment request.

WordPress verifies the local browser session, customer and project before
calling the action. Returned payment identifiers must match the existing
attempt. If a payable response omits status, a customer-authenticated payment
request read supplies the authoritative status before the link is exposed.
Unknown statuses and unsafe provider URLs are rejected. API errors preserve
the pending attempt and do not trigger an automatic POST retry.

The public operation requires CSRF proof and is rate-limited. A deliberate
recovery control appears only for nonterminal attempts with a known upstream
identifier and no usable action. Existing payment idempotency and ownership
remain unchanged. Terminal attempts do not invoke resume.

## Hosted payment cancellation

`POST /v2/projects/{project_id}/payment-requests/{payment_request_id}/cancel`
also accepts an empty body and query and restricts customer access to the
payment request owner. The backend first expires the provider session, then
changes the still-pending request to expired. A concurrent payment takes
precedence. Providers that cannot safely cancel return HTTP 409.

WordPress requires explicit confirmation, CSRF proof, the same session,
customer and project ownership checks, and a known hosted action. Crypto
instructions do not expose this control. A successful acknowledgement,
including an empty HTTP 204 response, triggers an authoritative
customer-authenticated payment request read. Cancellation never fabricates an
expired status or treats acknowledgement as proof that payment did not occur.
If the read still reports pending or authorized, the operation returns HTTP 409
with `PAYMENT_CANCELLATION_UNCONFIRMED` and retains the existing payment action.
An uncertain POST or follow-up read preserves the recoverable attempt; there
is no automatic cancellation POST retry. Terminal attempts do not send a
cancellation request. Cancelling a checkout does not cancel a subscription.
