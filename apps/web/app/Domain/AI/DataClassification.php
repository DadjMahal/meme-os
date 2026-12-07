<?php

declare(strict_types=1);


namespace App\Domain\AI;

/** Spec 11.3. A provider may only receive data at or below its own max class; `Secret` is never sendable. */
enum DataClassification: string
{
    case Public = 'public';
    case Internal = 'internal';
    case Confidential = 'confidential';
    case Secret = 'secret';

    private function rank(): int
    {
        return match ($this) {
            self::Public => 0,
            self::Internal => 1,
            self::Confidential => 2,
            self::Secret => 3,
        };
    }

    /** $this = provider's max class; $input = class of the data about to be sent. */
    public function allows(self $input): bool
    {
        return $input !== self::Secret && $input->rank() <= $this->rank();
    }
}
