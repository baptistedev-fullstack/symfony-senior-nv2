<?php

namespace App\Tests\Infrastructure;

use App\Application\Query\ListExpenses;
use App\Application\Query\ViewExpense;
use App\Domain\Month;
use App\Infrastructure\Messaging\ReadOnlyQueries;
use App\Infrastructure\ReadModel\ViewExpenseHandler;
use App\Tests\Support\ExpenseActions;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

final class ReadOnlyQueriesTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ExpenseActions;

    public function testAQueryCannotWrite(): void
    {
        self::mockTime('2027-05-10 12:00');
        $connection = self::getContainer()->get(Connection::class);
        $level = $connection->getTransactionNestingLevel();
        // Un handler fautif, à la place du vrai et sur le vrai bus.
        self::getContainer()->set(ViewExpenseHandler::class, new class($connection) {
            public function __construct(private readonly Connection $connection)
            {
            }

            public function __invoke(ViewExpense $query): void
            {
                $this->connection->executeStatement("INSERT INTO expense_month (month, revision) VALUES ('2027-03-01', 1)");
            }
        });

        try {
            self::queries()->ask(new ViewExpense('01943f2e-7c00-7000-8000-000000000001'));
            self::fail('L’écriture devait être refusée.');
        } catch (DriverException $error) {
            self::assertStringContainsString('read-only', $error->getMessage());
        }

        // La lecture seule s'arrête avec la requête, même en échec.
        self::assertSame($level, $connection->getTransactionNestingLevel());
        self::record('2027-03-12', 1250);
        self::assertCount(1, self::queries()->ask(new ListExpenses(Month::fromString('2027-03'))));
        self::record('2027-03-13', 750);
        self::assertCount(2, self::queries()->ask(new ListExpenses(Month::fromString('2027-03'))));
    }

    /**
     * Une connexion perdue n'a plus de transaction : l'annuler quand même remplacerait l'erreur d'origine.
     */
    public function testALostConnectionIsNotHiddenByTheRollback(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturn(false);
        $connection->expects($this->never())->method('rollBack');
        $lost = new \RuntimeException('connexion perdue');
        $failing = new class($lost) implements MiddlewareInterface {
            public function __construct(private readonly \RuntimeException $error)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                throw $this->error;
            }
        };

        $this->expectExceptionObject($lost);

        new MessageBus([new ReadOnlyQueries($connection), $failing])->dispatch(new \stdClass());
    }
}
