<?php

namespace App\Application\Command;

use App\Application\Port\ChangedMonths;
use App\Application\Port\Expenses;
use App\Application\Refusal\ExpenseNotFound;

final readonly class RemoveExpenseHandler implements CommandHandler
{
    public function __construct(
        private Expenses $expenses,
        private ChangedMonths $changedMonths,
    ) {
    }

    public function __invoke(RemoveExpense $command): void
    {
        $expense = $this->expenses->getForChange($command->id) ?? throw new ExpenseNotFound();
        $expense->assertVersion($command->version);
        $this->expenses->remove($expense);
        $this->changedMonths->announce($expense->month());
    }
}
