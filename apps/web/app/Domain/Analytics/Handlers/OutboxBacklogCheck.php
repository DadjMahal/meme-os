<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Handlers;

use App\Domain\Analytics\Contracts\AnalysisHandler;
use Illuminate\Support\Facades\DB;

/** Reference handler (job `ops.outbox_backlog`): the smallest end-to-end analytics job. Copy its shape. */
final class OutboxBacklogCheck implements AnalysisHandler
{
    public function run(array $job, int $windowStartS, int $windowEndS): array
    {
        return [
            'pending' => DB::table('outbox_messages')->where('status', 'pending')->count(),
            'failed' => DB::table('outbox_messages')->where('status', 'failed')->count(),
            'oldest_pending_age_s' => ($oldest = DB::table('outbox_messages')->where('status', 'pending')->min('created_at')) === null
                ? null
                : max(0, $windowEndS - strtotime((string) $oldest)),
        ];
    }
}
