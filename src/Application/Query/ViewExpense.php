<?php

namespace App\Application\Query;

/**
 * @implements Query<ExpenseLine|null>
 */
final readonly class ViewExpense implements Query
{
    public function __construct(public string $id)
    {
    }
}
