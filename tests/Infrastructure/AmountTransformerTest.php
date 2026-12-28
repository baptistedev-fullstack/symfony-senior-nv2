<?php

namespace App\Tests\Infrastructure;

use App\Infrastructure\Web\Form\AmountTransformer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Exception\TransformationFailedException;

final class AmountTransformerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int|false|null}> false : la saisie est refusée ; null : rien n'est saisi
     */
    public static function amounts(): iterable
    {
        yield 'espace et virgule' => ['1 234,5', 123450];
        yield 'espace insécable' => ["1\u{00A0}234,50", 123450];
        yield 'espace fine insécable' => ["1\u{202F}234", 123400];
        yield 'point' => ['12.50', 1250];
        yield 'un centime' => ['0,01', 1];
        yield 'sans décimale' => ['7', 700];
        yield 'zéro, que le métier refuse' => ['0', 0];
        yield 'jamais arrondi par un flottant' => ['1,15', 115];
        yield 'six chiffres' => ['999999,99', 99999999];
        yield 'sept chiffres' => ['1000000', false];
        yield 'virgule des milliers' => ['1,234.50', false];
        yield 'trois décimales' => ['12,345', false];
        yield 'négatif' => ['-3', false];
        yield 'exposant' => ['1e3', false];
        yield 'virgule seule' => ['12,', false];
        yield 'saut de ligne' => ["12\n", false];
        yield 'octet nul' => ["12\x00", false];
        yield 'chiffres d’une autre écriture' => ['١٢', false];
        yield 'vide' => ['', null];
    }

    #[DataProvider('amounts')]
    public function testAmounts(string $typed, int|false|null $cents): void
    {
        if (false === $cents) {
            $this->expectException(TransformationFailedException::class);
        }

        self::assertSame($cents, new AmountTransformer()->reverseTransform($typed));
    }

    public function testAnAmountIsShownWithAComma(): void
    {
        $transformer = new AmountTransformer();

        self::assertSame('1234,50', $transformer->transform(123450));
        self::assertSame('0,01', $transformer->transform(1));
        self::assertSame('', $transformer->transform(null));
    }
}
