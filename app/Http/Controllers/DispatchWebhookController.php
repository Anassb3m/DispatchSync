<?php

namespace App\Http\Controllers;

use App\DispatchSync\WebhookSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use JsonException;

final class DispatchWebhookController extends Controller
{
    private const KEYS = ['event_id', 'type', 'work_order_id', 'customer_ref', 'completed_at', 'currency', 'total_minor'];

    public function __invoke(Request $request): JsonResponse
    {
        $secret = config('dispatchsync.webhook_secret');
        if (! is_string($secret) || strlen($secret) < 32) {
            return response()->json(['error' => 'webhook_unavailable'], 503);
        }
        if (! $request->isJson()) {
            return response()->json(['error' => 'json_required'], 415);
        }

        $body = $request->getContent();
        if (strlen($body) > WebhookSignature::MAX_BODY_BYTES) {
            return response()->json(['error' => 'payload_too_large'], 413);
        }
        if (! WebhookSignature::valid(
            $secret, $request->header('X-Dispatch-Timestamp'), $request->header('X-Dispatch-Signature'), $body, now()->timestamp
        )) {
            return response()->json(['error' => 'invalid_signature'], 401);
        }

        try {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return response()->json(['error' => 'invalid_json'], 400);
        }

        if (! is_array($payload) || array_is_list($payload) || array_diff(array_keys($payload), self::KEYS)) {
            return response()->json(['error' => 'invalid_payload'], 422);
        }

        $identifier = 'regex:/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/D';
        $v = Validator::make($payload, [
            'event_id' => ['required', 'uuid', 'lowercase'],
            'type' => ['required', 'in:work_order.completed'],
            'work_order_id' => ['required', 'string', $identifier],
            'customer_ref' => ['required', 'string', $identifier],
            'completed_at' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
            'currency' => ['required', 'in:MAD,EUR,USD'],
            'total_minor' => ['required', 'integer', 'min:0', 'max:1000000000'],
        ]);

        if ($v->fails() || ! is_int($payload['total_minor'] ?? null)) {
            // No echo of payload contents or secrets to the caller.
            return response()->json(['error' => 'invalid_payload'], 422);
        }

        $accepted = $v->validated();
        $digest = hash('sha256', $body);
        $result = DB::transaction(function () use ($accepted, $digest): string {
            // The inbox record is itself the durable pending job. No second,
            // non-transactional dispatch exists between acceptance and work.
            $inserted = DB::table('dispatch_events')->insertOrIgnore([
                'event_id' => $accepted['event_id'],
                'payload_sha256' => $digest,
                'payload' => json_encode($accepted, JSON_THROW_ON_ERROR),
                'status' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($inserted === 1) {
                return 'accepted';
            }

            $existing = DB::table('dispatch_events')->where('event_id', $accepted['event_id'])->first();
            if ($existing === null) {
                throw new \RuntimeException('Durable event insertion did not create or find an event.');
            }

            return hash_equals($existing->payload_sha256, $digest) ? 'duplicate' : 'conflict';
        }, 3);

        return match ($result) {
            'accepted' => response()->json(['status' => 'accepted', 'event_id' => $accepted['event_id']], 202),
            'duplicate' => response()->json(['status' => 'duplicate', 'event_id' => $accepted['event_id']], 200),
            default => response()->json(['error' => 'event_id_conflict'], 409),
        };
    }
}
