<?php

namespace App\Tests\Infrastructure;

use App\Application\Command\RecordExpense;
use App\Application\Command\RemoveExpense;
use App\Application\Projection\MonthChanged;
use App\Application\Query\ViewExpense;
use App\Domain\Category;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

final class BusesTest extends KernelTestCase
{
    use ClockSensitiveTrait;

    private const ID = '01943f2e-7c00-7000-8000-000000000001';

    /**
     * @return iterable<string, array{string, object}>
     */
    public static function misplacedMessages(): iterable
    {
        $messages = [
            'command.bus' => new RemoveExpense(self::ID, 1),
            'query.bus' => new ViewExpense(self::ID),
            'event.bus' => new MonthChanged('2027-03'),
        ];
        foreach (array_keys($messages) as $bus) {
            foreach ($messages as $owner => $message) {
                if ($bus !== $owner) {
                    yield "$bus, message de $owner" => [$bus, $message];
                }
            }
        }
    }

    #[DataProvider('misplacedMessages')]
    public function testEachBusRefusesTheMessagesOfTheOthers(string $bus, object $message): void
    {
        $messageBus = self::getContainer()->get($bus);
        self::assertInstanceOf(MessageBusInterface::class, $messageBus);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('This bus only dispatches messages of type');

        $messageBus->dispatch($message);
    }

    public function testTheMessageHoldsOnlyTheMonth(): void
    {
        self::mockTime('2027-05-10 12:00');
        $day = new \DateTimeImmutable('2027-03-12', new \DateTimeZone('UTC'));
        self::getContainer()->get('command.bus')->dispatch(new RecordExpense(self::ID, 98765, $day, Category::Health, 'Pharmacie'));

        $stored = self::getContainer()->get(Connection::class)->fetchOne("SELECT body || headers FROM messenger_messages WHERE queue_name = 'default'");
        self::assertIsString($stored);
        self::assertStringContainsString('2027-03', $stored);
        foreach (['Pharmacie', '98765', 'sante', self::ID] as $private) {
            self::assertStringNotContainsString($private, $stored);
        }

        $envelopes = [...self::getContainer()->get('messenger.transport.async')->get()];
        self::assertCount(1, $envelopes);
        self::assertEquals(new MonthChanged('2027-03'), $envelopes[0]->getMessage());
    }

    public function testAFailingMonthIsRetriedFiveTimes(): void
    {
        $strategy = self::getContainer()->get('messenger.retry.multiplier_retry_strategy.async');
        $afterRetries = static fn (int $count): Envelope => new Envelope(new MonthChanged('2027-03'), [new RedeliveryStamp($count)]);

        foreach ([1000, 3000, 9000, 27000, 81000] as $retries => $delay) {
            self::assertTrue($strategy->isRetryable($afterRetries($retries)));
            // Symfony ajoute au plus 10 % de hasard, pour que des échecs simultanés ne reviennent pas ensemble.
            self::assertEqualsWithDelta($delay, $strategy->getWaitingTime($afterRetries($retries)), $delay / 10 + 1);
        }
        self::assertFalse($strategy->isRetryable($afterRetries(5)));
    }
}
