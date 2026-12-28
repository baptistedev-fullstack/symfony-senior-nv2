<?php

namespace App\Tests\Infrastructure;

use App\Domain\Category;
use App\Domain\Expense;
use App\Infrastructure\Persistence\ExpenseRecord;
use App\Infrastructure\Persistence\ExpenseTranslator;
use PHPUnit\Framework\TestCase;

final class ExpenseTranslatorTest extends TestCase
{
    /**
     * Une propriété ajoutée à l'entité mais oubliée ici ou dans le traducteur fait échouer ce test.
     */
    public function testEveryRecordPropertyIsTranslated(): void
    {
        $translator = new ExpenseTranslator();
        $source = self::first();
        $target = self::second();
        $properties = (new \ReflectionClass(ExpenseRecord::class))->getProperties();
        self::assertNotEmpty($properties);

        foreach ($properties as $property) {
            self::assertNotEquals($property->getValue($source), $property->getValue($target), $property->getName());
        }

        $translator->copy($translator->toDomain($source), $target);

        foreach ($properties as $property) {
            self::assertEquals($property->getValue($source), $property->getValue($target), $property->getName());
        }
    }

    /**
     * Part du métier : un champ ajouté à Expense avec une valeur par défaut, mais oublié dans l'entité,
     * aurait la même valeur dans les deux dépenses.
     */
    public function testEveryExpensePropertyIsTranslated(): void
    {
        $translator = new ExpenseTranslator();
        $first = $translator->toDomain(self::first());
        $second = $translator->toDomain(self::second());
        $properties = (new \ReflectionClass(Expense::class))->getProperties();
        self::assertNotEmpty($properties);

        foreach ($properties as $property) {
            self::assertNotEquals($property->getValue($first), $property->getValue($second), $property->getName());
        }
    }

    private static function first(): ExpenseRecord
    {
        return self::record('01943f2e-7c00-7000-8000-000000000001', '2027-03-12', Category::Groceries, 1250, 'Pain', 1);
    }

    private static function second(): ExpenseRecord
    {
        return self::record('01943f2e-7c00-7000-8000-000000000002', '2027-04-01', Category::Housing, 80000, 'Loyer', 3);
    }

    private static function record(string $id, string $day, Category $category, int $cents, string $label, int $version): ExpenseRecord
    {
        $record = new ExpenseRecord();
        $record->id = $id;
        $record->day = new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
        $record->category = $category;
        $record->cents = $cents;
        $record->label = $label;
        $record->version = $version;

        return $record;
    }
}
