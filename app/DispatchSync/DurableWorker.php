<?php

namespace App\DispatchSync;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DurableWorker
{
    public const MAX_ATTEMPTS = 3;

    public const LEASE_SECONDS = 30;

    private const RETRY_DELAYS = [1 => 30, 2 => 120];

    public function __construct(private readonly PartnerGateway $partner) {}

    /**
     * Process at most one due event. A conditional atomic UPDATE claims it,
     * and a unique lease token protects against a stale worker's result.
     * A crash can repeat the outbound call; partner idempotency is mandatory.
     */
    public function processOne(): bool
    {
        $now = now();

        // A final expired lease has unknown partner outcome, not proof of rejection.
        DB::table('dispatch_events')->where('status', 'processing')
            ->where('locked_until', '<=', $now)->where('attempts', '>=', self::MAX_ATTEMPTS)
            ->update([
                'status' => 'failed', 'last_error' => 'lease_expired_outcome_unknown',
                'claim_token' => null, 'locked_until' => null, 'updated_at' => $now,
            ]);

        $candidate = $this->due(DB::table('dispatch_events'), $now)->orderBy('available_at')->orderBy('id')->first();
        if ($candidate === null) {
            return false;
        }

        $token = (string) Str::uuid();
        $claimed = $this->due(DB::table('dispatch_events')->where('id', $candidate->id), $now)
            ->where('attempts', $candidate->attempts)
            ->update([
                'status' => 'processing', 'attempts' => DB::raw('attempts + 1'),
                'claim_token' => $token, 'locked_until' => $now->copy()->addSeconds(self::LEASE_SECONDS),
                'updated_at' => $now,
            ]);

        if ($claimed !== 1) {
            // Another worker won. The next bounded run will check remaining work.
            return false;
        }

        $event = DB::table('dispatch_events')->where('id', $candidate->id)->where('claim_token', $token)->first();
        if ($event === null) {
            return false;
        }

        $payload = json_decode($event->payload, true, 32, JSON_THROW_ON_ERROR);
        $result = $this->partner->submit($event->event_id, $payload);
        $now = now();
        $updates = [
            'claim_token' => null, 'locked_until' => null, 'updated_at' => $now,
            'last_error' => null,
        ];

        if ($result['outcome'] === 'success') {
            $updates += ['status' => 'succeeded', 'partner_draft_id' => $result['draft']];
        } elseif ($result['outcome'] === 'retry' && $event->attempts < self::MAX_ATTEMPTS) {
            $delay = max(self::RETRY_DELAYS[$event->attempts], (int) ($result['retry_after'] ?? 0));
            $updates['status'] = 'pending';
            $updates['last_error'] = $result['code'];
            $updates['available_at'] = $now->copy()->addSeconds($delay);
        } else {
            $updates['status'] = 'failed';
            $updates['last_error'] = $result['outcome'] === 'retry' ? 'retry_exhausted_'.$result['code'] : $result['code'];
        }

        DB::table('dispatch_events')->where('id', $event->id)->where('status', 'processing')
            ->where('claim_token', $token)->update($updates);

        return true;
    }

    private function due(Builder $query, \DateTimeInterface $now): Builder
    {
        return $query->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where(function (Builder $q) use ($now): void {
                $q->where(fn (Builder $b) => $b->where('status', 'pending')->where('available_at', '<=', $now))
                    ->orWhere(fn (Builder $b) => $b->where('status', 'processing')->where('locked_until', '<=', $now));
            });
    }
}
