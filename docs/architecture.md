# Architecture and correctness boundaries

## Technical contract

The example models a real business handoff: an external field-service tool emits
one completed work-order event; the accounting partner creates a **draft**,
not a real invoice or payment. No customer records, real credentials, or
external accounting provider are involved.

```
Dispatch producer       Laravel webhook             SQL durable event queue
       |                        |                               |
       | timestamp + HMAC      | verify raw bytes; validate    |
       |----------------------->| insert unique event ID       |
       |                        |------------------------------>|
       |<----- 202 accepted ----| commit (or 200 duplicate)     |
       |                        |                               |
       |                        |          worker claims lease  |
       |                        |                |--------------|
       |                        |                v
       |                        |   HTTP accounting mock
       |                        |   stable Idempotency-Key
       |                        |   2xx receipt / 4xx / 5xx
       |                        |         |
       |                        |   status + bounded retries
```

A single durable record is both inbox and outbox. The webhook inserts the
pending record and reads the existing record on collision within one database
transaction. There is no memory-only queue dispatch, or gap between committing
inbound data and durably scheduling its background operation. A 202 is the
commit receipt; processing is separate. Raw bytes are hashed, not silently
canonicalized: identical bytes with the same UUID are a duplicate; a different
body with the same UUID is a conflict (409). The stored JSON contains only the
validated allowlist of fields.

The worker selects a due, pending event or expired processing lease and makes
one conditional SQL update to claim it. The expected attempt count and due
state make stale candidate reads safe; the UUID lease token protects the
completion update from an earlier worker. Attempts increase at claim time.
A 30-second lease exceeds the 5-second configured HTTP timeout.

The destination URL is configuration, never event data. Bearer token is read
from environment configuration. Redirects are disabled and HTTPS is required
except explicitly local/testing loopback URLs. Numeric 429 Retry-After is
respected (capped at 900 seconds). Retry delays are 30 and 120 seconds, at most
three total attempts; nonretryable HTTP outcomes fail immediately. No full
partner response, authorization token or body is stored as diagnostic text.

## What happens if a worker crashes?

- Before claiming: the event remains pending.
- After claiming but before the request: the lease expires and another worker
  may claim the event.
- After the partner accepted but before local success is committed: the next
  request repeats the same idempotency key. **The partner must honor it.**
- After the last attempt's lease expires: the record becomes failed with
  `lease_expired_outcome_unknown`. An operator must reconcile the partner before
  deciding whether to retry. Exhausted retryable errors likewise require
  reconciliation, because a timeout/503 is not proof of absent side effects.

The design provides bounded at-least-once attempts, not exactly-once network
delivery. The synthetic mock implements a durable unique idempotency key. A
real API must explicitly offer equivalent semantics or be adapted using an
external reference and reconciliation procedure. Different event IDs for the
same work order are separate events under this producer contract; callers must
use stable IDs. Exactly-once across arbitrary upstream IDs is **not** claimed.

## Security and operational limitations

- Sign exact bytes with HMAC-SHA256 and a timestamp; reject wrong or old
  signatures before parsing. Fresh signed retries are deduped by database key.
- Secrets are injected separately; no real secrets in the repository.
- API's JSON schema is deliberately small, size-bounded, integer money only.
  The synthetic reference is an opaque identifier, never customer PII.
- Production rollout would require HTTPS, ingress body/rate limits, safe key
  storage and rotation, database authorization and encrypted backups,
  least-privilege partner credentials, monitoring/alerting, retention and
  agreed error/replay procedures. Keep worker scheduling outside the web
  request. No automatic replay of failed records.
- No dashboard, user authentication, real billing or production deployment.
- SQLite smoke exercises two real processes, not a load benchmark. The feature
  suite was verified against a real disposable PostgreSQL 17.12 database; the
  hosted CI workflow provides independent checks (see Actions for current status). Test configs target only disposable DBs.
- This is an AI-assisted proof lab, not an independently authored commercial
  solution by Anass. Reviewed implementation and individual contributions
  should be described truthfully in professional use.
