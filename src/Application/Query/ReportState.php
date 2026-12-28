<?php

namespace App\Application\Query;

/**
 * Ce que vaut un rapport, d'après la révision du mois et celle qu'il a comptée.
 */
enum ReportState
{
    /** Aucune dépense n'a jamais touché ce mois. */
    case Unused;
    /** Des dépenses, mais pas encore de rapport. */
    case Pending;
    /** Le rapport ne compte pas les derniers changements. */
    case Late;
    case UpToDate;

    /**
     * @param int|null $wanted la révision du mois
     * @param int|null $have   celle du rapport
     */
    public static function from(?int $wanted, ?int $have): self
    {
        return match (true) {
            null === $wanted => self::Unused,
            null === $have => self::Pending,
            $have < $wanted => self::Late,
            default => self::UpToDate,
        };
    }
}
