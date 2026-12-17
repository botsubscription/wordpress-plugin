# Plan coupon preview

Contract revision: 2 | authenticated validation.

`POST /v2/projects/{project_id}/coupons/validate` requires a Bearer user JWT.
It has no coupon-list scope gate, but is not anonymous. It accepts a code, decimal-string amount, currency,
plan ID and optional user ID. Its response includes eligibility, original amount,
applied amount, final amount and currency. Applied amount may be null for an
ineligible coupon.

WordPress accepts only a plan ID and coupon code from the browser, behind the
customer session, same-origin CSRF check and a bounded request rate. It obtains
the plan price and currency from the customer-visible catalog and the user ID
from the validated server-side session. No customer selector, amount override
or discount arithmetic is exposed to the browser. Both preview and purchase-time
validation send the server-held user JWT, never the project credential. Missing
authentication returns HTTP 401; rejection must not retry with a project key.

The response projection contains only boolean eligibility, bounded non-negative
decimal strings and the matching plan currency. Upstream reasons and customer
identifiers are not rendered. Responses are private and non-cacheable. Coupon
validation bodies are excluded from diagnostic traces because they contain
private codes and customer-specific eligibility; operational logs retain only
redacted request categories, HTTP status and correlation identifiers.

Preview is advisory, not a quote lock or payment authorization. Purchase still
revalidates the coupon and sends its identifier with the plan; it never submits
the preview's discounted amount. Changing the plan or code invalidates the
displayed preview. A failed preview does not create or retry a payment.
