<?php

namespace App\Tests\Infrastructure;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le web et la console lisent l'entrée, parlent aux bus et affichent : ni port, ni connexion, ni entité.
 */
final class EntryPointsTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function entryPoints(): iterable
    {
        $root = \dirname(__DIR__, 2).'/src/Infrastructure/';
        foreach ([...glob($root.'Web/*.php') ?: [], ...glob($root.'Web/Form/*.php') ?: [], ...glob($root.'Console/*.php') ?: []] as $file) {
            yield basename($file) => [$file];
        }
    }

    #[DataProvider('entryPoints')]
    public function testAnEntryPointOnlyGoesThroughTheBuses(string $file): void
    {
        $code = (string) file_get_contents($file);

        self::assertDoesNotMatchRegularExpression(
            '/App\\\\Application\\\\Port|App\\\\Infrastructure\\\\(Persistence|ReadModel|Messaging\\\\QueuedMonths)|Doctrine\\\\ORM|Doctrine\\\\Persistence|CommandHandler|QueryHandler/',
            $code,
        );
        // Deux exceptions lisent la base elles-mêmes : le contrôle « prêt » demande si elle répond, et la
        // reconstruction demande quels mois ont des dépenses.
        if (!str_ends_with($file, 'Web/HealthController.php') && !str_ends_with($file, 'Console/RebuildReportsCommand.php')) {
            self::assertDoesNotMatchRegularExpression('/Doctrine\\\\DBAL/', $code);
        }
    }

    public function testEveryKindOfEntryPointIsRead(): void
    {
        $names = array_keys(iterator_to_array(self::entryPoints()));

        self::assertEmpty(array_diff(['ExpenseController.php', 'ReportController.php', 'ExpenseType.php', 'RebuildReportsCommand.php'], $names));
    }
}
