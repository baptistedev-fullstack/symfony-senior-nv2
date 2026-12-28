<?php

namespace App\Application\Port;

use App\Domain\Month;

/**
 * Les mois dont les dépenses viennent de changer, pour que leurs rapports soient recalculés.
 */
interface ChangedMonths
{
    /**
     * Les mois égaux ne comptent qu'une fois.
     */
    public function announce(Month ...$months): void;
}
