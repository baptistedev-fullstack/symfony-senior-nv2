-- Lancé par mesurer.sh avec -v depenses=<nombre>, sur les tables créées par les migrations. Écrit une ligne de tableau.
--
-- Chaque durée est la médiane de cinq essais, après un premier qui n'est pas compté. Elle est prise par PostgreSQL
-- autour de la requête et de sa validation : analyse et plan compris, sans réseau ni PHP.
\set ON_ERROR_STOP on
SET client_min_messages = warning;

CREATE TEMP TABLE mesures (nom text PRIMARY KEY, ms numeric);

-- Une procédure, car elle peut valider : l'écriture sur le disque compte dans les deux recalculs.
CREATE PROCEDURE mesurer(quoi text, requete text) LANGUAGE plpgsql AS $$
DECLARE
    debut timestamptz;
    durees double precision[] := '{}';
BEGIN
    FOR essai IN 0..5 LOOP
        debut := clock_timestamp();
        EXECUTE requete;
        COMMIT;
        IF essai > 0 THEN
            durees := durees || extract(epoch FROM clock_timestamp() - debut)::double precision * 1000;
        END IF;
    END LOOP;
    INSERT INTO mesures SELECT quoi, percentile_cont(0.5) WITHIN GROUP (ORDER BY duree) FROM unnest(durees) AS duree;
END $$;

-- Des dépenses réparties sur dix ans, toujours les mêmes d'un lancement à l'autre.
SELECT setseed(0.5) \g /dev/null
INSERT INTO expense (id, day, category, cents, label, version)
SELECT gen_random_uuid(), date '2017-01-01' + floor(random() * 3652)::int,
    (ARRAY['courses', 'logement', 'transport', 'sante', 'loisirs', 'autres'])[1 + floor(random() * 6)::int],
    1 + floor(random() * 10000)::int, 'Une dépense quelconque', 1
FROM generate_series(1, :depenses);
INSERT INTO expense_month SELECT DISTINCT date_trunc('month', day)::date, 1 FROM expense;
INSERT INTO report SELECT month, revision, now() FROM expense_month;
INSERT INTO report_line SELECT date_trunc('month', day)::date, category, sum(cents) FROM expense GROUP BY 1, 2;
CREATE MATERIALIZED VIEW totaux AS
SELECT date_trunc('month', day)::date AS month, category, sum(cents) AS cents FROM expense GROUP BY 1, 2;
VACUUM ANALYZE expense, expense_month, report, report_line, totaux;

-- Les deux projections sont les requêtes de ViewReportHandler et de ViewYearHandler, à la valeur près : MeasuredQueriesTest
-- le vérifie. Elles lisent aussi l'état de chaque rapport, dont un GROUP BY n'a pas besoin : il est toujours à jour.
-- La page d'un mois montre l'écart avec le mois précédent : elle lit deux mois.
CALL mesurer('mois, GROUP BY', $$
    SELECT day >= '2024-03-01' AS asked, category, SUM(cents) AS cents
    FROM expense
    WHERE day >= '2024-02-01' AND day < '2024-04-01'
    GROUP BY 1, 2$$);
CALL mesurer('mois, projection', $$
    SELECT m.month = CAST('2024-03-01' AS date) AS asked, m.revision AS wanted, r.revision AS have, r.computed_at, l.category, l.cents
    FROM expense_month m
    LEFT JOIN report r ON r.month = m.month
    LEFT JOIN report_line l ON l.month = r.month
    WHERE m.month IN (CAST('2024-03-01' AS date), CAST(CAST('2024-03-01' AS date) - INTERVAL '1 month' AS date))$$);
CALL mesurer('année, GROUP BY', $$
    SELECT to_char(date_trunc('month', day), 'YYYY-MM'), SUM(cents) AS cents
    FROM expense
    WHERE day >= '2024-01-01' AND day < '2025-01-01'
    GROUP BY date_trunc('month', day)$$);
CALL mesurer('année, projection', $$
    SELECT to_char(m.month, 'YYYY-MM'), m.revision AS wanted, r.revision AS have, CAST(COALESCE(SUM(l.cents), 0) AS bigint) AS cents
    FROM expense_month m
    LEFT JOIN report r ON r.month = m.month
    LEFT JOIN report_line l ON l.month = r.month
    WHERE m.month BETWEEN '2024-01-01' AND '2024-12-01'
    GROUP BY m.month, r.month$$);
-- Le travail de MonthProjector : verrou, révision, somme, remplacement du rapport.
CALL mesurer('recalcul', $$
    SELECT pg_advisory_xact_lock(7201, 202403);
    SELECT revision FROM expense_month WHERE month = '2024-03-01';
    DELETE FROM report WHERE month = '2024-03-01';
    INSERT INTO report VALUES ('2024-03-01', 1, now());
    INSERT INTO report_line SELECT '2024-03-01', category, sum(cents) FROM expense
        WHERE day >= '2024-03-01' AND day < '2024-04-01' GROUP BY category$$);
CALL mesurer('vue matérialisée', 'REFRESH MATERIALIZED VIEW totaux');

-- Des durées de requêtes qui ne répondraient pas la même chose ne se compareraient pas.
DO $$ BEGIN
    IF (SELECT count(*) FROM report_line) = 0 OR EXISTS (
        (TABLE report_line EXCEPT TABLE totaux) UNION ALL (TABLE totaux EXCEPT TABLE report_line)
    ) THEN RAISE EXCEPTION 'La projection et le GROUP BY donnent des totaux différents.'; END IF;
END $$;

\pset format unaligned
\pset tuples_only on
\pset fieldsep ' | '
SELECT '| ' || replace(to_char(:depenses, 'FM9,999,999'), ',', ' ') || ' | '
    || string_agg(replace(CASE WHEN ms < 10 THEN round(ms, 2) ELSE round(ms) END::text, '.', ',') || ' ms', ' | '
        ORDER BY array_position(ARRAY['mois, GROUP BY', 'mois, projection', 'année, GROUP BY', 'année, projection', 'recalcul', 'vue matérialisée'], nom))
    || ' |'
FROM mesures;

DROP MATERIALIZED VIEW totaux;
DROP PROCEDURE mesurer;
TRUNCATE expense, expense_month, report CASCADE;
