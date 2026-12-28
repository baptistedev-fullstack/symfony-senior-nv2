<?php

namespace App\Tests\Support\Memory;

use App\Application\Port\Expenses;
use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Domain\Expense;

/**
 * Garde des copies, comme une base : modifier un objet rendu ne change rien sans save().
 * Aucun verrou : les tests en mémoire n'ont qu'un seul processus.
 */
final class InMemoryExpenses implements Expenses
{
    /** @var array<string, Expense> */
    private array $expenses = [];

    public function add(Expense $expense): void
    {
        if (isset($this->expenses[$expense->id])) {
            throw new ExpenseAlreadyRecorded();
        }

        $this->expenses[$expense->id] = clone $expense;
    }

    public function getForChange(string $id): ?Expense
    {
        return isset($this->expenses[$id]) ? clone $this->expenses[$id] : null;
    }

    public function save(Expense $expense): void
    {
        if (!isset($this->expenses[$expense->id])) {
            throw new \LogicException('Seule une dépense déjà ajoutée peut être enregistrée.');
        }

        $this->expenses[$expense->id] = clone $expense;
    }

    public function remove(Expense $expense): void
    {
        unset($this->expenses[$expense->id]);
    }
}
