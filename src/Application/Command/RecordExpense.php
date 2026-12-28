<?php

namespace App\Application\Command;

use App\Domain\Category;

final readonly class RecordExpense implements Command
{
    /**
     * @param string $id UUID v7 créé par l'appelant, qui retrouve ainsi sa dépense sans réponse
     */
    public function __construct(
        public string $id,
        public int $cents,
        public \DateTimeImmutable $day,
        public Category $category,
        public string $label,
    ) {
    }
}
