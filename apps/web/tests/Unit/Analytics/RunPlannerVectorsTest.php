<?php

declare(strict_types=1);

namespace Tests\Unit\Analytics;

use App\Domain\Analytics\RunPlanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** RunPlanner must agree with the Python reference on the shared vectors (pure PHPUnit, no DB). */
final class RunPlannerVectorsTest extends TestCase
{
    /** @return iterable<string,array{array<string,mixed>}> */
    public static function vectors(): iterable
    {
        $root = getenv('MEMEOS_CONTRACTS_PATH') ?: dirname(__DIR__, 5) . '/contracts';
        $doc = json_decode((string) file_get_contents($root . '/fixtures/analytics_planner_vectors.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($doc['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }

    /** @param array<string,mixed> $case */
    #[DataProvider('vectors')]
    public function test_matches_reference(array $case): void
    {
        $actual = RunPlanner::plan($case['job'], $case['state'], $case['ctx'], $case['cause']);
        $expected = $case['expected'];
        ksort($actual);
        ksort($expected);

        self::assertSame($expected, $actual);
    }

    public function test_vector_file_is_not_empty(): void
    {
        self::assertGreaterThanOrEqual(30, iterator_count(self::vectors()));
    }
}
