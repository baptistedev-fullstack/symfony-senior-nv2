<?php

namespace App\Infrastructure\Messaging;

use App\Application\Query\Query;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Pose une question sur le bus des requêtes et rend sa réponse, avec son type.
 */
final class Queries
{
    use HandleTrait;

    public function __construct(#[Target('query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    /**
     * @template TAnswer
     *
     * @param Query<TAnswer> $query
     *
     * @return TAnswer
     */
    public function ask(Query $query): mixed
    {
        return $this->handle($query);
    }
}
