<?php

declare(strict_types=1);


namespace Tests\Unit\AI;

use App\Domain\AI\AiErrorKind;
use App\Domain\AI\AiProviderException;
use App\Domain\AI\Contracts\AdapterFactory;
use App\Domain\AI\Contracts\AiProviderAdapter;
use App\Domain\AI\Contracts\RouteRepository;
use App\Domain\AI\Contracts\UsageRecorder;
use App\Domain\AI\DataClassification;
use App\Domain\AI\Dto\AiRequest;
use App\Domain\AI\Dto\AiResponse;
use App\Domain\AI\Dto\ResolvedRoute;
use App\Domain\AI\Dto\RouteCandidate;
use App\Domain\AI\TaskRouter;
use PHPUnit\Framework\TestCase;

final class TaskRouterTest extends TestCase
{
    /** @var \ArrayObject<int,string> */
    private \ArrayObject $log;

    protected function setUp(): void
    {
        $this->log = new \ArrayObject();
    }

    /** @param array<string,AiErrorKind|null> $behaviour providerKey => error to throw (null = success) */
    private function router(array $behaviour, DataClassification $primaryMax = DataClassification::Internal): TaskRouter
    {
        $routes = new class($primaryMax) implements RouteRepository {
            public function __construct(private DataClassification $primaryMax)
            {
            }

            public function find(string $taskKey): ?ResolvedRoute
            {
                return $taskKey !== 'wallet.research' ? null : new ResolvedRoute($taskKey, [
                    new RouteCandidate('primary', 'model-a', $this->primaryMax),
                    new RouteCandidate('backup', 'model-b', DataClassification::Internal),
                ], 45_000, 1_000, true);
            }
        };

        $adapters = new class($behaviour) implements AdapterFactory {
            /** @param array<string,AiErrorKind|null> $behaviour */
            public function __construct(private array $behaviour)
            {
            }

            public function forProvider(string $providerKey): AiProviderAdapter
            {
                $error = $this->behaviour[$providerKey] ?? null;

                return new class($providerKey, $error) implements AiProviderAdapter {
                    public function __construct(private string $key, private ?AiErrorKind $error)
                    {
                    }

                    public function listModels(): array
                    {
                        return [];
                    }

                    public function chat(AiRequest $request): AiResponse
                    {
                        if ($this->error !== null) {
                            throw new AiProviderException($this->error, $this->key);
                        }

                        return new AiResponse($this->key, $request->modelId, '{"ok":true}', 10, 5, 7);
                    }
                };
            }
        };

        $usage = new class($this->log) implements UsageRecorder {
            /** @param \ArrayObject<int,string> $log */
            public function __construct(private \ArrayObject $log)
            {
            }

            public function record(string $taskKey, string $providerKey, string $modelId, string $status, ?string $errorKind, bool $fallbackUsed, ?int $latencyMs, ?int $tokensIn, ?int $tokensOut): void
            {
                $this->log->append($providerKey . ':' . $status . ($errorKind !== null ? ':' . $errorKind : ''));
            }
        };

        return new TaskRouter($routes, $adapters, $usage);
    }

    public function test_primary_success(): void
    {
        $r = $this->router([])->run('wallet.research', [['role' => 'user', 'content' => 'hi']], DataClassification::Internal);
        $this->assertSame('primary', $r->providerKey);
        $this->assertFalse($r->fallbackUsed);
    }

    public function test_rate_limit_falls_back_and_both_attempts_are_recorded(): void
    {
        $r = $this->router(['primary' => AiErrorKind::RateLimited])->run('wallet.research', [], DataClassification::Public);
        $this->assertSame('backup', $r->providerKey);
        $this->assertTrue($r->fallbackUsed);
        $this->assertSame(['primary:error:rate_limited', 'backup:ok'], $this->log->getArrayCopy());
    }

    public function test_classification_policy_skips_a_provider_without_calling_it(): void
    {
        $r = $this->router([], DataClassification::Public)->run('wallet.research', [], DataClassification::Internal);
        $this->assertSame('backup', $r->providerKey);
        $this->assertSame('primary:error:policy_denied', $this->log[0]);
    }

    public function test_secret_data_is_never_sent_anywhere(): void
    {
        $this->expectException(AiProviderException::class);
        $this->router([])->run('wallet.research', [], DataClassification::Secret);
    }

    public function test_unknown_task_and_total_outage_raise_ai_exception_only(): void
    {
        try {
            $this->router([])->run('nope', [], DataClassification::Public);
            $this->fail('expected exception');
        } catch (AiProviderException $e) {
            $this->assertSame(AiErrorKind::NotConfigured, $e->kind);
        }

        $this->expectException(AiProviderException::class);
        $this->router(['primary' => AiErrorKind::Upstream, 'backup' => AiErrorKind::Unavailable])->run('wallet.research', [], DataClassification::Public);
    }
}
