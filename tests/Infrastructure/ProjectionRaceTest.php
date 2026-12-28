<?php

namespace App\Tests\Infrastructure;

use App\Application\Command\RecordExpense;
use App\Application\Query\ReportState;
use App\Domain\Category;
use App\Tests\Support\DrainsQueue;
use App\Tests\Support\ExpenseActions;
use App\Tests\Support\Race\RaceTestCase;
use App\Tests\Support\Race\Worker;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Uid\Uuid;

/**
 * Un verrou du test sur « report » laisse lire et arrête un vrai worker juste avant d'écrire, son calcul déjà fait.
 */
#[SkipDatabaseRollback]
final class ProjectionRaceTest extends RaceTestCase
{
    use DrainsQueue;
    use ExpenseActions;

    /**
     * Sans verrou par mois, un calcul ancien pourrait s'écrire après un plus récent et l'effacer. Ce test prouve que
     * le second worker du mois attend ce verrou, pas seulement le moment d'écrire.
     */
    public function testASecondWorkerWaitsForTheMonthLock(): void
    {
        self::record('2027-03-12', 1250);
        $first = $this->startAWorkerStoppedBeforeWriting();
        $this->recordFromAnotherProcess('2027-03-13', 750);

        $second = $this->startAWorker();
        self::assertSame('advisory', $this->waitUntilBlocked($second));
        $this->connection->commit();

        self::assertTrue($first->finish(), $first->errors());
        self::assertTrue($second->finish(), $second->errors());
        $this->assertMarchIsComplete();
    }

    public function testRecordingIsNotBlockedByARunningProjection(): void
    {
        self::record('2027-03-12', 1250);
        $worker = $this->startAWorkerStoppedBeforeWriting();

        $this->recordFromAnotherProcess('2027-03-13', 750);

        // Le calcul était bien encore en cours pendant la saisie.
        self::assertSame('relation', $this->waitUntilBlocked($worker));
        $this->connection->commit();
        self::assertTrue($worker->finish(), $worker->errors());
        // Il n'a pas vu la saisie : il le dit, et le message suivant le corrige.
        self::assertSame(ReportState::Late, self::report('2027-03')->state);
        self::drain();
        $this->assertMarchIsComplete();
    }

    public function testAnotherMonthDoesNotWait(): void
    {
        self::record('2027-03-12', 1250);
        $this->startAWorkerStoppedBeforeWriting();
        $this->recordFromAnotherProcess('2027-04-12', 750);

        // Arrêté comme le premier devant « report », et non par le verrou de mars.
        self::assertSame('relation', $this->waitUntilBlocked($this->startAWorker()));
    }

    /**
     * @return iterable<string, array{string, int, ReportState}>
     */
    public static function stopsWhileReading(): iterable
    {
        yield 'avant de lire la révision' => ['expense_month', 2, ReportState::UpToDate];
        yield 'entre la révision et les dépenses' => ['expense', 1, ReportState::Late];
    }

    /**
     * L'ordre « révision, puis dépenses » : une saisie arrivée pendant le calcul donne au pire un rapport complet
     * annoncé en retard, jamais un rapport incomplet annoncé à jour.
     */
    #[DataProvider('stopsWhileReading')]
    public function testAnExpenseArrivingWhileReadingIsNeverHidden(string $lockedTable, int $revision, ReportState $state): void
    {
        self::record('2027-03-12', 1250);
        $this->connection->beginTransaction();
        $this->connection->executeStatement("LOCK TABLE $lockedTable IN ACCESS EXCLUSIVE MODE");
        $worker = $this->startAWorker();
        self::assertSame('relation', $this->waitUntilBlocked($worker));
        self::record('2027-03-13', 750);
        $this->connection->commit();

        self::assertTrue($worker->finish(), $worker->errors());
        self::assertSame($revision, $this->connection->fetchOne('SELECT revision FROM report'));
        self::assertSame($state, self::report('2027-03')->state);
        self::assertSame(2000, self::report('2027-03')->totalCents());

        self::drain();
        $this->assertMarchIsComplete();
    }

    private function startAWorkerStoppedBeforeWriting(): Worker
    {
        $this->connection->beginTransaction();
        $this->connection->executeStatement('LOCK TABLE report IN SHARE MODE');
        $worker = $this->startAWorker();
        self::assertSame('relation', $this->waitUntilBlocked($worker));

        return $worker;
    }

    /**
     * Une seconde d'attente au plus : au-delà, la saisie est refusée et le test échoue.
     */
    private function recordFromAnotherProcess(string $day, int $cents): void
    {
        $person = $this->startAPerson(lockTimeout: '1s');
        $person->send(new RecordExpense(Uuid::v7()->toString(), $cents, self::day($day), Category::Groceries, 'Achat'));

        self::assertSame('accepté', $person->answer(), $person->errors());
    }

    private function assertMarchIsComplete(): void
    {
        self::assertSame(2, $this->connection->fetchOne("SELECT revision FROM report WHERE month = '2027-03-01'"));
        self::assertSame(ReportState::UpToDate, self::report('2027-03')->state);
        self::assertSame(2000, self::report('2027-03')->totalCents());
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }
}
