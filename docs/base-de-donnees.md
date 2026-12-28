# La base de données

PostgreSQL 16. Deux tables appartiennent à l'écriture, deux à la lecture, deux à la technique.

```mermaid
erDiagram
    expense }o..|| expense_month : "compte dans"
    expense_month |o..o| report : "comparée à"
    report ||--o{ report_line : "contient"
    expense {
        uuid id PK
        date day
        varchar category
        int cents
        varchar label
        int version
    }
    expense_month {
        date month PK
        int revision
    }
    report {
        date month PK
        int revision
        timestamptz computed_at
    }
    report_line {
        date month PK
        varchar category PK
        bigint cents
    }
```

Les traits pointillés ne sont pas des clés étrangères : la base ne les vérifie pas. Le trait plein en est une.

## L'écriture

### `expense`

Une dépense, décrite par [ExpenseRecord](../src/Infrastructure/Persistence/ExpenseRecord.php). C'est la source de vérité : tout le reste, sauf les révisions, s'en déduit.

| Colonne | Ce qu'il faut savoir |
|---|---|
| `id` | Un UUID choisi par l'application avant l'enregistrement ([fiche 2](formations/02-les-commandes.md#lidentifiant-est-choisi-par-lappelant)) |
| `day` | Un jour, sans heure |
| `cents` | Des centimes entiers. Un nombre à virgule comme `0.1` n'est pas exact en informatique |
| `version` | Augmente à chaque correction ([fiche 2](formations/02-les-commandes.md#deux-onglets-une-dépense)) |

L'index `expense_day` trouve les dépenses d'un mois sans lire toute la table. La liste et le recalcul s'en servent.

### `expense_month`

Le nombre de changements de chaque mois. `month` est toujours le premier jour du mois. **Cette table appartient à l'écriture** : supprimer un rapport ne la touche pas, et rien dans l'application ne sait la refaire ([fiche 7](formations/07-reconstruire.md#ce-quon-ne-peut-pas-refaire)).

## La lecture

### `report` et `report_line`

La projection : un rapport par mois, et un total par catégorie utilisée. On peut les vider, puis les refaire avec `app:reports:rebuild --all`.

| Colonne | Ce qu'il faut savoir |
|---|---|
| `report.revision` | La révision comptée. Plus petite que celle d'`expense_month`, le rapport est en retard |
| `report.computed_at` | L'heure du calcul, montrée sur la page |
| `report_line.cents` | `bigint`, car une somme peut dépasser la limite d'un `int` : environ 21 millions d'euros en centimes |

Supprimer un rapport supprime ses lignes (`ON DELETE CASCADE`).

## La technique

- `messenger_messages` est la file. La colonne `queue_name` sépare les messages à traiter (`default`) des échecs (`failed`). La migration crée cette table : le réglage `auto_setup=0` interdit à Messenger de le faire lui-même au premier message.
- `doctrine_migration_versions` retient les migrations déjà jouées.

## Des tables sans entité

`expense_month`, `report` et `report_line` n'ont pas de classe : elles sont lues et écrites en SQL. Doctrine ne les connaîtrait donc pas, et chaque migration générée voudrait les supprimer.

[ProjectionSchema](../src/Infrastructure/Persistence/ProjectionSchema.php) les lui déclare :

```php
#[AsDoctrineListener(ToolEvents::postGenerateSchema)]
```

`doctrine:schema:validate` compare alors toutes les tables à la base, et `composer test:base` le lance avant les tests. [SchemaTest](../tests/Infrastructure/SchemaTest.php) complète ce contrôle.

## Les migrations

| Fichier | Ce qu'il fait |
|---|---|
| [Version20261228065545](../src/Migrations/Version20261228065545.php) | Toutes les tables |

Elle est dans `src/Migrations/`, réglé par [doctrine_migrations.yaml](../config/packages/doctrine_migrations.yaml). En production, le service `migrate` la joue avant le site et le worker ([docker.md](docker.md#la-production)).

## Regarder dans la base

Dans le [terminal de production](formations/index.md#deux-terminaux), où le site tourne et contient une dépense :

```bash
docker compose exec database psql -U app -d app -c '\d report_line'
```

Pour voir d'un coup les mois en retard. Aucune ligne : tout est à jour.

```bash
docker compose exec database psql -U app -d app -c 'SELECT m.month, m.revision AS voulue, r.revision AS comptee FROM expense_month m LEFT JOIN report r USING (month) WHERE r.revision IS DISTINCT FROM m.revision'
```

Les mêmes commandes marchent en développement, une fois les migrations jouées. La base de développement s'appelle aussi `app`, celle des tests `app_test`.

**Lire, oui. Écrire, non.** Une dépense modifiée en SQL n'augmente pas la révision : la page dirait « à jour » avec un ancien total ([fiche 7](formations/07-reconstruire.md#quand-force-est-nécessaire)).
