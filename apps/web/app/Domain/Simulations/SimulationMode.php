<?php

declare(strict_types=1);


namespace App\Domain\Simulations;

enum SimulationMode: string
{
    case HistoricalReplay = 'historical_replay';
    case LivePaper = 'live_paper';
    case MirrorCopy = 'mirror_copy';
}
