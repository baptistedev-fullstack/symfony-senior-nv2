<?php

namespace App\Tests\Infrastructure;

use App\Application\Projection\MonthChanged;
use App\Application\Query\ReportState;
use App\Domain\Category;
use App\Tests\Support\DrainsQueue;
use App\Tests\Support\ExpenseActions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

final class ProjectionTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use DrainsQueue;
    use ExpenseActions;

    protected function setUp(): void
    {
        self::mockTime('2027-05-10 12:00');
    }

    public function testReportMatchesHandWrittenTotals(): void
    {
        self::recordMarch();
        // Les jours voisins de mars ne comptent pas.
        self::record('2027-02-28', 111);
        self::record('2027-04-01', 222);

        self::drain();

        self::assertMarchTotals();
        self::assertEquals(new \DateTimeImmutable('2027-05-10 12:00 UTC'), self::report('2027-03')->computedAt);
    }

    public function testADeletedProjectionIsRebuiltIdentically(): void
    {
        self::recordMarch();
        self::record('2027-04-02', 900, Category::Health);
        self::drain();
        $before = $this->projection();

        $this->connection()->executeStatement('DELETE FROM report');
        self::assertSame(ReportState::Pending, self::report('2027-03')->state);
        $rebuild = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:reports:rebuild'));
        self::assertSame(0, $rebuild->execute(['--all' => true]));
        self::drain();

        self::assertSame($before, $this->projection());
        self::assertMarchTotals();
        self::assertSame(900, self::report('2027-04')->totalCents());
    }

    public function testARebuildRepairsAWrongReport(): void
    {
        self::recordMarch();
        self::drain();
        $this->connection()->executeStatement("UPDATE report_line SET cents = 1 WHERE category = 'courses'");

        // La révision est déjà la bonne : un message ordinaire ne regarde pas plus loin.
        self::send(new MonthChanged('2027-03'));
        self::drain();
        self::assertSame(1, self::report('2027-03')->cents(Category::Groceries));

        self::send(new MonthChanged('2027-03', force: true));
        self::drain();
        self::assertMarchTotals();
    }

    public function testRepeatedAndDisorderedMessagesChangeNothing(): void
    {
        self::recordMarch();
        self::record('2027-04-02', 900);
        self::drain();
        $before = $this->projection();

        self::mockTime('2027-05-10 13:00');
        self::send(new MonthChanged('2027-04'), new MonthChanged('2027-03'), new MonthChanged('2027-04'), new MonthChanged('2027-03'));
        self::drain();
        self::assertSame($before, $this->projection());
        self::assertEquals(new \DateTimeImmutable('2027-05-10 12:00 UTC'), self::report('2027-03')->computedAt);

        self::send(new MonthChanged('2027-03', force: true), new MonthChanged('2027-03', force: true));
        self::drain();
        self::assertSame($before, $this->projection());
        self::assertEquals(new \DateTimeImmutable('2027-05-10 13:00 UTC'), self::report('2027-03')->computedAt);
    }

    public function testMovingAnExpenseUpdatesBothReports(): void
    {
        $id = self::record('2027-03-12', 1250);
        self::record('2027-03-13', 750);
        self::drain();

        self::correct($id, 1, '2027-04-12', 1250);
        self::drain();

        self::assertSame(750, self::report('2027-03')->totalCents());
        $april = self::report('2027-04');
        self::assertSame(1250, $april->totalCents());
        self::assertSame(500, $april->totalChangeCents());
        self::assertFalse($april->isLate());
    }

    public function testRemovingTheLastExpenseGivesZero(): void
    {
        $id = self::record('2027-03-12', 1250);
        self::drain();
        self::assertSame(1250, self::report('2027-03')->totalCents());

        self::remove($id, 1);
        self::drain();

        $report = self::report('2027-03');
        self::assertSame(ReportState::UpToDate, $report->state);
        self::assertSame(0, $report->totalCents());
    }

    public function testTheReportIsLateUntilTheWorkerRuns(): void
    {
        self::record('2027-03-12', 1250);
        self::assertSame(ReportState::Pending, self::report('2027-03')->state);
        self::drain();
        self::assertSame(ReportState::UpToDate, self::report('2027-03')->state);

        self::record('2027-03-13', 750);
        $late = self::report('2027-03');
        self::assertSame(ReportState::Late, $late->state);
        self::assertSame(1250, $late->totalCents());
        // Avril se compare à mars : il hérite de son retard.
        self::assertTrue(self::report('2027-04')->isLate());

        self::drain();
        self::assertSame(ReportState::UpToDate, self::report('2027-03')->state);
        self::assertSame(2000, self::report('2027-03')->totalCents());
    }

    public function testAMonthNeverUsedGetsNoReport(): void
    {
        self::send(new MonthChanged('2027-03'), new MonthChanged('2027-03', force: true));
        self::drain();

        self::assertSame(ReportState::Unused, self::report('2027-03')->state);
        self::assertSame(['reports' => 0, 'messages' => 0], $this->leftovers());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableMonths(): iterable
    {
        yield 'mois 13' => ['2027-13'];
        yield 'année 0, inconnue de PostgreSQL' => ['0000-03'];
        yield 'texte' => ['mars'];
    }

    /**
     * Recommencer ne le rendra pas lisible, mais ne doit ni arrêter le worker, ni perdre le message.
     */
    #[DataProvider('unreadableMonths')]
    public function testAnUnreadableMonthIsKeptInFailedEvenAfterARetry(string $month): void
    {
        self::send(new MonthChanged($month));
        self::record('2027-03-12', 1250);
        self::drain();
        self::assertSame(1250, self::report('2027-03')->totalCents());

        // Les cinq nouvelles tentatives.
        for ($retry = 1; $retry <= 5; ++$retry) {
            self::assertSame(['default'], $this->queues());
            self::drainRetries();
        }
        self::assertSame(['failed'], $this->queues());
        $firstId = $this->messageId();

        $retry = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('messenger:failed:retry'));
        self::assertSame(0, $retry->execute(['--force' => true]), $retry->getDisplay());

        self::assertSame(['failed'], $this->queues());
        // Un échec réécrit le message sous un nouvel identifiant : il a bien été rejoué.
        self::assertNotSame($firstId, $this->messageId());
        self::assertSame(['reports' => 1, 'messages' => 1], $this->leftovers());
    }

    private static function recordMarch(): void
    {
        self::record('2027-03-01', 1250);
        self::record('2027-03-31', 750);
        self::record('2027-03-12', 3000, Category::Transport);
    }

    private static function assertMarchTotals(): void
    {
        $march = self::report('2027-03');
        self::assertSame(ReportState::UpToDate, $march->state);
        self::assertSame(2000, $march->cents(Category::Groceries));
        self::assertSame(3000, $march->cents(Category::Transport));
        self::assertSame(5000, $march->totalCents());
    }

    private static function send(MonthChanged ...$messages): void
    {
        foreach ($messages as $message) {
            self::getContainer()->get('event.bus')->dispatch($message);
        }
    }

    /**
     * Tout ce que contiennent les rapports, sauf l'heure du calcul.
     *
     * @return list<array<string, mixed>>
     */
    private function projection(): array
    {
        $rows = $this->connection()->fetchAllAssociative(<<<'SQL'
            SELECT month, revision, category, cents FROM report LEFT JOIN report_line USING (month) ORDER BY month, category
            SQL);
        self::assertNotEmpty($rows);

        return $rows;
    }

    /**
     * @return array<string, mixed>|false
     */
    private function leftovers(): array|false
    {
        return $this->connection()->fetchAssociative(<<<'SQL'
            SELECT (SELECT COUNT(*) FROM report) AS reports, (SELECT COUNT(*) FROM messenger_messages) AS messages
            SQL);
    }

    /**
     * @return list<mixed> la file de chaque message gardé
     */
    private function queues(): array
    {
        return $this->connection()->fetchFirstColumn('SELECT queue_name FROM messenger_messages');
    }

    private function messageId(): mixed
    {
        return $this->connection()->fetchOne('SELECT id FROM messenger_messages');
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
