# Git

Les bases (commit, branche, index, pull request) sont dans [la fiche du premier niveau](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/08-git.md). Voici ce qui est propre à ce projet.

## Les branches

| Branche | Rôle |
|---|---|
| `main` | Doit rester en état de marche. Une arrivée publie une image si la CI réussit ([ci-cd.md](ci-cd.md)) |
| `feat/suivi-depenses` | La construction de ce niveau |

Une branche sert à un seul sujet, et rejoint `main` par une pull request, une fois la CI verte.

## Les messages de commit

Ils suivent la convention [Conventional Commits](https://www.conventionalcommits.org/fr/v1.0.0/) : un type, deux points, puis ce que fait le changement.

| Type | Usage | Exemple tiré de l'historique |
|---|---|---|
| `feat` | Une fonction de plus | `feat: projette les rapports mensuels et les reconstruit à la demande` |
| `fix` | Une correction | `fix: refuse un hôte étranger, qui lisait et modifiait les dépenses` |
| `test` | Les tests seuls | `test: ajoute la course de deux saisies du même identifiant` |
| `ci` | Les vérifications automatiques | `ci: vérifie la qualité, les pannes, la charge et les failles de l'image` |
| `docs` | La documentation | `docs: ajoute la documentation de formation` |

Un bon message dit l'effet, pas le geste. « Refuse un hôte étranger » se comprend sans ouvrir le code. « Modifie framework.yaml » n'apprend rien.

## Lire l'histoire du projet

```bash
git log --oneline --reverse
```

L'ordre des commits suit le trajet d'une dépense :

1. les règles, sans framework ;
2. les commandes et leurs ports ;
3. la transaction : la dépense et son message ;
4. la projection et sa reconstruction ;
5. les pages, retard compris ;
6. l'image, le worker, les pannes et la CI.

Les commits `fix` valent la lecture. Chacun corrige un défaut trouvé en relisant ou en essayant, par exemple une page qui disait « à jour » alors qu'elle était en retard :

```bash
git log --oneline --grep='^fix'
```

`git show` suivi d'un identifiant affiche la correction, avec son test.

## Ce qui n'est jamais commité

| Fichier | Pourquoi |
|---|---|
| `.env.local` et ses variantes | Vos valeurs personnelles |
| `config/secrets/**/*.decrypt.private.php` | Une clé qui ouvre les secrets chiffrés de Symfony. Le projet n'en a pas, mais la règle est là |
| `vendor/`, `var/` | Ils se refont avec une commande |
| `depenses.env` | Les secrets de production. Le [README](../README.md#démarrage-avec-limage-publiée) le crée hors du dépôt |

Les règles des trois premières lignes sont dans [.gitignore](../.gitignore). `depenses.env` n'y est pas : seul son emplacement, hors du dépôt, le protège. Ne le copiez pas dedans. Les fichiers [.env](../.env), [.env.dev](../.env.dev) et [.env.test](../.env.test) sont commités : ils ne contiennent que des valeurs de développement, donc publiques. L'image de production refuse leurs valeurs de `APP_SECRET` ([docker.md](docker.md#le-refus-de-démarrer)).

Un secret commité par erreur reste dans l'historique, même supprimé ensuite. Il faut le remplacer, pas seulement l'effacer.
