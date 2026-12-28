<?php

namespace App\Application\Command;

use App\Application\Port\ChangedMonths;
use App\Application\Port\Expenses;
use App\Domain\Expense;
use App\Domain\LocalTime;
use App\Domain\Money;
use Psr\Clock\ClockInterface;

final readonly class RecordExpenseHandler implements CommandHandler
{
    public function __construct(
        private Expenses $expenses,
        private ChangedMonths $changedMonths,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordExpense $command): void
    {
        $expense = Expense::record(
            $command->id,
            Money::ofCents($command->cents),
            $command->day,
            $command->category,
            $command->label,
            LocalTime::today($this->clock->now()),
        );
        $this->expenses->add($expense);
        $this->changedMonths->announce($expense->month());
    }
}
