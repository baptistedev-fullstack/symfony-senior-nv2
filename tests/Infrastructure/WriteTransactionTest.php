<?php

namespace App\Tests\Infrastructure;

use App\Application\Command\RecordExpense;
use App\Application\Port\ChangedMonths;
use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Domain\Category;
use App\Domain\Month;
use App\Domain\Refusal\InvalidAmount;
use App\Infrastructure\Messaging\QueuedMonths;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Uid\Uuid;

/**
 * La dépense, la révision du mois et le message : tout, ou rien.
 */
final class WriteTransactionTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected function setUp(): void
    {
        self::mockTime('2027-05-10 12:00');
    }

    public function testARecordedExpenseLeavesOneMessageAndOneRevision(): void
    {
        $this->record();

        self::assertSame(['expense' => 1, 'expense_month' => 1, 'messenger_messages' => 1], $this->rows());
        self::assertSame(1, $this->connection()->fetchOne("SELECT revision FROM expense_month WHERE month = '2027-03-01'"));
    }

    public function testAFailureAfterSendingLeavesNothing(): void
    {
        $queued = new QueuedMonths($this->connection(), self::getContainer()->get('event.bus'));
        $failing = new class($queued, $this->rows(...)) implements ChangedMonths {
            /** @var array<string, int> */
            public array $rowsBeforeFailure = [];

            /** @param \Closure(): array<string, int> $rows */
            public function __construct(private readonly ChangedMonths $inner, private readonly \Closure $rows)
            {
            }

            public function announce(Month ...$months): void
            {
                $this->inner->announce(...$months);
                $this->rowsBeforeFailure = ($this->rows)();

                throw new \RuntimeException('Panne après l’envoi.');
            }
        };
        self::getContainer()->set(ChangedMonths::class, $failing);

        try {
            $this->record();
            self::fail('La panne devait remonter.');
        } catch (\RuntimeException $error) {
            self::assertSame('Panne après l’envoi.', $error->getMessage());
        }

        // Tout était écrit au moment de la panne : c'est bien la transaction qui a tout effacé.
        self::assertSame(['expense' => 1, 'expense_month' => 1, 'messenger_messages' => 1], $failing->rowsBeforeFailure);
        self::assertSame(['expense' => 0, 'expense_month' => 0, 'messenger_messages' => 0], $this->rows());
    }

    public function testARefusalReachesTheCallerUnwrapped(): void
    {
        try {
            $this->record(cents: 0);
            self::fail('Le montant devait être refusé.');
        } catch (\Throwable $error) {
            self::assertSame(InvalidAmount::class, $error::class);
        }

        self::assertSame(['expense' => 0, 'expense_month' => 0, 'messenger_messages' => 0], $this->rows());
    }

    /**
     * Après une violation d'unicité, Doctrine ferme son EntityManager : le processus doit continuer à servir.
     */
    public function testTheNextCommandWorksAfterAnIdAlreadyTaken(): void
    {
        $id = Uuid::v7()->toString();
        $this->record($id);
        $level = $this->connection()->getTransactionNestingLevel();
        try {
            $this->record($id);
            self::fail('L’identifiant était déjà pris.');
        } catch (ExpenseAlreadyRecorded) {
        }
        // Une transaction restée ouverte ne se verrait pas dans les lignes : celle du test l'entoure.
        self::assertSame($level, $this->connection()->getTransactionNestingLevel());

        $this->record();

        self::assertSame(['expense' => 2, 'expense_month' => 1, 'messenger_messages' => 2], $this->rows());
        self::assertSame(2, $this->connection()->fetchOne("SELECT revision FROM expense_month WHERE month = '2027-03-01'"));
    }

    private function record(?string $id = null, int $cents = 1250): void
    {
        $day = new \DateTimeImmutable('2027-03-12', new \DateTimeZone('UTC'));

        self::getContainer()->get('command.bus')->dispatch(
            new RecordExpense($id ?? Uuid::v7()->toString(), $cents, $day, Category::Groceries, 'Pain'),
        );
    }

    /**
     * @return array<string, int>
     */
    private function rows(): array
    {
        $rows = [];
        foreach (['expense', 'expense_month', 'messenger_messages'] as $table) {
            $rows[$table] = (int) $this->connection()->fetchOne("SELECT COUNT(*) FROM $table");
        }

        return $rows;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
