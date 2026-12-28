<?php

namespace App\Tests\Infrastructure;

use App\Application\Query\ExpenseLine;
use App\Application\Query\ListExpenses;
use App\Application\Query\MonthTotal;
use App\Application\Query\ReportState;
use App\Application\Query\ViewExpense;
use App\Application\Query\ViewYear;
use App\Domain\Category;
use App\Domain\Month;
use App\Tests\Support\DrainsQueue;
use App\Tests\Support\ExpenseActions;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class QueriesTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use DrainsQueue;
    use ExpenseActions;

    protected function setUp(): void
    {
        self::mockTime('2027-05-10 12:00');
    }

    /**
     * Sans worker : la liste lit les dépenses elles-mêmes.
     */
    public function testTheListShowsTheLatestDaysFirst(): void
    {
        $first = self::record('2027-03-12', 1250, Category::Groceries, 'Pain');
        $second = self::record('2027-03-12', 300);
        $last = self::record('2027-03-31', 750);
        self::record('2027-02-28', 111);
        self::record('2027-04-01', 222);

        $lines = self::queries()->ask(new ListExpenses(Month::fromString('2027-03')));

        self::assertSame([$last, $first, $second], array_column($lines, 'id'));
        self::assertEquals(new ExpenseLine($first, self::day('2027-03-12'), Category::Groceries, 1250, 'Pain', 1), $lines[1]);
    }

    public function testOneExpenseIsReadWithItsVersion(): void
    {
        $id = self::record('2027-03-12', 1250);
        self::correct($id, 1, '2027-03-13', 1300, Category::Leisure);

        self::assertEquals(
            new ExpenseLine($id, self::day('2027-03-13'), Category::Leisure, 1300, 'Achat', 2),
            self::queries()->ask(new ViewExpense($id)),
        );
        self::assertNull(self::queries()->ask(new ViewExpense('01943f2e-7c00-7000-8000-000000000001')));
    }

    public function testTheChangeSpansTheTurnOfTheYear(): void
    {
        self::record('2026-12-31', 1000);
        self::record('2027-01-01', 1500, Category::Transport);
        self::drain();

        $january = self::report('2027-01');

        self::assertSame(ReportState::UpToDate, $january->previousState);
        self::assertSame(-1000, $january->changeCents(Category::Groceries));
        self::assertSame(1500, $january->changeCents(Category::Transport));
        self::assertSame(500, $january->totalChangeCents());
    }

    /**
     * Deux lectures pourraient montrer deux états de la base : un écart entre deux moments différents.
     */
    public function testAReportIsReadInOneQuery(): void
    {
        self::record('2027-02-10', 700);
        self::record('2027-03-10', 900);
        self::drain();
        $queries = self::getContainer()->get('doctrine.debug_data_holder');
        $queries->reset();

        self::report('2027-03');

        $reads = array_filter(
            array_column($queries->getData()['default'] ?? [], 'sql'),
            static fn (string $sql): bool => str_starts_with(ltrim($sql), 'SELECT'),
        );
        self::assertCount(1, $reads);
    }

    public function testAnUnusedMonthIsEmpty(): void
    {
        $report = self::report('2027-03');

        self::assertSame('2027-03', $report->month->value);
        self::assertSame([ReportState::Unused, ReportState::Unused], [$report->state, $report->previousState]);
        self::assertNull($report->computedAt);
        self::assertSame(0, $report->totalCents());
        // Le premier mois accepté n'a pas de précédent, mais se lit.
        self::assertSame(ReportState::Unused, self::report('0001-01')->state);
    }

    public function testTheYearHasTwelveMonths(): void
    {
        self::record('2026-12-31', 111);
        self::record('2027-01-10', 1000);
        self::record('2027-01-11', 500, Category::Transport);
        self::record('2027-02-10', 700);
        self::drain();
        self::record('2027-02-11', 50);
        self::record('2027-03-10', 900);

        $year = self::queries()->ask(new ViewYear(2027));

        self::assertSame(2027, $year->year);
        self::assertSame(
            ['2027-01', '2027-02', '2027-03', '2027-04', '2027-05', '2027-06', '2027-07', '2027-08', '2027-09', '2027-10', '2027-11', '2027-12'],
            array_map(static fn (MonthTotal $total): string => $total->month->value, $year->months),
        );
        self::assertSame([1500, 700, 0, 0], \array_slice(array_column($year->months, 'cents'), 0, 4));
        self::assertSame(
            [ReportState::UpToDate, ReportState::Late, ReportState::Pending, ReportState::Unused],
            \array_slice(array_column($year->months, 'state'), 0, 4),
        );
    }
}
