<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;

class AuditLogger
{
    public function record(string $event, ?int $tenantId = null, ?string $subjectType = null, ?string $subjectId = null, ?string $reason = null, array $metadata = [], ?int $actorUserId = null): AuditLog
    {
        $request = app(Request::class);
        return AuditLog::create([
            'tenant_id' => $tenantId,
            'actor_user_id' => $actorUserId ?? $request->user()?->id,
            'event' => $event,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'reason' => $reason !== null ? substr($reason, 0, 1000) : null,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 1000),
            'metadata' => $this->redact($metadata),
            'created_at' => now(),
        ]);
    }

    /** Strip anything that looks like a credential from audit metadata. */
    private function redact(array $metadata): array
    {
        foreach ($metadata as $key => $value) {
            if (is_string($key) && preg_match('/(secret|token|password|api[_-]?key|private|credential|authorization)/i', $key)) {
                $metadata[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $metadata[$key] = $this->redact($value);
            }
        }
        return $metadata;
    }
}
