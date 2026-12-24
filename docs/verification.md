# Verification receipt — 2026-12-24 UTC

Scope: DispatchSync, a new AI-assisted local Laravel integration lab, not
the live FreeWings or Azur applications. Tested using disposable databases,
synthetic entities, randomly generated demo secrets, and a simulated partner.

## Actual executions

| Gate | Result | Evidence |
|---|---|---|
| Locked dependencies from source-only clean copy | PASS | Composer installed 106 locked packages, no scripts/plugins during install; package discovery and locked platform check passed |
| Composer manifest validation | PASS | `composer.json is valid` |
| Code style | PASS | Laravel Pint test passed on clean copy |
| SQLite feature suite | PASS | PHP 8.4.29, Laravel 12.78.0, PHPUnit 11.5.58; **18 tests / 90 assertions** |
| PostgreSQL feature suite | PASS | Real disposable PostgreSQL 17.12, same clean source; **18 tests / 90 assertions** |
| Dependency advisory audit | PASS | `composer audit --locked --format=summary`: no known advisories found at check time |
| Real loopback HTTP and database-backed workers | PASS | Ran twice, including clean installation. Signed admission, competing workers, actual 31s delay, ambiguous partner acceptance, idempotent retry |
| OpenAPI and CI YAML | PASS (syntax) | Parsed both YAML documents |
| Hosted GitHub CI | PREPARED, NOT RUN | Local verification before the first repository push; see the Actions tab for current hosted results |

36 test executions / 180 assertions total across both database engines.
This is 18 distinct feature tests, not 36 distinct cases. Scope of HTTP smoke:
real independent processes and loopback requests, SQLite only, synthetic
accounting partner, one event and two workers. Not a load or penetration test.

## Real HTTP smoke receipt

From the source-only clean installation, with a fresh temporary database:

```text
1. Webhook admission: valid_signature=202, duplicate_event=200,
   changed_payload=409, invalid_signature=401.
2. Competing workers: one claim; partner created draft then returned 503.
3. Retry blocked until the real backoff elapsed (31 seconds).
4. PASS: external_http_attempts=2, unique_partner_drafts=1,
   local_event_status=succeeded, local_attempt_count=2.
```

The partner persisted the draft before simulating the transient response. The
second HTTP request used the same idempotency key; the mock returned the
original draft instead of creating another. Test fixtures did not involve
real payments, invoices or customer data.

## Feature-suite coverage

- valid acceptance without downstream I/O; identical retries even after success
- same UUID with changed signed bytes; bad signature; stale/future timestamp
- malformed, unknown fields and non-integer money; body size; absent secret
- temporary failure then recovery; retry backoff; hard 422; exhausted retries
- connection failure; 429 Retry-After; invalid successful response
- lease protection and lease recovery; last attempt outcome unknown
- stale worker cannot overwrite a new owner; insecure destination fails closed

A clean instance and real PostgreSQL both passed all of these. Hosted workflow status is tracked separately in GitHub Actions; customer production integration still requires independent verification.
Audit output is time-scoped dependency evidence, not a security guarantee.

## Reproduce

```bash
composer install --prefer-dist --no-interaction
php vendor/bin/phpunit --colors=never
php vendor/bin/pint --test
composer audit --locked
python3 scripts/smoke_demo.py
```

For PostgreSQL, use **a disposable localhost database named dispatchsync_test**
and user dispatchsync_ci, configured by the supplied CI workflow. The separate
test configuration forces that database name, host and user. Supply the
dedicated database port and password only via environment. Never run migration
tests on an existing application database.

## What is not verified

Production hosting, real accounting-provider contracts, real settlement,
additional database engines, throughput/latency under load, production backup
and disaster recovery, privacy or legal compliance, independent security
assessment, and customer value in production. The partner's idempotency
capability is simulated, not independently established for any real provider.
AI assistance was used to create the lab, and individual contribution should
be described accurately.
