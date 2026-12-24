# DispatchSync

**A small, reproducible integration reliability lab.** A fictional field-service
system sends a signed work-order completion event; a Laravel receiver accepts
the event durably and a background worker creates an accounting draft. Failures,
duplicate events and uncertain HTTP outcomes are part of the demonstration,
not hidden edge cases.

| Evidence | Implementation |
|---|---|
| Secure inbound integration | HMAC-SHA256 over timestamp + exact body; 5-minute freshness, allowlisted JSON validation |
| Atomic acceptance | Persistent SQL inbox/outbox with unique event ID and raw-body SHA-256 |
| Reliable processing | Bounded background worker, conditional claim, lease and backoff |
| Partner integration | Authenticated JSON HTTP call, explicit error classification, stable idempotency key |
| Reproducibility | Locked dependencies, tracked API schema, feature tests, real loopback HTTP smoke demo |

Synthetic data only. This is an AI-assisted engineering practice and proof project.
The initial implementation was generated with AI assistance for Anass Benameur to
review and extend. It is not a production client delivery or independently
authored work. See [architecture and limits](docs/architecture.md)
and [OpenAPI contract](docs/openapi.yaml).

## Run the evidence in about one minute

Requirements: PHP 8.4.1+ (verified on PHP 8.4.29), Composer, SQLite extension,
and Python 3.10+. No Docker, Node, database service, paid API, external key or
third-party account is needed for the SQLite proof.

```bash
composer install --prefer-dist --no-interaction
php vendor/bin/phpunit --colors=never
php vendor/bin/pint --test
composer audit --locked
python3 scripts/smoke_demo.py
```

The smoke script creates isolated temporary SQLite databases and random
ephemeral secrets, starts Laravel and a synthetic partner on loopback only,
sends signed HTTP requests, runs two independent worker processes and waits for
the real retry delay. It tears down its temporary servers and databases.
Expected final result: **2 partner calls, 1 unique draft, local event succeeded**.
First request is accepted (202), same-body retry is 200, same ID changed body is
409, invalid signature is 401. The mock deliberately creates its draft before
responding 503, modeling an uncertain acceptance.

```
producer event -> signed POST /webhooks/dispatch -> durable pending SQL record
   -> worker (claim lease) -> accounting POST /drafts (Idempotency-Key=event_id)
   -> receipt OR retry OR failed / reconciliation required
```

## Local manual use

Create a fresh local database only. Do not point the test suite at live data.

```bash
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
php artisan migrate
```

Set nonempty random 32+ character values for DISPATCH_WEBHOOK_SECRET and
DISPATCH_PARTNER_TOKEN in the local environment; configure a documented test
partner with the same token and idempotency contract. Use the synthetic mock
above for testing. No hardcoded credentials are required. A receiver with no
webhook secret cannot accept events.

```bash
php artisan serve --host=127.0.0.1 --port=8000
# In a separate shell, bounded worker job:
php artisan dispatchsync:work --limit=20
php artisan dispatchsync:status <event-uuid>
```

One API endpoint (POST /webhooks/dispatch). The status command exposes a
bounded status receipt, not event payloads or credentials. A practical
deployment would schedule the bounded worker and monitor the failed-status
count; no production deployment is included.

## Verification status

See [verification record](docs/verification.md) for the exact observed result.
The clean source was installed and tested locally on SQLite and real PostgreSQL
17.12, with identical 18-test/90-assertion results per database. The real HTTP
smoke demo also passed on the clean source. The GitHub Actions workflow independently exercises both database suites.
See [CI runs](https://github.com/Anassb3m/DispatchSync/actions) for current hosted results.

## Review and make it yours

Anass should be able to explain each of the following before using this proof
commercially: raw-body signing, why an atomic durable insert matters, why a
2xx acceptance is not payment, recovery after a crash, and why downstream
idempotency is necessary. For a concrete personal contribution, implement
HTTP-date Retry-After support with an explicit test and document your exact
change. Alternatively integrate a real permitted sandbox after reviewing its
contract. Do not push keys, client data, or claim independent authorship of
AI-generated implementation. Use the existing FreeWings and Azur examples
for evidence of earlier work.
