<?php

namespace App\Infrastructure;

use App\Domain\Month;
use Twig\Attribute\AsTwigFilter;

/**
 * Ce que les entrées acceptent dans une adresse ou un champ, et ce que les pages affichent.
 */
final class Formats
{
    /** Les seules années qu'une adresse peut demander : le reste est une page introuvable. */
    public const YEAR = '[1-9]\d{0,3}';

    private const MONTH_NAMES = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    /**
     * AAAA-MM-JJ exactement, sinon rien : PHP seul ferait du 30 février le 2 mars, et ignorerait ce qui suit.
     */
    public static function parseDate(string $typed): ?\DateTimeImmutable
    {
        $date = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/D', $typed)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d', $typed, new \DateTimeZone('UTC'))
            : false;

        return false !== $date && $date->format('Y-m-d') === $typed ? $date : null;
    }

    /**
     * Sans ICU : avant 1582, il compterait les jours dans l'ancien calendrier et nommerait un autre mois.
     */
    #[AsTwigFilter('month_name')]
    public static function monthName(Month $month): string
    {
        [$year, $number] = explode('-', $month->value);

        return self::MONTH_NAMES[(int) $number - 1].' '.(int) $year;
    }

    /**
     * « de mars 2027 », mais « d’avril 2027 ».
     */
    #[AsTwigFilter('of_month')]
    public static function ofMonth(Month $month): string
    {
        $name = self::monthName($month);

        return (str_starts_with($name, 'a') || str_starts_with($name, 'o') ? 'd’' : 'de ').$name;
    }

    #[AsTwigFilter('euros')]
    public static function euros(int $cents): string
    {
        return (string) new \NumberFormatter('fr_FR', \NumberFormatter::CURRENCY)->formatCurrency($cents / 100, 'EUR');
    }

    /**
     * Un écart porte toujours son signe : il ne se lit pas qu'à la couleur.
     */
    #[AsTwigFilter('signed_euros')]
    public static function signedEuros(int $cents): string
    {
        return match ($cents <=> 0) {
            1 => '+',
            -1 => '-',
            0 => '±',
        }.self::euros(abs($cents));
    }
}
