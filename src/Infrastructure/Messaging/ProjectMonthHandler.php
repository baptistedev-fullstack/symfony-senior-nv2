<?php

namespace App\Infrastructure\Messaging;

use App\Application\Projection\MonthChanged;
use App\Domain\Month;
use App\Infrastructure\ReadModel\MonthProjector;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;

#[AsMessageHandler(bus: 'event.bus')]
final readonly class ProjectMonthHandler
{
    public function __construct(private MonthProjector $projector)
    {
    }

    public function __invoke(MonthChanged $message): void
    {
        try {
            $month = Month::fromString($message->month);
        } catch (\InvalidArgumentException $error) {
            // Recommencer n'y changerait rien : le message va tout de suite dans « failed ».
            throw new UnrecoverableMessageHandlingException($error->getMessage(), previous: $error);
        }

        $this->projector->project($month, $message->force);
    }
}
