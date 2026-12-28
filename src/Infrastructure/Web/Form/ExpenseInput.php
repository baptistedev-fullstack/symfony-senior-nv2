<?php

namespace App\Infrastructure\Web\Form;

use App\Application\Query\ExpenseLine;
use App\Domain\Category;

/**
 * Ce que porte le formulaire d'une dépense. Tout peut manquer tant qu'il n'est pas validé.
 */
final class ExpenseInput
{
    /** À l'ajout seulement : créé avec la page, il fait d'un double envoi une seule dépense. */
    public ?string $id = null;
    /** À la correction seulement : la version que la personne avait sous les yeux. */
    public ?string $version = null;
    public ?int $cents = null;
    public ?\DateTimeImmutable $day = null;
    public ?Category $category = null;
    public ?string $label = null;

    public static function from(ExpenseLine $expense): self
    {
        $input = new self();
        $input->version = (string) $expense->version;
        $input->cents = $expense->cents;
        $input->day = $expense->day;
        $input->category = $expense->category;
        $input->label = $expense->label;

        return $input;
    }
}
