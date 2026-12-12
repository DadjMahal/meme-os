<?php

namespace Tests\Feature\Ui;

use App\Domain\Ui\ResourceRegistry;
use App\Http\Support\ResourceResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 | Sprint 04 — W-210: every /api/v1 response carries meta.stale. Market and system panels are allowed
 | 60 seconds of age, everything else 120; no as_of at all means stale.
 */
class ResourceFreshnessTest extends TestCase
{
    use RefreshDatabase;

    private function response(string $key, ?\DateTimeInterface $asOf): array
    {
        $json = ResourceResponse::make(app(ResourceRegistry::class), $key, [], $asOf)->getData(true);

        return $json['meta'];
    }

    public function test_a_market_panel_is_fresh_within_a_minute_and_stale_after(): void
    {
        $this->assertFalse($this->response('market.pulse', new \DateTimeImmutable('-30 seconds'))['stale']);
        $this->assertTrue($this->response('market.pulse', new \DateTimeImmutable('-5 minutes'))['stale']);
    }

    public function test_analytical_output_is_allowed_more_age(): void
    {
        $this->assertFalse($this->response('analytics.jobs', new \DateTimeImmutable('-90 seconds'))['stale']);
        $this->assertTrue($this->response('analytics.jobs', new \DateTimeImmutable('-10 minutes'))['stale']);
    }

    public function test_no_as_of_is_stale(): void
    {
        $this->assertTrue($this->response('market.tape', null)['stale']);
    }
}
