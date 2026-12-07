<?php

namespace Tests\Feature\Bus;

use App\Domain\Analytics\Handlers\ResearchResultHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Task AN-004: a research result closes the analytics run it belongs to.
 *
 *  ok -> succeeded with the reported metrics; error/expired/unknown_task -> failed with the reason;
 *  an unknown or already finished run is left alone (at-least-once delivery must be harmless).
 */
final class ResearchResultHandlerTest extends TestCase
{
    use RefreshDatabase;

    private function analysisRun(string $status = 'running'): string
    {
        $id = (string) Str::uuid();
        DB::table('analysis_runs')->insert([
            'id' => $id,
            'job_key' => 'data.coverage',
            'trigger' => 'schedule',
            'dedupe_key' => 'test:' . $id,
            'window_start_s' => time() - 60,
            'window_end_s' => time(),
            'executor' => 'python',
            'status' => $status,
            'correlation_id' => (string) Str::uuid(),
            'claimed_at_s' => time() - 30,
        ]);

        return $id;
    }

    /** @return array<string,mixed> */
    private function payload(?string $runId, string $status, ?array $result = null, ?string $error = null): array
    {
        return [
            'run_id' => $runId,
            'task_type' => 'data_coverage',
            'status' => $status,
            'result' => $result,
            'error' => $error,
            'code_version' => 'test-sha',
            'dataset_ref' => null,
            'params' => null,
        ];
    }

    public function test_ok_marks_the_run_succeeded_with_metrics(): void
    {
        $id = $this->analysisRun();
        $outcome = app(ResearchResultHandler::class)->handle($this->payload($id, 'ok', ['pools' => 12, 'coverage' => '0.93']));

        $this->assertSame('applied', $outcome);
        $row = DB::table('analysis_runs')->where('id', $id)->first();
        $this->assertSame('succeeded', $row->status);
        $this->assertEquals(['pools' => 12, 'coverage' => '0.93'], json_decode((string) $row->metrics, true));
        $this->assertNotNull($row->finished_at_s);
    }

    public function test_error_expired_and_unknown_task_all_fail_with_a_reason(): void
    {
        foreach ([['error', 'boom', 'boom'], ['expired', null, 'expired'], ['unknown_task', null, 'unknown_task']] as [$status, $error, $expected]) {
            $id = $this->analysisRun();
            $this->assertSame('applied', app(ResearchResultHandler::class)->handle($this->payload($id, $status, null, $error)));

            $row = DB::table('analysis_runs')->where('id', $id)->first();
            $this->assertSame('failed', $row->status, $status);
            $this->assertSame($expected, $row->error, $status);
        }
    }

    public function test_unknown_and_finished_runs_are_left_alone(): void
    {
        $this->assertSame('unknown_run', app(ResearchResultHandler::class)->handle($this->payload((string) Str::uuid(), 'ok', [])));
        $this->assertSame('no_run_id', app(ResearchResultHandler::class)->handle($this->payload(null, 'ok', [])));

        $id = $this->analysisRun('succeeded');
        $this->assertSame('already_finished', app(ResearchResultHandler::class)->handle($this->payload($id, 'ok', ['pools' => 1])));
        $this->assertSame('succeeded', DB::table('analysis_runs')->where('id', $id)->value('status'));
    }

    public function test_repeated_delivery_does_not_flip_a_finished_run(): void
    {
        $id = $this->analysisRun();
        $handler = app(ResearchResultHandler::class);

        $this->assertSame('applied', $handler->handle($this->payload($id, 'ok', ['pools' => 3])));
        $this->assertSame('already_finished', $handler->handle($this->payload($id, 'error', null, 'late failure')));
        $this->assertSame('succeeded', DB::table('analysis_runs')->where('id', $id)->value('status'));
    }
}
