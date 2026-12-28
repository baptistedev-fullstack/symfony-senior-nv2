# 6. Pannes, doublons et désordre

Un système asynchrone fait une partie du travail **plus tard**, dans un autre programme. Ce programme peut être arrêté, mourir ou échouer. Cette fiche prend les pannes une par une.

| Panne | Ce qui se passe | Preuve |
|---|---|---|
| Échec pendant la commande | Ni dépense, ni message | [WriteTransactionTest](../../tests/Infrastructure/WriteTransactionTest.php) |
| Message reçu deux fois, ou dans le désordre | Aucun effet | [ProjectionTest](../../tests/Infrastructure/ProjectionTest.php) |
| Worker arrêté | La saisie marche, la page annonce le retard, tout se rattrape au redémarrage | [verifier-pannes.sh](../../tests/verifier-pannes.sh) |
| Worker arrêté proprement pendant un calcul | Il finit son calcul, puis s'arrête | Le même script |
| Worker tué pendant un calcul | L'ancien rapport reste entier. Le message est repris après environ 70 secondes | Le même script |
| Échecs répétés | Le message est gardé dans la file `failed`, la page annonce toujours le retard | Essayé à la main, [plus bas](#les-échecs-répétés) |

Le script lance la vraie image et tue un vrai worker. Il dure environ une minute et demie. Dans le [terminal de développement](index.md#deux-terminaux) :

```bash
docker build -t senior-nv2-prod .
bash tests/verifier-pannes.sh senior-nv2-prod
```

## Tout, ou rien

La dépense, la révision et le message sont écrits dans une seule transaction ([fiche 2](02-les-commandes.md#une-seule-transaction)). Il n'existe donc pas de dépense enregistrée dont le message n'est jamais parti. C'est la base de tout le reste : **tant que le message existe, le rapport peut être rattrapé**.

## Le même message, deux fois

Messenger peut donner deux fois un message. Un exemple : le worker finit son calcul, puis meurt avant d'avoir retiré le message de la file. Un autre le reprendra.

Vouloir « exactement une fois » serait un combat difficile. Il est plus simple de rendre le doublon sans effet :

```php
if (!$force && $revision === $this->connection->fetchOne('SELECT revision FROM report WHERE month = ?', [$firstDay])) {
    return;
}
```

Le rapport a déjà la révision du mois : il n'y a rien à faire. Et même recalculé, il donnerait les mêmes totaux ([MonthProjector](../../src/Infrastructure/ReadModel/MonthProjector.php)).

Le désordre ne gêne pas non plus. Aucun message ne dit « voici la valeur 3 ». Chacun dit « va voir », et le worker lit l'état actuel.

## Le worker tué

Un worker qui prend un message ne le supprime pas. Il note l'heure dans la colonne `delivered_at`. La ligne est supprimée quand le travail est fini. Si le worker meurt, la ligne reste, marquée « en cours », et personne ne sait qu'il est mort.

Deux réglages décident de la suite, dans [messenger.yaml](../../config/packages/messenger.yaml) :

```yaml
async:
    dsn: 'doctrine://default?auto_setup=0&redeliver_timeout=60&get_notify_timeout=10000'
```

| Réglage | Ici | Par défaut | Rôle |
|---|---|---|---|
| `redeliver_timeout` | 60 s | 1 heure | Après ce délai, un message « en cours » est considéré comme abandonné |
| `get_notify_timeout` | 10 s | 1 minute | Un worker inactif se réveille au moins à cette fréquence |

**La reprise prend environ 70 secondes** : 60 pour que le message soit considéré comme abandonné, puis jusqu'à 10 pour qu'un worker inactif se réveille et le voie. « Environ », car les heures de la file sont notées à la seconde.

**Pourquoi le second réglage ?** Un worker inactif dort jusqu'au signal que PostgreSQL envoie à l'arrivée d'un message. Or un message abandonné n'arrive pas : il est déjà là, donc aucun signal ne part. Seul un réveil régulier le trouve. Régler `redeliver_timeout` sans `get_notify_timeout` laisserait le worker dormir jusqu'à une minute de plus.

**Pourquoi ne pas mettre 5 secondes ?** Un calcul plus long que ce délai serait repris par un second worker alors que le premier travaille encore. Le verrou et la révision rendent ce doublon inoffensif : il attend, puis, pour un message ordinaire, s'arrête à la révision. Avec `force`, il refait le calcul. Mais un worker attendrait pour rien, au lieu de s'occuper d'un autre mois.

Pendant l'attente, la page montre l'ancien rapport entier et annonce le retard. La transaction du worker mort n'a pas été validée : rien de son travail n'est visible.

Il faut aussi **un worker vivant** pour reprendre le message. Docker relance celui qui s'arrête de lui-même ou plante (`restart: unless-stopped`), mais pas celui que vous arrêtez avec `docker stop` ou `docker kill`.

## L'arrêt propre

Une mise à jour arrête le worker. Docker envoie d'abord une demande d'arrêt (le signal `SIGTERM`), puis tue le programme s'il tarde.

- L'extension PHP `pcntl` permet au worker d'entendre la demande. Il finit le message en cours, puis s'arrête.
- `stop_grace_period: 30s`, dans [compose.prod.yaml](../../compose.prod.yaml), lui en laisse le temps.

Sans cela, chaque mise à jour pourrait coûter 70 secondes de retard.

## Les échecs répétés

Le worker est vivant, mais le calcul échoue : la base est saturée, ou le code a un bug. Messenger essaie de nouveau, en attendant de plus en plus : 1, 3, 9, 27 et 81 secondes, à 10 % près. Une panne passagère a donc environ deux minutes pour se résoudre.

Au sixième échec, le message va dans une seconde file, `failed`. Il n'est pas perdu, mais personne ne le reprendra tout seul. Pour regarder, dans le [terminal de production](index.md#deux-terminaux) :

```bash
docker compose exec worker php bin/console messenger:stats
docker compose exec worker php bin/console messenger:failed:show
```

Sans échec, la file est vide. Pour en provoquer un, nous avons renommé la table `report` pendant deux minutes. Le message est arrivé dans `failed` après 116 secondes. La page a continué d'annoncer le retard.

**Réparer**, une fois la cause corrigée : demander un nouveau calcul du mois ([fiche 7](07-reconstruire.md)), puis retirer le message gardé. Il ne contient qu'un mois, donc rien n'est perdu en le supprimant. Remplacez `2027-03` par le mois touché, et `24` par le numéro que montre `messenger:failed:show`.

```bash
docker compose exec app php bin/console app:reports:rebuild 2027-03
docker compose exec worker php bin/console messenger:failed:remove 24 --force
```

Une nouvelle saisie dans ce mois réparerait aussi le rapport : son message fait recalculer tout le mois.

Un message que l'on ne pourra jamais traiter, comme un mois écrit `2027-13`, suit le même chemin : environ deux minutes de tentatives inutiles, puis `failed`. On pourrait l'y envoyer tout de suite, avec l'exception `UnrecoverableMessageHandlingException` de Messenger. Mais un message ainsi marqué serait **supprimé** au premier rejeu avec `messenger:failed:retry`. [ProjectMonthHandler](../../src/Infrastructure/Messaging/ProjectMonthHandler.php) préfère attendre et ne rien perdre.

## Ce que le contrôle de santé ne dit pas

Docker vérifie le worker toutes les 30 secondes avec `messenger:stats async`. La commande réussit si l'application démarre et si la base répond. **Elle ne prouve pas que le worker avance** : avec un calcul bloqué pendant 40 secondes, le conteneur restait « healthy » (essayé).

Pour une vraie surveillance, regardez plutôt l'âge du plus vieux message en attente, et le nombre de messages dans `failed`. Ce projet n'a pas d'alerte.

## À retenir

- Le message part avec la dépense, ou pas du tout.
- Un doublon arrive un jour. Le rendre inoffensif est plus simple que l'empêcher.
- Une reprise rapide demande deux réglages : l'abandon du message et le réveil du worker.
- Une file `failed` que personne ne regarde est une perte silencieuse.
