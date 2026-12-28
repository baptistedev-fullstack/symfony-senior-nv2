# L'arborescence

Chaque fichier du dépôt et son rôle, sauf les fiches, listées dans [le guide](formations/index.md), et les `.gitignore` qui gardent un dossier vide. [DocsConsistencyTest](../tests/Docs/DocsConsistencyTest.php) échoue si un autre fichier manque ici.

```text
src/
├── Domain/                les règles d'une dépense, en PHP pur
├── Application/
│   ├── Command/           ce qu'on peut changer, et comment
│   ├── Port/              ce que les commandes demandent à l'extérieur
│   ├── Projection/        le message « ce mois a changé »
│   └── Query/             ce qu'on peut demander, et la forme des réponses
├── Infrastructure/
│   ├── Persistence/       l'écriture : Doctrine
│   ├── Messaging/         les bus et la file
│   ├── ReadModel/         la lecture : SQL direct et calcul des rapports
│   └── Web/, Console/…    les entrées
└── Migrations/            les changements de la base
```

**Où est la séparation du CQRS ?** L'écriture va de `Command/` à `Persistence/`. La lecture va de `Query/` à `ReadModel/`. Les handlers de lecture sont dans `Infrastructure`, car ils sont écrits en SQL ([fiche 3](formations/03-les-requetes.md#où-vont-ces-classes-)).

## Les couches

Ce que chaque couche a le droit d'utiliser, dans [deptrac.yaml](../deptrac.yaml) :

| Couche | Peut utiliser |
|---|---|
| `Domain` | rien |
| `Application` | `Domain`, `Clock` |
| `Infrastructure` | `Domain`, `Application`, `Clock`, `Vendor` |

`Clock` est l'horloge standard de PHP (`Psr\Clock`), `Vendor` toutes les autres bibliothèques. Pour voir une faute refusée, dans une copie jetable du code, lancez ce script dans le [terminal de développement](formations/index.md#deux-terminaux) :

```bash
bash tests/verifier-architecture.sh
```

**Ce que Deptrac ne vérifie pas ici** : la séparation entre lecture et écriture à l'intérieur d'`Infrastructure`. Rien n'empêcherait une classe de `ReadModel/` d'utiliser l'ORM. Seule la relecture le voit.

## `src/Domain/` : les règles

| Fichier | Rôle |
|---|---|
| [Expense.php](../src/Domain/Expense.php) | Une dépense : la créer, la relire, la corriger |
| [Money.php](../src/Domain/Money.php) | Un montant en centimes |
| [Month.php](../src/Domain/Month.php) | Un mois, comme `2027-03` |
| [Category.php](../src/Domain/Category.php) | Les six catégories |
| [LocalTime.php](../src/Domain/LocalTime.php) | Le jour à Paris |

Les refus, un par règle, sans message :

| Fichier | La règle qui dit non |
|---|---|
| [Refusal.php](../src/Domain/Refusal/Refusal.php) | La classe commune à tous les refus |
| [DayInFuture.php](../src/Domain/Refusal/DayInFuture.php) | Date à venir |
| [DayTooOld.php](../src/Domain/Refusal/DayTooOld.php) | Date de plus de dix ans |
| [ExpenseChangedMeanwhile.php](../src/Domain/Refusal/ExpenseChangedMeanwhile.php) | Dépense modifiée entre-temps |
| [InvalidAmount.php](../src/Domain/Refusal/InvalidAmount.php) | Montant hors limites |
| [InvalidLabel.php](../src/Domain/Refusal/InvalidLabel.php) | Libellé vide, trop long ou trompeur |

## `src/Application/` : les commandes et les questions

| Fichier | Rôle |
|---|---|
| [Command/Command.php](../src/Application/Command/Command.php) | L'interface vide de toute commande |
| [Command/CommandHandler.php](../src/Application/Command/CommandHandler.php) | Celle de tout handler de commande |
| [Command/RecordExpense.php](../src/Application/Command/RecordExpense.php) | Enregistrer une dépense |
| [Command/RecordExpenseHandler.php](../src/Application/Command/RecordExpenseHandler.php) | Son handler |
| [Command/CorrectExpense.php](../src/Application/Command/CorrectExpense.php) | Corriger une dépense |
| [Command/CorrectExpenseHandler.php](../src/Application/Command/CorrectExpenseHandler.php) | Son handler |
| [Command/RemoveExpense.php](../src/Application/Command/RemoveExpense.php) | Supprimer une dépense |
| [Command/RemoveExpenseHandler.php](../src/Application/Command/RemoveExpenseHandler.php) | Son handler |
| [Port/Expenses.php](../src/Application/Port/Expenses.php) | Le port vers les dépenses enregistrées |
| [Port/ChangedMonths.php](../src/Application/Port/ChangedMonths.php) | Le port qui annonce un mois changé |
| [Projection/MonthChanged.php](../src/Application/Projection/MonthChanged.php) | Le message lu par le worker |
| [Query/Query.php](../src/Application/Query/Query.php) | L'interface de toute requête, avec le type de sa réponse |
| [Query/QueryHandler.php](../src/Application/Query/QueryHandler.php) | L'interface vide de tout handler de requête |
| [Query/ListExpenses.php](../src/Application/Query/ListExpenses.php) | Les dépenses d'un mois ? |
| [Query/ViewExpense.php](../src/Application/Query/ViewExpense.php) | Une dépense ? |
| [Query/ViewReport.php](../src/Application/Query/ViewReport.php) | Le rapport d'un mois ? |
| [Query/ViewYear.php](../src/Application/Query/ViewYear.php) | Les totaux d'une année ? |
| [Query/ExpenseLine.php](../src/Application/Query/ExpenseLine.php) | Réponse : une dépense à afficher |
| [Query/MonthReport.php](../src/Application/Query/MonthReport.php) | Réponse : un rapport, ses totaux et ses écarts |
| [Query/YearReport.php](../src/Application/Query/YearReport.php) | Réponse : une année |
| [Query/MonthTotal.php](../src/Application/Query/MonthTotal.php) | Un mois dans cette année |
| [Query/ReportState.php](../src/Application/Query/ReportState.php) | Les quatre états d'un rapport |
| [Refusal/ExpenseAlreadyRecorded.php](../src/Application/Refusal/ExpenseAlreadyRecorded.php) | Identifiant déjà utilisé |
| [Refusal/ExpenseNotFound.php](../src/Application/Refusal/ExpenseNotFound.php) | Dépense inconnue |

## `src/Infrastructure/` : la technique

| Fichier | Rôle |
|---|---|
| [Persistence/DoctrineExpenses.php](../src/Infrastructure/Persistence/DoctrineExpenses.php) | Remplit le port `Expenses` |
| [Persistence/ExpenseRecord.php](../src/Infrastructure/Persistence/ExpenseRecord.php) | Une ligne de la table `expense` |
| [Persistence/ExpenseTranslator.php](../src/Infrastructure/Persistence/ExpenseTranslator.php) | Traduit entre `Expense` et `ExpenseRecord` |
| [Persistence/ProjectionSchema.php](../src/Infrastructure/Persistence/ProjectionSchema.php) | Déclare à Doctrine les tables sans entité |
| [Messaging/QueuedMonths.php](../src/Infrastructure/Messaging/QueuedMonths.php) | Remplit le port `ChangedMonths` : révision et message |
| [Messaging/ProjectMonthHandler.php](../src/Infrastructure/Messaging/ProjectMonthHandler.php) | Reçoit le message, dans le worker |
| [Messaging/Queries.php](../src/Infrastructure/Messaging/Queries.php) | Pose une question et rend la réponse |
| [Messaging/ReadOnlyQueries.php](../src/Infrastructure/Messaging/ReadOnlyQueries.php) | Met chaque requête en lecture seule |
| [ReadModel/MonthProjector.php](../src/Infrastructure/ReadModel/MonthProjector.php) | Recalcule le rapport d'un mois |
| [ReadModel/ListExpensesHandler.php](../src/Infrastructure/ReadModel/ListExpensesHandler.php) | Répond à `ListExpenses` |
| [ReadModel/ViewExpenseHandler.php](../src/Infrastructure/ReadModel/ViewExpenseHandler.php) | Répond à `ViewExpense` |
| [ReadModel/ViewReportHandler.php](../src/Infrastructure/ReadModel/ViewReportHandler.php) | Répond à `ViewReport` |
| [ReadModel/ViewYearHandler.php](../src/Infrastructure/ReadModel/ViewYearHandler.php) | Répond à `ViewYear` |
| [ReadModel/ExpenseRow.php](../src/Infrastructure/ReadModel/ExpenseRow.php) | Une ligne SQL en `ExpenseLine` |
| [Web/ExpenseController.php](../src/Infrastructure/Web/ExpenseController.php) | Lister, ajouter, corriger, supprimer |
| [Web/ReportController.php](../src/Infrastructure/Web/ReportController.php) | Le rapport d'un mois et la page d'une année |
| [Web/HealthController.php](../src/Infrastructure/Web/HealthController.php) | Les deux adresses de santé |
| [Web/Neighbours.php](../src/Infrastructure/Web/Neighbours.php) | Les liens vers la période précédente et la suivante |
| [Web/HostPattern.php](../src/Infrastructure/Web/HostPattern.php) | L'hôte de `DEFAULT_URI`, pour `trusted_hosts` |
| [Web/Form/ExpenseType.php](../src/Infrastructure/Web/Form/ExpenseType.php) | Le formulaire d'une dépense |
| [Web/Form/ExpenseInput.php](../src/Infrastructure/Web/Form/ExpenseInput.php) | Ce qu'il contient |
| [Web/Form/AmountTransformer.php](../src/Infrastructure/Web/Form/AmountTransformer.php) | Lit « 12,50 » et l'écrit |
| [Console/RebuildReportsCommand.php](../src/Infrastructure/Console/RebuildReportsCommand.php) | `app:reports:rebuild` |
| [Logging/RedactDetails.php](../src/Infrastructure/Logging/RedactDetails.php) | Garde libellés et montants hors des journaux |
| [Formats.php](../src/Infrastructure/Formats.php) | Lit et écrit les dates et les mois |
| [RefusalMessages.php](../src/Infrastructure/RefusalMessages.php) | Le message français de chaque refus |

## Le reste de `src/`

| Fichier | Rôle |
|---|---|
| [Kernel.php](../src/Kernel.php) | Le noyau de Symfony |
| [Migrations/Version20261228065545.php](../src/Migrations/Version20261228065545.php) | Toutes les tables |

## `templates/` et `public/` : les pages

| Fichier | Rôle |
|---|---|
| [base.html.twig](../templates/base.html.twig) | Le cadre commun |
| [expenses.html.twig](../templates/expenses.html.twig) | Les dépenses d'un mois |
| [expense_form.html.twig](../templates/expense_form.html.twig) | Ajouter ou corriger |
| [expense_remove.html.twig](../templates/expense_remove.html.twig) | Confirmer la suppression |
| [report.html.twig](../templates/report.html.twig) | Le rapport d'un mois, retard compris |
| [year.html.twig](../templates/year.html.twig) | Une année |
| [error.html.twig](../templates/bundles/TwigBundle/Exception/error.html.twig) | Une erreur |
| [error404.html.twig](../templates/bundles/TwigBundle/Exception/error404.html.twig) | Page introuvable |
| [public/index.php](../public/index.php) | Le point d'entrée du web |
| [public/style.css](../public/style.css) | Le style |

## `config/` : les réglages

| Fichier | Rôle |
|---|---|
| [messenger.yaml](../config/packages/messenger.yaml) | Les trois bus, la file et les nouvelles tentatives |
| [services.yaml](../config/services.yaml) | Relie chaque port à son adaptateur, et chaque handler à son bus |
| [framework.yaml](../config/packages/framework.yaml) | Le cœur de Symfony, dont les hôtes acceptés |
| [csrf.yaml](../config/packages/csrf.yaml) | La protection des formulaires, sans session |
| [doctrine.yaml](../config/packages/doctrine.yaml) | La base, et la recherche des entités |
| [doctrine_migrations.yaml](../config/packages/doctrine_migrations.yaml) | Le dossier des migrations |
| [monolog.yaml](../config/packages/monolog.yaml) | Les journaux |
| [cache.yaml](../config/packages/cache.yaml) | Le cache, avec ses valeurs par défaut |
| [routing.yaml](../config/packages/routing.yaml) | L'adresse publique du site |
| [translation.yaml](../config/packages/translation.yaml) | Le français |
| [twig.yaml](../config/packages/twig.yaml) | Les pages |
| [validator.yaml](../config/packages/validator.yaml) | La validation |
| [bundles.php](../config/bundles.php) | Les extensions de Symfony actives |
| [routes.yaml](../config/routes.yaml) | Où trouver les routes |
| [routes/framework.yaml](../config/routes/framework.yaml) | Les pages d'erreur, en développement |
| [preload.php](../config/preload.php) | Préchargement de PHP, posé par Symfony, inutilisé ici |
| [reference.php](../config/reference.php) | Toutes les options possibles, généré par Symfony |
| [schema.json](../config/schema.json) | Les mêmes options, pour l'aide de l'éditeur |

## `tests/`

| Fichier | Ce qu'il vérifie |
|---|---|
| [Domain/ExpenseTest.php](../tests/Domain/ExpenseTest.php) | Les règles d'une dépense |
| [Domain/MoneyTest.php](../tests/Domain/MoneyTest.php) | Les montants |
| [Domain/MonthTest.php](../tests/Domain/MonthTest.php) | Les mois |
| [Domain/LocalTimeTest.php](../tests/Domain/LocalTimeTest.php) | Le jour à Paris |
| [Application/RecordExpenseTest.php](../tests/Application/RecordExpenseTest.php) | Enregistrer, avec des ports en mémoire |
| [Application/CorrectExpenseTest.php](../tests/Application/CorrectExpenseTest.php) | Corriger, et les mois annoncés |
| [Application/RemoveExpenseTest.php](../tests/Application/RemoveExpenseTest.php) | Supprimer |
| [Application/MonthReportTest.php](../tests/Application/MonthReportTest.php) | Les totaux, les écarts et le retard |
| [Isolation/NoFrameworkLoadedTest.php](../tests/Isolation/NoFrameworkLoadedTest.php) | Le métier et les commandes ne chargent aucun framework |
| [Contract/ExpensesContract.php](../tests/Contract/ExpensesContract.php) | Les tests communs à toute version de `Expenses` |
| [Contract/InMemoryExpensesTest.php](../tests/Contract/InMemoryExpensesTest.php) | Les mêmes, en mémoire |
| [Contract/DoctrineExpensesTest.php](../tests/Contract/DoctrineExpensesTest.php) | Les mêmes, avec PostgreSQL |
| [Infrastructure/BusesTest.php](../tests/Infrastructure/BusesTest.php) | Chaque bus refuse les messages des autres |
| [Infrastructure/WriteTransactionTest.php](../tests/Infrastructure/WriteTransactionTest.php) | La dépense et son message : tout, ou rien |
| [Infrastructure/WriteRaceTest.php](../tests/Infrastructure/WriteRaceTest.php) | Deux personnes qui écrivent au même instant |
| [Infrastructure/QueuedMonthsTest.php](../tests/Infrastructure/QueuedMonthsTest.php) | L'ordre des mois et les révisions |
| [Infrastructure/ReadOnlyQueriesTest.php](../tests/Infrastructure/ReadOnlyQueriesTest.php) | Une requête ne peut pas écrire |
| [Infrastructure/QueriesTest.php](../tests/Infrastructure/QueriesTest.php) | Les réponses des quatre requêtes |
| [Infrastructure/ProjectionTest.php](../tests/Infrastructure/ProjectionTest.php) | Le calcul des rapports, doublons et désordre compris |
| [Infrastructure/ProjectionRaceTest.php](../tests/Infrastructure/ProjectionRaceTest.php) | Deux workers, ou un worker et une saisie |
| [Infrastructure/RebuildReportsCommandTest.php](../tests/Infrastructure/RebuildReportsCommandTest.php) | La reconstruction |
| [Infrastructure/MeasuredQueriesTest.php](../tests/Infrastructure/MeasuredQueriesTest.php) | La mesure porte sur les vraies requêtes des pages |
| [Infrastructure/SchemaTest.php](../tests/Infrastructure/SchemaTest.php) | Les tables de PostgreSQL |
| [Infrastructure/ExpenseTranslatorTest.php](../tests/Infrastructure/ExpenseTranslatorTest.php) | Aucun champ oublié |
| [Infrastructure/EntryPointsTest.php](../tests/Infrastructure/EntryPointsTest.php) | Une entrée passe par les bus |
| [Infrastructure/LayersTest.php](../tests/Infrastructure/LayersTest.php) | Chaque classe de `src/` est dans une couche |
| [Infrastructure/AmountTransformerTest.php](../tests/Infrastructure/AmountTransformerTest.php) | La lecture des montants |
| [Infrastructure/RefusalMessagesTest.php](../tests/Infrastructure/RefusalMessagesTest.php) | Chaque refus a son message |
| [Infrastructure/Logging/RedactDetailsTest.php](../tests/Infrastructure/Logging/RedactDetailsTest.php) | Les journaux masqués |
| [Infrastructure/Web/ExpenseWebTestCase.php](../tests/Infrastructure/Web/ExpenseWebTestCase.php) | La base commune des tests de pages |
| [Infrastructure/Web/ExpensePagesTest.php](../tests/Infrastructure/Web/ExpensePagesTest.php) | La saisie, la correction, la suppression |
| [Infrastructure/Web/ReportPagesTest.php](../tests/Infrastructure/Web/ReportPagesTest.php) | Les rapports et leurs phrases |
| [Infrastructure/Web/ErrorPagesTest.php](../tests/Infrastructure/Web/ErrorPagesTest.php) | Les pages d'erreur |
| [Infrastructure/Web/HealthTest.php](../tests/Infrastructure/Web/HealthTest.php) | Les adresses de santé |
| [Infrastructure/Web/TrustedHostsTest.php](../tests/Infrastructure/Web/TrustedHostsTest.php) | Un hôte étranger est refusé |
| [Infrastructure/Web/DeclaredProxyTest.php](../tests/Infrastructure/Web/DeclaredProxyTest.php) | Les en-têtes d'un proxy déclaré |
| [Docker/DockerSetupTest.php](../tests/Docker/DockerSetupTest.php) | Les réglages de Docker |
| [Docker/VerifyEnvironmentTest.php](../tests/Docker/VerifyEnvironmentTest.php) | Le refus de démarrer |
| [Docker/CiWorkflowTest.php](../tests/Docker/CiWorkflowTest.php) | Les règles de la CI |
| [Docs/DocsConsistencyTest.php](../tests/Docs/DocsConsistencyTest.php) | Cette documentation correspond au code |

Les outils des tests :

| Fichier | Rôle |
|---|---|
| [bootstrap.php](../tests/bootstrap.php) | Le démarrage de la suite complète |
| [Support/DrainsQueue.php](../tests/Support/DrainsQueue.php) | Vide la file avec la vraie commande du worker |
| [Support/ExpenseActions.php](../tests/Support/ExpenseActions.php) | Enregistrer, corriger, lire, par les vrais bus |
| [Support/Memory/InMemoryExpenses.php](../tests/Support/Memory/InMemoryExpenses.php) | Des dépenses en mémoire |
| [Support/Memory/RecordedMonths.php](../tests/Support/Memory/RecordedMonths.php) | Note les mois annoncés |
| [Support/Memory/FixedClock.php](../tests/Support/Memory/FixedClock.php) | Une horloge arrêtée |
| [Support/Race/RaceTestCase.php](../tests/Support/Race/RaceTestCase.php) | La base commune des courses |
| [Support/Race/Person.php](../tests/Support/Race/Person.php) | Pilote une personne, dans son propre processus |
| [Support/Race/dispatch-commands.php](../tests/Support/Race/dispatch-commands.php) | Ce que ce processus exécute |
| [Support/Race/Worker.php](../tests/Support/Race/Worker.php) | Un vrai worker, dans son propre processus |

Les scripts, lancés contre la vraie image ou les vrais outils ([ci-cd.md](ci-cd.md)) :

| Fichier | Rôle |
|---|---|
| [commun.sh](../tests/commun.sh) | Les fonctions partagées |
| [verifier-architecture.sh](../tests/verifier-architecture.sh) | Deptrac détecte trois fautes |
| [verifier-image.sh](../tests/verifier-image.sh) | L'image, du démarrage aux journaux |
| [verifier-pannes.sh](../tests/verifier-pannes.sh) | Le worker arrêté, puis tué |
| [verifier-charge.sh](../tests/verifier-charge.sh) | 200 saisies, deux workers, des totaux exacts |
| [charge/saisies.js](../tests/charge/saisies.js) | Le scénario k6 de cette charge |
| [scanner-image.sh](../tests/scanner-image.sh) | Les failles connues |
| [envoyer-image.sh](../tests/envoyer-image.sh) | L'envoi, en trois essais |
| [verifier-envoi.sh](../tests/verifier-envoi.sh) | Essaie cet envoi avec un registre local |
| [verifier-couverture.php](../tests/verifier-couverture.php) | La couverture minimale |
| [mesure/mesurer.sh](../tests/mesure/mesurer.sh) | La mesure de la [fiche 9](formations/09-defendre-ce-choix.md#la-mesure), lancée à la main |
| [mesure/mesure.sql](../tests/mesure/mesure.sql) | Les requêtes mesurées |

## Docker et CI

| Fichier | Rôle |
|---|---|
| [Dockerfile](../Dockerfile) | Les images de développement et de production |
| [compose.yaml](../compose.yaml) | Développer |
| [compose.prod.yaml](../compose.prod.yaml) | Lancer l'image publiée |
| [.dockerignore](../.dockerignore) | Ce qui n'entre pas dans la construction |
| [docker/Caddyfile](../docker/Caddyfile) | Le serveur web : port, en-têtes, journaux |
| [docker/entrypoint.sh](../docker/entrypoint.sh) | Le démarrage du conteneur |
| [docker/verifier-environnement.php](../docker/verifier-environnement.php) | Refuse un mauvais réglage |
| [docker/php-prod.ini](../docker/php-prod.ini) | PHP en production |
| [.github/workflows/ci.yml](../.github/workflows/ci.yml) | La CI et la publication |
| [.trivyignore.yaml](../.trivyignore.yaml) | Les failles acceptées pour un temps : aucune |

## La racine

| Fichier | Rôle |
|---|---|
| [README.md](../README.md) | Le point de départ |
| [LICENSE](../LICENSE) | La licence MIT |
| [AGENTS.md](../AGENTS.md) | Les règles du projet pour les assistants de code |
| [composer.json](../composer.json) | Les paquets et les commandes `composer …` |
| [composer.lock](../composer.lock) | Les versions exactes |
| [symfony.lock](../symfony.lock) | Les recettes installées |
| [deptrac.yaml](../deptrac.yaml) | Les règles de dépendance |
| [phpstan.dist.neon](../phpstan.dist.neon) | L'analyse des types |
| [phpunit.dist.xml](../phpunit.dist.xml) | La suite complète |
| [phpunit.domain.xml](../phpunit.domain.xml) | Les tests sans framework |
| [infection/infection.json5](../infection/infection.json5) | Le test de mutation |
| [infection/phpunit.xml](../infection/phpunit.xml) | Les tests qu'il lance |
| [.php-cs-fixer.dist.php](../.php-cs-fixer.dist.php) | Le style du code |
| [.editorconfig](../.editorconfig) | Les réglages de l'éditeur |
| [.symfony.local.yaml](../.symfony.local.yaml) | L'outil `symfony`, non utilisé ici |
| [.gitignore](../.gitignore) | Ce que Git ignore |
| [.env](../.env) | Les valeurs par défaut |
| [.env.dev](../.env.dev) | Celles du développement |
| [.env.test](../.env.test) | Celles des tests |
| [bin/console](../bin/console) | Les commandes de Symfony |
| [bin/phpunit](../bin/phpunit) | Un lanceur de PHPUnit |

## `docs/`

| Fichier | Rôle |
|---|---|
| [formations/index.md](formations/index.md) | Le guide, et la liste des fiches |
| [base-de-donnees.md](base-de-donnees.md) | Les tables et les révisions |
| [docker.md](docker.md) | L'image, les services, les variables |
| [ci-cd.md](ci-cd.md) | Les vérifications et la publication |
| [git.md](git.md) | Les branches et les commits |
| [versions.md](versions.md) | Paquets, images, nouveautés |
