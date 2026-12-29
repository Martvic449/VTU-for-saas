<?php

namespace App\Services\Outbox;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Durable outbox consumer. Operational events are surfaced exactly once as
 * risk events for the platform security/finance screens; unknown event types
 * are also surfaced rather than silently dropped.
 */
final class OutboxProcessor
{
    /** @return array{processed:int,failed:int,skipped:int} */
    public function process(int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $maxAttempts = max(1, (int) config('finance.outbox_max_attempts', 5));
        $ids = DB::table('outbox_events')->where(function ($q) {
                $q->where(function ($due) {
                    $due->where('status', 'pending')->where('available_at', '<=', now());
                })->orWhere(function ($stale) {
                    $stale->where('status', 'processing')->where('updated_at', '<=', now()->subMinutes(10));
                });
            })->orderBy('available_at')->orderBy('id')->limit($limit)->pluck('id');
        $counts = ['processed' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($ids as $id) {
            try {
                $outcome = DB::transaction(function () use ($id, $maxAttempts): string {
                    $event = DB::table('outbox_events')->where('id', $id)->lockForUpdate()->first();
                    if (! $event || in_array($event->status, ['processed', 'failed'], true)) return 'skipped';
                    if ($event->status === 'processing' && $event->updated_at > now()->subMinutes(10)->toDateTimeString()) return 'skipped';
                    if ($event->status === 'pending' && $event->available_at > now()->toDateTimeString()) return 'skipped';
                    $attempts = (int) $event->attempts + 1;
                    if ($attempts > $maxAttempts) {
                        DB::table('outbox_events')->where('id', $id)->update(['status' => 'failed', 'attempts' => $attempts, 'updated_at' => now()]);
                        return 'failed';
                    }
                    DB::table('outbox_events')->where('id', $id)->update(['status' => 'processing', 'attempts' => $attempts, 'updated_at' => now()]);
                    $payload = json_decode($event->payload ?: '{}', true) ?: [];
                    $this->surface($event, is_array($payload) ? $payload : []);
                    DB::table('outbox_events')->where('id', $id)->update([
                        'status' => 'processed', 'processed_at' => now(), 'updated_at' => now(),
                    ]);
                    return 'processed';
                }, 3);
                $counts[$outcome]++;
            } catch (Throwable $exception) {
                report($exception);
                $event = DB::table('outbox_events')->where('id', $id)->first();
                if ($event) {
                    $attempts = max(1, (int) $event->attempts);
                    $failed = $attempts >= $maxAttempts;
                    DB::table('outbox_events')->where('id', $id)->update([
                        'status' => $failed ? 'failed' : 'pending',
                        'available_at' => now()->addSeconds(min(3600, 60 * (2 ** max(0, $attempts - 1)))),
                        'updated_at' => now(),
                    ]);
                    $counts[$failed ? 'failed' : 'skipped']++;
                }
            }
        }
        return $counts;
    }

    private function surface(object $event, array $payload): void
    {
        $rule = substr('outbox.'.$event->event_type, 0, 80);
        $exists = DB::table('risk_events')->where('rule_code', $rule)
            ->where('subject_type', $event->aggregate_type)->where('subject_id', $event->aggregate_id)
            ->where('signals_redacted', 'like', '%'.$event->event_uuid.'%')->exists();
        if ($exists) return;
        $severity = str_contains($event->event_type, 'manual_review')
            || str_contains($event->event_type, 'reconciliation')
            || str_contains($event->event_type, 'dispatch_blocked') ? 'high' : 'medium';
        DB::table('risk_events')->insert([
            'tenant_id' => isset($payload['tenant_id']) && is_numeric($payload['tenant_id']) ? (int) $payload['tenant_id'] : null,
            'user_id' => null,
            'subject_type' => $event->aggregate_type,
            'subject_id' => $event->aggregate_id,
            'rule_code' => $rule,
            'severity' => $severity,
            'signals_redacted' => json_encode(['event_uuid' => $event->event_uuid, 'payload' => $this->redact($payload)]),
            'status' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function redact(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_string($key) && preg_match('/(secret|token|password|api[_-]?key|private|credential|authorization|purchased_code|pin)/i', $key)) {
                $payload[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $payload[$key] = $this->redact($value);
            } elseif (is_string($value) && strlen($value) > 500) {
                $payload[$key] = substr($value, 0, 500);
            }
        }
        return $payload;
    }
}
