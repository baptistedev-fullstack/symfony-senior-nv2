# 7. Reconstruire un rapport

Une projection se calcule à partir d'autres données. On peut donc la jeter et la refaire. C'est son grand avantage, et il faut un outil pour s'en servir.

## La commande

Un mois, ou tous :

```bash
docker compose exec app php bin/console app:reports:rebuild 2027-03
docker compose exec app php bin/console app:reports:rebuild --all
```

```text
Recalcul demandé au worker : 1 mois.
```

[RebuildReportsCommand](../../src/Infrastructure/Console/RebuildReportsCommand.php) **ne calcule rien elle-même**. Elle place un message par mois dans la file, et le worker fait le travail. Ainsi, il n'existe qu'un seul code qui écrit les rapports, avec un seul verrou. Si le worker est arrêté, la commande réussit quand même, et le calcul attend.

Elle demande les mois à la table des révisions. Un mois qui n'a jamais eu de dépense est refusé avec une phrase claire.

Pour `--all`, les messages partent en un seul lot, avec un outil nouveau dans Symfony 8.2 :

```php
new BatchDispatcher($this->eventBus)->dispatch(
    array_map(static fn (string $month): MonthChanged => new MonthChanged($month, force: true), $months),
);
```

Sur dix ans, cela fait environ 120 messages. Le transport peut les écrire à plusieurs par `INSERT`, au lieu d'un par message.

## Quand `force` est nécessaire

Remarquez `force: true`. Un message ordinaire s'arrête si le rapport a déjà la révision du mois. La reconstruction, elle, doit calculer même dans ce cas. Pourquoi ?

La révision dit « j'ai compté tous les changements ». Elle ne dit pas « j'ai bien compté ».

| Situation | La révision est… | Un message ordinaire suffit ? |
|---|---|---|
| Le worker a pris du retard | Ancienne | Oui |
| Les rapports ont été supprimés | Absente | Oui |
| Le calcul avait un bug, corrigé depuis | **La bonne** | Non, il faut `force` |
| Le rapport change de forme (une nouvelle colonne) | **La bonne** | Non, il faut `force` |
| Une dépense a été modifiée en SQL, sans passer par une commande | **La bonne** | Non, il faut `force` |

Le troisième cas est testé par `testARebuildRepairsAWrongReport`, dans [ProjectionTest](../../tests/Infrastructure/ProjectionTest.php) : un total est faussé en base, un message ordinaire ne le voit pas, un message avec `force` le répare.

Le dernier cas a été essayé à la main : la page affichait l'ancien total et « à jour ». **La page ne connaît que les changements annoncés.** Ne modifiez donc pas la table `expense` en SQL, ou reconstruisez ensuite.

## Tout perdre, tout refaire

Essayez, avec l'image de production ou une base de développement. Supprimer un rapport supprime aussi ses lignes :

```bash
docker compose exec database psql -U app -d app -c 'DELETE FROM report'
```

La page d'un mois utilisé dit « Rapport en préparation ». Reconstruisez avec `--all` : les totaux reviennent.

Le test `testADeletedProjectionIsRebuiltIdentically` fait la même chose et compare. **Identique ne suffit pas** : un calcul faux, refait deux fois, donne deux fois le même résultat faux. Le test compare donc aussi à des totaux écrits à la main ([fiche 8](08-tester-l-asynchrone.md#des-totaux-écrits-à-la-main)).

## Ce qu'on ne peut pas refaire

- **La table des révisions.** `expense_month` appartient à l'écriture. Sans elle, l'application croit qu'aucun mois n'a servi : la page affiche zéro, et la commande ne trouve aucun mois (essayé). Il faudrait la réécrire à partir des dépenses, en SQL.
- **Un ancien rapport.** Corriger une dépense remplace son ancienne valeur. Personne ne peut demander « le rapport de mars, tel qu'il était le 5 avril ». Il faudrait garder tous les changements : c'est l'*event sourcing* ([fiche 9](09-defendre-ce-choix.md#pourquoi-pas-levent-sourcing-)).

## Pendant une reconstruction

Le site reste ouvert. Chaque mois est remplacé d'un coup, et les saisies n'attendent pas ([fiche 4](04-la-projection.md#remplacer-sans-trou)). Avec `--all`, des mois recalculés côtoient un moment des mois qui ne le sont pas encore. Après la correction d'un bug, l'écart entre deux mois peut donc être faux pendant ce temps, et rien ne l'annonce : les révisions, elles, sont bonnes.

## À retenir

- Une projection se jette et se refait. Les révisions et les dépenses, non.
- La reconstruction passe par le même worker et le même code que le reste.
- `force` sert quand le calcul a changé, pas les données.
- « Refait à l'identique » ne prouve pas « juste ».
