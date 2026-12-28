<?php

namespace App\Infrastructure\Messaging;

use Doctrine\DBAL\Connection;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;

/**
 * PostgreSQL lui-même refuse qu'une requête écrive.
 */
#[AsMessageMiddleware(bus: 'query.bus')]
final readonly class ReadOnlyQueries implements MiddlewareInterface
{
    public function __construct(private Connection $connection)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $this->connection->beginTransaction();
        try {
            $this->connection->executeStatement('SET TRANSACTION READ ONLY');

            return $stack->next()->handle($envelope, $stack);
        } finally {
            // Jamais commit() : il n'y a rien à garder, et après une erreur il échouerait en cachant la première.
            // Une connexion perdue n'a plus de transaction : rollBack() échouerait à son tour.
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        }
    }
}
