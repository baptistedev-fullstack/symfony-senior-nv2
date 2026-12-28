<?php

namespace App\Infrastructure\Messaging;

use App\Application\Port\ChangedMonths;
use App\Application\Projection\MonthChanged;
use App\Domain\Month;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Augmente la révision de chaque mois, puis place un message par mois dans la file. La file est dans la même base :
 * tout cela tient dans la transaction de la commande.
 */
final readonly class QueuedMonths implements ChangedMonths
{
    public function __construct(
        private Connection $connection,
        #[Target('event.bus')]
        private MessageBusInterface $eventBus,
    ) {
    }

    public function announce(Month ...$months): void
    {
        $firstDays = [];
        foreach ($months as $month) {
            $firstDays[$month->value] = $month->firstDay()->format('Y-m-d');
        }
        // Chaque révision verrouille son mois : dans un ordre commun, deux commandes ne s'attendent jamais l'une l'autre.
        ksort($firstDays);

        foreach ($firstDays as $firstDay) {
            $this->connection->executeStatement(<<<'SQL'
                INSERT INTO expense_month (month, revision) VALUES (?, 1)
                ON CONFLICT (month) DO UPDATE SET revision = expense_month.revision + 1
                SQL, [$firstDay]);
        }
        foreach (array_keys($firstDays) as $month) {
            $this->eventBus->dispatch(new MonthChanged($month));
        }
    }
}
