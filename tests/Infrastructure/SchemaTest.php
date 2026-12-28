<?php

namespace App\Tests\Infrastructure;

use App\Infrastructure\Persistence\ProjectionSchema;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * « composer test » compare déjà la base au schéma déclaré. Ici, ce que la suite du projet attend de PostgreSQL.
 */
final class SchemaTest extends KernelTestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testTheTablesHoldTheExpectedTypes(): void
    {
        $columns = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT table_name || '.' || column_name || ' ' || data_type || CASE is_nullable WHEN 'YES' THEN ' null' ELSE '' END
            FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name IN ('expense', 'expense_month', 'report', 'report_line')
            SQL);

        self::assertEqualsCanonicalizing([
            'expense.id uuid',
            'expense.day date',
            'expense.category character varying',
            'expense.cents integer',
            'expense.label character varying',
            'expense.version integer',
            'expense_month.month date',
            'expense_month.revision integer',
            'report.month date',
            'report.revision integer',
            'report.computed_at timestamp with time zone',
            'report_line.month date',
            'report_line.category character varying',
            'report_line.cents bigint',
        ], $columns);
    }

    /**
     * Les tables sans entité : une colonne non déclarée à Doctrine disparaîtrait à la prochaine migration générée.
     * Seuls les noms de colonnes sont comparés, ni les types ni les clés. « doctrine:schema:validate », lancé par
     * « composer test » hors de PHPUnit, vérifie déjà cela et davantage.
     */
    public function testTheTablesWithoutEntityAreDeclaredAsInTheDatabase(): void
    {
        $event = new GenerateSchemaEventArgs(self::getContainer()->get(EntityManagerInterface::class), new Schema());
        (new ProjectionSchema())->postGenerateSchema($event);

        $declared = [];
        foreach ($event->getSchema()->getTables() as $table) {
            foreach ($table->getColumns() as $column) {
                $declared[] = $table->getObjectName()->getUnqualifiedName()->getValue().'.'.$column->getObjectName()->getIdentifier()->getValue();
            }
        }

        self::assertEqualsCanonicalizing($this->connection->fetchFirstColumn(<<<'SQL'
            SELECT table_name || '.' || column_name FROM information_schema.columns
            WHERE table_schema = 'public' AND table_name IN ('expense_month', 'report', 'report_line')
            SQL), $declared);
    }

    public function testDeletingAReportDeletesItsLinesOnly(): void
    {
        $this->connection->executeStatement("INSERT INTO expense_month (month, revision) VALUES ('2027-03-01', 4)");
        $this->connection->executeStatement("INSERT INTO report (month, revision, computed_at) VALUES ('2027-03-01', 4, now()), ('2027-04-01', 1, now())");
        $this->connection->executeStatement("INSERT INTO report_line (month, category, cents) VALUES ('2027-03-01', 'courses', 1250), ('2027-04-01', 'courses', 900)");

        $this->connection->executeStatement("DELETE FROM report WHERE month = '2027-03-01'");

        self::assertSame(['2027-04-01'], $this->connection->fetchFirstColumn('SELECT month FROM report_line'));
        // La révision appartient à l'écriture : supprimer un rapport ne la touche pas.
        self::assertSame(4, $this->connection->fetchOne("SELECT revision FROM expense_month WHERE month = '2027-03-01'"));
    }
}
