<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Category;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligne de la table, sans aucune règle. Seul ExpenseTranslator la lit ou l'écrit.
 */
#[ORM\Entity]
#[ORM\Table(name: 'expense')]
#[ORM\Index(name: 'expense_day', columns: ['day'])]
class ExpenseRecord
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\Column(type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $day;

    #[ORM\Column(length: 20)]
    public Category $category;

    #[ORM\Column]
    public int $cents;

    #[ORM\Column(length: 120)]
    public string $label;

    // Sans #[ORM\Version] : c'est le métier qui compte les versions, et la ligne est verrouillée avant d'être jugée.
    #[ORM\Column]
    public int $version;
}
