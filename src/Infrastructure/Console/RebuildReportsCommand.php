<?php

namespace App\Infrastructure\Console;

use App\Application\Projection\MonthChanged;
use App\Domain\Month;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\BatchDispatcher;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:reports:rebuild',
    description: 'Demande au worker de recalculer un rapport, ou tous',
)]
final readonly class RebuildReportsCommand
{
    public function __construct(
        private Connection $connection,
        #[Target('event.bus')]
        private MessageBusInterface $eventBus,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Mois à recalculer, AAAA-MM')] ?string $month = null,
        #[Option('Recalcule tous les mois')] bool $all = false,
    ): int {
        if ($all === (null !== $month)) {
            return self::refuse($io, 'Indiquez un mois ou --all, pas les deux.');
        }

        $months = $this->usedMonths();
        if (null !== $month) {
            try {
                $asked = Month::fromString($month)->value;
            } catch (\InvalidArgumentException) {
                return self::refuse($io, 'Mois invalide : écrivez-le au format AAAA-MM.');
            }
            if (!\in_array($asked, $months, true)) {
                return self::refuse($io, \sprintf('Aucune dépense n’a jamais été enregistrée pour %s.', $asked));
            }
            $months = [$asked];
        }

        new BatchDispatcher($this->eventBus)->dispatch(
            array_map(static fn (string $month): MonthChanged => new MonthChanged($month, force: true), $months),
        );
        $io->writeln(\sprintf('Recalcul demandé au worker : %d mois.', \count($months)));

        return Command::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function usedMonths(): array
    {
        return $this->connection->fetchFirstColumn("SELECT to_char(month, 'YYYY-MM') FROM expense_month ORDER BY month");
    }

    private static function refuse(SymfonyStyle $io, string $message): int
    {
        $io->getErrorStyle()->error($message);

        return Command::FAILURE;
    }
}
