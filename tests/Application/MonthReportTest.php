<?php

namespace App\Tests\Application;

use App\Application\Query\MonthReport;
use App\Application\Query\ReportState;
use App\Domain\Category;
use App\Domain\Month;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MonthReportTest extends TestCase
{
    /**
     * @return iterable<string, array{?int, ?int, ReportState}>
     */
    public static function revisions(): iterable
    {
        yield 'mois jamais utilisé' => [null, null, ReportState::Unused];
        yield 'aucun rapport' => [1, null, ReportState::Pending];
        yield 'rapport plus ancien' => [3, 2, ReportState::Late];
        yield 'même révision' => [3, 3, ReportState::UpToDate];
    }

    #[DataProvider('revisions')]
    public function testTheStateComparesTheTwoRevisions(?int $wanted, ?int $have, ReportState $expected): void
    {
        self::assertSame($expected, ReportState::from($wanted, $have));
    }

    /**
     * @return iterable<string, array{ReportState, ?int, bool}>
     */
    public static function previousStates(): iterable
    {
        yield 'jamais utilisé' => [ReportState::Unused, null, false];
        yield 'en préparation' => [ReportState::Pending, null, true];
        yield 'en retard' => [ReportState::Late, 500, true];
        yield 'à jour' => [ReportState::UpToDate, 500, false];
    }

    #[DataProvider('previousStates')]
    public function testNoChangeIsShownWithoutAPreviousReport(ReportState $previous, ?int $change, bool $late): void
    {
        $report = self::report(ReportState::UpToDate, $previous, ['courses' => 2000], ['courses' => 1500]);

        self::assertSame($change, $report->changeCents(Category::Groceries));
        self::assertSame($change, $report->totalChangeCents());
        self::assertSame($late, $report->isLate());
    }

    /**
     * @return iterable<string, array{ReportState, bool}>
     */
    public static function currentStates(): iterable
    {
        yield 'jamais utilisé' => [ReportState::Unused, false];
        yield 'en préparation' => [ReportState::Pending, true];
        yield 'en retard' => [ReportState::Late, true];
        yield 'à jour' => [ReportState::UpToDate, false];
    }

    #[DataProvider('currentStates')]
    public function testAMonthNotFullyCountedIsLate(ReportState $current, bool $late): void
    {
        self::assertSame($late, self::report($current, ReportState::UpToDate)->isLate());
    }

    /**
     * Ses totaux ne sont pas encore connus : « -15,00 € » serait faux.
     */
    public function testAPendingMonthHasNoChange(): void
    {
        $report = self::report(ReportState::Pending, ReportState::UpToDate, [], ['courses' => 1500]);

        self::assertNull($report->changeCents(Category::Groceries));
        self::assertNull($report->totalChangeCents());
    }

    public function testCategoriesAreComparedOneByOne(): void
    {
        $report = self::report(
            ReportState::UpToDate,
            ReportState::UpToDate,
            ['courses' => 2000, 'transport' => 3000],
            ['courses' => 2500, 'sante' => 700],
        );

        self::assertSame(2000, $report->cents(Category::Groceries));
        self::assertSame(3000, $report->cents(Category::Transport));
        self::assertSame(0, $report->cents(Category::Health));
        self::assertSame(5000, $report->totalCents());

        self::assertSame(-500, $report->changeCents(Category::Groceries));
        self::assertSame(3000, $report->changeCents(Category::Transport));
        self::assertSame(-700, $report->changeCents(Category::Health));
        self::assertSame(0, $report->changeCents(Category::Leisure));
        self::assertSame(1800, $report->totalChangeCents());
    }

    /**
     * @param array<string, int> $cents
     * @param array<string, int> $previousCents
     */
    private static function report(ReportState $state, ReportState $previousState, array $cents = [], array $previousCents = []): MonthReport
    {
        return new MonthReport(Month::fromString('2027-03'), $state, $previousState, null, $cents, $previousCents);
    }
}
