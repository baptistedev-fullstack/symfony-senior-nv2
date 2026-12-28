<?php

namespace App\Infrastructure\ReadModel;

use App\Application\Query\MonthReport;
use App\Application\Query\QueryHandler;
use App\Application\Query\ReportState;
use App\Application\Query\ViewReport;
use Doctrine\DBAL\Connection;

final readonly class ViewReportHandler implements QueryHandler
{
    public function __construct(private Connection $connection)
    {
    }

    public function __invoke(ViewReport $query): MonthReport
    {
        // Les deux mois en une seule lecture : deux lectures pourraient montrer deux états de la base.
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT m.month = CAST(:month AS date) AS asked, m.revision AS wanted, r.revision AS have, r.computed_at, l.category, l.cents
            FROM expense_month m
            LEFT JOIN report r ON r.month = m.month
            LEFT JOIN report_line l ON l.month = r.month
            WHERE m.month IN (CAST(:month AS date), CAST(CAST(:month AS date) - INTERVAL '1 month' AS date))
            SQL, ['month' => $query->month->firstDay()->format('Y-m-d')]);

        $asked = array_values(array_filter($rows, static fn (array $row): bool => $row['asked']));
        $previous = array_values(array_filter($rows, static fn (array $row): bool => !$row['asked']));
        $computedAt = $asked[0]['computed_at'] ?? null;

        return new MonthReport(
            $query->month,
            self::state($asked),
            self::state($previous),
            null === $computedAt ? null : new \DateTimeImmutable($computedAt)->setTimezone(new \DateTimeZone('UTC')),
            self::cents($asked),
            self::cents($previous),
        );
    }

    /**
     * @param list<array<string, mixed>> $rows celles d'un mois : toutes portent les mêmes révisions
     */
    private static function state(array $rows): ReportState
    {
        return ReportState::from($rows[0]['wanted'] ?? null, $rows[0]['have'] ?? null);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, int>
     */
    private static function cents(array $rows): array
    {
        $cents = [];
        foreach ($rows as $row) {
            // Un rapport à zéro, ou absent, donne une seule ligne, sans catégorie.
            if (null !== $row['category']) {
                $cents[$row['category']] = $row['cents'];
            }
        }

        return $cents;
    }
}
