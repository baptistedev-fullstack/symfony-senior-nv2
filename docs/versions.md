# Versions

Les versions de ce niveau. [DocsConsistencyTest](../tests/Docs/DocsConsistencyTest.php) compare ce document à [composer.lock](../composer.lock), au [Dockerfile](../Dockerfile), aux fichiers Compose, aux scripts, à [ci.yml](../.github/workflows/ci.yml) et au journal des changements des paquets Symfony. Il échoue si une version ne correspond plus.

**Relevé à la main**, donc à relire à chaque mise à jour :

- la version de Caddy, lue dans l'image avec `frankenphp version` ;
- le lien entre une étiquette et son empreinte : le test compare cette page aux commentaires du code, sans interroger le registre ;
- les versions de DoctrineBundle, de l'ORM, du transport Doctrine et de PHP citées dans [les nouveautés](#ce-qui-est-nouveau-et-ce-qui-ne-lest-pas).

## Socle

| Élément | Version | Rôle |
|---|---|---|
| PHP | 8.5.14 | Le langage |
| Symfony | 8.2.* | Le framework |
| FrankenPHP | 1.14.3 | Le serveur web et PHP, dans un seul programme |
| Caddy | 2.11.9 | Le serveur web à l'intérieur de FrankenPHP |

`8.2.*` accepte toutes les corrections de la version 8.2, mais pas la 8.3. Les autres écritures sont expliquées dans [la fiche sur Composer](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md).

**Un paquet du système n'a pas de version figée : `linux-libc-dev`.** Il vient de l'image de base et contient des fichiers du noyau Linux, utiles à la compilation. Des failles y ont été corrigées après la construction de cette image. L'étape `production` installe donc la version la plus récente, celle du jour de la construction. La ligne est à retirer quand une image de base plus récente contient la correction.

**Des failles connues restent dans l'image de PostgreSQL.** Relevé du 2 janvier 2027, avec Trivy : des failles graves y sont signalées, alors que c'est la version la plus récente de cette image. Pour PostgreSQL, presque toutes viennent de `gosu`, un petit outil qui ne sert qu'au démarrage. Il faut attendre que leurs auteurs publient une image corrigée, puis la mettre à jour ici.

## Images épinglées par empreinte

Une étiquette comme `postgres:16-alpine` peut être déplacée : le même nom donne alors une autre image. Ce n'est pas une crainte théorique. Pendant l'écriture de ce projet, cette étiquette désignait déjà une autre image que celle du tableau.

Une **empreinte** (*digest*, `sha256:…`) désigne une image précise, pour toujours. Le tableau donne le début de chacune.

| Étiquette d'origine | Début de l'empreinte | Rôle | Où |
|---|---|---|---|
| `dunglas/frankenphp:1.14.3-php8.5-trixie` | `844173728f93` | La base du site et du worker | [Dockerfile](../Dockerfile) |
| `postgres:16-alpine` | `e7642ac3e515` | La base de données et la file | [compose.yaml](../compose.yaml), [compose.prod.yaml](../compose.prod.yaml) |
| `grafana/k6:2.4.0` | `3d8e5c7f1d53` | Les 200 saisies simultanées | [verifier-charge.sh](../tests/verifier-charge.sh) |
| `aquasec/trivy:0.77.0` | `6c905f47039c` | La recherche de failles | [scanner-image.sh](../tests/scanner-image.sh) |
| `registry:3.1.5` | `b16f50434f3f` | Un registre local, pour essayer l'envoi | [verifier-envoi.sh](../tests/verifier-envoi.sh) |

L'envers de l'épinglage : une correction de sécurité n'arrive pas seule. Il faut changer l'empreinte à la main, puis relancer les vérifications.

Les actions de la CI sont épinglées de la même façon, par l'empreinte de leur commit : `actions/checkout` v7.0.1, `actions/upload-artifact` v7.0.2, `actions/download-artifact` v8.0.2.

## Ce qui est nouveau, et ce qui ne l'est pas

### Nouveau avec Symfony 8.2

| Nouveauté | Depuis | Dans ce projet |
|---|---|---|
| `#[AsMessageMiddleware]` branche un middleware sur un bus | Messenger 8.2 | [ReadOnlyQueries](../src/Infrastructure/Messaging/ReadOnlyQueries.php), [fiche 3](formations/03-les-requetes.md#la-base-refuse-quune-requête-écrive) |
| L'option `messages` : un bus refuse les messages des autres | Messenger 8.2 | [messenger.yaml](../config/packages/messenger.yaml), [fiche 2](formations/02-les-commandes.md#les-trois-bus) |
| L'option `unwrap_exceptions` : l'appelant reçoit l'erreur d'origine | Messenger 8.2 | Le même fichier |
| `BatchDispatcher` envoie plusieurs messages en un lot | Messenger 8.2 | [RebuildReportsCommand](../src/Infrastructure/Console/RebuildReportsCommand.php), [fiche 7](formations/07-reconstruire.md#la-commande) |
| Messenger se règle à sa propre racine, `messenger:` | Messenger 8.2 | [messenger.yaml](../config/packages/messenger.yaml) |
| De même pour le cache, `cache:` | Cache 8.2 | [cache.yaml](../config/packages/cache.yaml), gardé avec ses valeurs par défaut |
| De même pour les routes, `router:` | Routing 8.2 | [routing.yaml](../config/packages/routing.yaml) |
| `auto_discover_entities` trouve les entités à leurs attributs | DoctrineBundle 3.4, avec Symfony 8.2 et ORM 3.6 | [doctrine.yaml](../config/packages/doctrine.yaml) |
| L'option `outbox` d'un transport | Messenger 8.2 | **Écartée** : [fiche 9](formations/09-defendre-ce-choix.md#et-avec-rabbitmq-) |

### Plus ancien, à ne pas confondre

| Élément | Depuis | Dans ce projet |
|---|---|---|
| Les jetons CSRF sans état | FrameworkBundle 7.2 | [csrf.yaml](../config/packages/csrf.yaml) |
| Le signal de PostgreSQL qui réveille le worker (`LISTEN`/`NOTIFY`) | Transport Doctrine 5.1 | [fiche 6](formations/06-pannes-et-doublons.md#le-worker-tué) |
| `public private(set)` | PHP 8.4 | [Expense](../src/Domain/Expense.php) |

## Paquets de production (`require`)

| Paquet | Version | Rôle |
|---|---|---|
| `doctrine/doctrine-bundle` | 3.4.2 | Doctrine dans Symfony |
| `doctrine/doctrine-migrations-bundle` | 4.0.1 | Les migrations |
| `doctrine/orm` | 3.8.0 | Le lien entre `ExpenseRecord` et sa table |
| `symfony/clock` | v8.2.3 | L'horloge, que les tests peuvent arrêter. Apporte l'interface `Psr\Clock\ClockInterface`, la seule bibliothèque que nomme `Application` |
| `symfony/console` | v8.2.3 | Les commandes, dont le worker |
| `symfony/doctrine-messenger` | v8.2.3 | La file dans PostgreSQL |
| `symfony/dotenv` | v8.2.3 | La lecture de `.env` |
| `symfony/flex` | v2.12.0 | Les recettes, à l'installation d'un paquet |
| `symfony/form` | v8.2.3 | Les formulaires |
| `symfony/framework-bundle` | v8.2.3 | Le cœur du framework |
| `symfony/messenger` | v8.2.3 | Les bus, les messages et le worker |
| `symfony/monolog-bundle` | v4.1.0 | Les journaux |
| `symfony/runtime` | v8.2.1 | Le lancement de l'application |
| `symfony/security-csrf` | v8.2.0 | La protection contre les formulaires d'un autre site |
| `symfony/translation` | v8.2.3 | Les messages de Symfony en français |
| `symfony/twig-bundle` | v8.2.3 | Les pages |
| `symfony/uid` | v8.2.3 | Les identifiants UUID |
| `symfony/validator` | v8.2.3 | La forme de la saisie |
| `symfony/yaml` | v8.2.3 | La lecture de la configuration |
| `twig/extra-bundle` | v3.32.0 | Branche les extensions de Twig |
| `twig/intl-extra` | v3.32.0 | Les dates et les montants en français |

## Paquets de développement (`require-dev`)

Ils ne sont pas dans l'image de production.

| Paquet | Version | Rôle |
|---|---|---|
| `dama/doctrine-test-bundle` | v8.8.0 | Annule après chaque test ce qu'il a écrit en base |
| `deptrac/deptrac` | 4.7.3 | Les règles de dépendance |
| `friendsofphp/php-cs-fixer` | v3.96.2 | Le style du code |
| `infection/infection` | 0.35.16 | Le test de mutation |
| `phpstan/extension-installer` | 1.4.4 | Branche les extensions de PHPStan |
| `phpstan/phpstan` | 2.4.1 | Cherche des erreurs sans exécuter le code |
| `phpstan/phpstan-doctrine` | 2.1.10 | PHPStan et Doctrine |
| `phpstan/phpstan-symfony` | 2.1.3 | PHPStan et Symfony |
| `phpunit/phpunit` | 13.5.7 | Les tests |
| `symfony/browser-kit` | v8.2.3 | Simule un navigateur dans un test |
| `symfony/css-selector` | v8.2.3 | Trouve un élément d'une page dans un test |
| `symfony/maker-bundle` | 1.68.0 | Les générateurs de code |
| `symfony/phpunit-bridge` | v8.2.1 | Les outils de test de Symfony |
| `symfony/process` | v8.2.3 | Lance les processus des tests de course |
