<?php

namespace App\Infrastructure\ReadModel;

use App\Application\Query\ExpenseLine;
use App\Domain\Category;

/**
 * Le passage d'une ligne SQL à une dépense affichée, commun aux deux requêtes qui en lisent.
 */
final class ExpenseRow
{
    public const COLUMNS = 'id, day, category, cents, label, version';

    /**
     * @param array<string, mixed> $row
     */
    public static function toLine(array $row): ExpenseLine
    {
        return new ExpenseLine(
            $row['id'],
            new \DateTimeImmutable($row['day'], new \DateTimeZone('UTC')),
            Category::from($row['category']),
            $row['cents'],
            $row['label'],
            $row['version'],
        );
    }
}
