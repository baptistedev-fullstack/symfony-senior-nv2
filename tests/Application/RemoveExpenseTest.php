<?php

namespace App\Tests\Application;

use App\Application\Command\RemoveExpense;
use App\Application\Command\RemoveExpenseHandler;
use App\Application\Refusal\ExpenseNotFound;
use App\Domain\Category;
use App\Domain\Expense;
use App\Domain\Money;
use App\Domain\Refusal\ExpenseChangedMeanwhile;
use App\Tests\Support\Memory\InMemoryExpenses;
use App\Tests\Support\Memory\RecordedMonths;
use PHPUnit\Framework\TestCase;

final class RemoveExpenseTest extends TestCase
{
    private InMemoryExpenses $expenses;
    private RecordedMonths $months;

    protected function setUp(): void
    {
        $this->expenses = new InMemoryExpenses();
        $this->months = new RecordedMonths();
        $day = new \DateTimeImmutable('2027-03-12', new \DateTimeZone('UTC'));
        $this->expenses->add(Expense::restore('id-1', Money::ofCents(1250), $day, Category::Groceries, 'Pain', 2));
    }

    public function testRemovingAnnouncesTheMonth(): void
    {
        $this->remove(new RemoveExpense('id-1', 2));

        self::assertNull($this->expenses->getForChange('id-1'));
        self::assertSame([['2027-03']], $this->months->announcements);
    }

    public function testRemovingWithAnOldVersionIsRefused(): void
    {
        try {
            $this->remove(new RemoveExpense('id-1', 1));
            self::fail('La suppression devait être refusée.');
        } catch (ExpenseChangedMeanwhile) {
        }

        self::assertNotNull($this->expenses->getForChange('id-1'));
        self::assertSame([], $this->months->announcements);
    }

    public function testAnUnknownExpenseIsNotFound(): void
    {
        try {
            $this->remove(new RemoveExpense('id-2', 1));
            self::fail('La dépense n’existe pas.');
        } catch (ExpenseNotFound) {
        }

        self::assertSame([], $this->months->announcements);
    }

    private function remove(RemoveExpense $command): void
    {
        (new RemoveExpenseHandler($this->expenses, $this->months))($command);
    }
}
