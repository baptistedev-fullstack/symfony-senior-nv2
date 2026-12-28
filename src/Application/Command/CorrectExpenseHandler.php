<?php

namespace App\Application\Command;

use App\Application\Port\ChangedMonths;
use App\Application\Port\Expenses;
use App\Application\Refusal\ExpenseNotFound;
use App\Domain\LocalTime;
use App\Domain\Money;
use Psr\Clock\ClockInterface;

final readonly class CorrectExpenseHandler implements CommandHandler
{
    public function __construct(
        private Expenses $expenses,
        private ChangedMonths $changedMonths,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(CorrectExpense $command): void
    {
        $expense = $this->expenses->getForChange($command->id) ?? throw new ExpenseNotFound();
        $previousMonth = $expense->month();

        $expense->correct(
            $command->version,
            Money::ofCents($command->cents),
            $command->day,
            $command->category,
            $command->label,
            LocalTime::today($this->clock->now()),
        );
        $this->expenses->save($expense);
        // Un changement de jour peut déplacer la dépense : l'ancien mois a changé aussi.
        $this->changedMonths->announce($previousMonth, $expense->month());
    }
}
