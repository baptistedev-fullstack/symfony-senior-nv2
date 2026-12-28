<?php

namespace App\Infrastructure\ReadModel;

use App\Application\Query\ExpenseLine;
use App\Application\Query\ListExpenses;
use App\Application\Query\QueryHandler;
use Doctrine\DBAL\Connection;

/**
 * Lit les dépenses elles-mêmes, pas une projection : la personne voit sa saisie tout de suite.
 */
final readonly class ListExpensesHandler implements QueryHandler
{
    public function __construct(private Connection $connection)
    {
    }

    /**
     * @return list<ExpenseLine>
     */
    public function __invoke(ListExpenses $query): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.ExpenseRow::COLUMNS.' FROM expense WHERE day >= ? AND day < ? ORDER BY day DESC, id',
            [$query->month->firstDay()->format('Y-m-d'), $query->month->next()->firstDay()->format('Y-m-d')],
        );

        return array_map(ExpenseRow::toLine(...), $rows);
    }
}
