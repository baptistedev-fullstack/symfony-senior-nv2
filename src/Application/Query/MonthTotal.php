<?php

namespace App\Application\Query;

use App\Domain\Month;

final readonly class MonthTotal
{
    public function __construct(
        public Month $month,
        public ReportState $state,
        public int $cents,
    ) {
    }
}
