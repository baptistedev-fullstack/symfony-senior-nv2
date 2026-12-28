<?php

namespace App\Tests\Domain;

use App\Domain\Month;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MonthTest extends TestCase
{
    public function testAMonthComesFromItsTextOrFromOneOfItsDays(): void
    {
        $month = Month::containing(new \DateTimeImmutable('2027-03-31', new \DateTimeZone('UTC')));

        self::assertSame('2027-03', $month->value);
        self::assertTrue($month->equals(Month::fromString('2027-03')));
        self::assertFalse($month->equals(Month::fromString('2026-03')));
        self::assertSame('2027-03-01 00:00:00 UTC', $month->firstDay()->format('Y-m-d H:i:s e'));
    }

    public function testMonthNeighbours(): void
    {
        self::assertSame('2026-12', Month::fromString('2027-01')->previous()->value);
        self::assertSame('2027-01', Month::fromString('2026-12')->next()->value);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badMonths(): iterable
    {
        yield 'treizième mois' => ['2027-13'];
        yield 'mois zéro' => ['2027-00'];
        yield 'mois sur un chiffre' => ['2027-3'];
        yield 'un jour' => ['2027-03-01'];
        yield 'vide' => [''];
        yield 'année sur deux chiffres' => ['27-03'];
        yield 'année sur cinq chiffres' => ['12027-03'];
        yield 'année 0, qui n’existe pas' => ['0000-03'];
        yield 'retour à la ligne final' => ["2027-03\n"];
    }

    #[DataProvider('badMonths')]
    public function testABadMonthIsRefused(string $month): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Month::fromString($month);
    }
}
