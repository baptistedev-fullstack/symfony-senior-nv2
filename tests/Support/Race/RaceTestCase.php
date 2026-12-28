<?php

namespace App\Tests\Support\Race;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Les autres processus ne voient que ce qui est vraiment enregistré : pas de transaction de test ici,
 * donc un nettoyage à la main. Chaque classe porte l'attribut SkipDatabaseRollback.
 *
 * Le test tient lui-même un verrou jusqu'à ce que les autres processus attendent : la course est réelle à chaque fois.
 */
abstract class RaceTestCase extends KernelTestCase
{
    use ClockSensitiveTrait;

    protected Connection $connection;

    /** @var list<Person|Worker> */
    private array $processes = [];

    protected function setUp(): void
    {
        self::mockTime('2027-05-10 12:00');
        $this->connection = self::getContainer()->get(Connection::class);
        // Un essai tué en pleine course a pu laisser des lignes.
        $this->removeEverything();
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop();
        }
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->removeEverything();
        $this->connection->close();

        parent::tearDown();
    }

    /**
     * @param string $lockTimeout au-delà, PostgreSQL arrête la commande qui attend ; « 0 » : jamais
     */
    protected function startAPerson(string $lockTimeout = '0'): Person
    {
        return $this->processes[] = new Person($this->nextName(), $lockTimeout);
    }

    protected function startAWorker(): Worker
    {
        return $this->processes[] = new Worker($this->nextName());
    }

    /**
     * PostgreSQL dit lui-même quand la connexion de ce processus attend un verrou.
     *
     * @return string la sorte de verrou attendu, par exemple « advisory » ou « relation »
     */
    protected function waitUntilBlocked(Person|Worker $process): string
    {
        $deadline = microtime(true) + 10;
        do {
            // Dans une transaction, PostgreSQL garde sinon la première liste de connexions qu'il a lue.
            $this->connection->executeQuery('SELECT pg_stat_clear_snapshot()');
            $lock = $this->connection->fetchOne(<<<'SQL'
                SELECT wait_event FROM pg_stat_activity
                WHERE application_name = ? AND wait_event_type = 'Lock' AND cardinality(pg_blocking_pids(pid)) > 0
                SQL, [$process->name]);
            if (\is_string($lock)) {
                return $lock;
            }
            usleep(5_000);
        } while ($process->isRunning() && microtime(true) < $deadline);

        self::fail('Le processus n’a pas attendu : la course n’a pas eu lieu. '.$process->errors());
    }

    private function nextName(): string
    {
        return 'course-'.getmypid().'-'.\count($this->processes);
    }

    /**
     * Hors des transactions de test, la base de test est vide : tout ce qui s'y trouve vient d'ici.
     * Supprimer un rapport supprime ses lignes.
     */
    private function removeEverything(): void
    {
        foreach (['expense', 'expense_month', 'report', 'messenger_messages'] as $table) {
            $this->connection->executeStatement("DELETE FROM $table");
        }
    }
}
