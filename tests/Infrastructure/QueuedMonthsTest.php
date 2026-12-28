<?php

namespace App\Tests\Infrastructure;

use App\Application\Port\ChangedMonths;
use App\Application\Projection\MonthChanged;
use App\Domain\Month;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

final class QueuedMonthsTest extends KernelTestCase
{
    public function testEqualMonthsCountOnce(): void
    {
        $this->announce('2027-03', '2027-03');

        self::assertSame(['2027-03-01' => 1], $this->revisions());
        self::assertEquals([new MonthChanged('2027-03')], $this->messages());
    }

    public function testMonthsAreTakenInCalendarOrder(): void
    {
        $this->announce('2027-04', '2026-12', '2027-04', '2027-03');

        self::assertSame(['2026-12-01' => 1, '2027-03-01' => 1, '2027-04-01' => 1], $this->revisions());
        self::assertEquals([new MonthChanged('2026-12'), new MonthChanged('2027-03'), new MonthChanged('2027-04')], $this->messages());
    }

    public function testEachAnnouncementRaisesTheRevision(): void
    {
        $this->announce('2027-03');
        $this->announce('2027-03', '2027-04');

        self::assertSame(['2027-03-01' => 2, '2027-04-01' => 1], $this->revisions());
        self::assertCount(3, $this->messages());
    }

    private function announce(string ...$months): void
    {
        self::getContainer()->get(ChangedMonths::class)->announce(...array_map(Month::fromString(...), $months));
    }

    /**
     * @return array<string, int>
     */
    private function revisions(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllKeyValue('SELECT month, revision FROM expense_month ORDER BY month');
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
