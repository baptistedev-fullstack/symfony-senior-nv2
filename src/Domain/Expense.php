<?php

namespace App\Domain;

use App\Domain\Refusal\DayInFuture;
use App\Domain\Refusal\DayTooOld;
use App\Domain\Refusal\ExpenseChangedMeanwhile;
use App\Domain\Refusal\InvalidAmount;
use App\Domain\Refusal\InvalidLabel;

final class Expense
{
    private const MAX_CENTS = 10_000_000;

    private function __construct(
        public readonly string $id,
        public private(set) Money $amount,
        public private(set) \DateTimeImmutable $day,
        public private(set) Category $category,
        public private(set) string $label,
        public private(set) int $version,
    ) {
    }

    public static function record(
        string $id,
        Money $amount,
        \DateTimeImmutable $day,
        Category $category,
        string $label,
        \DateTimeImmutable $today,
    ): self {
        $day = self::dateOnly($day);
        self::checkAmount($amount);
        self::checkDay($day, $today);

        return new self($id, $amount, $day, $category, self::label($label), 1);
    }

    /**
     * Relit une dépense enregistrée, sans rejouer les règles de sa saisie.
     */
    public static function restore(
        string $id,
        Money $amount,
        \DateTimeImmutable $day,
        Category $category,
        string $label,
        int $version,
    ): self {
        return new self($id, $amount, self::dateOnly($day), $category, $label, $version);
    }

    public function correct(
        int $expectedVersion,
        Money $amount,
        \DateTimeImmutable $day,
        Category $category,
        string $label,
        \DateTimeImmutable $today,
    ): void {
        // En premier : sur des valeurs périmées, les autres refus n'auraient pas de sens.
        $this->assertVersion($expectedVersion);

        $day = self::dateOnly($day);
        self::checkAmount($amount);
        // Un jour inchangé n'est pas rejugé : une dépense devenue trop vieille reste corrigeable.
        if ($day != $this->day) {
            self::checkDay($day, $today);
        }
        $label = self::label($label);

        // Tout est vérifié avant d'écrire : un refus laisse la dépense intacte.
        $this->amount = $amount;
        $this->day = $day;
        $this->category = $category;
        $this->label = $label;
        ++$this->version;
    }

    public function assertVersion(int $expectedVersion): void
    {
        if ($expectedVersion !== $this->version) {
            throw new ExpenseChangedMeanwhile();
        }
    }

    public function month(): Month
    {
        return Month::containing($this->day);
    }

    private static function dateOnly(\DateTimeImmutable $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day->format('Y-m-d'), new \DateTimeZone('UTC'));
    }

    private static function checkAmount(Money $amount): void
    {
        if ($amount->cents < 1 || $amount->cents > self::MAX_CENTS) {
            throw new InvalidAmount();
        }
    }

    private static function checkDay(\DateTimeImmutable $day, \DateTimeImmutable $today): void
    {
        $today = self::dateOnly($today);

        if ($day > $today) {
            throw new DayInFuture();
        }

        if ($day < $today->modify('-10 years')) {
            throw new DayTooOld();
        }
    }

    private static function label(string $label): string
    {
        if (!mb_check_encoding($label, 'UTF-8')) {
            throw new InvalidLabel();
        }

        $label = mb_trim($label);
        // Sur une ligne : ni caractère de contrôle (Cc), ni séparateur de ligne (Zl) ou de paragraphe (Zp).
        if (1 !== preg_match('/^[^\p{Cc}\p{Zl}\p{Zp}]{1,120}$/u', $label)) {
            throw new InvalidLabel();
        }
        // Les caractères de format (Cf) masquent du texte ou en inversent le sens. Seuls les liants
        // U+200C et U+200D sont gardés : certaines écritures en ont besoin.
        if (1 === preg_match('/[^\P{Cf}\x{200C}\x{200D}]/u', $label)) {
            throw new InvalidLabel();
        }
        // Au moins une lettre, un chiffre, un signe ou un symbole, hors ceux qui s'affichent en blanc.
        if (1 !== preg_match('/(?![\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}])[\p{L}\p{N}\p{P}\p{S}]/u', $label)) {
            throw new InvalidLabel();
        }

        return $label;
    }
}
