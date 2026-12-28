<?php

namespace App\Infrastructure\Persistence;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

/**
 * Déclare les tables sans entité, lues et écrites en SQL. Sans cela, chaque migration générée voudrait les supprimer.
 *
 * « month » est toujours le premier jour du mois.
 */
#[AsDoctrineListener(ToolEvents::postGenerateSchema)]
final readonly class ProjectionSchema
{
    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $event->setSchema(
            $event->getSchema()->edit()
                ->addTable($this->expenseMonth())
                ->addTable($this->report())
                ->addTable($this->reportLine())
                ->create(),
        );
    }

    /**
     * Le nombre de changements de chaque mois. Il appartient à l'écriture : supprimer un rapport ne le touche pas.
     */
    private function expenseMonth(): Table
    {
        return Table::editor()
            ->setUnquotedName('expense_month')
            ->setColumns(self::column('month', Types::DATE_IMMUTABLE), self::column('revision', Types::INTEGER))
            ->setPrimaryKeyConstraint(self::primaryKey('month'))
            ->create();
    }

    private function report(): Table
    {
        return Table::editor()
            ->setUnquotedName('report')
            ->setColumns(
                self::column('month', Types::DATE_IMMUTABLE),
                self::column('revision', Types::INTEGER),
                self::column('computed_at', Types::DATETIMETZ_IMMUTABLE),
            )
            ->setPrimaryKeyConstraint(self::primaryKey('month'))
            ->create();
    }

    private function reportLine(): Table
    {
        return Table::editor()
            ->setUnquotedName('report_line')
            ->setColumns(
                self::column('month', Types::DATE_IMMUTABLE),
                Column::editor()->setUnquotedName('category')->setTypeName(Types::STRING)->setLength(20)->create(),
                self::column('cents', Types::BIGINT),
            )
            ->setPrimaryKeyConstraint(self::primaryKey('month', 'category'))
            ->setForeignKeyConstraints(
                ForeignKeyConstraint::editor()
                    ->setUnquotedName('report_line_month')
                    ->setUnquotedReferencingColumnNames('month')
                    ->setUnquotedReferencedTableName('report')
                    ->setUnquotedReferencedColumnNames('month')
                    ->setOnDeleteAction(ReferentialAction::CASCADE)
                    ->create(),
            )
            ->create();
    }

    /**
     * @param non-empty-string $name
     */
    private static function column(string $name, string $type): Column
    {
        return Column::editor()->setUnquotedName($name)->setTypeName($type)->create();
    }

    /**
     * @param non-empty-string $first
     * @param non-empty-string ...$others
     */
    private static function primaryKey(string $first, string ...$others): PrimaryKeyConstraint
    {
        return PrimaryKeyConstraint::editor()->setUnquotedColumnNames($first, ...$others)->create();
    }
}
