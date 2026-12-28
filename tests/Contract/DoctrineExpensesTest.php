<?php

namespace App\Tests\Contract;

use App\Application\Port\Expenses;
use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Domain\Category;
use App\Domain\Expense;
use App\Domain\Money;
use App\Infrastructure\Persistence\ExpenseRecord;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineExpensesTest extends KernelTestCase
{
    use ExpensesContract;

    private const OTHER_ID = '01943f2e-7c00-7000-8000-000000000002';

    private Connection $connection;

    /**
     * En vrai, le bus des commandes ouvre cette transaction.
     */
    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();

        parent::tearDown();
    }

    public function testAnotherExpenseCanBeAddedRightAfterARefusal(): void
    {
        $expenses = $this->expenses();
        $expenses->add(self::expense('Pain'));
        try {
            $expenses->add(self::expense('Brioche'));
            self::fail('L’identifiant était déjà pris.');
        } catch (ExpenseAlreadyRecorded) {
        }

        $other = self::restored(self::OTHER_ID, 'Brioche');
        $expenses->add($other);

        self::assertEquals($other, $expenses->getForChange(self::OTHER_ID));
    }

    public function testAnotherDatabaseErrorIsNotAnExpenseAlreadyRecorded(): void
    {
        $expenses = $this->expenses();

        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('SQLSTATE[22001]');

        $expenses->add(self::restored(self::ID, str_repeat('a', 121)));
    }

    /**
     * Une autre personne écrit entre les deux lectures : l'objet que Doctrine garde en mémoire est périmé.
     */
    public function testAnExpenseIsAlwaysReadFromTheDatabase(): void
    {
        $expenses = $this->expenses();
        $expenses->add(self::expense('Pain'));
        self::getContainer()->get(EntityManagerInterface::class)->find(ExpenseRecord::class, self::ID);

        $this->connection->executeStatement("UPDATE expense SET label = 'Brioche', version = 2 WHERE id = ?", [self::ID]);

        $expense = $expenses->getForChange(self::ID);
        self::assertSame('Brioche', $expense?->label);
        self::assertSame(2, $expense->version);

        $this->connection->executeStatement('DELETE FROM expense WHERE id = ?', [self::ID]);

        self::assertNull($expenses->getForChange(self::ID));
    }

    private function expenses(): Expenses
    {
        return self::getContainer()->get(Expenses::class);
    }

    private static function restored(string $id, string $label): Expense
    {
        return Expense::restore($id, Money::ofCents(1250), self::day('2026-12-27'), Category::Groceries, $label, 1);
    }
}
