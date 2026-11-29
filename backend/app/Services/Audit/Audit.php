<?php

namespace App\Services\Audit;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

class Audit
{
    // keys we never want to end up in the audit table, even by accident
    const SECRET_KEYS = ['password', 'current_password', 'password_confirmation', 'key_pem', 'private_key', 'credentials', 'token', 'content'];

    public static function record(string $action, ?Model $subject = null, array $context = [], string $status = 'success', ?int $userId = null): void
    {
        try {
            AuditLog::create([
                'user_id' => $userId ?? auth()->id(),
                'action' => $action,
                'status' => $status,
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject?->getKey(),
                'ip' => request()?->ip(),
                'user_agent' => substr((string) request()?->userAgent(), 0, 250),
                'context' => static::scrub($context),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            // auditing must never break the actual operation, but don't hide it either
            Log::error('audit log write failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    public static function scrub(array $context): array
    {
        foreach ($context as $key => $value) {
            if (in_array($key, self::SECRET_KEYS, true)) {
                $context[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $context[$key] = static::scrub($value);
            }
        }
        return $context;
    }
}
