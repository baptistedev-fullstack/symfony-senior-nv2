<?php

namespace App\Application\Query;

use App\Domain\Category;
use App\Domain\Month;

/**
 * Les totaux d'un mois et leur écart avec le mois précédent.
 */
final readonly class MonthReport
{
    /**
     * @param array<string, int> $cents         par catégorie ; une catégorie absente vaut zéro
     * @param array<string, int> $previousCents ceux du mois précédent
     */
    public function __construct(
        public Month $month,
        public ReportState $state,
        public ReportState $previousState,
        public ?\DateTimeImmutable $computedAt,
        private array $cents,
        private array $previousCents,
    ) {
    }

    public function cents(Category $category): int
    {
        return $this->cents[$category->value] ?? 0;
    }

    public function totalCents(): int
    {
        return array_sum($this->cents);
    }

    /**
     * @return int|null null quand il n'y a rien à comparer
     */
    public function changeCents(Category $category): ?int
    {
        return $this->isComparable() ? $this->cents($category) - ($this->previousCents[$category->value] ?? 0) : null;
    }

    public function totalChangeCents(): ?int
    {
        return $this->isComparable() ? $this->totalCents() - array_sum($this->previousCents) : null;
    }

    /**
     * L'écart dépend des deux mois : le retard de l'un ou de l'autre le rend provisoire.
     */
    public function isLate(): bool
    {
        return array_any(
            [$this->state, $this->previousState],
            static fn (ReportState $state): bool => ReportState::Late === $state || ReportState::Pending === $state,
        );
    }

    private function isComparable(): bool
    {
        return ReportState::Pending !== $this->state
            && ReportState::Pending !== $this->previousState
            && ReportState::Unused !== $this->previousState;
    }
}
