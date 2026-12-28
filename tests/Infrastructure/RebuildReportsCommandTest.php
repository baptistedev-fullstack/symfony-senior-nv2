<?php

namespace App\Tests\Infrastructure;

use App\Application\Projection\MonthChanged;
use App\Tests\Support\DrainsQueue;
use App\Tests\Support\ExpenseActions;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

final class RebuildReportsCommandTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use DrainsQueue;
    use ExpenseActions;

    protected function setUp(): void
    {
        self::mockTime('2027-05-10 12:00');
    }

    public function testRebuildAllSendsOneMessagePerMonth(): void
    {
        $this->useThreeMonths();

        $command = $this->rebuild(['--all' => true]);

        self::assertSame(0, $command->getStatusCode());
        self::assertStringContainsString('3 mois', $command->getDisplay());
        self::assertEquals(
            [new MonthChanged('2027-02', true), new MonthChanged('2027-03', true), new MonthChanged('2027-04', true)],
            $this->messages(),
        );
    }

    public function testRebuildOneMonth(): void
    {
        $this->useThreeMonths();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE report_line SET cents = 1');

        $command = $this->rebuild(['month' => '2027-03']);
        self::assertSame(0, $command->getStatusCode());
        self::assertStringContainsString('1 mois', $command->getDisplay());
        self::drain();

        self::assertSame(200, self::report('2027-03')->totalCents());
        self::assertSame(1, self::report('2027-04')->totalCents());
    }

    public function testRebuildAllWithoutAnyExpense(): void
    {
        $command = $this->rebuild(['--all' => true]);

        self::assertSame(0, $command->getStatusCode());
        self::assertStringContainsString('0 mois', $command->getDisplay());
        self::assertSame([], $this->messages());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function refusedInputs(): iterable
    {
        yield 'ni mois ni --all' => [[], 'Indiquez un mois ou --all'];
        yield 'un mois et --all' => [['month' => '2027-03', '--all' => true], 'Indiquez un mois ou --all'];
        yield 'mois mal écrit' => [['month' => '2027-13'], 'AAAA-MM'];
        yield 'année 0' => [['month' => '0000-03'], 'AAAA-MM'];
        yield 'mois vide' => [['month' => ''], 'AAAA-MM'];
        yield 'mois jamais utilisé' => [['month' => '2027-01'], 'Aucune dépense n’a jamais été enregistrée'];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('refusedInputs')]
    public function testARefusedInputSendsNothing(array $input, string $message): void
    {
        $this->useThreeMonths();

        $command = $this->rebuild($input);

        self::assertSame(1, $command->getStatusCode());
        self::assertStringContainsString($message, $command->getErrorOutput());
        self::assertSame([], $this->messages());
    }

    private function useThreeMonths(): void
    {
        self::record('2027-04-12', 100);
        self::record('2027-02-12', 300);
        self::record('2027-03-12', 200);
        self::drain();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function rebuild(array $input): CommandTester
    {
        $command = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('app:reports:rebuild'));
        // Assez large pour qu'un message ne soit pas coupé en deux lignes.
        putenv('COLUMNS=200');
        try {
            $command->execute($input, ['capture_stderr_separately' => true]);
        } finally {
            putenv('COLUMNS');
        }

        return $command;
    }

    /**
     * @return list<object>
     */
    private function messages(): array
    {
        $queue = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(ListableReceiverInterface::class, $queue);

        return array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), array_values([...$queue->all()]));
    }
}
