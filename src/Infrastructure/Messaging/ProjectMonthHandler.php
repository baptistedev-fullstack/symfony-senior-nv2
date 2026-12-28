<?php

namespace App\Infrastructure\Messaging;

use App\Application\Projection\MonthChanged;
use App\Domain\Month;
use App\Infrastructure\ReadModel\MonthProjector;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'event.bus')]
final readonly class ProjectMonthHandler
{
    public function __construct(private MonthProjector $projector)
    {
    }

    public function __invoke(MonthChanged $message): void
    {
        // Un mois illisible échoue comme une panne. Avec UnrecoverableMessageHandlingException, il irait plus vite dans
        // « failed », mais Messenger le supprimerait au premier rejeu.
        $this->projector->project(Month::fromString($message->month), $message->force);
    }
}
