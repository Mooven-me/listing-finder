<?php

declare(strict_types=1);

namespace App\Message;

final readonly class RunLeBonCoinCronTasksMessage
{
    public function __construct(
        public bool $forceAll = false,
    ) {
    }
}
