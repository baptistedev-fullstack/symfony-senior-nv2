# 4. La projection : recalculer un mois

Une **projection** est un résultat calculé d'avance et rangé dans une table. La lecture n'a plus qu'à le prendre.

| Table | Contenu | À qui elle appartient |
|---|---|---|
| `expense` | Les dépenses. La seule source de vérité | L'écriture |
| `expense_month` | La révision de chaque mois | L'écriture |
| `report` | Un rapport par mois : la révision comptée, l'heure du calcul | La lecture |
| `report_line` | Un total par mois et par catégorie | La lecture |

On peut supprimer `report` et `report_line` : ils se recalculent ([fiche 7](07-reconstruire.md)). On ne peut pas perdre les deux autres. Leur détail est dans [base-de-donnees.md](../base-de-donnees.md).

## Recalculer plutôt qu'ajouter

Une dépense de 42 € arrive en mars. Il y a deux façons de mettre à jour le rapport :

| | Ajouter la différence | Recalculer le mois (choisi) |
|---|---|---|
| Le message dit | « +42 € en mars » | « mars a changé » |
| Le worker fait | `total = total + 42` | La somme de toutes les dépenses de mars |
| Message reçu deux fois | Total faux : 84 € | Aucun effet |
| Messages dans le désordre | À étudier, cas par cas | Aucun effet |
| Travail | Très court | Relit tout le mois |

Une file peut donner deux fois le même message, par exemple après la mort d'un worker ([fiche 6](06-pannes-et-doublons.md)). Le recalcul est idempotent : une fois ou dix, le résultat est le même.

Le message ne contient donc que le mois ([MonthChanged](../../src/Application/Projection/MonthChanged.php)) :

```php
public function __construct(
    public string $month,
    public bool $force = false,
) {
}
```

Ni montant, ni libellé : il n'y a rien à perdre, rien à fausser, et rien de personnel dans la file. `force` sert à la [reconstruction](07-reconstruire.md#quand-force-est-nécessaire).

Le coût du recalcul reste faible : environ 3 ms dans PostgreSQL pour un mois d'un carnet d'un million de dépenses ([fiche 9](09-defendre-ce-choix.md#la-mesure)).

## Les cinq étapes

Tout est dans [MonthProjector](../../src/Infrastructure/ReadModel/MonthProjector.php), et dans une transaction :

1. prendre le verrou du mois ;
2. lire la révision du mois ;
3. s'arrêter si le rapport a déjà cette révision ;
4. faire la somme des dépenses, par catégorie ;
5. remplacer le rapport, avec la révision lue à l'étape 2.

L'ordre de ces étapes n'est pas un détail. Les deux sections suivantes disent pourquoi.

## La révision avant les dépenses

La révision est le compteur que chaque commande augmente ([fiche 2](02-les-commandes.md#une-seule-transaction)). Le rapport garde celle qu'il a comptée. Si celle du rapport est plus petite, il est en retard.

Une saisie peut arriver **pendant** le calcul, entre deux lectures, même si elles sont dans une seule transaction. Par défaut, PostgreSQL montre à chaque requête SQL ce qui est validé au moment où elle commence (niveau `READ COMMITTED`). Que se passe-t-il selon l'ordre ?

| Ordre | Saisie arrivée entre les deux lectures | Résultat |
|---|---|---|
| Révision, puis dépenses (choisi) | Comptée dans la somme, mais la révision lue est l'ancienne | Rapport complet, annoncé en retard. Le message suivant le corrige |
| Dépenses, puis révision | Absente de la somme, mais la révision lue est la nouvelle | Rapport **faux, annoncé à jour**. Personne ne le corrigera |

Le premier ordre se trompe du bon côté : il peut annoncer un retard qui n'existe pas, jamais cacher un retard réel.

```php
// La révision avant les dépenses : une saisie arrivée entre les deux est comptée, et le rapport
// annoncé en retard. Dans l'autre ordre, elle manquerait dans un rapport annoncé à jour.
$revision = $this->connection->fetchOne('SELECT revision FROM expense_month WHERE month = ?', [$firstDay]);
```

`testAnExpenseArrivingWhileReadingIsNeverHidden`, dans [ProjectionRaceTest](../../tests/Infrastructure/ProjectionRaceTest.php), arrête un vrai worker à cet endroit et ajoute une dépense. Avec l'ordre inverse, il trouve 1250 centimes au lieu de 2000 (essayé).

## Le verrou du mois

Deux workers peuvent recevoir deux messages pour mars. Sans précaution :

1. A lit la révision 1 et la somme : 12,50 € ;
2. une saisie de 7,50 € arrive : révision 2 ;
3. B lit la révision 2, calcule 20,00 € et écrit le rapport ;
4. A, plus lent, écrit **son** rapport par-dessus : révision 1, 12,50 €.

Le résultat récent est perdu. La page annonce bien un retard, puisque 1 est plus petit que 2. Mais la file est vide : plus rien ne viendra le rattraper avant la prochaine saisie (essayé à la main, sans verrou, avec deux connexions).

La solution : un seul calcul à la fois pour un même mois.

```php
// Avant toute lecture : sinon un calcul ancien pourrait s'écrire après un plus récent.
$this->connection->executeQuery('SELECT pg_advisory_xact_lock(?, ?)', [self::LOCK, (int) $month->firstDay()->format('Ym')]);
```

C'est un **verrou consultatif** de PostgreSQL. Il ne verrouille aucune ligne : c'est un simple numéro que l'on réserve. Ici, il y en a deux : `7201`, choisi au hasard pour cet usage, et le mois, par exemple `202703`. La base le rend à la fin de la transaction. Si le worker meurt, elle le rend aussi, dès qu'elle a fini la requête SQL en cours.

**Pourquoi pas `SELECT … FOR UPDATE` sur la ligne du mois ?** Les commandes modifient cette ligne pour augmenter la révision. Une saisie devrait donc attendre la fin du calcul. Le verrou consultatif ne gêne que ceux qui le demandent, donc les autres calculs du même mois. Avec `FOR UPDATE`, `testRecordingIsNotBlockedByARunningProjection` échoue (essayé).

Pour voir le verrou servir, lancez ce test dans le [terminal de développement](index.md#deux-terminaux). Il réussit :

```bash
docker compose run --rm app vendor/bin/phpunit --filter testASecondWorkerWaitsForTheMonthLock
```

Retirez la ligne `pg_advisory_xact_lock` et relancez : il échoue, car le second worker n'attend plus `advisory`, le verrou du mois, mais `relation`, la table. Remettez la ligne avec `git restore src/Infrastructure/ReadModel/MonthProjector.php`.

## Remplacer sans trou

Le worker supprime l'ancien rapport, puis écrit le nouveau. Pendant ce temps, une page peut-elle trouver un rapport vide ? Non : les autres connexions ne voient une transaction qu'une fois validée. Jusque-là, elles lisent l'ancien rapport, entier.

Quand la dernière dépense d'un mois est supprimée, la somme ne donne aucune ligne. Le rapport existe alors sans aucun total, et la page affiche zéro. Une simple mise à jour des lignes trouvées aurait gardé l'ancien total. Le test s'appelle `testRemovingTheLastExpenseGivesZero` ([ProjectionTest](../../tests/Infrastructure/ProjectionTest.php)).

## L'écart se calcule à la lecture

La page montre « +38,20 € par rapport à février ». Cet écart n'est pas dans la projection : [MonthReport](../../src/Application/Query/MonthReport.php) le calcule à partir des deux mois.

S'il était enregistré avec mars, une correction de février obligerait à recalculer mars aussi. Une projection doit dépendre du moins de choses possible.

## À retenir

- Un message « ce mois a changé » supporte les doublons et le désordre. « +42 € » ne les supporte pas.
- Lire la révision avant les dépenses : au pire un faux retard, jamais un faux « à jour ».
- Un seul calcul à la fois par mois, avec un verrou qui ne gêne pas les saisies.
- Ce qui dépend de deux projections se calcule à la lecture.
