# Hosted checkout recovery

Contract revision 7. Payment creation supplies the hosted `payment_url`.
The project payment status endpoint can omit that URL. WordPress retains
the encrypted redirect while the same payment and provider remain pending.
Authorization, an explicit null URL or a terminal state removes the previous
redirect. There is no separate resume endpoint.

Unpaid requests expire according to the provider's rules. Leaving the payment
page does not cancel the order.

Ordinary checkout visits start at plan selection. Only an explicit submission
can navigate directly to a hosted payment. Status reads never redirect.
On a cancellation return WordPress checks the named attempt. Confirmed
completion takes precedence. Otherwise a signed-in buyer returns to the
ordinary plan form. Each new purchase uses a fresh idempotency key. Retries
of an uncertain submission retain its original key and request body.

## Expired login

A status read needs the customer who started the payment. WordPress checks
the current login with BotSubscription even for a terminal payment or a
read during the polling delay. A failed login check withholds the saved
result. If the account is unavailable, the browser stops recovery.

When a login expires during payment or polling, checkout stops checking
and asks the buyer to log in. Choosing to log in keeps the attempt identifier
and return result in tab storage. The next page load removes them. Only a login callback uses
them, so the same customer returns to the payment while an ordinary visit
starts at plan selection. A different customer sees that the payment was not
found. Once another customer has logged in on the browser, the first customer
can no longer reopen an earlier payment there. Webhooks and scheduled checks
still record its result.

## Interrupted submissions

The browser can check the original form at the same-origin WordPress route
`POST /botsubscription-checkout/v1/attempts/lookup`. The request uses the
unchanged submission body and session CSRF proof. It must match the current
project, browser session, customer, operation and original request fingerprint.
WordPress verifies the login with BotSubscription before returning a stored
result or reporting that the submission is still in progress.
HTTP 202 with `data.waiting` means the result is not yet available. Lookup
never starts a payment, calls the provider or triggers reconciliation.

When a fresh plan submission is rejected because an earlier request is already
in progress, and a customer-authenticated status read confirms that earlier
request is completed, WordPress keeps a server-side link between the two local
attempt UUIDs for three minutes. A matching retry or lookup returns the
confirmed attempt and opens Memberships. The link is checked against the
project, plan, customer, browser session, request type and record retention
window. If it is absent or does not match, WordPress returns the existing
conflict guidance so the buyer can check the payment or Memberships.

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

WordPress checks the earlier order for the same project, session, customer
and plan with the customer credential. A confirmed completion takes the
buyer to Memberships. If automatic recovery does not apply, a payable order
can be reopened only when its request fingerprint matches. A change of
provider, currency or coupon keeps the conflict and offers a status link.
The form stays available. A different plan has its own checkout. An active paid
membership with an active subscription can produce
`409 DUPLICATE_ACTIVE_SUBSCRIPTION`. A one-time plan with an active paid
membership can return `409 DUPLICATE_ACTIVE_MEMBERSHIP`. Both membership
conflicts link to Memberships and release the rejected key. Replaying a
rejected key returns the conflict without another provider request.

Top-ups use a separate recovery path on Balance. A new idempotency key
creates an independent payment. Both orders can remain payable. Require an
explicit new hosted checkout and warn the buyer before submitting. Track
the earlier order for reconciliation even when it no longer opens by default.

## Automatic recovery of a blocked plan purchase

There is no customer cancellation button or public cancellation route.
Only a fresh, CSRF-protected plan purchase that receives HTTP 409
`PURCHASE_IN_PROGRESS` can start recovery. The earlier order must already
have existed when the buyer submitted the new one. Page loads, provider
returns, status checks, top-ups and replays never trigger cancellation.

Automatic closure is enabled by default. Returning false from
`botsubscription_checkout_hosted_actions` disables it. Only a fresh
customer-authenticated read confirming a pending Stripe redirect qualifies.
WordPress never requests cancellation for a known authorization. The read
and cancellation are separate requests. If Stripe authorizes payment in
between, the backend can void the new hold. WordPress does not retry the
cancellation, even after a timeout.

WordPress calls
`POST /v2/projects/{project_id}/payment-requests/{payment_request_id}/cancel`
with the customer credential and the server-generated attempt UUID as the
stable cancellation key. Only HTTP 200 with a matching, confirmed cancelled
payment permits one retry of the blocked purchase with the original body,
callback URLs and creation key. A second refusal stops recovery.

A 409 `CONFLICT` can indicate a provider refusal or concurrent completion.
WordPress reads the full payment with the customer credential before changing
state. A refusal, timeout, malformed result or missing endpoint never triggers
another cancellation or purchase. Completed payments take precedence over
a stale cancellation. Cancelling a checkout never refunds a payment or
ends a subscription.
