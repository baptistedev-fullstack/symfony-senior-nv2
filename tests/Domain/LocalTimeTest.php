<?php

namespace App\Tests\Domain;

use App\Domain\LocalTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalTimeTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function instants(): iterable
    {
        yield 'été, juste avant minuit à Paris' => ['2027-06-14 21:59:59', '2027-06-14'];
        yield 'été, après minuit à Paris' => ['2027-06-14 22:30:00', '2027-06-15'];
        yield 'hiver, juste avant minuit à Paris' => ['2027-01-14 22:59:59', '2027-01-14'];
        yield 'hiver, minuit à Paris' => ['2027-01-14 23:00:00', '2027-01-15'];
    }

    #[DataProvider('instants')]
    public function testTodayIsTheParisDay(string $now, string $today): void
    {
        $now = new \DateTimeImmutable($now, new \DateTimeZone('UTC'));

        // Le jour de Paris, rendu comme tous les jours : à minuit UTC.
        self::assertSame($today.' 00:00:00 UTC', LocalTime::today($now)->format('Y-m-d H:i:s e'));
    }
}
