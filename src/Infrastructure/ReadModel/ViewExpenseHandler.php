<?php

namespace App\Infrastructure\ReadModel;

use App\Application\Query\ExpenseLine;
use App\Application\Query\QueryHandler;
use App\Application\Query\ViewExpense;
use Doctrine\DBAL\Connection;

final readonly class ViewExpenseHandler implements QueryHandler
{
    public function __construct(private Connection $connection)
    {
    }

    public function __invoke(ViewExpense $query): ?ExpenseLine
    {
        $row = $this->connection->fetchAssociative('SELECT '.ExpenseRow::COLUMNS.' FROM expense WHERE id = ?', [$query->id]);

        return false === $row ? null : ExpenseRow::toLine($row);
    }
}
