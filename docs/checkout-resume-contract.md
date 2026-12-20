# Hosted checkout recovery

Contract revision 4. Payment creation and `GET /v2/projects/{project_id}/payment-requests/{payment_request_id}`
supply a live `payment_url` while the request remains unpaid, and return `null`
once it reaches a terminal state. WordPress keeps the encrypted redirect for
the same payment and provider while the status remains pending. Authorization
or a terminal state removes the previous redirect.

There is no separate resume endpoint.
Resuming an unpaid checkout uses `GET /v2/projects/{project_id}/payment-requests/{payment_request_id}`
to reopen its `payment_url`, or resubmits the same order within the provider's
reuse window (reuse-url providers such as Paddle and PayPal return the live
link; Stripe closes the old session and issues a new one).

Hosted payment cancellation is disabled by default. Unpaid requests expire
according to the provider's rules. Leaving the payment page does not cancel
the order.

Ordinary checkout visits start at plan selection. Only an explicit submission
can navigate directly to a hosted payment. Status reads never redirect.
On a cancellation return WordPress checks the named attempt. Confirmed
completion takes precedence. Otherwise a signed-in buyer returns to the
ordinary plan form. Each new purchase uses a fresh idempotency key. Retries
of an uncertain submission retain its original key and request body.

## Interrupted submissions

The browser can check the original form at the same-origin WordPress route
`POST /botsubscription-checkout/v1/attempts/lookup`. The request uses the
unchanged submission body and session CSRF proof. It must match the current
project, unexpired local customer session, customer, operation and original
request fingerprint. Only a matching stored result can continue checkout.
HTTP 202 with `data.waiting` means the result is not yet available. Lookup
never starts a payment, calls the provider or triggers reconciliation.

Recovery is limited to the submitting view. After an interrupted response,
the browser checks at most 12 times within 100 seconds, respecting server
backoff. Normal status polling resumes once an upstream ID is known.
The original controls remain locked during these checks. If no result
arrives, the buyer can retry the same frozen request. A new page visit
does not launch this recovery loop.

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

## Hosted payment cancellation

Leave `botsubscription_checkout_hosted_actions` at its default of `false`
unless the API supports cancellation of the hosted payment. A provider must
be able to void an existing authorization before cancelling a held payment.

WordPress requires explicit confirmation, CSRF proof, the same session,
customer and project ownership checks, and a known hosted action. Crypto
instructions do not expose this control. A successful acknowledgement,
including an empty HTTP 204 response, triggers an authoritative
customer-authenticated payment request read. Cancellation never fabricates an
expired or cancelled status or treats acknowledgement as proof that payment did
not occur. If the read still reports pending or authorized, the operation
returns HTTP 409 with `PAYMENT_CANCELLATION_UNCONFIRMED` and retains the
existing payment action. Terminal attempts do not send a cancellation request.
Cancelling a checkout does not cancel a subscription.
