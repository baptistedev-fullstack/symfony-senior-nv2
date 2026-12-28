<?php

namespace App\Application\Query;

final readonly class YearReport
{
    /**
     * @param list<MonthTotal> $months les douze, de janvier à décembre
     */
    public function __construct(
        public int $year,
        public array $months,
    ) {
    }
}
