# 8. Tester l'asynchrone

Un test ordinaire appelle le code, puis regarde le résultat. Ici, une partie du travail se fait plus tard, ailleurs. Trois difficultés :

1. savoir **quand** le worker a fini ;
2. provoquer **exprès** deux actions au même instant ;
3. ne pas se contenter de « le résultat est identique au précédent ».

## Quatre étages

| Étage | Commande | Ce qu'il prouve |
|---|---|---|
| Le métier et les commandes, sans framework | `composer test:domaine` | Les règles, et ce que chaque commande annonce |
| Avec PostgreSQL et la vraie file | `composer test` | La transaction, les projections, les pages, les courses |
| Le métier modifié exprès | `composer mutation` | Que les tests des règles détectent une erreur |
| La vraie image, avec de vrais workers | Les scripts `tests/verifier-*.sh` | Les pannes, la charge, l'arrêt et la reprise |

Toutes les commandes de cette fiche se lancent dans le [terminal de développement](index.md#deux-terminaux). Celles de Composer passent par l'image : `docker compose run --rm app composer test`. Les scripts se lancent directement, avec `bash`.

Au premier étage, une commande est testée avec deux ports en mémoire. [InMemoryExpenses](../../tests/Support/Memory/InMemoryExpenses.php) garde les dépenses dans un tableau, et [RecordedMonths](../../tests/Support/Memory/RecordedMonths.php) note les mois annoncés. Une fausse base peut mentir : [ExpensesContract](../../tests/Contract/ExpensesContract.php) fait donc passer les mêmes tests à la version en mémoire et à celle de PostgreSQL.

## Vider la file

Une mauvaise idée : attendre deux secondes, puis regarder. Trop court, le test échoue parfois. Trop long, la suite devient lente.

Ici, le test lance lui-même la vraie commande du worker, dans son propre processus, et lui demande de s'arrêter quand la file est vide ([DrainsQueue](../../tests/Support/DrainsQueue.php)) :

```php
private static function drain(): void
{
    $worker = new CommandTester(new Application(self::$kernel ?? self::bootKernel())->find('messenger:consume'));

    self::assertSame(0, $worker->execute(['receivers' => ['async'], '--stop-when-empty' => true]), $worker->getDisplay());
}
```

Le test choisit donc le moment du calcul. Il peut regarder **avant** et **après** :

```php
// Exemple : la forme d'un test de retard.
self::record('2027-03-12', 1250);
self::assertSame(ReportState::Pending, self::report('2027-03')->state);
self::drain();
self::assertSame(ReportState::UpToDate, self::report('2027-03')->state);
```

Messenger propose aussi `sync://` (traiter tout de suite) et `in-memory://` (garder en mémoire). Ils sont plus simples, mais **ils cacheraient ce qu'on veut voir** : avec `sync://`, il n'y a plus de retard. Avec `in-memory://`, le message n'est plus dans la transaction de PostgreSQL. Ici, les tests gardent le même transport que la production.

## Des totaux écrits à la main

Un test qui recalcule le total avec le même SQL que le programme ferait la même erreur que lui. Les totaux attendus sont donc écrits en toutes lettres, dans [ProjectionTest](../../tests/Infrastructure/ProjectionTest.php) :

```php
self::record('2027-03-01', 1250);
self::record('2027-03-31', 750);
self::record('2027-03-12', 3000, Category::Transport);
```

```php
self::assertSame(2000, $march->cents(Category::Groceries));
self::assertSame(3000, $march->cents(Category::Transport));
self::assertSame(5000, $march->totalCents());
```

Des dépenses du 28 février et du 1er avril sont ajoutées exprès : elles ne doivent pas compter. C'est là que se cachent les erreurs de `<` et de `<=`.

## Provoquer une course

Une **course** est un résultat qui dépend de qui arrive le premier. Lancer deux processus en espérant qu'ils se croisent ne prouve rien : la plupart du temps, ils ne se croisent pas, et le test passe.

La méthode de ce projet ([RaceTestCase](../../tests/Support/Race/RaceTestCase.php)) :

1. le test prend lui-même un verrou dans PostgreSQL ;
2. il lance un vrai worker, ou une vraie personne, dans un autre processus ;
3. il demande à PostgreSQL si ce processus **attend** bien un verrou ;
4. il agit pendant cette attente ;
5. il rend le verrou et regarde le résultat.

L'étape 3 fait toute la différence. Si le processus n'attend pas, le test échoue avec « la course n'a pas eu lieu », au lieu de passer pour rien.

Voici comment arrêter un worker juste avant qu'il écrive, son calcul déjà fait ([ProjectionRaceTest](../../tests/Infrastructure/ProjectionRaceTest.php)) :

```php
$this->connection->beginTransaction();
$this->connection->executeStatement('LOCK TABLE report IN SHARE MODE');
$worker = $this->startAWorker();
self::assertSame('relation', $this->waitUntilBlocked($worker));
```

Un verrou `SHARE` laisse lire la table et empêche d'y écrire. Le mot `relation` est la réponse de PostgreSQL : le worker attend une table. Quand il attend le verrou du mois, la réponse est `advisory`. Le test sait ainsi **quel** verrou a servi.

**Une exception à connaître.** Les autres tests annulent leurs écritures à la fin, avec une transaction. Ici, les processus ne se verraient pas : une transaction non validée est invisible des autres. Ces classes portent l'attribut `SkipDatabaseRollback` et nettoient elles-mêmes.

## Casser pour vérifier

Un test qui passe prouve quelque chose seulement s'il peut échouer. Chaque ligne a été essayée :

| Ce qu'on retire ou change | Le test qui échoue |
|---|---|
| Le verrou du mois, dans [MonthProjector](../../src/Infrastructure/ReadModel/MonthProjector.php) | `testASecondWorkerWaitsForTheMonthLock` |
| L'ordre « révision, puis dépenses », dans le même fichier | `testAnExpenseArrivingWhileReadingIsNeverHidden` |
| Le verrou du mois remplacé par `FOR UPDATE` | `testRecordingIsNotBlockedByARunningProjection` |
| Le tri des mois, dans [QueuedMonths](../../src/Infrastructure/Messaging/QueuedMonths.php) | `testTwoOppositeMovesDoNotDeadlock` |
| `doctrine_transaction`, dans [messenger.yaml](../../config/packages/messenger.yaml) | `testAFailureAfterSendingLeavesNothing` |
| `SET TRANSACTION READ ONLY`, dans [ReadOnlyQueries](../../src/Infrastructure/Messaging/ReadOnlyQueries.php) | `testAQueryCannotWrite` |

Pour en essayer une, lancez d'abord le test : il doit réussir. Cassez, relancez, puis remettez le fichier avec `git restore`.

```bash
docker compose run --rm app vendor/bin/phpunit --filter testTwoOppositeMovesDoNotDeadlock
```

### La mutation

**Infection** fait ce travail tout seul pour les règles : il change un `<` en `<=`, retire un appel, puis lance les tests. Si aucun n'échoue, le changement a « survécu ».

```bash
docker compose run --rm app composer mutation
```

La commande échoue si moins de 75 % des changements sont détectés ([infection.json5](../../infection/infection.json5)). Le seuil est bas exprès : certains changements n'ont aucun effet visible. Un exemple réel : remplacer `'2027-03-01'` par `'2027-03'` dans [Month](../../src/Domain/Month.php) survit, car PHP lit les deux comme le premier jour du mois.

Infection ne regarde que `Domain` et `Application`. Le SQL et les verrous sont couverts par les courses, pas par lui.

## La vraie image

Les tests PHP ne disent rien de Docker, du signal d'arrêt ni du délai de reprise. Trois scripts s'en chargent :

- [verifier-image.sh](../../tests/verifier-image.sh) vérifie les réglages du conteneur, une saisie comptée et l'arrêt du worker ;
- [verifier-pannes.sh](../../tests/verifier-pannes.sh) arrête puis tue un vrai worker ([fiche 6](06-pannes-et-doublons.md)) ;
- [verifier-charge.sh](../../tests/verifier-charge.sh) fait envoyer 200 saisies de 1 € par 20 personnes à la fois, sur deux mois, avec deux workers.

Ils essaient une image construite sur votre machine. Pour la charge :

```bash
docker build -t senior-nv2-prod .
bash tests/verifier-charge.sh senior-nv2-prod
```

À la fin, ce script exige des totaux exacts, une file vide et aucun interblocage. Il vérifie aussi que 200 messages sont **passés** par la file : une file vide ne prouve rien si personne n'y a rien mis.

## À retenir

- Vider la file avec la vraie commande, au moment choisi. Jamais « attendre un peu ».
- Une course se provoque avec un verrou, et se prouve en demandant à la base qui attend.
- Les totaux attendus s'écrivent à la main.
- Un test qu'on n'a jamais vu échouer n'a encore rien prouvé.
