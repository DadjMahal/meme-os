<?php

declare(strict_types=1);


namespace App\Domain\Risk;

/** UI must always badge which one the user is looking at (spec 18.3). */
enum Environment: string
{
    case Paper = 'paper';
    case Shadow = 'shadow';
    case Live = 'live';
}
