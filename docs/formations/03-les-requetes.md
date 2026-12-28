# 3. Les requêtes

Une **requête** pose une question. Elle ne change rien, et elle a une réponse. Le mot désigne ici un objet PHP, à ne pas confondre avec une requête HTTP (la demande du navigateur) ni avec une requête SQL (la demande faite à la base).

### La liste des requêtes

| Requête | Ce qu'elle contient | Réponse | Lit |
|---|---|---|---|
| [ListExpenses](../../src/Application/Query/ListExpenses.php) | `month` | Une liste d'[ExpenseLine](../../src/Application/Query/ExpenseLine.php) | `expense` |
| [ViewExpense](../../src/Application/Query/ViewExpense.php) | `id` | Une [ExpenseLine](../../src/Application/Query/ExpenseLine.php), ou `null` | `expense` |
| [ViewReport](../../src/Application/Query/ViewReport.php) | `month` | Un [MonthReport](../../src/Application/Query/MonthReport.php) | La projection |
| [ViewYear](../../src/Application/Query/ViewYear.php) | `year` | Un [YearReport](../../src/Application/Query/YearReport.php) | La projection |

## Du SQL direct

Voici un handler de lecture, presque entier ([ListExpensesHandler](../../src/Infrastructure/ReadModel/ListExpensesHandler.php)) :

```php
public function __invoke(ListExpenses $query): array
{
    $rows = $this->connection->fetchAllAssociative(
        'SELECT '.ExpenseRow::COLUMNS.' FROM expense WHERE day >= ? AND day < ? ORDER BY day DESC, id',
        [$query->month->firstDay()->format('Y-m-d'), $query->month->next()->firstDay()->format('Y-m-d')],
    );

    return array_map(ExpenseRow::toLine(...), $rows);
}
```

Pas d'entité, pas de port, pas de règle. Une requête SQL, puis de petits objets. `$this->connection` est la connexion de **DBAL**, la couche de Doctrine qui envoie du SQL. L'**ORM**, la couche au-dessus qui relie des classes à des tables, ne sert qu'à l'écriture.

**Pourquoi se passer de l'ORM ici ?** Par défaut, il charge des objets qu'il surveille, pour enregistrer leurs changements. Une lecture n'a aucun changement à enregistrer. L'ORM sait aussi rendre des tableaux ou de petits objets, mais il faudrait alors écrire une requête presque identique au SQL : autant écrire le SQL.

**Pourquoi se passer du métier ?** `Expense` protège des règles d'écriture. Pour afficher une dépense déjà enregistrée, il n'y a plus rien à protéger.

### Des objets de résultat

[ExpenseLine](../../src/Application/Query/ExpenseLine.php) contient ce que la page affiche, plus `id` et `version`, dont les liens et les formulaires ont besoin. Ces classes sont `readonly` : on les lit, on ne les modifie pas. Elles n'ont pas de méthode qui change ou enregistre quoi que ce soit.

`MonthReport` sait quand même calculer : le total, et l'écart avec le mois précédent. Ce sont des calculs d'affichage, faits à la lecture ([fiche 4](04-la-projection.md#lécart-se-calcule-à-la-lecture)).

### Où vont ces classes ?

| Quoi | Où | Pourquoi |
|---|---|---|
| La question et la réponse | `src/Application/Query/` | Elles disent ce que l'application sait répondre, sans technique |
| Le handler | `src/Infrastructure/ReadModel/` | Il est écrit en SQL : c'est de la technique |

Les handlers de commande sont, eux, dans `Application`, car ils passent par des ports. Une lecture n'a pas de port : l'interface n'aurait qu'une version, et le SQL est tout ce qu'il y a à dire.

## Poser une question

Un bus Messenger ne rend pas la réponse directement : il la range dans une enveloppe. [Queries](../../src/Infrastructure/Messaging/Queries.php) la sort, avec l'aide de `HandleTrait`, fourni par Symfony :

```php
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
```

Le contrôleur écrit `$this->queries->ask(new ViewReport($month))`. Pour PHP, le résultat est `mixed`, c'est-à-dire n'importe quoi. Le commentaire donne le vrai type à **PHPStan**, l'outil qui cherche des erreurs sans exécuter le code : « une `Query` de `MonthReport` répond un `MonthReport` ».

## La base refuse qu'une requête écrive

« Une requête ne change rien » : comment en être sûr ? Une relecture attentive ne suffit pas toujours. Ici, PostgreSQL s'en charge. [ReadOnlyQueries](../../src/Infrastructure/Messaging/ReadOnlyQueries.php) entoure chaque requête d'une transaction **en lecture seule** :

```php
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
```

Une ligne suffit à le brancher, grâce à un attribut nouveau dans Symfony 8.2 :

```php
#[AsMessageMiddleware(bus: 'query.bus')]
```

Un handler de lecture qui ferait un `INSERT` recevrait l'erreur « read-only transaction ». [ReadOnlyQueriesTest](../../tests/Infrastructure/ReadOnlyQueriesTest.php) l'essaie avec un handler fautif. Dans le [terminal de développement](index.md#deux-terminaux) :

```bash
docker compose run --rm app vendor/bin/phpunit --filter testAQueryCannotWrite
```

Le test réussit. Retirez la ligne `SET TRANSACTION READ ONLY` et relancez : il échoue avec « L'écriture devait être refusée ». Remettez-la avec `git restore src/Infrastructure/Messaging/ReadOnlyQueries.php`.

**Ce que cela ne couvre pas** : une lecture faite hors de `query.bus`. [EntryPointsTest](../../tests/Infrastructure/EntryPointsTest.php) empêche donc les contrôleurs d'ouvrir eux-mêmes une connexion. Deux classes y ont droit, avec une raison : la page de santé, et la commande de reconstruction.

## La liste n'a pas de projection

Le rapport lit une projection. La liste des dépenses, elle, lit la table `expense`, celle de l'écriture. C'est voulu :

- **la personne voit sa saisie tout de suite.** Avec une projection, elle cliquerait sur « Ajouter » et ne trouverait pas sa dépense dans la liste ;
- **il n'y a rien à calculer.** La table a déjà la bonne forme. Une copie n'apporterait qu'un retard.

Une projection se justifie par une lecture difficile, pas par principe. Séparer les modèles ne veut pas dire séparer toutes les tables.

**La limite** : la liste d'un mois n'a pas de pages. Tout le mois est chargé d'un coup.

## Une question, une seule lecture

Le rapport montre deux mois : celui demandé, et le précédent pour l'écart. [ViewReportHandler](../../src/Infrastructure/ReadModel/ViewReportHandler.php) les lit avec un seul `SELECT`. Avec deux, un calcul fini entre les deux lectures montrerait deux moments différents de la base. `testAReportIsReadInOneQuery`, dans [QueriesTest](../../tests/Infrastructure/QueriesTest.php), le vérifie.

## À retenir

- Une requête a une réponse et ne change rien. PostgreSQL le garantit pour tout ce qui passe par `query.bus`.
- Côté lecture : du SQL et de petits objets. Ni entité, ni règle.
- Une lecture simple n'a pas besoin de projection.
