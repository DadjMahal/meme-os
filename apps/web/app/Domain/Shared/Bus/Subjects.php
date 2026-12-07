<?php

declare(strict_types=1);


namespace App\Domain\Shared\Bus;

/** Mirror of contracts/nats/streams.json. Never build subject strings by hand elsewhere. */
final class Subjects
{
    public const SIM_START = 'sim.cmd.v1.start';
    public const SIM_CANCEL = 'sim.cmd.v1.cancel';
    public const SIM_EVENTS_ALL = 'sim.evt.v1.>';
    public const RESEARCH_RESULTS_ALL = 'research.result.v1.>';

    public static function researchTask(string $taskType): string
    {
        return 'research.task.v1.' . $taskType;
    }
}
