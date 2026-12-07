<?php

declare(strict_types=1);

namespace App\Domain\Analytics;

use Illuminate\Support\Facades\DB;
use Throwable;

/** Durable, audited runtime switches. Reads fail CLOSED: if the flag cannot be read, AI agents are considered paused. */
final class SystemFlags
{
    public const AI_PAUSED = 'ai_paused';

    public function aiPaused(): bool
    {
        try {
            $value = DB::table('system_flags')->where('key', self::AI_PAUSED)->value('value');

            return $value !== null && json_decode((string) $value, true) === true;
        } catch (Throwable) {
            return true;
        }
    }

    /** Caller is responsible for Gate::authorize + AuditLogger::record in the same transaction. */
    public function set(string $key, bool $value, ?int $userId): void
    {
        DB::table('system_flags')->upsert(
            [['key' => $key, 'value' => json_encode($value), 'updated_by' => $userId, 'updated_at' => now()]],
            ['key'],
            ['value', 'updated_by', 'updated_at'],
        );
    }
}
