<?php

namespace App\DispatchSync;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class PartnerGateway
{
    /**
     * Result fields contain bounded categories only, never response bodies or tokens.
     *
     * @return array{outcome: 'success'|'retry'|'permanent', code: string, draft?: string, retry_after?: int}
     */
    public function submit(string $eventId, array $payload): array
    {
        $url = config('dispatchsync.partner_url');
        $token = config('dispatchsync.partner_token');

        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! is_string($token) || strlen($token) < 32 || ! $this->allowedDestination($url)) {
            return ['outcome' => 'permanent', 'code' => 'partner_configuration_invalid'];
        }

        try {
            $response = Http::asJson()->acceptJson()->withToken($token)
                ->withHeaders(['Idempotency-Key' => $eventId])
                ->connectTimeout(2)->timeout(5)->withOptions(['allow_redirects' => false])
                ->post($url, [
                    'source_event_id' => $eventId,
                    'work_order_id' => $payload['work_order_id'],
                    'customer_ref' => $payload['customer_ref'],
                    'completed_at' => $payload['completed_at'],
                    'currency' => $payload['currency'],
                    'total_minor' => $payload['total_minor'],
                ]);
        } catch (ConnectionException) {
            return ['outcome' => 'retry', 'code' => 'partner_connection_error'];
        }

        if ($response->successful()) {
            $draft = $response->json('draft_id');
            if (is_string($draft) && preg_match('/\A[A-Za-z0-9_-]{1,100}\z/D', $draft)) {
                return ['outcome' => 'success', 'code' => 'partner_accepted', 'draft' => $draft];
            }

            return ['outcome' => 'retry', 'code' => 'partner_invalid_success'];
        }

        $status = $response->status();
        if ($status >= 500 || in_array($status, [408, 429], true)) {
            $result = ['outcome' => 'retry', 'code' => 'partner_http_'.$status];
            $retryAfter = $response->header('Retry-After');
            if ($status === 429 && is_string($retryAfter) && preg_match('/\A[0-9]{1,5}\z/D', $retryAfter)) {
                $result['retry_after'] = min(900, (int) $retryAfter);
            }

            return $result;
        }

        return ['outcome' => 'permanent', 'code' => 'partner_http_'.$status];
    }

    private function allowedDestination(string $url): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        return ($parts['scheme'] ?? '') === 'https'
            || (($parts['scheme'] ?? '') === 'http' && app()->environment(['local', 'testing'])
                && in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost', '[::1]'], true));
    }
}
