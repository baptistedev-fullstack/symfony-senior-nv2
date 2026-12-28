<?php

namespace App\Infrastructure\Web;

use App\Domain\Month;

/**
 * Les mois d'avant et d'après, pour les liens. Aux bords du calendrier, il n'y en a qu'un : « 0000-12 » ou
 * « 10000-01 » ne sont pas des adresses.
 */
final readonly class Neighbours
{
    private function __construct(
        public ?Month $previous,
        public ?Month $next,
    ) {
    }

    public static function of(Month $month): self
    {
        return new self(
            '0001-01' === $month->value ? null : $month->previous(),
            '9999-12' === $month->value ? null : $month->next(),
        );
    }
}
