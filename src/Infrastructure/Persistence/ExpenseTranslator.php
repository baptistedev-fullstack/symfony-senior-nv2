<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Expense;
use App\Domain\Money;

/**
 * Le seul passage entre la dépense du métier et sa ligne en base.
 */
final readonly class ExpenseTranslator
{
    public function toDomain(ExpenseRecord $record): Expense
    {
        return Expense::restore(
            $record->id,
            Money::ofCents($record->cents),
            $record->day,
            $record->category,
            $record->label,
            $record->version,
        );
    }

    public function copy(Expense $expense, ExpenseRecord $record): void
    {
        $record->id = $expense->id;
        $record->day = $expense->day;
        $record->category = $expense->category;
        $record->cents = $expense->amount->cents;
        $record->label = $expense->label;
        $record->version = $expense->version;
    }
}
