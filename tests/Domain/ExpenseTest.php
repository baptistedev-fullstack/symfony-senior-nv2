<?php

namespace App\Tests\Domain;

use App\Domain\Category;
use App\Domain\Expense;
use App\Domain\Money;
use App\Domain\Refusal\DayInFuture;
use App\Domain\Refusal\DayTooOld;
use App\Domain\Refusal\ExpenseChangedMeanwhile;
use App\Domain\Refusal\InvalidAmount;
use App\Domain\Refusal\InvalidLabel;
use App\Domain\Refusal\Refusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExpenseTest extends TestCase
{
    private const TODAY = '2026-12-28';

    public function testRecordKeepsWhatWasAsked(): void
    {
        $expense = self::record();

        self::assertSame('id-1', $expense->id);
        self::assertSame(1250, $expense->amount->cents);
        self::assertEquals(self::day('2026-12-27'), $expense->day);
        self::assertSame(Category::Groceries, $expense->category);
        self::assertSame('Pain', $expense->label);
        self::assertSame(1, $expense->version);
        self::assertSame('2026-12', $expense->month()->value);
    }

    public function testADayCarriesNoHour(): void
    {
        $expense = self::record(day: new \DateTimeImmutable(self::TODAY.' 18:45', new \DateTimeZone('Europe/Paris')));

        self::assertSame(self::TODAY.' 00:00:00 UTC', $expense->day->format('Y-m-d H:i:s e'));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function amounts(): iterable
    {
        yield 'zéro' => [0, false];
        yield 'un centime' => [1, true];
        yield 'cent mille euros' => [10_000_000, true];
        yield 'un centime de trop' => [10_000_001, false];
    }

    #[DataProvider('amounts')]
    public function testAmountLimits(int $cents, bool $accepted): void
    {
        if (!$accepted) {
            $this->expectException(InvalidAmount::class);
        }

        self::assertSame($cents, self::record(cents: $cents)->amount->cents);
    }

    /**
     * @return iterable<string, array{string, ?string}> le libellé donné, puis celui gardé, ou null s'il est refusé
     */
    public static function labels(): iterable
    {
        yield 'vide' => ['', null];
        yield 'des espaces' => ['   ', null];
        yield 'des espaces insécables' => ["\u{A0}\u{A0}", null];
        yield '121 caractères' => [str_repeat('a', 121), null];
        yield 'deux lignes' => ["a\nb", null];
        yield 'séparateur de ligne' => ["a\u{2028}b", null];
        yield 'caractère nul' => ["a\0b", null];
        yield 'encodage invalide' => ["a\xC3b", null];
        // mb_trim remplacerait l'octet invalide par « ? » : l'encodage doit être vérifié avant.
        yield 'encodage invalide entre des espaces' => [" a\xC3b ", null];
        yield 'un caractère' => ['a', 'a'];
        yield '120 « é »' => [str_repeat('é', 120), str_repeat('é', 120)];
        yield 'espaces des bords' => ['  Pain ', 'Pain'];
        yield 'seulement des caractères invisibles' => ["\u{200B}\u{FEFF}", null];
        yield 'seulement des liants' => ["\u{200C}\u{200D}", null];
        yield 'seulement des signes combinants invisibles' => ["\u{34F}\u{34F}", null];
        yield 'seulement des remplissages hangul' => ["\u{3164}\u{3164}", null];
        yield 'seulement des cellules braille vides' => ["\u{2800}\u{2800}", null];
        yield 'sens d’écriture inversé' => ["Pain \u{202E}niaP", null];
        yield 'espace sans chasse' => ["Pain\u{200B}complet", null];
        yield 'liant sans chasse dans un texte' => ["क्\u{200D}ष", "क्\u{200D}ष"];
        yield 'antiliant sans chasse dans un texte' => ["می\u{200C}خواه", "می\u{200C}خواه"];
    }

    #[DataProvider('labels')]
    public function testLabelRules(string $label, ?string $kept): void
    {
        if (null === $kept) {
            $this->expectException(InvalidLabel::class);
        }

        self::assertSame($kept, self::record(label: $label)->label);
    }

    /**
     * @return iterable<string, array{string, ?class-string<Refusal>}>
     */
    public static function days(): iterable
    {
        yield 'aujourd’hui' => ['2026-12-28', null];
        yield 'demain' => ['2026-12-29', DayInFuture::class];
        yield 'dix ans jour pour jour' => ['2016-12-28', null];
        yield 'un jour de plus que dix ans' => ['2016-12-27', DayTooOld::class];
    }

    /**
     * @param ?class-string<Refusal> $refusal
     */
    #[DataProvider('days')]
    public function testDayLimits(string $day, ?string $refusal): void
    {
        if (null !== $refusal) {
            $this->expectException($refusal);
        }

        self::assertEquals(self::day($day), self::record(day: self::day($day))->day);
    }

    public function testAnOldExpenseCanStillBeCorrectedWithoutChangingItsDay(): void
    {
        $expense = self::restore('2010-05-03');

        self::correct($expense, day: self::day('2010-05-03'), label: 'Loyer de mai');

        self::assertSame('Loyer de mai', $expense->label);
    }

    public function testANewDayFollowsTheDayRules(): void
    {
        $expense = self::restore('2010-05-03');

        $this->expectException(DayTooOld::class);

        self::correct($expense, day: self::day('2010-05-04'));
    }

    public function testCorrectingWithAnOldVersionIsRefused(): void
    {
        $expense = self::restore('2026-12-01', version: 2);
        $before = clone $expense;

        try {
            // Montant et libellé refusables aussi : la version est vérifiée en premier.
            self::correct($expense, version: 1, cents: 0, label: '');
            self::fail('La correction devait être refusée.');
        } catch (ExpenseChangedMeanwhile) {
            self::assertEquals($before, $expense);
        }
    }

    public function testCorrectingRaisesTheVersion(): void
    {
        $expense = self::record();

        self::correct($expense, cents: 9900, day: self::day('2026-11-30'), category: Category::Leisure, label: ' Cinéma ');

        self::assertSame(2, $expense->version);
        self::assertSame(9900, $expense->amount->cents);
        self::assertEquals(self::day('2026-11-30'), $expense->day);
        self::assertSame(Category::Leisure, $expense->category);
        self::assertSame('Cinéma', $expense->label);
        self::assertSame('2026-11', $expense->month()->value);
    }

    /**
     * @return iterable<string, array{int, string, string, class-string<Refusal>}>
     */
    public static function refusedCorrections(): iterable
    {
        yield 'montant' => [0, '2026-12-01', 'Cinéma', InvalidAmount::class];
        yield 'jour' => [9900, '2027-01-01', 'Cinéma', DayInFuture::class];
        yield 'libellé' => [9900, '2026-11-30', '', InvalidLabel::class];
    }

    /**
     * @param class-string<Refusal> $refusal
     */
    #[DataProvider('refusedCorrections')]
    public function testARefusedCorrectionChangesNothing(int $cents, string $day, string $label, string $refusal): void
    {
        $expense = self::record();
        $before = clone $expense;

        try {
            self::correct($expense, cents: $cents, day: self::day($day), category: Category::Leisure, label: $label);
            self::fail('La correction devait être refusée.');
        } catch (Refusal $e) {
            self::assertInstanceOf($refusal, $e);
            self::assertEquals($before, $expense);
        }
    }

    public function testTheVersionCanBeCheckedAlone(): void
    {
        $expense = self::restore('2026-12-01', version: 3);
        $expense->assertVersion(3);

        $this->expectException(ExpenseChangedMeanwhile::class);

        $expense->assertVersion(2);
    }

    public function testRestoreAcceptsAnyDay(): void
    {
        self::assertEquals(self::day('1999-01-01'), self::restore('1999-01-01')->day);
        self::assertEquals(self::day('2040-01-01'), self::restore('2040-01-01')->day);
    }

    public function testARestoredDayCarriesNoHour(): void
    {
        $expense = self::restore('2010-05-03 18:45');

        self::assertSame('2010-05-03 00:00:00 UTC', $expense->day->format('Y-m-d H:i:s e'));
    }

    public function testACorrectedDayCarriesNoHour(): void
    {
        $expense = self::restore('2010-05-03');

        // Le même jour à une autre heure n'est pas un nouveau jour : il n'est pas rejugé.
        self::correct($expense, day: self::day('2010-05-03 18:45'));

        self::assertSame('2010-05-03 00:00:00 UTC', $expense->day->format('Y-m-d H:i:s e'));
    }

    public function testEachCategoryHasItsFrenchLabel(): void
    {
        $labels = [];
        foreach (Category::cases() as $category) {
            $labels[$category->value] = $category->label();
        }

        self::assertSame([
            'courses' => 'Courses',
            'logement' => 'Logement',
            'transport' => 'Transport',
            'sante' => 'Santé',
            'loisirs' => 'Loisirs',
            'autres' => 'Autres',
        ], $labels);
    }

    private static function record(
        int $cents = 1250,
        ?\DateTimeImmutable $day = null,
        string $label = 'Pain',
    ): Expense {
        return Expense::record('id-1', Money::ofCents($cents), $day ?? self::day('2026-12-27'), Category::Groceries, $label, self::day(self::TODAY));
    }

    private static function restore(string $day, int $version = 1): Expense
    {
        return Expense::restore('id-1', Money::ofCents(1250), self::day($day), Category::Housing, 'Loyer', $version);
    }

    private static function correct(
        Expense $expense,
        int $version = 1,
        int $cents = 1250,
        ?\DateTimeImmutable $day = null,
        Category $category = Category::Groceries,
        string $label = 'Pain',
    ): void {
        $expense->correct($version, Money::ofCents($cents), $day ?? $expense->day, $category, $label, self::day(self::TODAY));
    }

    private static function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
    }
}
