<?php

namespace App\Tests\Infrastructure;

use App\Application\Query\ViewReport;
use App\Application\Query\ViewYear;
use App\Domain\Category;
use App\Domain\Month;
use App\Infrastructure\ReadModel\ViewReportHandler;
use App\Infrastructure\ReadModel\ViewYearHandler;
use App\Tests\Support\DrainsQueue;
use App\Tests\Support\ExpenseActions;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * tests/mesure/mesure.sql compare ce que lisent les pages à un GROUP BY. Le tableau publié ne vaut que si les requêtes
 * mesurées sont celles des pages, et si les deux colonnes donnent les mêmes totaux.
 */
final class MeasuredQueriesTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use DrainsQueue;
    use ExpenseActions;

    public function testTheMeasuredProjectionsAreTheQueriesOfThePages(): void
    {
        $sent = [];
        $connection = $this->createStub(Connection::class);
        $spy = static function (string $sql, array $parameters) use (&$sent): array {
            foreach ($parameters as $name => $value) {
                $sql = \is_int($name)
                    ? (string) preg_replace('/\?/', "'$value'", $sql, 1)
                    : str_replace(":$name", "'$value'", $sql);
            }
            $sent[] = self::oneLine($sql);

            return [];
        };
        $connection->method('fetchAllAssociative')->willReturnCallback($spy);
        $connection->method('fetchAllAssociativeIndexed')->willReturnCallback($spy);

        new ViewReportHandler($connection)(new ViewReport(Month::fromString('2024-03')));
        new ViewYearHandler($connection)(new ViewYear(2024));

        self::assertSame([self::measured('mois, projection'), self::measured('année, projection')], $sent);
    }

    public function testBothColumnsGiveTheSameTotals(): void
    {
        self::mockTime('2027-05-10 12:00');
        foreach (['2023-12-31', '2024-01-01', '2024-01-31', '2024-02-01', '2024-02-29', '2024-03-01', '2024-03-31', '2024-04-01', '2024-12-31', '2025-01-01'] as $index => $day) {
            self::record($day, 2 ** $index);
            self::record($day, 2 ** $index * 5000, Category::Housing);
        }
        self::drain();
        $connection = self::getContainer()->get(Connection::class);

        $totals = static function (string $name, string $key) use ($connection): array {
            $sums = [];
            foreach ($connection->fetchAllAssociative("SELECT ($key) AS key, cents FROM (".self::measured($name).') AS measured') as $row) {
                $sums[$row['key']] = (int) $row['cents'];
            }
            ksort($sums);

            return $sums;
        };

        $month = $totals('mois, projection', "asked || ' ' || category");
        self::assertCount(4, $month, 'Deux mois, deux catégories.');
        self::assertSame($month, $totals('mois, GROUP BY', "asked || ' ' || category"));

        $year = $totals('année, projection', 'to_char');
        self::assertCount(5, $year, 'Les mois utilisés de 2024.');
        self::assertSame($year, $totals('année, GROUP BY', 'to_char'));
    }

    private static function measured(string $name): string
    {
        $file = (string) file_get_contents(__DIR__.'/../mesure/mesure.sql');
        if (1 !== preg_match('/CALL mesurer\(\''.preg_quote($name, '/').'\', \$\$(.+?)\$\$\)/s', $file, $found)) {
            self::fail("La mesure « $name » est introuvable.");
        }

        return self::oneLine($found[1]);
    }

    private static function oneLine(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
