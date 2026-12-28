<?php

namespace App\Tests\Support\Memory;

use Psr\Clock\ClockInterface;

/**
 * Une heure choisie par le test. MockClock ferait charger Symfony.
 */
final readonly class FixedClock implements ClockInterface
{
    private function __construct(private \DateTimeImmutable $now)
    {
    }

    public static function at(string $time): self
    {
        return new self(new \DateTimeImmutable($time, new \DateTimeZone('UTC')));
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }
}
