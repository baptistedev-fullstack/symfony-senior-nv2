<?php

namespace App\Application\Query;

use App\Domain\Category;

/**
 * Une dépense telle qu'on l'affiche.
 */
final readonly class ExpenseLine
{
    /**
     * @param int $version à renvoyer avec une correction ou une suppression
     */
    public function __construct(
        public string $id,
        public \DateTimeImmutable $day,
        public Category $category,
        public int $cents,
        public string $label,
        public int $version,
    ) {
    }
}
