<?php

namespace App\Application\Port;

use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Domain\Expense;

/**
 * Les dépenses enregistrées. Les objets rendus sont détachés : les modifier ne change rien sans save().
 *
 * add(), save() et remove() écrivent tout de suite ; la transaction appartient à l'appelant.
 */
interface Expenses
{
    /**
     * Un refus n'abîme pas la transaction : la dépense déjà enregistrée reste lisible.
     *
     * @throws ExpenseAlreadyRecorded quand l'identifiant est déjà pris
     */
    public function add(Expense $expense): void;

    /**
     * Lit une dépense pour la changer, et la verrouille jusqu'à la fin de la transaction.
     * S'appelle donc dans une transaction.
     */
    public function getForChange(string $id): ?Expense;

    /**
     * Enregistre une dépense déjà ajoutée, avec sa version, même si rien d'autre n'a changé.
     */
    public function save(Expense $expense): void;

    public function remove(Expense $expense): void;
}
