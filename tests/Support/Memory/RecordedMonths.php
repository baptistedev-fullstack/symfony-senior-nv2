<?php

namespace App\Tests\Support\Memory;

use App\Application\Port\ChangedMonths;
use App\Domain\Month;

/**
 * Retient chaque annonce, pour que le test les lise.
 */
final class RecordedMonths implements ChangedMonths
{
    /** @var list<list<string>> les mois de chaque annonce */
    public private(set) array $announcements = [];

    public function announce(Month ...$months): void
    {
        $this->announcements[] = array_values(array_unique(array_map(static fn (Month $month): string => $month->value, $months)));
    }
}
