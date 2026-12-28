<?php

namespace App\Infrastructure\ReadModel;

use App\Application\Query\MonthTotal;
use App\Application\Query\QueryHandler;
use App\Application\Query\ReportState;
use App\Application\Query\ViewYear;
use App\Application\Query\YearReport;
use App\Domain\Month;
use Doctrine\DBAL\Connection;

final readonly class ViewYearHandler implements QueryHandler
{
    public function __construct(private Connection $connection)
    {
    }

    public function __invoke(ViewYear $query): YearReport
    {
        $months = array_map(
            static fn (int $number): Month => Month::fromString(\sprintf('%04d-%02d', $query->year, $number)),
            range(1, 12),
        );
        $rows = $this->connection->fetchAllAssociativeIndexed(<<<'SQL'
            SELECT to_char(m.month, 'YYYY-MM'), m.revision AS wanted, r.revision AS have, CAST(COALESCE(SUM(l.cents), 0) AS bigint) AS cents
            FROM expense_month m
            LEFT JOIN report r ON r.month = m.month
            LEFT JOIN report_line l ON l.month = r.month
            WHERE m.month BETWEEN ? AND ?
            GROUP BY m.month, r.month
            SQL, [$months[0]->firstDay()->format('Y-m-d'), $months[11]->firstDay()->format('Y-m-d')]);

        return new YearReport($query->year, array_map(static function (Month $month) use ($rows): MonthTotal {
            $row = $rows[$month->value] ?? null;

            return new MonthTotal($month, ReportState::from($row['wanted'] ?? null, $row['have'] ?? null), $row['cents'] ?? 0);
        }, $months));
    }
}
