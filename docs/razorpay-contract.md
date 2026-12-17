# Razorpay payment link modes

Contract revision: 1.

The project-scoped payment-request contract accepts an optional `payment_type`
override. The confirmed values are `standard` and `upi`. This field is not
declared by the merchant requirements expansion.

The plugin accepts the override only when the selected, server-validated merchant
account belongs to Razorpay. Omission preserves the backend's configured mode;
the plugin does not infer a default or modify merchant configuration. Payment
creation continues to use the authenticated customer token and the existing
merchant/plan eligibility checks.

The explicit mode is included in the canonical attempt fingerprint. Changing or
removing it while reusing an idempotency key returns a conflict without another
payment request. Requests without an override retain their existing fingerprint.
Unknown values and modes submitted for another provider fail before payment
creation. Provider availability and actual payment eligibility remain backend
decisions; selecting UPI is not a claim that every plan supports it.
