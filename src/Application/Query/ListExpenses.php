<?php

namespace App\Application\Query;

use App\Domain\Month;

/**
 * Les dépenses d'un mois, les jours les plus récents d'abord.
 *
 * @implements Query<list<ExpenseLine>>
 */
final readonly class ListExpenses implements Query
{
    public function __construct(public Month $month)
    {
    }
}
