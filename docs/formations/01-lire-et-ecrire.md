# 1. Lire et écrire sont deux besoins

## Le besoin

Une personne tient ses dépenses. Elle fait deux choses très différentes :

- **elle écrit** : « 12,50 € de courses, aujourd'hui ». Il faut vérifier le montant, la date, le libellé, et ne rien enregistrer de faux ;
- **elle lit** : « combien ai-je dépensé en mars, par catégorie, et est-ce plus qu'en février ? ». Il n'y a rien à vérifier. Il faut additionner beaucoup de lignes et les présenter.

L'écriture porte sur **une** dépense et beaucoup de règles. La lecture porte sur **beaucoup** de dépenses et aucune règle.

## Avec un seul modèle

Un **modèle** est la forme que le code donne aux données : des classes, et les tables derrière. Dans une application Symfony habituelle, une seule entité `Expense` servirait à tout : au formulaire, à la liste, au rapport.

C'est simple, et c'est souvent le bon choix. La gêne arrive quand les deux besoins tirent dans des sens opposés. Pour un rapport, charger des centaines d'objets faits pour être modifiés serait du gâchis, alors qu'on veut six nombres. On écrit donc à part une requête qui additionne dans la base : c'est déjà un début de modèle de lecture.

## Deux modèles

Le **CQRS** (*Command Query Responsibility Segregation*, « séparer la responsabilité des commandes et celle des requêtes ») donne un modèle à chaque besoin :

- une **commande** demande un changement, et ne renvoie rien ;
- une **requête** pose une question, et ne change rien.

| | Écriture | Lecture |
|---|---|---|
| Question posée | « Ai-je le droit ? » | « Que dois-je afficher ? » |
| Objet central | [Expense](../../src/Domain/Expense.php), avec ses règles | [MonthReport](../../src/Application/Query/MonthReport.php), un résultat prêt à afficher |
| Accès à la base | Doctrine ORM, une ligne à la fois | SQL direct |
| Tables | `expense`, `expense_month` | `report`, `report_line`, et `expense` pour la liste |
| Bus | `command.bus` | `query.bus` |

Un **bus** est un objet à qui l'on confie un message : il trouve la classe qui sait le traiter. Ici, c'est celui de Symfony Messenger ([fiche 2](02-les-commandes.md#les-trois-bus)).

Les deux côtés ne se croisent pas :

- l'écriture ne lit ni n'écrit jamais `report` et `report_line` ;
- la lecture n'utilise ni la classe `Expense`, ni l'ORM. Elle partage seulement deux petits types du métier, [Month](../../src/Domain/Month.php) et [Category](../../src/Domain/Category.php).

**Deux bus ne suffisent pas à faire du CQRS.** Si les deux côtés passaient par la même entité, il n'y aurait qu'un modèle, avec plus de fichiers autour.

## Qui remplit les rapports ?

Les tables `report` et `report_line` sont une **projection** : des données calculées à partir d'autres données, et rangées dans la forme où on les lira. Personne ne les saisit.

Quand une dépense change, un message part dans une **file**, une liste de travaux à faire. Un **worker**, un programme qui tourne à côté du site, lit la file et recalcule le mois touché.

```mermaid
flowchart LR
    P[Personne] -->|commande| E[Écriture<br/>Expense et ses règles]
    E --> T[(expense<br/>expense_month)]
    E -->|le mois a changé| F[(file)]
    F --> K[Worker]
    T --> K
    K --> R[(report<br/>report_line)]
    P -->|requête| L[Lecture<br/>SQL direct]
    R --> L
    T -->|liste d'un mois| L
```

## Le trajet d'une saisie

1. Le [contrôleur](../../src/Infrastructure/Web/ExpenseController.php) lit le formulaire et envoie une commande `RecordExpense`.
2. [RecordExpenseHandler](../../src/Application/Command/RecordExpenseHandler.php) demande au métier de vérifier la dépense, l'enregistre, puis annonce que son mois a changé.
3. La personne revient sur la liste. Sa dépense y est déjà, car la liste lit la table des dépenses.
4. Le worker reçoit le message et recalcule le rapport du mois.
5. La page du rapport lit la projection. Si le worker n'a pas encore fini, elle le dit.

Voici l'étape 2, en entier :

```php
public function __invoke(RecordExpense $command): void
{
    $expense = Expense::record(
        $command->id,
        Money::ofCents($command->cents),
        $command->day,
        $command->category,
        $command->label,
        LocalTime::today($this->clock->now()),
    );
    $this->expenses->add($expense);
    $this->changedMonths->announce($expense->month());
}
```

Le mot « rapport » n'y est pas. Celui qui écrit sait que le mois a changé. Il ne sait pas ce que d'autres en feront.

Le métier, lui, est isolé comme au [niveau précédent](https://github.com/baptistedev-fullstack/symfony-senior-nv1) : `src/Domain/` n'utilise que PHP, et Deptrac le vérifie. Ce n'est pas exigé par le CQRS. Les deux idées vont bien ensemble, mais chacune existe sans l'autre.

## Ce qu'on gagne

- **Chaque côté a la forme qui lui convient.** Ajouter une colonne au rapport ne touche pas aux règles d'une dépense.
- **Une lecture est courte à écrire** : une requête SQL, un objet de résultat.
- **Une saisie n'attend pas le calcul du rapport.** Un [test](../../tests/Infrastructure/ProjectionRaceTest.php) enregistre une dépense pendant qu'un calcul est retenu : `testRecordingIsNotBlockedByARunningProjection`.

## Ce qu'on paie

- **Le rapport peut être en retard.** C'est le vrai prix, et il se voit à l'écran ([fiche 5](05-coherence-a-terme.md)).
- **Un programme de plus** à lancer et à surveiller : le worker ([fiche 6](06-pannes-et-doublons.md)).
- **Des pannes nouvelles** : message doublé, message en désordre, worker tué.
- **Plus de fichiers** : une commande et son handler, une requête et le sien.

Martin Fowler, auteur d'un article de référence sur le sujet, [prévient](https://martinfowler.com/bliki/CQRS.html) que pour la plupart des systèmes, il ajoute une complexité risquée. Pour ce carnet de dépenses, un simple `GROUP BY` suffirait : la [fiche 9](09-defendre-ce-choix.md) le mesure. Le CQRS est ici le sujet, pas une nécessité.

## À retenir

- Écrire, c'est vérifier une chose. Lire, c'est présenter beaucoup de choses.
- Le CQRS donne un modèle à chacun. Deux bus sur le même modèle n'en sont pas.
- La lecture peut être en retard sur l'écriture : il faut le dire à la personne.
- C'est un choix qui a un prix, pas une étape obligatoire.
