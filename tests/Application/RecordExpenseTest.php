<?php

namespace App\Tests\Application;

use App\Application\Command\RecordExpense;
use App\Application\Command\RecordExpenseHandler;
use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Domain\Category;
use App\Domain\Refusal\InvalidAmount;
use App\Domain\Refusal\Refusal;
use App\Tests\Support\Memory\FixedClock;
use App\Tests\Support\Memory\InMemoryExpenses;
use App\Tests\Support\Memory\RecordedMonths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecordExpenseTest extends TestCase
{
    private InMemoryExpenses $expenses;
    private RecordedMonths $months;

    protected function setUp(): void
    {
        $this->expenses = new InMemoryExpenses();
        $this->months = new RecordedMonths();
    }

    public function testRecordingSavesTheExpense(): void
    {
        $this->record(self::command());

        $expense = $this->expenses->getForChange('id-1');
        self::assertNotNull($expense);
        self::assertSame(1250, $expense->amount->cents);
        self::assertSame('2027-03-12', $expense->day->format('Y-m-d'));
        self::assertSame(Category::Groceries, $expense->category);
        self::assertSame('Pain', $expense->label);
        self::assertSame(1, $expense->version);
    }

    public function testRecordingAnnouncesItsMonth(): void
    {
        $this->record(self::command());

        self::assertSame([['2027-03']], $this->months->announcements);
    }

    public function testTodayIsTheDayInParis(): void
    {
        // À 23 h 30 UTC le 31 mars, Paris est déjà le 1er avril.
        $this->record(self::command(day: '2027-04-01'), '2027-03-31 23:30');

        self::assertNotNull($this->expenses->getForChange('id-1'));
    }

    /**
     * @return iterable<string, array{RecordExpense, class-string<Refusal>}>
     */
    public static function refusedCommands(): iterable
    {
        yield 'règle métier' => [self::command(id: 'id-2', cents: 0), InvalidAmount::class];
        yield 'identifiant déjà pris' => [self::command(cents: 9900), ExpenseAlreadyRecorded::class];
    }

    /**
     * @param class-string<Refusal> $refusal
     */
    #[DataProvider('refusedCommands')]
    public function testARefusalSavesAndAnnouncesNothing(RecordExpense $command, string $refusal): void
    {
        $this->record(self::command());
        $before = $this->expenses->getForChange('id-1');

        try {
            $this->record($command);
            self::fail('La saisie devait être refusée.');
        } catch (Refusal $e) {
            self::assertInstanceOf($refusal, $e);
        }

        self::assertEquals($before, $this->expenses->getForChange('id-1'));
        self::assertNull($this->expenses->getForChange('id-2'));
        self::assertSame([['2027-03']], $this->months->announcements);
    }

    private function record(RecordExpense $command, string $now = '2027-05-10 12:00'): void
    {
        (new RecordExpenseHandler($this->expenses, $this->months, FixedClock::at($now)))($command);
    }

    private static function command(string $id = 'id-1', int $cents = 1250, string $day = '2027-03-12'): RecordExpense
    {
        return new RecordExpense($id, $cents, new \DateTimeImmutable($day, new \DateTimeZone('UTC')), Category::Groceries, 'Pain');
    }
}
