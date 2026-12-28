# Le guide de formation

Ce niveau apprend à **séparer l'écriture et la lecture**, à vivre avec le retard que cela crée, et à dire quand cela n'en vaut pas la peine. Les fiches se lisent dans l'ordre. Le code est à côté, et chaque fiche dit où le voir.

## Ce que vous saurez expliquer

- Qu'est-ce que le CQRS, et pourquoi deux bus ne suffisent-ils pas à en faire ?
- Comment enregistrer une donnée et son message, sans jamais avoir l'un sans l'autre ?
- Que faire quand un message arrive deux fois, ou dans le désordre ?
- Comment dire à une personne que son rapport est en retard, sans mentir ?
- Que se passe-t-il quand un worker meurt au milieu d'un calcul ?
- Comment tester deux actions au même instant, sans compter sur la chance ?
- À partir de quand le CQRS vaut-il son prix ?

## L'ordre de lecture

| Fiche | Titre | Ce qu'elle répond |
|---|---|---|
| [1](01-lire-et-ecrire.md) | Lire et écrire sont deux besoins | Deux modèles, le trajet d'une saisie |
| [2](02-les-commandes.md) | Les commandes | Bus, transaction, double envoi, versions |
| [3](03-les-requetes.md) | Les requêtes | SQL direct, lecture seule, la liste sans projection |
| [4](04-la-projection.md) | La projection | Recalculer un mois, révision, verrou |
| [5](05-coherence-a-terme.md) | La cohérence à terme | Quatre états, et comment les dire |
| [6](06-pannes-et-doublons.md) | Pannes, doublons et désordre | Reprise, nouvelles tentatives, file d'échecs |
| [7](07-reconstruire.md) | Reconstruire un rapport | Un mois, tous, et quand forcer |
| [8](08-tester-l-asynchrone.md) | Tester l'asynchrone | Vider la file, provoquer une course |
| [9](09-defendre-ce-choix.md) | Défendre ce choix | La mesure, et les questions d'un entretien |

Les fiches 1 à 4 suivent une dépense, de la saisie au rapport. Les fiches 5 à 7 traitent de ce qui peut mal se passer. La fiche 8 donne les preuves, et la fiche 9 remet tout en question.

## Deux terminaux

Les fiches proposent des commandes à essayer. Elles ne marchent pas toutes au même endroit. Ouvrez deux terminaux, tous les deux dans le dossier du projet :

| Terminal | Pour les fiches | Ce qui doit être prêt |
|---|---|---|
| **De production** | 5, 6, 7, et la fin de la 9 | Les étapes 1 à 5 du [démarrage avec l'image publiée](../../README.md#démarrage-avec-limage-publiée) : la ligne `export` est faite, le site tourne et contient une dépense |
| **De développement** | 2, 3, 4, 8, le script de la 6 et la mesure de la 9 | **Sans** la ligne `export`. Les commandes du [démarrage pour développer](../../README.md#démarrage-pour-développer), jusqu'à un premier `composer test` réussi |

Les deux peuvent tourner ensemble : ils n'ont ni les mêmes conteneurs, ni la même base.

**Le premier `composer test` compte** : il crée la base des tests. Sans elle, un test échoue avec « database "app_test" does not exist », et vous pourriez croire que votre expérience a réussi. Avant de casser quelque chose, lancez donc le test une fois : il doit passer.

## Le trajet d'une dépense

Une personne envoie le formulaire. Tout ce qui est avant la réponse 303 se passe pendant qu'elle attend. Le reste se passe à côté.

```mermaid
sequenceDiagram
    actor P as Personne
    participant W as ExpenseController
    participant H as RecordExpenseHandler
    participant S as PostgreSQL
    participant K as Worker

    P->>W: POST /depenses/ajouter
    W->>H: RecordExpense, par command.bus
    rect rgba(128, 128, 128, 0.15)
        Note over H,S: une seule transaction
        H->>S: la dépense
        H->>S: la révision du mois, plus 1
        H->>S: le message « mars a changé »
    end
    W-->>P: 303, vers la liste du mois
    S-->>K: signal : un message est arrivé
    rect rgba(128, 128, 128, 0.15)
        Note over S,K: une autre transaction
        K->>S: verrou du mois, puis révision
        K->>S: somme des dépenses de mars
        K->>S: nouveau rapport, avec sa révision
    end
    P->>W: GET /rapports/2027-03
    W->>S: ViewReport, par query.bus, en lecture seule
    S-->>W: totaux et révisions
    W-->>P: « à jour », ou l'avis de retard
```

| Étape | Où le voir |
|---|---|
| Le contrôleur lit la saisie et envoie une commande | [ExpenseController](../../src/Infrastructure/Web/ExpenseController.php), [fiche 2](02-les-commandes.md) |
| Le métier vérifie la dépense | [Expense](../../src/Domain/Expense.php) |
| La révision et le message partent avec elle | [QueuedMonths](../../src/Infrastructure/Messaging/QueuedMonths.php), [fiche 2](02-les-commandes.md#une-seule-transaction) |
| Le worker recalcule le mois | [MonthProjector](../../src/Infrastructure/ReadModel/MonthProjector.php), [fiche 4](04-la-projection.md) |
| La page lit le rapport et son état | [ViewReportHandler](../../src/Infrastructure/ReadModel/ViewReportHandler.php), [fiche 5](05-coherence-a-terme.md) |

Corriger et supprimer suivent le même trajet, avec une version en plus. Une correction qui change de mois annonce deux mois, donc envoie deux messages.

## Le vocabulaire

| Mot | Sens ici |
|---|---|
| Commande | Un changement demandé. Ne renvoie rien |
| Requête | Une question. Ne change rien |
| Handler | La classe qui traite un message |
| Bus | L'objet qui apporte chaque message à son handler |
| File | Les messages en attente, dans la table `messenger_messages` |
| Worker | Le programme qui lit la file, à côté du site |
| Projection | Un résultat calculé d'avance, dans la forme où on le lira |
| Révision | Le nombre de changements d'un mois |
| Idempotent | Même résultat, fait une fois ou plusieurs |
| Cohérence à terme | La lecture rejoint l'écriture, avec un délai |

Les mots **port** et **refus** sont expliqués dans la [fiche 2](02-les-commandes.md).

## Les documents autour

| Document | Contenu |
|---|---|
| [README](../../README.md) | Démarrer, les pages, les limites |
| [arborescence.md](../arborescence.md) | Chaque dossier et fichier |
| [base-de-donnees.md](../base-de-donnees.md) | Les tables et les révisions |
| [docker.md](../docker.md) | L'image, les services, les variables |
| [ci-cd.md](../ci-cd.md) | Les vérifications et la publication |
| [git.md](../git.md) | Les branches et les commits |
| [versions.md](../versions.md) | Paquets, images, nouveautés |
