# 2. Les commandes

Une **commande** est un petit objet qui décrit un changement demandé. Elle porte un verbe : enregistrer, corriger, supprimer.

```php
final readonly class RecordExpense implements Command
{
    /**
     * @param string $id UUID v7 créé par l'appelant, qui retrouve ainsi sa dépense sans réponse
     */
    public function __construct(
        public string $id,
        public int $cents,
        public \DateTimeImmutable $day,
        public Category $category,
        public string $label,
    ) {
    }
}
```

Elle ne fait rien elle-même. Un **handler** (« celui qui traite ») la reçoit et agit.

### La liste des commandes

| Commande | Ce qu'elle contient | Handler |
|---|---|---|
| [RecordExpense](../../src/Application/Command/RecordExpense.php) | `id`, `cents`, `day`, `category`, `label` | [RecordExpenseHandler](../../src/Application/Command/RecordExpenseHandler.php) |
| [CorrectExpense](../../src/Application/Command/CorrectExpense.php) | `id`, `version`, `cents`, `day`, `category`, `label` | [CorrectExpenseHandler](../../src/Application/Command/CorrectExpenseHandler.php) |
| [RemoveExpense](../../src/Application/Command/RemoveExpense.php) | `id`, `version` | [RemoveExpenseHandler](../../src/Application/Command/RemoveExpenseHandler.php) |

## Un handler organise, le métier décide

```php
$expense = $this->expenses->getForChange($command->id) ?? throw new ExpenseNotFound();
$expense->assertVersion($command->version);
$this->expenses->remove($expense);
$this->changedMonths->announce($expense->month());
```

Trouver, demander au métier, enregistrer, annoncer. Les règles (montant, date, libellé, version) sont dans [Expense](../../src/Domain/Expense.php), pas ici.

### Les deux ports

Un **port** est une interface que l'application déclare pour demander un service à l'extérieur. Ce projet en a deux :

| Port | Méthodes | Rempli par |
|---|---|---|
| [Expenses](../../src/Application/Port/Expenses.php) | `add`, `getForChange`, `save`, `remove` | [DoctrineExpenses](../../src/Infrastructure/Persistence/DoctrineExpenses.php), une table de PostgreSQL |
| [ChangedMonths](../../src/Application/Port/ChangedMonths.php) | `announce` | [QueuedMonths](../../src/Infrastructure/Messaging/QueuedMonths.php), une révision et un message |

Regardez ce que `Expenses` n'a pas : ni « les dépenses d'un mois », ni « le total ». Ce sont des lectures, et elles passent ailleurs ([fiche 3](03-les-requetes.md)). Au niveau précédent, un seul port servait aux deux.

## Les trois bus

Le contrôleur ne connaît pas le handler. Il donne la commande au bus :

```php
$this->commandBus->dispatch(new RemoveExpense($id, (int) $version));
```

Ils sont trois, déclarés dans [messenger.yaml](../../config/packages/messenger.yaml) :

| Bus | Accepte | Rôle |
|---|---|---|
| `command.bus` | `Command` | Changer quelque chose, dans une transaction |
| `query.bus` | `Query` | Répondre à une question, en lecture seule ([fiche 3](03-les-requetes.md#la-base-refuse-quune-requête-écrive)) |
| `event.bus` | `MonthChanged` | Annoncer un fait : ce mois a changé. Le message part dans la file |

```yaml
command.bus:
    messages: ['App\Application\Command\Command']
    unwrap_exceptions: true
    # La dépense, la révision du mois et le message sont enregistrés ensemble, ou pas du tout.
    middleware: [doctrine_transaction]
```

Trois réglages, trois effets :

- **`messages`** : le bus refuse les messages des autres. Une commande envoyée par erreur sur `query.bus` donne une exception. [BusesTest](../../tests/Infrastructure/BusesTest.php) essaie les six erreurs possibles.
- **`unwrap_exceptions`** : le contrôleur attrape directement `ExpenseNotFound`. Sans cette option, Messenger l'emballe dans une `HandlerFailedException`, qu'il faudrait ouvrir à chaque fois.
- **`doctrine_transaction`** : voir [plus bas](#une-seule-transaction). C'est un **middleware**, une étape que le bus ajoute autour de chaque handler.

Les deux premiers sont nouveaux dans Symfony 8.2 ([versions.md](../versions.md#nouveau-avec-symfony-82)).

### Comment Symfony trouve le bon handler

La documentation de Symfony pose l'attribut `#[AsMessageHandler]` sur le handler. Ici, `Application` n'a pas le droit de nommer Symfony. Chaque handler porte donc une interface vide, [CommandHandler](../../src/Application/Command/CommandHandler.php) ou [QueryHandler](../../src/Application/Query/QueryHandler.php), et [services.yaml](../../config/services.yaml) fait le lien :

```yaml
# Les handlers n'ont pas d'attribut Symfony : leur interface dit à quel bus ils appartiennent.
_instanceof:
    App\Application\Command\CommandHandler:
        tags: [{ name: messenger.message_handler, bus: command.bus }]
```

Pour voir le résultat, dans le [terminal de développement](index.md#deux-terminaux) :

```bash
docker compose run --rm app php bin/console debug:messenger
```

## Une seule transaction

Une **transaction** est une suite d'écritures que la base applique en entier, ou pas du tout. Une saisie en écrit trois :

1. la dépense, dans `expense` ;
2. la **révision** du mois, dans `expense_month` : un compteur, augmenté de 1 à chaque changement ;
3. le message pour le worker, dans `messenger_messages`, la table de la file.

`doctrine_transaction` ouvre la transaction avant le handler, et la valide après. Les trois lignes existent ensemble, ou aucune.

**C'est possible parce que la file est dans la même base.** Avec un autre serveur de messages, comme RabbitMQ, il y aurait deux systèmes à mettre d'accord : un arrêt entre les deux enregistrerait la dépense sans message, ou l'inverse ([fiche 9](09-defendre-ce-choix.md#et-avec-rabbitmq-)).

Pour voir ce que cette ligne apporte, lancez d'abord ce test dans le [terminal de développement](index.md#deux-terminaux). Il réussit :

```bash
docker compose run --rm app vendor/bin/phpunit --filter testAFailureAfterSendingLeavesNothing
```

Ce [test](../../tests/Infrastructure/WriteTransactionTest.php) provoque une panne juste après l'envoi du message, et cherche ce qui reste. Retirez la ligne `middleware: [doctrine_transaction]` de `config/packages/messenger.yaml` et relancez : le test échoue, car il trouve une dépense là où il n'en attendait aucune. Remettez ensuite le fichier : `git restore config/packages/messenger.yaml`.

## L'identifiant est choisi par l'appelant

Une commande ne renvoie rien. Alors comment retrouver la dépense créée ? En choisissant son identifiant **avant** :

```php
$input->id = Uuid::v7()->toString();
```

Un **UUID** est un identifiant de 128 bits, assez long pour ne pas en tirer deux fois le même en pratique. La version 7 commence par l'heure : les nouveaux se rangent après les anciens, ce qui convient bien à l'index d'une base.

Avec un numéro donné par la base, il faudrait attendre l'enregistrement pour le connaître, et la commande devrait le renvoyer.

## Le double envoi

La page du formulaire porte l'identifiant dans un champ caché. Un double clic sur « Ajouter » envoie donc deux fois **le même identifiant**. PostgreSQL refuse le second, car `id` est la clé primaire. L'adaptateur en fait un refus nommé, `ExpenseAlreadyRecorded`.

Le [contrôleur](../../src/Infrastructure/Web/ExpenseController.php) compare alors ce qui est enregistré avec ce qui vient d'arriver :

| La saisie | Réponse |
|---|---|
| Identique (même montant, jour, catégorie et libellé) | Retour à la liste, comme si de rien n'était. Une seule dépense |
| Différente | Erreur 409 (« conflit »). La saisie est gardée sous un nouvel identifiant, avec un lien vers la dépense enregistrée |

Pourquoi le second cas ? La personne revient en arrière, change le montant et renvoie. Répondre « c'est fait » perdrait sa saisie en silence.

Une opération qui donne le même résultat, faite une ou deux fois, est dite **idempotente**. Le mot revient pour les messages ([fiche 4](04-la-projection.md#recalculer-plutôt-quajouter)).

**La limite.** Sur le même formulaire, l'application ne distingue pas un double clic de deux vrais achats identiques. Pour deux cafés au même prix le même jour, ouvrez deux fois la page « Ajouter ».

## Deux onglets, une dépense

Une dépense est ouverte dans deux onglets. Le premier corrige le montant, le second le libellé. Sans précaution, le second effacerait la correction du premier, sans que personne ne le voie.

Chaque dépense a donc une **version**, augmentée à chaque correction. Le formulaire garde celle que la personne avait sous les yeux, et le métier compare :

```php
public function assertVersion(int $expectedVersion): void
{
    if ($expectedVersion !== $this->version) {
        throw new ExpenseChangedMeanwhile();
    }
}
```

La page répond 409, garde la saisie et propose de voir la version actuelle.

Et si les deux envois arrivent au même instant ? `getForChange()` verrouille la ligne : le second attend que le premier ait fini, puis lit la nouvelle version, et il est refusé. [WriteRaceTest](../../tests/Infrastructure/WriteRaceTest.php) le montre avec deux vrais processus.

## Deux mois, toujours dans le même ordre

Déplacer une dépense de mars à avril change **deux** mois. Chaque révision augmentée verrouille sa ligne jusqu'à la fin de la transaction.

Imaginez deux personnes : l'une déplace de mars à avril, l'autre d'avril à mars. La première tient mars et attend avril. La seconde tient avril et attend mars. Aucune ne peut finir : c'est un **interblocage** (*deadlock*), et PostgreSQL arrête l'une des deux.

La réponse tient en une ligne de [QueuedMonths](../../src/Infrastructure/Messaging/QueuedMonths.php) : prendre les mois dans l'ordre du calendrier.

```php
// Chaque révision verrouille son mois : dans un ordre commun, deux commandes ne s'attendent jamais l'une l'autre.
ksort($firstDays);
```

Sans ce tri, `testTwoOppositeMovesDoNotDeadlock` échoue avec « deadlock detected » (essayé).

**Le coût** : deux saisies du même mois passent l'une après l'autre, le temps de la transaction. Pour un carnet, cela ne se voit pas. Pour des milliers de saisies par seconde sur le même mois, ce compteur deviendrait un goulot.

### La liste des refus

Un **refus** est une règle qui dit non. Ce n'est pas une panne. Le métier donne le nom de la règle ; [RefusalMessages](../../src/Infrastructure/RefusalMessages.php) donne la phrase :

| Refus | Message affiché |
|---|---|
| [DayInFuture](../../src/Domain/Refusal/DayInFuture.php) | La date ne peut pas être dans le futur. |
| [DayTooOld](../../src/Domain/Refusal/DayTooOld.php) | La date ne peut pas remonter à plus de dix ans. |
| [ExpenseChangedMeanwhile](../../src/Domain/Refusal/ExpenseChangedMeanwhile.php) | Cette dépense a été modifiée entre-temps, par exemple dans un autre onglet ou par un double clic. Voyez la version actuelle avant de recommencer. |
| [InvalidAmount](../../src/Domain/Refusal/InvalidAmount.php) | Le montant doit aller de 0,01 € à 100 000 €, avec deux décimales au plus. |
| [InvalidLabel](../../src/Domain/Refusal/InvalidLabel.php) | Le libellé doit compter de 1 à 120 caractères, sur une ligne et sans caractère invisible. |
| [ExpenseAlreadyRecorded](../../src/Application/Refusal/ExpenseAlreadyRecorded.php) | Ce formulaire a déjà servi à enregistrer une dépense. Votre saisie n’est pas enregistrée : vérifiez-la, puis envoyez-la de nouveau pour l’ajouter. |
| [ExpenseNotFound](../../src/Application/Refusal/ExpenseNotFound.php) | Cette dépense n’existe pas ou a déjà été supprimée. |

## À retenir

- Une commande décrit un changement et ne renvoie rien. L'appelant choisit l'identifiant.
- La dépense, la révision et le message sont dans une seule transaction, car la file est dans la même base.
- Un double envoi ne crée qu'une dépense, et une saisie différente n'est pas perdue en silence.
- Une version protège contre deux onglets, un ordre commun contre l'interblocage.
