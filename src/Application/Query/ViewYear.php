<?php

namespace App\Application\Query;

/**
 * @implements Query<YearReport>
 */
final readonly class ViewYear implements Query
{
    public function __construct(public int $year)
    {
    }
}
