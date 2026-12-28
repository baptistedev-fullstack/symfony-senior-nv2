<?php

namespace App\Tests\Contract;

use App\Application\Port\Expenses;
use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Domain\Category;
use App\Domain\Expense;
use App\Domain\Money;

/**
 * Ce que tout adaptateur de Expenses doit faire. Il part sans aucune dépense.
 *
 * getForChange() s'appelle dans une transaction : un adaptateur qui en a besoin l'ouvre autour du test.
 */
trait ExpensesContract
{
    private const ID = '01943f2e-7c00-7000-8000-000000000001';

    abstract private function expenses(): Expenses;

    public function testAnExpenseComesBackIdentical(): void
    {
        $expenses = $this->expenses();
        $expense = self::expense('Crème brûlée à la « Fête »');
        $expenses->add($expense);

        self::assertEquals($expense, $expenses->getForChange(self::ID));
    }

    public function testAnUnknownIdGivesNothing(): void
    {
        self::assertNull($this->expenses()->getForChange(self::ID));
    }

    public function testTheSameIdIsRefusedTwice(): void
    {
        $expenses = $this->expenses();
        $first = self::expense('Pain');
        $expenses->add($first);

        try {
            $expenses->add(self::expense('Brioche'));
            self::fail('L’identifiant était déjà pris.');
        } catch (ExpenseAlreadyRecorded) {
        }

        self::assertEquals($first, $expenses->getForChange(self::ID));
    }

    public function testACorrectionIsKept(): void
    {
        $expenses = $this->expenses();
        $expenses->add(self::expense('Pain'));
        $expense = $expenses->getForChange(self::ID);
        self::assertNotNull($expense);

        self::correct($expense);
        $expenses->save($expense);

        self::assertEquals($expense, $expenses->getForChange(self::ID));
    }

    public function testACorrectionThatChangesNothingStillRaisesTheVersion(): void
    {
        $expenses = $this->expenses();
        $expenses->add(self::expense('Pain'));
        $expense = $expenses->getForChange(self::ID);
        self::assertNotNull($expense);

        $expense->correct(1, $expense->amount, $expense->day, $expense->category, $expense->label, self::day('2026-12-28'));
        $expenses->save($expense);

        self::assertSame(2, $expenses->getForChange(self::ID)?->version);
    }

    public function testSavingAnUnknownExpenseIsAnError(): void
    {
        $expenses = $this->expenses();

        $this->expectException(\LogicException::class);

        $expenses->save(self::expense('Pain'));
    }

    public function testARemovedExpenseIsGone(): void
    {
        $expenses = $this->expenses();
        $expenses->add(self::expense('Pain'));
        $expense = $expenses->getForChange(self::ID);
        self::assertNotNull($expense);

        $expenses->remove($expense);

        self::assertNull($expenses->getForChange(self::ID));
    }

    public function testChangingAReturnedExpenseChangesNothingUntilSaved(): void
    {
        $expenses = $this->expenses();
        $added = self::expense('Pain');
        $expenses->add($added);
        // Ni l'objet ajouté ni l'objet relu ne sont reliés à ce qui est enregistré.
        self::correct($added);

        $read = $expenses->getForChange(self::ID);
        self::assertNotNull($read);
        self::assertSame('Pain', $read->label);
        self::correct($read);

        self::assertSame('Pain', $expenses->getForChange(self::ID)?->label);

        $expenses->save($read);

        self::assertSame('Loyer', $expenses->getForChange(self::ID)?->label);
    }

    private static function expense(string $label): Expense
    {
        return Expense::record(self::ID, Money::ofCents(1250), self::day('2026-12-27'), Category::Groceries, $label, self::day('2026-12-28'));
    }

    private static function correct(Expense $expense): void
    {
        $expense->correct($expense->version, Money::ofCents(80000), self::day('2026-11-30'), Category::Housing, 'Loyer', self::day('2026-12-28'));
    }

    private static function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
    }
}
