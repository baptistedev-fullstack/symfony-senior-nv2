<?php

namespace App\Tests\Domain;

use App\Domain\Money;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testAnAmountIsKeptInCents(): void
    {
        self::assertSame(0, Money::ofCents(0)->cents);
        self::assertSame(1250, Money::ofCents(1250)->cents);
    }

    public function testANegativeAmountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Money::ofCents(-1);
    }
}
