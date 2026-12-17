# Customer entitlement contract

Contract revision: 1.

The documented project endpoint is
`GET /v2/projects/{project_id}/users/{user_id}/entitlement`. Authentication
requires membership-read permission or the customer requesting their own
entitlement. WordPress uses the validated customer session JWT and its
server-side user identifier, never a browser-supplied identifier or project key.

The response `data` contains boolean `active`, a `plans` array of grants with
`plan_id` and `end_date`, and `computed_at`. The backend computes access from
memberships, including grace periods and lifetime grants. WordPress does not
infer access from subscription billing status or payment callbacks.

The customer projection contains only `active` and deduplicated UUID `plan_ids`.
Dates are omitted until their exact wire encoding is confirmed. Malformed or
oversized grant lists fail closed; failure is not represented as an empty list
or revoked access. The boolean remains authoritative rather than being inferred
from the number of plans.

The user identifier exists only in the in-memory customer context after session
validation. It is not added to the public session projection or persistence.
Entitlement HTTP bodies and URLs are excluded from diagnostic traces, and
operational request paths replace the user identifier with a placeholder.
Customer responses are private and non-cacheable. This read-only snapshot does
not grant WordPress content access or create a second entitlement store.
