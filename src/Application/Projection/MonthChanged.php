<?php

namespace App\Application\Projection;

/**
 * Les dépenses d'un mois ont changé : son rapport est à recalculer. Le message ne dit pas ce qui a changé,
 * donc le recevoir deux fois ou dans le désordre est sans danger.
 */
final readonly class MonthChanged
{
    /**
     * @param string $month AAAA-MM
     * @param bool   $force recalcule même un rapport déjà à jour
     */
    public function __construct(
        public string $month,
        public bool $force = false,
    ) {
    }
}
