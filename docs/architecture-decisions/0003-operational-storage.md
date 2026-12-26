# ADR 0003: Minimal Operational Storage

**Status:** Accepted\
**Date:** 2026-07-10

## Context

Browser redirect recovery, stable idempotency, webhook deduplication, scheduled
reconciliation, and encrypted customer-session expiry require queryable
records. Options and transients do not provide durable uniqueness or efficient
bounded cleanup.

## Decision

The plugin creates three per-site tables with the WordPress database prefix:

1. Checkout attempts, keyed by a local UUID with unique idempotency key and an
   indexed upstream payment-request ID.
2. Webhook events, keyed by the upstream event UUID for replay protection.
3. Customer sessions, keyed by the one-way opaque browser-session hash.

Attempt records contain opaque identifiers, session hash, keyed customer hash,
plan and merchant identifiers, status, timestamps, retry metadata, a short-lived encrypted
provider-action projection required for redirect/QR recovery, and the encrypted
request projection needed to replay an uncertain creation under the same
idempotency key. The request projection is cleared as soon as the upstream
payment-request ID is known, a hard failure is confirmed, or the uncertain
creation is processed after reaching nine minutes of age. WordPress schedules a
single expiry event, while checkout recovery and reconciliation enforce the
same age limit. On request-driven WP-Cron installations, actual deletion can be
delayed until the next site request. Attempt records do not store card data,
authorization headers, full customer profiles, or raw API responses.

Schema version 4 adds a nullable `request_fingerprint` to each attempt. It is
an HMAC-SHA256 of a versioned, canonical projection of plan, merchant, email,
currency, network and coupon-code input, keyed with the WordPress authentication
salt. It detects changed details under the same idempotency key even after the
encrypted recovery body is deleted. It is not a plain hash of customer data,
is never exposed in public responses or diagnostics, and has no index. Its
cardinality and retention are identical to the owning attempt; it adds no new
table, profile, cleanup process or privacy-export identity mapping.

The fingerprint compares normalized buyer input, not a newly resolved wire
body. An exact replay must reuse the original attempt rather than resolve a
coupon again or apply changed catalog pricing. The encrypted recovery request,
when retained, remains the sole source for uncertain upstream replay.

The additive migration preserves old rows with a null fingerprint. Those rows
remain readable and recoverable by opaque attempt ID, but cannot accept a
creation replay whose equivalence cannot be established. Salt rotation similarly
fails closed for creation replay without authorizing another payment. Ownership
checks precede fingerprint comparison, including duplicate-insert races.
Only after those checks may a conflict response include the opaque attempt ID
for the customer's existing-checkout recovery action. It does not include input
values or the fingerprint. Recovery reads status; it never creates a new payment.
Downgrading leaves the extra column intact; older code cannot enforce the new
conflict check. Do not downgrade during active checkout recovery.

Webhook records contain event identifiers, type, project/payment identifiers,
payload hash, processing state, timestamps, and a bounded sanitized error code.
The raw body is discarded after signature and schema verification.

### Balance funding attempts

Schema version 5 adds `request_type` with default `plan` and makes `plan_id`
nullable. Balance funding uses `request_type=balance` and a real null plan ID;
it must never fabricate a plan identifier. Existing rows remain plan attempts.
The same unique idempotency key, ownership hashes, encrypted temporary request,
status protection, retention and cleanup apply. No balance ledger is stored.

Existing plan fingerprints remain byte-compatible. Balance input uses a separate
fingerprint namespace, exact decimal-string normalization and explicit saving
consent. Cross-type idempotency reuse is rejected. Uncertain replay chooses its
upstream operation from the stored type, never from browser input. The public
type distinguishes wallet funding from membership purchases without exposing
the retained request body. The new column has no index and adds no separate
privacy identity or retention policy. Per-site migration preserves all records.
Downgrading while balance attempts remain active is unsupported: old code does
not know how to replay them. Extra columns are not dropped on downgrade.

Customer-session records contain the opaque-session hash, project ID, keyed
customer hash, platform, authenticated-encrypted customer JWT, and timestamps.
The plaintext platform user ID and profile are never stored. The JWT expiry is
authoritative. Confirmed upstream logout removes the row; a transient logout
failure retains it for a safe revocation retry. Rows are also removed on
credential removal or daily expiry cleanup. Payment attempts retain only the
keyed customer hash so uncertain
creation cannot be replayed under another authenticated customer.

Retention defaults:

- checkout attempts: 7 days from creation by default, configurable from 4 to
  30 days;
- attempts without an upstream ID stop automated replay after 9 minutes and
  remain available for manual support reconciliation until retention expires;
- webhook deduplication records: 14 days, exceeding the documented three-day
  delivery retry window;
- customer sessions: the upstream JWT expiry, normally two days;
- no persistent free-form application log.

Cleanup runs daily. Uninstall preserves configuration and operational records
unless an administrator explicitly enabled deletion before uninstall.

Compact configuration uses non-autoloaded options. Secrets use a versioned
authenticated-encryption envelope whose key is derived from WordPress secret
keys and the current blog ID. Only this site-bound envelope is accepted. The
documented threat boundary is protection against a
database-only disclosure; compromise of both WordPress configuration and the
database remains a full site compromise.

Schema version 6 adds an indexed nullable `replaces_attempt_id` to the
attempt table. It holds an opaque local attempt ID for a deliberate follow-up
payment. A new upstream ID for the same plan or a second balance top-up
suppresses automatic recovery of the older attempt. Both records retain
their own status, webhook identity and expiry. A rejected create has no
upstream ID and leaves the original recoverable. Existing rows start with
a null reference, and older versions can ignore the column.

Schema version 7 keeps the same layout. It makes every site confirm once that
all tables and columns exist. `dbDelta()` does not report a rejected
statement, so the version is recorded only after every defined column exists
and `plan_id` accepts null. Column types are not compared. Activation stops
with an explanation when that check fails. An active site keeps running, shows
administrators a notice and tries again after five minutes.

## Consequences

The tables are operational caches and ledgers, never billing or entitlement
authority. They require schema versioning, `dbDelta()`-compatible migrations,
unique constraints, bounded indexes, privacy review, and migration tests.

Changing retention affects expiry timestamps assigned to newly created records;
it does not redefine BotSubscription ownership of payment state.
