<?php

namespace Tests\Feature;

use App\DispatchSync\DurableWorker;
use App\DispatchSync\WebhookSignature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class DispatchSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'synthetic-only-webhook-key-for-testing-01';

    private const TOKEN = 'synthetic-only-partner-key-for-testing-02';

    private const PARTNER = 'https://accounting.example.test/drafts';

    private const ID = '75edc36b-6214-4af7-bbc5-ed60866d55ee';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'dispatchsync.webhook_secret' => self::SECRET,
            'dispatchsync.partner_url' => self::PARTNER,
            'dispatchsync.partner_token' => self::TOKEN,
        ]);
        Http::preventStrayRequests();
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'event_id' => self::ID,
            'type' => 'work_order.completed',
            'work_order_id' => 'WO-SYNTHETIC-001',
            'customer_ref' => 'DEMO-CUSTOMER-001',
            'completed_at' => '2026-12-24T14:00:00Z',
            'currency' => 'EUR',
            'total_minor' => 12500,
        ], $overrides);
    }

    private function send(array $payload = [], ?string $body = null, ?string $timestamp = null, ?string $signature = null): TestResponse
    {
        $body ??= json_encode($this->payload($payload), JSON_THROW_ON_ERROR);
        $timestamp ??= (string) now()->timestamp;
        $signature ??= WebhookSignature::sign(self::SECRET, $timestamp, $body);

        return $this->call('POST', '/webhooks/dispatch', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_DISPATCH_TIMESTAMP' => $timestamp,
            'HTTP_X_DISPATCH_SIGNATURE' => $signature,
        ], $body);
    }

    private function event(): object
    {
        return DB::table('dispatch_events')->where('event_id', self::ID)->firstOrFail();
    }

    private function work(): void
    {
        $this->artisan('dispatchsync:work', ['--limit' => 1])->assertSuccessful();
    }

    public function test_signed_event_is_durably_accepted_without_waiting_for_partner(): void
    {
        $this->send()->assertAccepted()->assertExactJson(['status' => 'accepted', 'event_id' => self::ID]);
        $this->assertDatabaseHas('dispatch_events', ['event_id' => self::ID, 'status' => 'pending', 'attempts' => 0]);
        Http::assertNothingSent();
    }

    public function test_identical_redelivery_is_idempotent_before_and_after_worker_succeeds(): void
    {
        Http::fake([self::PARTNER => Http::response(['draft_id' => 'draft_001'], 201)]);
        $this->send()->assertAccepted();
        $this->send()->assertOk()->assertJsonPath('status', 'duplicate');
        $this->work();
        $this->send()->assertOk()->assertJsonPath('status', 'duplicate');
        $this->work();

        $this->assertDatabaseCount('dispatch_events', 1);
        $this->assertDatabaseHas('dispatch_events', ['event_id' => self::ID, 'status' => 'succeeded', 'attempts' => 1, 'partner_draft_id' => 'draft_001']);
        Http::assertSentCount(1);
        Http::assertSent(fn (OutgoingRequest $r) => $r->url() === self::PARTNER
            && $r->hasHeader('Idempotency-Key', self::ID)
            && $r->hasHeader('Authorization', 'Bearer '.self::TOKEN)
            && $r['total_minor'] === 12500 && $r['work_order_id'] === 'WO-SYNTHETIC-001'
            && $r['source_event_id'] === self::ID);
    }

    public function test_same_event_id_with_changed_signed_bytes_is_rejected_without_overwriting(): void
    {
        $this->send()->assertAccepted();
        $digest = $this->event()->payload_sha256;
        $this->send(['total_minor' => 12900])->assertConflict()->assertExactJson(['error' => 'event_id_conflict']);
        $this->assertSame($digest, $this->event()->payload_sha256);
        $this->assertDatabaseCount('dispatch_events', 1);
        Http::assertNothingSent();
    }

    public function test_bad_signature_cannot_persist_an_event(): void
    {
        $this->send(signature: 'sha256='.str_repeat('0', 64))->assertUnauthorized()->assertJsonPath('error', 'invalid_signature');
        $this->assertDatabaseCount('dispatch_events', 0);
    }

    public function test_old_and_future_timestamps_are_rejected_even_with_valid_mac(): void
    {
        $this->send(timestamp: (string) (now()->timestamp - 301))->assertUnauthorized();
        $this->send(timestamp: (string) (now()->timestamp + 301))->assertUnauthorized();
        $this->assertDatabaseCount('dispatch_events', 0);
    }

    public function test_signed_malformed_json_unknown_fields_and_noninteger_money_are_rejected(): void
    {
        $this->send(body: '{oops')->assertBadRequest();
        $this->send(['secret_note' => 'not in schema'])->assertUnprocessable();
        $this->send(['total_minor' => '12500'])->assertUnprocessable();
        $this->send(['currency' => 'XYZ'])->assertUnprocessable();
        $this->send(['completed_at' => 'nope'])->assertUnprocessable();
        $this->assertDatabaseCount('dispatch_events', 0);
    }

    public function test_oversized_requests_are_rejected_before_parsing(): void
    {
        $this->send(body: str_repeat('x', WebhookSignature::MAX_BODY_BYTES + 1))
            ->assertStatus(413)->assertJsonPath('error', 'payload_too_large');
        $this->assertDatabaseCount('dispatch_events', 0);
    }

    public function test_missing_webhook_secret_fails_closed(): void
    {
        config(['dispatchsync.webhook_secret' => '']);
        $this->send()->assertServiceUnavailable();
        $this->assertDatabaseCount('dispatch_events', 0);
    }

    public function test_temporary_partner_failure_retries_only_after_backoff_and_succeeds(): void
    {
        Http::fake([self::PARTNER => Http::sequence()->push(['error' => 'synthetic outage'], 503)->push(['draft_id' => 'draft_recovered'], 201)]);
        $this->send()->assertAccepted();
        $this->work();
        $this->assertDatabaseHas('dispatch_events', ['event_id' => self::ID, 'status' => 'pending', 'attempts' => 1, 'last_error' => 'partner_http_503']);
        $this->work();
        Http::assertSentCount(1);
        $this->travel(31)->seconds();
        $this->work();
        $this->assertDatabaseHas('dispatch_events', ['event_id' => self::ID, 'status' => 'succeeded', 'attempts' => 2, 'last_error' => null]);
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            $this->assertTrue($request->hasHeader('Idempotency-Key', self::ID));
        }
    }

    public function test_permanent_422_failure_is_terminal_and_never_retried(): void
    {
        Http::fake([self::PARTNER => Http::response(['error' => 'synthetic invalid customer'], 422)]);
        $this->send()->assertAccepted();
        $this->work();
        $this->travel(15)->minutes();
        $this->work();
        $this->assertDatabaseHas('dispatch_events', ['status' => 'failed', 'attempts' => 1, 'last_error' => 'partner_http_422']);
        Http::assertSentCount(1);
    }

    public function test_retries_are_bounded_and_leave_diagnostic_category(): void
    {
        Http::fake([self::PARTNER => Http::response(['error' => 'outage'], 503)]);
        $this->send()->assertAccepted();
        $this->work();
        $this->travel(31)->seconds();
        $this->work();
        $this->travel(121)->seconds();
        $this->work();
        $this->travel(15)->minutes();
        $this->work();
        Http::assertSentCount(3);
        $this->assertDatabaseHas('dispatch_events', ['status' => 'failed', 'attempts' => DurableWorker::MAX_ATTEMPTS, 'last_error' => 'retry_exhausted_partner_http_503']);
    }

    public function test_connection_failure_is_retryable_without_recording_raw_exception(): void
    {
        Http::fake([self::PARTNER => Http::failedConnection()]);
        $this->send()->assertAccepted();
        $this->work();
        $this->assertDatabaseHas('dispatch_events', ['status' => 'pending', 'attempts' => 1, 'last_error' => 'partner_connection_error']);
    }

    public function test_rate_limit_numeric_retry_after_is_respected(): void
    {
        Http::fake([self::PARTNER => Http::sequence()->push([], 429, ['Retry-After' => '80'])->push(['draft_id' => 'draft_001'], 201)]);
        $this->send()->assertAccepted();
        $this->work();
        $this->travel(31)->seconds();
        $this->work();
        Http::assertSentCount(1);
        $this->travel(50)->seconds();
        $this->work();
        $this->assertSame('succeeded', $this->event()->status);
        Http::assertSentCount(2);
    }

    public function test_invalid_success_response_is_not_claimed_as_success(): void
    {
        Http::fake([self::PARTNER => Http::response(['unexpected' => 'not a draft receipt'], 200)]);
        $this->send()->assertAccepted();
        $this->work();
        $this->assertDatabaseHas('dispatch_events', ['status' => 'pending', 'last_error' => 'partner_invalid_success', 'partner_draft_id' => null]);
    }

    public function test_valid_claim_is_not_stolen_but_expired_claim_is_recovered(): void
    {
        Http::fake([self::PARTNER => Http::response(['draft_id' => 'draft_after_crash'], 200)]);
        $this->send()->assertAccepted();
        DB::table('dispatch_events')->update([
            'status' => 'processing', 'attempts' => 1, 'locked_until' => now()->addSeconds(30),
            'claim_token' => '0257d882-5942-498e-ab73-aa9af8e0f777',
        ]);
        $this->work();
        Http::assertNothingSent();
        $this->travel(31)->seconds();
        $this->work();
        $this->assertDatabaseHas('dispatch_events', ['status' => 'succeeded', 'attempts' => 2, 'partner_draft_id' => 'draft_after_crash', 'claim_token' => null]);
        Http::assertSent(fn (OutgoingRequest $r) => $r->hasHeader('Idempotency-Key', self::ID));
    }

    public function test_last_expired_claim_is_marked_unknown_without_an_unbounded_fourth_attempt(): void
    {
        $this->send()->assertAccepted();
        DB::table('dispatch_events')->update([
            'status' => 'processing', 'attempts' => 3, 'locked_until' => now()->subSecond(),
            'claim_token' => '0257d882-5942-498e-ab73-aa9af8e0f777',
        ]);
        $this->work();
        Http::assertNothingSent();
        $this->assertDatabaseHas('dispatch_events', ['status' => 'failed', 'attempts' => 3, 'last_error' => 'lease_expired_outcome_unknown']);
    }

    public function test_stale_worker_cannot_overwrite_a_different_claim(): void
    {
        $this->send()->assertAccepted();
        Http::fake([self::PARTNER => function () {
            DB::table('dispatch_events')->where('event_id', self::ID)->update([
                'status' => 'processing', 'claim_token' => '0257d882-5942-498e-ab73-aa9af8e0f777', 'locked_until' => now()->addSeconds(30),
            ]);

            return Http::response(['draft_id' => 'draft_stale'], 200);
        }]);
        $this->work();
        $this->assertDatabaseHas('dispatch_events', ['status' => 'processing', 'claim_token' => '0257d882-5942-498e-ab73-aa9af8e0f777', 'partner_draft_id' => null]);
    }

    public function test_partner_missing_token_or_insecure_nonlocal_destination_fails_closed(): void
    {
        config(['dispatchsync.partner_url' => 'http://example.test/drafts']);
        $this->send()->assertAccepted();
        $this->work();
        $this->assertDatabaseHas('dispatch_events', ['status' => 'failed', 'last_error' => 'partner_configuration_invalid']);
        Http::assertNothingSent();
    }
}
