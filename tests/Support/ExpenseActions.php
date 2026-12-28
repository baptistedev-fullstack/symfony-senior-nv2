<?php

namespace App\Tests\Support;

use App\Application\Command\CorrectExpense;
use App\Application\Command\RecordExpense;
use App\Application\Command\RemoveExpense;
use App\Application\Query\MonthReport;
use App\Application\Query\ViewReport;
use App\Domain\Category;
use App\Domain\Month;
use App\Infrastructure\Messaging\Queries;
use Symfony\Component\Uid\Uuid;

/**
 * Pour un KernelTestCase : ce que fait une personne, par les vrais bus.
 */
trait ExpenseActions
{
    private static function record(string $day, int $cents, Category $category = Category::Groceries, string $label = 'Achat'): string
    {
        $id = Uuid::v7()->toString();
        self::getContainer()->get('command.bus')->dispatch(new RecordExpense($id, $cents, self::day($day), $category, $label));

        return $id;
    }

    private static function correct(string $id, int $version, string $day, int $cents, Category $category = Category::Groceries): void
    {
        self::getContainer()->get('command.bus')->dispatch(new CorrectExpense($id, $version, $cents, self::day($day), $category, 'Achat'));
    }

    private static function remove(string $id, int $version): void
    {
        self::getContainer()->get('command.bus')->dispatch(new RemoveExpense($id, $version));
    }

    private static function report(string $month): MonthReport
    {
        return self::queries()->ask(new ViewReport(Month::fromString($month)));
    }

    private static function queries(): Queries
    {
        return new Queries(self::getContainer()->get('query.bus'));
    }

    private static function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
    }
}
