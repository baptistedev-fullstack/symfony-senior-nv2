# 9. Défendre ce choix

En entretien, « j'ai fait du CQRS » appelle aussitôt « pourquoi ? ». Cette fiche prépare la réponse, chiffres compris. Elle commence par ce qui dérange.

## La mesure

Le rapport pourrait être calculé à chaque visite, avec un `GROUP BY` : la requête SQL qui additionne par catégorie. Est-ce trop lent ? [mesurer.sh](../../tests/mesure/mesurer.sh) compare :

| Dépenses | Page du mois, `GROUP BY` | Page du mois, projection | Page de l’année, `GROUP BY` | Page de l’année, projection | Recalcul d’un mois | `REFRESH` de la vue |
|---|---|---|---|---|---|---|
| 1 000 | 0,04 ms | 0,16 ms | 0,06 ms | 0,19 ms | 0,23 ms | 0,92 ms |
| 100 000 | 0,45 ms | 0,16 ms | 2,07 ms | 0,19 ms | 0,50 ms | 21 ms |
| 1 000 000 | 5,34 ms | 0,15 ms | 25 ms | 0,19 ms | 3,10 ms | 77 ms |

*Le 2026-12-28, Apple M3, Docker 29.10.2 avec 8 processeurs et 8.2 Go, PostgreSQL 16.13. Médiane de cinq, dans PostgreSQL seul : ni réseau ni PHP. La projection est la vraie requête de la page, état des rapports compris. La page du mois lit aussi le mois précédent.*

Les dépenses sont réparties sur dix ans. Un million, c'est plus de 270 dépenses par jour, tous les jours.

**Ce que ces chiffres disent :**

- à 1 000 dépenses, **la projection est plus lente** que le `GROUP BY`. Elle lit aussi les révisions, pour connaître le retard ;
- à 100 000, elle est environ trois fois plus rapide pour le mois. Mais on passe de 0,45 à 0,16 milliseconde : personne ne le verra ;
- à un million, l'écart est grand (environ 35 fois pour le mois), et pourtant le `GROUP BY` reste **sous 30 millisecondes**, même pour une année ;
- la durée de la projection ne dépend presque pas du nombre de dépenses. C'est sa vraie qualité.

**Comment ils sont pris :** le premier essai n'est pas compté, donc les données sont déjà en mémoire. « Recalcul d’un mois » est le même travail que `MonthProjector`, écrit en SQL dans [mesure.sql](../../tests/mesure/mesure.sql) : ce n'est pas la classe PHP elle-même.

**Ce qu'ils ne disent pas :** le temps du réseau, de PHP et de la page, ni ce qui se passe quand beaucoup de personnes lisent en même temps. Sur votre machine, ils seront différents. Pour mesurer, dans le [terminal de développement](index.md#deux-terminaux) :

```bash
bash tests/mesure/mesurer.sh
```

### La conclusion honnête

**Pour un carnet personnel, la vitesse ne justifie pas le CQRS.** Une requête `GROUP BY` et l'index sur le jour suffisent, sans worker, sans retard et sans file. Ce projet utilise le CQRS pour l'apprendre.

### Ce qui le justifierait

- **Un calcul vraiment long**, même avec de bons index : des millions de lignes par page, ou des données venues de plusieurs systèmes.
- **Beaucoup plus de lectures que d'écritures**, sur le même résultat : calculer une fois, lire mille fois.
- **Des lectures d'une autre forme** que l'écriture : un moteur de recherche, un tableau de bord, un export.
- **Des règles d'écriture riches**, que les besoins d'affichage viennent sans cesse déformer.

Avant d'y passer, il faut mesurer, et accepter le retard. Si le métier refuse tout retard, la projection asynchrone n'est pas la réponse.

## Les autres solutions

| Solution | Pour | Contre |
|---|---|---|
| `GROUP BY` à chaque lecture | Toujours juste, rien à entretenir | Plus lent quand les données grandissent |
| Vue matérialisée | Une ligne de SQL, aucun worker obligatoire | Recalcule **tout** à chaque fois, et rien ne la rafraîchit seule |
| Projection dans la même transaction | Aucun retard | La saisie attend le calcul, et les saisies d'un même mois s'attendent plus longtemps |
| Projection asynchrone (choisie) | La saisie n'attend pas | Un retard, un worker, des pannes à prévoir |

### Et une vue matérialisée ?

C'est une requête dont PostgreSQL garde le résultat. `REFRESH MATERIALIZED VIEW` le recalcule, en entier : 77 ms à un million de dépenses, contre 3 ms pour un seul mois ici.

77 ms, c'est peu ! Un `REFRESH` toutes les cinq minutes serait une très bonne réponse à beaucoup de besoins réels. Il manquerait deux choses que ce projet montre : savoir **quel** mois est en retard, et ne recalculer que lui. Un `REFRESH` ordinaire bloque aussi les lectures pendant qu'il travaille. L'option `CONCURRENTLY` l'évite, avec un index unique sur la vue ([documentation](https://www.postgresql.org/docs/16/sql-refreshmaterializedview.html)).

### Pourquoi ne pas ajouter la différence ?

« +42 € en mars » serait plus rapide que relire tout le mois. Mais un message doublé compterait deux fois, et il faudrait garder la liste des messages déjà traités. Une correction demanderait l'ancienne valeur et la nouvelle. Le recalcul coûte environ 3 ms avec un million de dépenses : ce n'est pas assez pour accepter ce risque ([fiche 4](04-la-projection.md#recalculer-plutôt-quajouter)).

La différence devient utile quand relire coûte trop cher : des millions de lignes par rapport.

## Les questions

### CQRS, est-ce deux bases de données ?

Non. C'est deux **modèles**. Ici, une seule base PostgreSQL, avec des tables d'écriture et des tables de lecture. Séparer les bases est une étape de plus, pour d'autres raisons.

### CQRS est-il forcément asynchrone ?

Non plus. La liste des dépenses est une lecture CQRS sans aucun retard : du SQL direct, sur la table d'écriture. Le retard vient de la projection asynchrone, pas du CQRS.

### Pourquoi une commande ne renvoie-t-elle rien ?

Pour garder les deux rôles séparés : qui veut une réponse pose une question. L'identifiant, choisi avant l'envoi, suffit pour retrouver la dépense ([fiche 2](02-les-commandes.md#lidentifiant-est-choisi-par-lappelant)). C'est une convention, pas une loi : beaucoup de projets renvoient l'identifiant, et s'en portent bien.

### Pourquoi pas l'event sourcing ?

L'**event sourcing** enregistre tous les événements (« dépense ajoutée », « montant corrigé ») au lieu de l'état actuel. L'état se retrouve en les rejouant. On confond souvent les deux, car ils vont bien ensemble. Mais **ils sont indépendants**, et ce projet le montre.

On y gagne l'histoire complète. On y perd la simplicité : un événement écrit il y a trois ans doit rester lisible pour toujours. Pour des comptes bancaires ou des dossiers à contrôler, cela se défend. Ici, personne n'a demandé l'histoire d'une dépense.

### Et avec RabbitMQ ?

Il faudrait alors écrire dans deux systèmes, sans transaction commune. La réponse classique est l'***outbox*** (« boîte d'envoi ») : écrire le message dans une table, avec la donnée, puis laisser un programme le transmettre à RabbitMQ.

Symfony 8.2 ajoute pour cela une option `outbox` aux transports. Elle n'est pas utilisée ici, car **la file est déjà dans la base** : il n'y a rien à transmettre. Si la file devenait trop lente, l'outbox serait l'étape suivante, sans changer les handlers.

### Que se passe-t-il si le worker meurt ?

L'ancien rapport reste affiché, entier, avec l'avis de retard. Le message est repris après environ 70 secondes ([fiche 6](06-pannes-et-doublons.md#le-worker-tué)). Aucune saisie n'est perdue, car la dépense est déjà enregistrée.

### Et deux workers en même temps ?

Deux mois différents avancent en parallèle. Pour le même mois, le second attend le verrou, puis s'arrête s'il n'y a plus rien à compter ([fiche 4](04-la-projection.md#le-verrou-du-mois)). Le script de charge le fait avec 200 saisies et deux workers. Pour en lancer deux, dans le [terminal de production](index.md#deux-terminaux) :

```bash
docker compose up -d --wait --scale worker=2
```

### Comment savez-vous que le rapport est juste ?

Trois preuves : des totaux écrits à la main, des courses provoquées avec des verrous, et un script qui tue un vrai worker ([fiche 8](08-tester-l-asynchrone.md)). Et une limite avouée : une dépense modifiée en SQL, sans passer par une commande, ne serait pas vue ([fiche 7](07-reconstruire.md#quand-force-est-nécessaire)).

### Qu'est-ce qui lâcherait en premier avec cent fois plus de monde ?

Je ne l'ai pas mesuré. Mon hypothèse, d'après le code : la ligne de révision du mois, car toutes les saisies d'un même mois y passent une par une. L'étape d'après serait une ligne par personne et par mois, ce qui demande d'abord des comptes.

Le recalcul, lui, se regroupe déjà tout seul. Si 50 messages attendent pour mars, le premier compte tout, et les autres s'arrêtent à la révision (essayé : 50 saisies, un seul calcul).

## Quand s'en passer

- L'application enregistre et affiche les mêmes données, sans calcul. C'est le cas de la plupart des formulaires.
- Un `GROUP BY` bien indexé répond assez vite. **Mesurez d'abord.**
- Personne ne peut surveiller un worker et une file d'échecs.
- Le métier n'accepte aucun retard.

On peut aussi s'arrêter en chemin. Des lectures en SQL direct, à côté d'une écriture avec l'ORM, sans bus ni projection, apportent déjà une bonne part du bénéfice pour un coût très faible.

## La réponse en une minute

> « J'ai séparé l'écriture, qui protège des règles, et la lecture, qui présente des totaux. Les rapports sont calculés par un worker, dans la même base, donc le message part dans la même transaction que la dépense. Un message dit seulement quel mois a changé : un doublon est sans effet. Chaque mois a un numéro de révision, et la page dit quand elle est en retard. J'ai mesuré : pour un carnet personnel, un `GROUP BY` suffisait. Je l'ai fait pour apprendre, et je sais à partir de quand cela vaut son prix. »

## À retenir

- Le CQRS est un choix local, pour une partie de l'application, pas pour toute.
- Donner la mesure, même quand elle va contre son propre choix.
- CQRS, asynchrone et event sourcing sont trois décisions différentes.
