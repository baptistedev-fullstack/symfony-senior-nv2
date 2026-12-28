<?php

namespace App\Infrastructure\Persistence;

use App\Application\Port\Expenses;
use App\Application\Refusal\ExpenseAlreadyRecorded;
use App\Domain\Expense;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Chaque méthode détache la ligne qu'elle a utilisée : Doctrine n'en garde aucune en mémoire,
 * donc la suivante relit toujours la base, et un identifiant déjà pris est refusé par PostgreSQL.
 *
 * Après une autre erreur SQL, l'EntityManager reste fermé jusqu'à la remise à zéro des services, que Symfony fait
 * entre deux requêtes et entre deux messages.
 */
final readonly class DoctrineExpenses implements Expenses
{
    public function __construct(
        private ManagerRegistry $registry,
        private ExpenseTranslator $translator,
    ) {
    }

    public function add(Expense $expense): void
    {
        $record = new ExpenseRecord();
        $this->translator->copy($expense, $record);
        $manager = $this->manager();

        try {
            $manager->persist($record);
            $manager->flush();
        } catch (UniqueConstraintViolationException $error) {
            // Doctrine a fermé son EntityManager : il en faut un neuf pour la commande suivante.
            $this->registry->resetManager();

            throw new ExpenseAlreadyRecorded(previous: $error);
        }
        $manager->detach($record);
    }

    public function getForChange(string $id): ?Expense
    {
        $manager = $this->manager();
        $record = $manager->find(ExpenseRecord::class, $id, LockMode::PESSIMISTIC_WRITE);
        if (null === $record) {
            return null;
        }
        $manager->detach($record);

        return $this->translator->toDomain($record);
    }

    public function save(Expense $expense): void
    {
        $manager = $this->manager();
        $record = $manager->find(ExpenseRecord::class, $expense->id)
            ?? throw new \LogicException('Seule une dépense déjà ajoutée peut être enregistrée.');

        $this->translator->copy($expense, $record);
        $manager->flush();
        $manager->detach($record);
    }

    public function remove(Expense $expense): void
    {
        $manager = $this->manager();
        $record = $manager->find(ExpenseRecord::class, $expense->id);
        if (null !== $record) {
            $manager->remove($record);
            $manager->flush();
        }
    }

    /**
     * Demandé à chaque appel : après un refus, l'ancien ne sert plus.
     */
    private function manager(): EntityManagerInterface
    {
        $manager = $this->registry->getManager();
        \assert($manager instanceof EntityManagerInterface);

        return $manager;
    }
}
