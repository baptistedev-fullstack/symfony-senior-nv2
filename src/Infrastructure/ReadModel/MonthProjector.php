<?php

namespace App\Infrastructure\ReadModel;

use App\Domain\Month;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Recalcule tout le rapport d'un mois à partir de ses dépenses.
 *
 * Aucune ligne des dépenses ni des révisions n'est verrouillée : une saisie n'attend jamais un calcul.
 */
final readonly class MonthProjector
{
    /** Un numéro choisi au hasard : il sépare ce verrou des autres verrous consultatifs de la base. */
    private const LOCK = 7201;

    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param bool $force recalcule même un rapport déjà à jour
     */
    public function project(Month $month, bool $force): void
    {
        $this->connection->transactional(function () use ($month, $force): void {
            $firstDay = $month->firstDay()->format('Y-m-d');

            // Avant toute lecture : sinon un calcul ancien pourrait s'écrire après un plus récent.
            $this->connection->executeQuery('SELECT pg_advisory_xact_lock(?, ?)', [self::LOCK, (int) $month->firstDay()->format('Ym')]);

            // La révision avant les dépenses : une saisie arrivée entre les deux est comptée, et le rapport
            // annoncé en retard. Dans l'autre ordre, elle manquerait dans un rapport annoncé à jour.
            $revision = $this->connection->fetchOne('SELECT revision FROM expense_month WHERE month = ?', [$firstDay]);
            if (false === $revision) {
                // Ce mois n'a jamais eu de dépense : il n'a pas de rapport.
                return;
            }
            if (!$force && $revision === $this->connection->fetchOne('SELECT revision FROM report WHERE month = ?', [$firstDay])) {
                return;
            }

            $cents = $this->connection->fetchAllKeyValue(
                'SELECT category, SUM(cents) FROM expense WHERE day >= ? AND day < ? GROUP BY category',
                [$firstDay, $month->next()->firstDay()->format('Y-m-d')],
            );

            // Supprime aussi les lignes du rapport. Un lecteur voit l'ancien rapport entier jusqu'à la validation.
            $this->connection->executeStatement('DELETE FROM report WHERE month = ?', [$firstDay]);
            $this->connection->insert('report', [
                'month' => $firstDay,
                'revision' => $revision,
                // L'horloge de l'application, lue ici : now() de PostgreSQL donnerait le début de la transaction,
                // avant l'attente du verrou.
                'computed_at' => $this->clock->now()->format(\DATE_ATOM),
            ]);
            foreach ($cents as $category => $sum) {
                $this->connection->insert('report_line', ['month' => $firstDay, 'category' => $category, 'cents' => $sum]);
            }
        });
    }
}
