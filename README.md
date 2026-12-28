# Symfony Senior Nv2 : un suivi de dépenses en CQRS

Dix-septième niveau du parcours de formation Symfony, et deuxième du palier Senior. Le projet tient un carnet de dépenses : on ajoute, on corrige, on supprime, et des rapports par mois et par année se mettent à jour.

L'application est volontairement petite. Le sujet est le **CQRS** : l'écriture et la lecture ont chacune leur modèle. Celui qui écrit protège des règles. Celui qui lit présente des totaux, calculés à l'avance par un programme à part, le **worker**. Le rapport peut donc être en retard de quelques instants, et la page le dit.

```mermaid
flowchart LR
    P[Navigateur]

    subgraph ECR[Écriture]
        C[command.bus] --> H[Handlers<br/>et règles]
    end

    subgraph LEC[Lecture]
        Q[query.bus<br/>lecture seule] --> S[Handlers<br/>SQL direct]
    end

    subgraph BDD[Une seule base PostgreSQL]
        E[(dépenses et<br/>révisions)]
        F[(file)]
        R[(rapports)]
    end

    P -->|changer| C
    P -->|demander| Q
    H -->|une transaction| E
    H -->|même transaction| F
    F --> W[Worker]
    E --> W
    W -->|recalcule le mois| R
    S --> R
    S -->|liste d'un mois| E
```

Quatre affirmations, et leur preuve :

| Affirmation | Preuve |
|---|---|
| Une dépense n'est jamais enregistrée sans son message, ni l'inverse | [WriteTransactionTest](tests/Infrastructure/WriteTransactionTest.php) provoque une panne entre les deux |
| Une requête ne peut pas écrire | PostgreSQL le refuse : [ReadOnlyQueriesTest](tests/Infrastructure/ReadOnlyQueriesTest.php) |
| Un worker tué ne perd aucune saisie, et la page annonce le retard | [verifier-pannes.sh](tests/verifier-pannes.sh) tue un vrai worker. La reprise prend environ 70 secondes |
| Les totaux restent justes avec deux workers et 20 personnes à la fois | [verifier-charge.sh](tests/verifier-charge.sh) compte 200 saisies |

**Et le CQRS était-il nécessaire ?** Non. Pour un carnet personnel, une requête `GROUP BY` suffit, et elle est même plus rapide quand il y a peu de données. La [fiche 9](docs/formations/09-defendre-ce-choix.md) donne la mesure, et dit quand ce choix vaut son prix.

Commencez par [le guide de formation](docs/formations/index.md). Si vous n'avez qu'une heure, lisez [la fiche 1](docs/formations/01-lire-et-ecrire.md), puis [la fiche 9](docs/formations/09-defendre-ce-choix.md).

## Prérequis

- Connaître Symfony, Doctrine, les tests et Docker Compose. La séparation du métier et du framework vient du [niveau précédent](https://github.com/baptistedev-fullstack/symfony-senior-nv1). Messenger est expliqué ici, dans la mesure où ce projet s'en sert.
- Docker avec Docker Compose 2.24 ou plus, `git` et `openssl`. PHP et Composer ne sont pas nécessaires : ils sont dans l'image de développement.

Les commandes sont écrites pour un terminal `bash` ou `zsh`. Sous Windows, utilisez WSL (non essayé).

## Démarrage avec l'image publiée

Une **image** est un paquet qui contient le site, son serveur web et PHP. Celle de ce projet est publiée sur GHCR, le registre d'images de GitHub : vous n'avez rien à construire.

**1. Récupérer le dépôt.**

```bash
git clone https://github.com/baptistedev-fullstack/symfony-senior-nv2.git
cd symfony-senior-nv2
```

**2. Tirer deux secrets au hasard**, dans un fichier à côté du dépôt, lisible par vous seul. Hors du dépôt, il ne peut pas être commité par erreur.

```bash
( umask 077; printf 'APP_SECRET=%s\nPOSTGRES_PASSWORD=%s\n' "$(openssl rand -hex 32)" "$(openssl rand -hex 24)" > ../depenses.env )
```

**3. Dire à Docker Compose quels fichiers lire**, pour ce terminal. Refaites cette ligne dans chaque nouveau terminal : sans elle, Compose lirait `compose.yaml`, le projet de développement.

```bash
export COMPOSE_ENV_FILES=../depenses.env COMPOSE_FILE=compose.prod.yaml
```

**4. Démarrer.**

```bash
docker pull --platform linux/amd64 ghcr.io/baptistedev-fullstack/symfony-senior-nv2:latest
docker compose up -d --wait
```

L'image n'existe que pour les processeurs `amd64` (Intel et AMD). Sur un Mac récent (Apple Silicon), l'option `--platform linux/amd64` est nécessaire : Docker exécute alors l'image en l'**émulant**, c'est-à-dire en traduisant ses instructions. Pour une image adaptée à votre machine, voir [Construire l'image soi-même](#construire-limage-soi-même).

Compose lance dans l'ordre la base, la création des tables, puis le site et le worker.

**5. Ajouter une dépense.** Ouvrez <http://127.0.0.1:8080>, puis « Ajouter une dépense ». Vous revenez sur la liste du mois, et votre dépense y est. Le rapport du mois la compte aussi : le worker a déjà fini.

**6. Voir le retard.** Arrêtez le worker :

```bash
docker compose stop worker
```

Ajoutez une autre dépense. La liste la montre, mais le rapport garde son ancien total et prévient : « Une saisie récente n'est pas encore comptée ». Relancez le worker, attendez quelques secondes et rechargez la page : le total est juste.

```bash
docker compose start worker
```

**7. Tout recalculer.** Un rapport se jette et se refait :

```bash
docker compose exec app php bin/console app:reports:rebuild --all
```

Si le port 8080 est pris, ajoutez `APP_PORT=8090` dans `../depenses.env`, puis relancez `docker compose up -d --wait`. Les autres variables sont dans [docker.md](docs/docker.md#les-variables).

### Arrêter

```bash
docker compose down
```

Les dépenses restent dans un volume : `docker compose up -d --wait` les retrouve. `docker compose down --volumes` efface tout, sans retour possible.

### Construire l'image soi-même

```bash
docker build -t senior-nv2-prod .
echo 'IMAGE=senior-nv2-prod' >> ../depenses.env
docker compose up -d --wait
```

## Démarrage pour développer

Prenez un **nouveau terminal**, sans la ligne `export` précédente. PHP tourne dans l'image de développement, et votre dossier y est monté : un fichier modifié est lu aussitôt, sauf par le worker.

```bash
docker compose build app
docker compose run --rm app composer install
docker compose run --rm app composer test:domaine
docker compose run --rm app composer test
docker compose run --rm app composer qualite
```

| Commande | Ce qu'elle fait |
|---|---|
| `composer test:domaine` | Les règles et les commandes, sans framework ni base |
| `composer test` | Crée la base de test, joue les migrations, compare le schéma, puis lance la suite complète |
| `composer architecture` | Deptrac : qui a le droit d'utiliser quoi |
| `composer qualite` | Style, configuration, PHPStan, puis Deptrac |
| `composer mutation` | Infection : modifie le métier et vérifie qu'un test échoue |

Pour voir le site avec votre code, sur <http://127.0.0.1:8000> :

```bash
docker compose run --rm app php bin/console doctrine:migrations:migrate --no-interaction
docker compose up -d worker
docker compose run --rm -p 127.0.0.1:8000:80 -e SERVER_NAME=:80 app
```

La dernière commande garde le terminal : `Ctrl+C` l'arrête. Le worker garde le code qu'il a chargé : `docker compose restart worker` après un changement.

## Les pages

| Adresse | Méthodes | Rôle |
|---|---|---|
| `/` | `GET` | Mène au mois en cours |
| `/depenses/{month}` | `GET` | Les dépenses d'un mois, comme `/depenses/2027-03` |
| `/depenses/ajouter` | `GET`, `POST` | Ajouter |
| `/depense/{id}/corriger` | `GET`, `POST` | Corriger |
| `/depense/{id}/supprimer` | `GET`, `POST` | Supprimer, après une confirmation |
| `/rapports/{month}` | `GET` | Les totaux d'un mois par catégorie, et l'écart avec le mois précédent |
| `/annees/{year}` | `GET` | Les totaux d'une année, mois par mois |
| `/sante/vivant` | `GET`, `HEAD` | PHP répond |
| `/sante/pret` | `GET`, `HEAD` | La base répond aussi |

## Les règles d'une dépense

- Un montant va de 0,01 € à 100 000 €, avec deux décimales au plus. On peut écrire « 1 234,5 » ou « 12.50 ». « 1,234.50 » est refusé, car il est ambigu.
- Une date n'est jamais dans le futur, et remonte à dix ans au plus. « Aujourd'hui » est le jour à Paris.
- Un libellé compte de 1 à 120 caractères, sur une ligne.
- Il y a six catégories : Courses, Logement, Transport, Santé, Loisirs, Autres.
- Une dépense devenue plus vieille que dix ans reste corrigeable, si sa date ne change pas.

## Limites connues

**Le choix d'architecture**

- **Pour un projet de cette taille, une application Symfony classique suffirait.** Le CQRS est ici le sujet, pas une nécessité. Voir [la fiche 9](docs/formations/09-defendre-ce-choix.md#quand-sen-passer).
- **Deptrac ne garde pas la séparation entre lecture et écriture dans `src/Infrastructure/`.** Il vérifie les couches, pas ce qui se passe à l'intérieur de l'une d'elles. PostgreSQL refuse une écriture faite par `query.bus`, mais rien n'empêche, par exemple, une classe de `ReadModel/` d'utiliser l'ORM. Voir [arborescence.md](docs/arborescence.md#les-couches).

**La sécurité**

- **Il n'y a pas de compte.** Le site n'écoute que sur votre machine (`127.0.0.1`), et toute personne qui peut l'atteindre peut tout lire et tout changer. Ne l'ouvrez pas sur internet sans un proxy qui demande un mot de passe.
- **Un hôte inconnu est refusé.** Sans cela, un site malveillant pourrait lire vos dépenses à travers votre navigateur, même si le site n'écoute que chez vous. [docker.md](docs/docker.md#lhôte-est-contrôlé) explique cette attaque, le *DNS rebinding*. Un site servi sous deux noms doit déclarer le second dans `config/packages/framework.yaml`.

**L'application**

- **Le même formulaire ne peut pas enregistrer deux dépenses identiques.** Le second envoi est pris pour un double clic. Pour deux achats identiques, ouvrez deux fois la page « Ajouter une dépense ».
- **Un ancien formulaire peut faire revenir une dépense supprimée.** Si vous supprimez une dépense, puis revenez en arrière jusqu'au formulaire d'ajout et le renvoyez, elle est enregistrée de nouveau.
- **Un double clic sur « Enregistrer la correction » peut afficher un refus**, alors que la correction est enregistrée : le second envoi porte l'ancienne version. « Voir la version actuelle » le montre.
- **Corriger une dépense supprimée entre-temps donne une page « introuvable »**, et la correction n'est pas enregistrée.
- **Une suppression est définitive.** Une correction remplace aussi l'ancienne valeur, et un ancien rapport ne peut pas être revu ([fiche 7](docs/formations/07-reconstruire.md#ce-quon-ne-peut-pas-refaire)).
- **La liste d'un mois n'a pas de pages.** Tout le mois est affiché : 3 000 dépenses donnent une page d'environ 2 Mo.
- **Une page ne se met pas à jour seule.** Il n'y a pas de JavaScript : quand un rapport est en retard, rechargez la page.
- **L'heure d'un rapport est celle de son calcul**, pas celle de la dernière dépense.
- **Une dépense modifiée en SQL n'est pas vue par les rapports**, jusqu'à une reconstruction ([fiche 7](docs/formations/07-reconstruire.md#quand-force-est-nécessaire)). Celle-ci ignore un mois jamais utilisé : pour une dépense placée en SQL dans un mois neuf, il faut [réparer les révisions](docs/formations/07-reconstruire.md#réparer-les-révisions).

**Le worker**

- **Après la mort d'un worker, son message attend environ 70 secondes** avant d'être repris. Voir [la fiche 6](docs/formations/06-pannes-et-doublons.md#le-worker-tué).
- **Son contrôle de santé prouve l'accès à la base, pas l'avancement du travail.** Un worker bloqué reste « healthy ». Il n'y a pas d'alerte sur la file `failed`.
- **Toutes les saisies d'un même mois passent une par une**, le temps d'une transaction. Pour un carnet, cela ne se voit pas.

**L'image et la CI**

- **Après un redémarrage de la base, des pages peuvent donner une erreur 500**, puis le site se répare seul. Voir [docker.md](docs/docker.md#si-la-base-redémarre).
- **`amd64` seulement.** Sur un Mac récent, il faut `--platform linux/amd64`.
- **Le scan de failles ne voit pas PHP**, compilé dans l'image de base. Voir [ci-cd.md](docs/ci-cd.md#ce-que-le-scan-ne-voit-pas).
- **Un commit de `main` peut rester sans image `sha-…`**, si plusieurs arrivent de près. Voir [ci-cd.md](docs/ci-cd.md#latest-et-sha-).

**Hors sujet à ce niveau** : comptes, budgets, plusieurs devises, import bancaire, API, event sourcing.

## Documentation

| Document | Contenu |
|---|---|
| [Le guide](docs/formations/index.md) | L'ordre de lecture et le trajet d'une dépense |
| [1. Lire et écrire](docs/formations/01-lire-et-ecrire.md) | Deux besoins, deux modèles |
| [2. Les commandes](docs/formations/02-les-commandes.md) | Bus, transaction, double envoi, versions |
| [3. Les requêtes](docs/formations/03-les-requetes.md) | SQL direct et lecture seule |
| [4. La projection](docs/formations/04-la-projection.md) | Recalculer un mois, révision, verrou |
| [5. La cohérence à terme](docs/formations/05-coherence-a-terme.md) | Quatre états, et comment les dire |
| [6. Pannes et doublons](docs/formations/06-pannes-et-doublons.md) | Un worker meurt, un message revient |
| [7. Reconstruire](docs/formations/07-reconstruire.md) | Un mois, tous, et quand forcer |
| [8. Tester l'asynchrone](docs/formations/08-tester-l-asynchrone.md) | Vider la file, provoquer une course |
| [9. Défendre ce choix](docs/formations/09-defendre-ce-choix.md) | La mesure, et les questions d'un entretien |
| [arborescence.md](docs/arborescence.md) | Chaque dossier et fichier |
| [base-de-donnees.md](docs/base-de-donnees.md) | Les tables et les révisions |
| [docker.md](docs/docker.md) | L'image, les services, les variables, l'hôte contrôlé |
| [ci-cd.md](docs/ci-cd.md) | Les vérifications et la publication |
| [git.md](docs/git.md) | Les branches, les commits, ce qui n'est jamais commité |
| [versions.md](docs/versions.md) | Paquets, images, nouveautés |

## Navigation dans le parcours

- Niveau précédent : [symfony-senior-nv1](https://github.com/baptistedev-fullstack/symfony-senior-nv1), des réservations d'hôtel en architecture hexagonale.
- Niveau suivant : [symfony-senior-nv3](https://github.com/baptistedev-fullstack/symfony-senior-nv3), une petite boutique en DDD.

## Licence

MIT, voir [LICENSE](LICENSE).
