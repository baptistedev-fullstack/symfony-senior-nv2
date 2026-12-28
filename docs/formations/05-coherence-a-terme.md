# 5. La cohérence à terme, et comment la dire

## Le retard

Entre une saisie et le recalcul du rapport, il y a un délai. Pendant ce délai, la liste compte la dépense et le rapport ne la compte pas. Les deux se rejoignent ensuite : c'est la **cohérence à terme** (*eventual consistency*).

**Combien de temps ?** Dans le cas ordinaire, moins d'une demi-seconde (mesuré avec l'image de production sur un Mac, dix saisies de suite). Le worker attend un signal de PostgreSQL et se réveille aussitôt. Si le worker est arrêté, le délai dure aussi longtemps que l'arrêt.

Le retard n'est pas un défaut à cacher. Le défaut serait d'afficher un ancien total comme s'il était bon.

## Comment savoir

Deux nombres suffisent :

- la révision du mois, augmentée par chaque commande ;
- la révision du rapport, celle qu'il a comptée.

La requête lit les deux en même temps que les totaux, et [ReportState](../../src/Application/Query/ReportState.php) en tire un état :

```php
return match (true) {
    null === $wanted => self::Unused,
    null === $have => self::Pending,
    $have < $wanted => self::Late,
    default => self::UpToDate,
};
```

Pas d'heure dans cette comparaison. Deux horloges peuvent différer, et deux saisies peuvent arriver dans la même seconde. Un compteur, lui, ne se trompe pas.

### Les quatre états

| État | Ce qui s'est passé | Ce que dit la page du mois |
|---|---|---|
| `Unused` | Aucune dépense n'a jamais touché ce mois | « Aucune dépense ce mois-ci. », total à zéro |
| `Pending` | Des dépenses, mais pas encore de rapport | « Rapport en préparation. Rechargez la page. », aucun total |
| `Late` | Un rapport, plus ancien que le dernier changement | « calculé à 14:32:07 », puis « Une saisie récente n'est pas encore comptée. Rechargez la page. » |
| `UpToDate` | Le rapport compte tout | « à jour à 14:32:07 » |

## Des phrases justes

Le [gabarit](../../templates/report.html.twig) suit quelques règles :

- **Ne jamais afficher zéro pour « je ne sais pas ».** `Pending` et `Unused` n'ont pas de rapport tous les deux, mais l'un vaut « bientôt » et l'autre « rien ». Les confondre annoncerait 0 € à une personne qui vient de saisir 500 €.
- **Ne jamais écrire « à jour » sur un rapport en retard.** L'heure reste utile, mais le mot change : « calculé à ».
- **L'avis de retard est au-dessus du tableau.** On le lit avant les chiffres.
- **La date s'ajoute si le calcul n'est pas du jour** : « à jour le 27 décembre 2026 à 14:32:07 ». Une heure seule tromperait le lendemain.
- **Dire quoi faire** : « Rechargez la page ». Elle ne se met pas à jour seule, car le site n'a pas de JavaScript.

Le mot « révision » n'est affiché nulle part. C'est notre vocabulaire, pas celui de la personne.

## L'écart dépend de deux mois

Mars est à jour, mais février est en retard. L'écart « par rapport à février » est donc provisoire, même si les totaux de mars sont bons. `isLate()` regarde les deux :

```php
return array_any(
    [$this->state, $this->previousState],
    static fn (ReportState $state): bool => ReportState::Late === $state || ReportState::Pending === $state,
);
```

Et quand il n'y a rien à comparer, la colonne disparaît. [MonthReport](../../src/Application/Query/MonthReport.php) rend `null`, pas zéro, dans deux cas : l'un des deux rapports n'est pas prêt, ou le mois précédent n'a jamais servi. [ReportPagesTest](../../tests/Infrastructure/Web/ReportPagesTest.php) vérifie ces phrases.

## La personne qui vient d'écrire

Le pire moment pour un retard est juste après une saisie : « j'ai cliqué, et rien n'a changé ». Voici trois réponses possibles :

| Réponse | Ici |
|---|---|
| Lire la source après une écriture | Oui : on revient sur la liste, qui lit la table des dépenses |
| Dire que la suite arrive | Oui : la page du rapport annonce le retard |
| Attendre la fin du calcul avant de répondre | Non : un worker arrêté bloquerait les saisies |

## Essayer

Dans le [terminal de production](index.md#deux-terminaux), avec au moins une dépense déjà comptée ce mois-ci :

```bash
docker compose stop worker
```

Ajoutez une dépense du même mois. Elle est dans la liste. Le rapport du mois annonce le retard, avec ses anciens totaux. Puis :

```bash
docker compose start worker
```

Rechargez le rapport après quelques secondes : le retard a disparu.

## À retenir

- La cohérence à terme est un délai, en général très court, mais sans maximum si le worker est arrêté.
- Un compteur dit le retard mieux qu'une heure.
- « Pas encore calculé », « en retard » et « zéro » sont trois réponses différentes.
- Juste après une saisie, montrer une page qui lit la source.
