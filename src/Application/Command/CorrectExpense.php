<?php

namespace App\Application\Command;

use App\Domain\Category;

final readonly class CorrectExpense implements Command
{
    /**
     * @param int $version celle que la personne avait sous les yeux
     */
    public function __construct(
        public string $id,
        public int $version,
        public int $cents,
        public \DateTimeImmutable $day,
        public Category $category,
        public string $label,
    ) {
    }
}
