<?php

declare(strict_types=1);

namespace App\Domain\Analytics\Agents;

use App\Domain\AI\AiProviderException;
use App\Domain\AI\DataClassification;
use App\Domain\AI\TaskRouter;
use JsonException;

/**
 * One bounded agent step: fact sheet in -> schema-checked, number-grounded interpretation out.
 *
 * "Continuous AI agents" in MEME OS are NOT long-lived processes with tools and free rein. A
 * continuous agent is a paced loop of these short steps, each one planned by RunPlanner (budget,
 * kill switch, circuit breaker) and recorded in the run ledger (ADR-0011). An agent:
 *   - sees only the fact sheet built for it by deterministic code (never raw DB / secrets / keys);
 *   - returns text about those facts; it cannot call tools, write to the DB or publish to the bus;
 *   - can produce an `insight` or a `proposal`. A proposal changes nothing until a human approves it.
 *
 * Wired into `RunAnalysisJob` by task AN-021: an `ai_agent` job builds its fact sheet from the database, runs one
 * step here, and the result becomes an `insights` row (or a `rejected` run when the quality gate refuses it).
 */
final class AgentRunner
{
    private const SEVERITIES = ['info', 'warn', 'bad'];

    public function __construct(private readonly TaskRouter $router)
    {
    }

    /**
     * @param array<string,mixed> $job   catalog entry with executor = ai_agent
     * @param array<string,mixed> $facts {"<fact id>": scalar|array} computed by code, already classified
     * @return array{status:'ok',insight:array<string,mixed>,model_ref:string}|array{status:'rejected',reason:string}
     *
     * @throws AiProviderException when every route candidate failed - the caller records a failed run; nothing else breaks
     */
    public function step(array $job, string $role, array $facts): array
    {
        $system = $role . "\n"
            . "You are given a FACT SHEET as JSON. Rules:\n"
            . "1. Use only these facts. Do not compute, estimate, round or invent any number: every number you write must appear verbatim in the fact sheet.\n"
            . "2. If the facts are insufficient, say so. Unknown stays unknown.\n"
            . "3. You explain; you never declare something safe, never accuse, never recommend a live trade.\n"
            . 'Answer with one JSON object: {"title": string (max 200), "body": string, "severity": "info"|"warn"|"bad", "cited_fact_ids": [string, ...]}';

        $response = $this->router->run(
            $job['ai_task_key'],
            [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => json_encode(['facts' => $facts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)],
            ],
            DataClassification::from($job['input_classification']),
        );

        try {
            $out = json_decode($response->content, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return ['status' => 'rejected', 'reason' => 'not_json'];
        }
        if (! is_array($out) || ! is_string($out['title'] ?? null) || ! is_string($out['body'] ?? null)
            || ! in_array($out['severity'] ?? null, self::SEVERITIES, true) || ! is_array($out['cited_fact_ids'] ?? null)) {
            return ['status' => 'rejected', 'reason' => 'schema'];
        }
        if ($out['cited_fact_ids'] === [] || array_diff($out['cited_fact_ids'], array_map('strval', array_keys($facts))) !== []) {
            return ['status' => 'rejected', 'reason' => 'unknown_or_missing_citation'];
        }
        $ungrounded = NumericGrounding::ungrounded($out['title'] . "\n" . $out['body'], $facts);
        if ($ungrounded !== []) {
            return ['status' => 'rejected', 'reason' => 'ungrounded_number:' . implode(',', array_slice($ungrounded, 0, 5))];
        }

        return [
            'status' => 'ok',
            'insight' => [
                'kind' => 'ai_interpretation',
                'output' => $job['output'],
                'severity' => $out['severity'],
                'title' => mb_substr($out['title'], 0, 200),
                'body' => $out['body'],
                'facts' => array_intersect_key($facts, array_flip($out['cited_fact_ids'])),
            ],
            // AN-021: the reference names the candidate that actually answered, so a fallback cannot hide behind the
            // primary's name. The landing rule for insights is built on this string (`provider/model`).
            'model_ref' => $response->providerKey . '/' . $response->modelId,
        ];
    }
}
