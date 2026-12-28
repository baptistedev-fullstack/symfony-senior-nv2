<?php

namespace App\Tests\Application;

use App\Application\Command\CorrectExpense;
use App\Application\Command\CorrectExpenseHandler;
use App\Application\Refusal\ExpenseNotFound;
use App\Domain\Category;
use App\Domain\Expense;
use App\Domain\Money;
use App\Domain\Refusal\ExpenseChangedMeanwhile;
use App\Domain\Refusal\InvalidAmount;
use App\Domain\Refusal\Refusal;
use App\Tests\Support\Memory\FixedClock;
use App\Tests\Support\Memory\InMemoryExpenses;
use App\Tests\Support\Memory\RecordedMonths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CorrectExpenseTest extends TestCase
{
    private InMemoryExpenses $expenses;
    private RecordedMonths $months;

    protected function setUp(): void
    {
        $this->expenses = new InMemoryExpenses();
        $this->months = new RecordedMonths();
        $this->expenses->add(Expense::restore('id-1', Money::ofCents(1250), self::day('2027-03-12'), Category::Groceries, 'Pain', 1));
    }

    public function testCorrectingSavesTheExpense(): void
    {
        $this->correct(self::command(cents: 9900, day: '2027-03-20'));

        $expense = $this->expenses->getForChange('id-1');
        self::assertNotNull($expense);
        self::assertSame(9900, $expense->amount->cents);
        self::assertSame('2027-03-20', $expense->day->format('Y-m-d'));
        self::assertSame(Category::Leisure, $expense->category);
        self::assertSame('Cinéma', $expense->label);
        self::assertSame(2, $expense->version);
    }

    public function testMovingFromMarchToAprilAnnouncesBothMonths(): void
    {
        $this->correct(self::command(day: '2027-04-02'));

        self::assertSame([['2027-03', '2027-04']], $this->months->announcements);
    }

    public function testCorrectingWithinAMonthAnnouncesItOnce(): void
    {
        $this->correct(self::command(day: '2027-03-20'));

        self::assertSame([['2027-03']], $this->months->announcements);
    }

    public function testACorrectionThatChangesNothingStillAnnouncesTheMonth(): void
    {
        $this->correct(new CorrectExpense('id-1', 1, 1250, self::day('2027-03-12'), Category::Groceries, 'Pain'));

        self::assertSame(2, $this->expenses->getForChange('id-1')?->version);
        self::assertSame([['2027-03']], $this->months->announcements);
    }

    public function testTodayIsTheDayInParis(): void
    {
        // À 23 h 30 UTC le 31 mars, Paris est déjà le 1er avril.
        $this->correct(self::command(day: '2027-04-01'), '2027-03-31 23:30');

        self::assertSame('2027-04-01', $this->expenses->getForChange('id-1')?->day->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{CorrectExpense, class-string<Refusal>}>
     */
    public static function refusedCommands(): iterable
    {
        yield 'règle métier' => [self::command(cents: 0), InvalidAmount::class];
        yield 'ancienne version' => [self::command(version: 0), ExpenseChangedMeanwhile::class];
    }

    /**
     * @param class-string<Refusal> $refusal
     */
    #[DataProvider('refusedCommands')]
    public function testARefusalSavesAndAnnouncesNothing(CorrectExpense $command, string $refusal): void
    {
        $before = $this->expenses->getForChange('id-1');

        try {
            $this->correct($command);
            self::fail('La correction devait être refusée.');
        } catch (Refusal $e) {
            self::assertInstanceOf($refusal, $e);
        }

        self::assertEquals($before, $this->expenses->getForChange('id-1'));
        self::assertSame([], $this->months->announcements);
    }

    public function testAnUnknownExpenseIsNotFound(): void
    {
        try {
            $this->correct(self::command(id: 'id-2'));
            self::fail('La dépense n’existe pas.');
        } catch (ExpenseNotFound) {
        }

        self::assertNull($this->expenses->getForChange('id-2'));
        self::assertSame([], $this->months->announcements);
    }

    private function correct(CorrectExpense $command, string $now = '2027-05-10 12:00'): void
    {
        (new CorrectExpenseHandler($this->expenses, $this->months, FixedClock::at($now)))($command);
    }

    private static function command(string $id = 'id-1', int $version = 1, int $cents = 1250, string $day = '2027-03-12'): CorrectExpense
    {
        return new CorrectExpense($id, $version, $cents, self::day($day), Category::Leisure, 'Cinéma');
    }

    private static function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
    }
}
