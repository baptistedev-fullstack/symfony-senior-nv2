<?php

namespace App\Application\Command;

final readonly class RemoveExpense implements Command
{
    /**
     * @param int $version celle que la personne avait sous les yeux
     */
    public function __construct(
        public string $id,
        public int $version,
    ) {
    }
}
