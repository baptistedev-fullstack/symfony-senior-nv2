# AGENTS.md

Règles pour un assistant de code qui travaille sur ce dépôt. Le projet tient un carnet de dépenses avec Symfony 8.2, en CQRS. C'est un dépôt de formation : le code et la documentation doivent se lire facilement.

## Les commandes

Tout passe par l'image de développement. N'utilisez ni le PHP de la machine, ni l'outil `symfony` : la version et les extensions seraient différentes.

```bash
docker compose build app
docker compose run --rm app composer install
docker compose run --rm app composer test:domaine
docker compose run --rm app composer test
docker compose run --rm app composer qualite
docker compose run --rm app composer mutation
docker compose run --rm app php bin/console debug:messenger
```

- Pendant le travail : `docker compose run --rm app vendor/bin/phpunit --filter NomDuTest`.
- Avant un commit : `composer test` et `composer qualite`, sans erreur ni dépréciation.
- Après un changement du serveur web ou de l'image : `docker build -t senior-nv2-prod .`, puis `bash tests/verifier-image.sh senior-nv2-prod`.
- Après un changement du worker, de la file ou des projections : aussi `bash tests/verifier-pannes.sh senior-nv2-prod` et `bash tests/verifier-charge.sh senior-nv2-prod`.
- `docker compose down` arrête la base de développement.

## Les couches

| Dossier | Contient | Peut utiliser |
|---|---|---|
| `src/Domain/` | Les règles d'une dépense | PHP seulement |
| `src/Application/` | Commandes, requêtes, ports, handlers de commande | `Domain`, `Psr\Clock\ClockInterface` |
| `src/Infrastructure/` | Web, console, Doctrine, file, handlers de requête | Tout |

[deptrac.yaml](deptrac.yaml) vérifie ces règles. N'y ajoutez pas d'exception : déplacez le code.

## Écrire ou lire

- **Une commande** change quelque chose et ne renvoie rien. Son handler est dans `src/Application/Command/` et passe par des ports.
- **Une requête** répond et ne change rien. Son handler est dans `src/Infrastructure/ReadModel/`, en SQL direct : ni ORM, ni classe `Expense`.
- Une commande qui touche une dépense annonce ses mois avec `ChangedMonths`, l'ancien et le nouveau. Sans cela, le rapport resterait faux et annoncé à jour.
- L'écriture ne lit ni n'écrit `report` et `report_line`.
- Un contrôleur, un formulaire ou une commande de console passe par un bus : ni port, ni ORM, ni handler, ni `Persistence/`, `ReadModel/` ou `QueuedMonths`. Seuls `HealthController` et `RebuildReportsCommand` peuvent utiliser Doctrine DBAL ([EntryPointsTest](tests/Infrastructure/EntryPointsTest.php)).

## La projection

- Un message ne contient qu'un mois. Jamais un montant, un libellé ou une différence.
- Dans [MonthProjector](src/Infrastructure/ReadModel/MonthProjector.php), l'ordre compte : le verrou, la révision, puis les dépenses.
- Les transports restent en `doctrine://default` : le message part dans la transaction de la dépense.
- Une page n'écrit « à jour » que si aucun des rapports lus n'est en retard.
- Une course se teste avec `RaceTestCase`, qui prouve l'attente. Jamais avec une pause.

## Le style

- Interface, documentation, commentaires et messages de commit en français, avec les accents. Noms du code en anglais.
- Un commentaire explique un pourquoi, en une ou deux phrases. Il ne raconte pas le code.
- Un refus est une classe sans message. Son texte est dans [RefusalMessages](src/Infrastructure/RefusalMessages.php).
- Le schéma change seulement par une migration. Une table sans entité se déclare dans [ProjectionSchema](src/Infrastructure/Persistence/ProjectionSchema.php).
- Une correction commence par un test qui échoue.
- Un changement ne contient que ce que la tâche demande.
- Commits : [docs/git.md](docs/git.md).

## La documentation

`tests/Docs/DocsConsistencyTest.php` compare la documentation au projet. Un fichier ajouté doit figurer dans [docs/arborescence.md](docs/arborescence.md). Un extrait de code doit être la copie exacte de sa source.

## La sécurité

- Un libellé ou un montant ne va jamais dans un journal, ni un message d'erreur.
- N'élargissez pas `trusted_hosts`, et n'ajoutez pas `x-forwarded-host` : [docs/docker.md](docs/docker.md#lhôte-est-contrôlé) dit pourquoi.
- Ni session, ni JavaScript, ni style en ligne, ni ressource d'un autre site. La `Content-Security-Policy` de [docker/Caddyfile](docker/Caddyfile) bloque les trois derniers.
- Jamais de `.env.local` ni de clé privée dans un commit.

## En cas de doute

Lisez la version installée : `vendor/symfony/<paquet>/CHANGELOG.md`, `config/reference.php`, et les commandes `debug:` et `lint:` de la console.
