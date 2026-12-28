<?php

namespace App\Tests\Infrastructure;

use App\Application\Command\CorrectExpense;
use App\Application\Command\RecordExpense;
use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Domain\Category;
use App\Domain\Refusal\ExpenseChangedMeanwhile;
use App\Tests\Support\Race\RaceTestCase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;

#[SkipDatabaseRollback]
final class WriteRaceTest extends RaceTestCase
{
    private const FIRST_ID = '01943f2e-7c00-7000-8000-000000000001';
    private const SECOND_ID = '01943f2e-7c00-7000-8000-000000000002';

    /**
     * Sans ordre commun, chacune tiendrait le mois que l'autre attend, et PostgreSQL en arrêterait une.
     */
    public function testTwoOppositeMovesDoNotDeadlock(): void
    {
        $this->record(self::FIRST_ID, '2027-03-12');
        $this->record(self::SECOND_ID, '2027-04-12');
        [$leavesMarch, $leavesApril] = [self::FIRST_ID, self::SECOND_ID];
        [$first, $second] = [$this->startAPerson(), $this->startAPerson()];

        for ($version = 1; $version <= 20; ++$version) {
            $this->connection->beginTransaction();
            $this->connection->executeStatement("SELECT revision FROM expense_month WHERE month = '2027-03-01' FOR UPDATE");
            // Dans cet ordre : celle qui quitte mars l'aura en premier, puis voudra avril.
            $first->send(self::correction($leavesMarch, $version, '2027-04-12'));
            $this->waitUntilBlocked($first);
            $second->send(self::correction($leavesApril, $version, '2027-03-12'));
            $this->waitUntilBlocked($second);
            $this->connection->commit();

            self::assertSame(['accepté', 'accepté'], [$first->answer(), $second->answer()], $first->errors().$second->errors());
            [$leavesMarch, $leavesApril] = [$leavesApril, $leavesMarch];
        }

        // La saisie, puis vingt déplacements de chaque personne : aucun n'est perdu.
        self::assertSame(['2027-03-01' => 41, '2027-04-01' => 41], $this->connection->fetchAllKeyValue('SELECT month, revision FROM expense_month ORDER BY month'));
        self::assertSame(82, $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    public function testTwoSimultaneousCorrectionsKeepOne(): void
    {
        $this->record(self::FIRST_ID, '2027-03-12');
        $labels = ['Pain', 'Brioche'];
        $this->connection->beginTransaction();
        $this->connection->executeStatement('SELECT id FROM expense WHERE id = ? FOR UPDATE', [self::FIRST_ID]);
        $people = [];
        foreach ($labels as $label) {
            $people[] = $person = $this->startAPerson();
            $person->send(self::correction(self::FIRST_ID, 1, '2027-03-12', $label));
            $this->waitUntilBlocked($person);
        }
        $this->connection->commit();

        $answers = [$people[0]->answer(), $people[1]->answer()];

        self::assertEqualsCanonicalizing(['accepté', ExpenseChangedMeanwhile::class], $answers);
        $kept = $labels[array_search('accepté', $answers, true)];
        self::assertSame(['label' => $kept, 'version' => 2], $this->connection->fetchAssociative('SELECT label, version FROM expense'));
        self::assertSame(2, $this->connection->fetchOne('SELECT revision FROM expense_month'));
        self::assertSame(2, $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    /**
     * Un double clic : le même identifiant, envoyé deux fois en même temps.
     */
    public function testTwoSimultaneousRecordingsOfTheSameIdKeepOne(): void
    {
        [$first, $second] = [$this->startAPerson(), $this->startAPerson()];
        $this->connection->beginTransaction();
        // Une ligne non validée arrête la première personne sur le mois, sa dépense déjà écrite.
        $this->connection->executeStatement("INSERT INTO expense_month (month, revision) VALUES ('2027-03-01', 1)");
        $first->send(self::recording(self::FIRST_ID, '2027-03-12'));
        $this->waitUntilBlocked($first);
        $second->send(self::recording(self::FIRST_ID, '2027-03-12'));
        $this->waitUntilBlocked($second);
        $this->connection->rollBack();

        self::assertSame(['accepté', ExpenseAlreadyRecorded::class], [$first->answer(), $second->answer()], $first->errors().$second->errors());
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM expense'));
        self::assertSame(['2027-03-01' => 1], $this->connection->fetchAllKeyValue('SELECT month, revision FROM expense_month'));
        self::assertSame(1, $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_messages'));
    }

    private function record(string $id, string $day): void
    {
        self::getContainer()->get('command.bus')->dispatch(self::recording($id, $day));
    }

    private static function recording(string $id, string $day): RecordExpense
    {
        return new RecordExpense($id, 1250, self::day($day), Category::Groceries, 'Courses');
    }

    private static function correction(string $id, int $version, string $day, string $label = 'Courses'): CorrectExpense
    {
        return new CorrectExpense($id, $version, 1250, self::day($day), Category::Groceries, $label);
    }

    private static function day(string $day): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day, new \DateTimeZone('UTC'));
    }
}
