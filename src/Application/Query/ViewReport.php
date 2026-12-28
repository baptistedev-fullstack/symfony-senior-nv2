<?php

namespace App\Application\Query;

use App\Domain\Month;

/**
 * @implements Query<MonthReport>
 */
final readonly class ViewReport implements Query
{
    public function __construct(public Month $month)
    {
    }
}
