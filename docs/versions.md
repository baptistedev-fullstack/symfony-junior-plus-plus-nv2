# Versions

Les versions de ce niveau. [tests/Docs/DocsConsistencyTest.php](../tests/Docs/DocsConsistencyTest.php) compare ce document à [composer.lock](../composer.lock), [composer.json](../composer.json), au [Dockerfile](../Dockerfile) et aux deux fichiers Compose : le test échoue si une version ne correspond plus.

Pour lire une contrainte comme `8.2.*` ou `^3.8`, voir [la fiche sur Composer](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md).

## Socle

| Élément | Version | Rôle |
|---|---|---|
| PHP | 8.5.14 | Le langage. Version de l'image Docker. `composer.json` exige 8.5.12 au minimum |
| Symfony | 8.2.* | Le framework. Les composants Symfony sont limités à cette branche |
| FrankenPHP | 1.14.3 | Le serveur web et PHP, voir [docker.md](docker.md). L'image de base est épinglée par son digest, l'étiquette est en commentaire dans le [Dockerfile](../Dockerfile) |

La CI demande PHP `8.5` : elle reçoit la dernière version disponible de cette branche (voir [ci-cd.md](ci-cd.md)).

**Un paquet du système n'a pas de version figée : `linux-libc-dev`.** Il vient de l'image de base et contient des fichiers du noyau Linux, utiles à la compilation. Des failles y ont été corrigées après la construction de cette image. Le `Dockerfile` installe donc la version la plus récente, celle du jour de la construction. La ligne est à retirer quand une image de base plus récente contient la correction.

**Des failles connues restent dans les images de Redis et PHP (`alpine`).** Relevé du 2 janvier 2027, avec Trivy : des failles graves y sont signalées, alors que ce sont les versions les plus récentes de ces images. Il faut attendre que leurs auteurs publient une image corrigée, puis la mettre à jour ici.

## Images épinglées par digest

Une étiquette comme `redis:8-alpine` peut être repoussée par ses auteurs : le même nom donnerait alors une autre image. Un **digest** (`sha256:…`) désigne une image précise, et ne bouge pas. Trois images sont épinglées ; ce tableau donne le début de chaque digest, et le fichier le reste :

| Image | Début du digest | Étiquette d'origine | Où |
|---|---|---|---|
| FrankenPHP (base de l'application) | `844173728f93` | `dunglas/frankenphp:1.14.3-php8.5.14-trixie` | [Dockerfile](../Dockerfile) |
| Redis | `7c001f908c1f` | `redis:8-alpine` : le serveur est en 8.12.2 (`redis-server --version`) | [compose.yaml](../compose.yaml) |
| PHP des sources factices | `1b48ad5ea01c` | `php:8.5.14-cli-alpine` | [tests/fake-sources/compose.yaml](../tests/fake-sources/compose.yaml) |

Le digest est celui de l'**index multi-architecture** : Docker en tire l'image qui convient à la machine (Apple Silicon ou Intel).

Les actions de la CI sont épinglées de la même façon, par le SHA du commit de l'action, avec la version en commentaire : `actions/checkout` 7.0.1, `shivammathur/setup-php` 2.40.0, `actions/cache` 6.1.0.

## Ce que ce niveau utilise de nouveau

Chaque ligne a été contrôlée dans le CHANGELOG du composant (dans `vendor/`) ou dans son code, pas dans une description.

| Nouveauté | Depuis | Où |
|---|---|---|
| `extra.cache_policy` : une fonction qui reçoit la `CachePolicy`, le code de statut et les en-têtes, pour étiqueter une réponse ou forcer sa durée | HttpClient 8.2 | [OpenMeteoSource.php](../src/Weather/Source/OpenMeteoSource.php), [la fiche 4](formations/04-cache-http-et-cache-policy.md) |
| `RecorderHttpClient` et les fichiers HAR, branché par défaut quand `framework.test` est vrai | HttpClient 8.2 | [la fiche 8](formations/08-tester-sans-internet.md) |
| `#[UseRecord]` et la variable `SYMFONY_HTTP_RECORDER` (**dans `symfony/phpunit-bridge`**, pas dans http-client) | PHPUnit Bridge 8.2 | [CityDirectoryTest.php](../tests/City/CityDirectoryTest.php), [la fiche 8](formations/08-tester-sans-internet.md) |
| Les arguments `exposeHeaders` et `if` de `#[RateLimit]` (la clé en `Closure` est plus ancienne, 8.1) | HttpKernel 8.2 | [WeatherController.php](../src/Controller/WeatherController.php), [la fiche 7](formations/07-limiter-les-requetes.md) |
| La configuration de chaque composant à sa propre racine : `cache:`, `rate_limiter:` (et `framework.http_client` en alias) | 8.2 | [cache.yaml](../config/packages/cache.yaml), [rate_limiter.yaml](../config/packages/rate_limiter.yaml), [http_client.yaml](../config/packages/http_client.yaml) |
| `CacheBundle` : la configuration `cache:` à sa propre racine. Les commandes `cache:pool:*` ne sont pas nouvelles : elles ont changé de paquet (FrameworkBundle les fournissait avant) | Cache 8.2 | [cache.yaml](../config/packages/cache.yaml), [la fiche 5](formations/05-cache-applicatif.md) |

## Paquets de production (`require`)

| Paquet | Version | Rôle |
|---|---|---|
| `predis/predis` | v3.9.0 | Le client Redis en PHP pur : l'extension `redis` n'est pas nécessaire |
| `symfony/asset` | v8.2.3 | `asset()` dans Twig, pour la feuille de style |
| `symfony/cache` | v8.2.3 | Les pools de cache et les contrats ([fiche 5](formations/05-cache-applicatif.md)) |
| `symfony/clock` | v8.2.3 | L'heure injectée, donc simulable en test ([fiche 6](formations/06-reponse-degradee.md)) |
| `symfony/console` | v8.2.3 | `bin/console` |
| `symfony/dotenv` | v8.2.3 | La lecture de `.env` |
| `symfony/flex` | v2.12.0 | Les recettes à l'installation d'un paquet |
| `symfony/framework-bundle` | v8.2.3 | Le noyau du framework |
| `symfony/http-client` | v8.2.3 | Les appels aux API, le cache HTTP, les nouvelles tentatives ([fiches 1 à 4](formations/index.md)) |
| `symfony/rate-limiter` | v8.2.3 | Le limiteur de débit ([fiche 7](formations/07-limiter-les-requetes.md)) |
| `symfony/runtime` | v8.2.1 | Le lancement de l'application, dont le mode worker de FrankenPHP |
| `symfony/twig-bundle` | v8.2.3 | Les gabarits |
| `symfony/yaml` | v8.2.3 | La lecture des fichiers de configuration |
| `twig/extra-bundle` | v3.32.0 | Les extensions de Twig regroupées |
| `twig/intl-extra` | v3.32.0 | Les filtres de format des nombres et des dates, en français |

`symfony/http-client` est ici une dépendance de production : c'est le sujet du niveau, pas un outil de test.

## Paquets de développement (`require-dev`)

| Paquet | Version | Rôle |
|---|---|---|
| `friendsofphp/php-cs-fixer` | v3.96.2 | Le style du code |
| `phpstan/extension-installer` | 1.4.4 | Branche les extensions de PHPStan toutes seules |
| `phpstan/phpstan` | 2.4.1 | L'analyse statique |
| `phpstan/phpstan-symfony` | 2.1.3 | PHPStan qui comprend le conteneur de Symfony |
| `phpunit/phpunit` | 13.5.7 | Les tests |
| `symfony/browser-kit` | v8.2.3 | Le client de test (`createClient()`) |
| `symfony/css-selector` | v8.2.3 | Les sélecteurs CSS du crawler dans les tests de pages |
| `symfony/maker-bundle` | 1.68.0 | `make:controller` |
| `symfony/phpunit-bridge` | v8.2.1 | `#[UseRecord]` et l'extension PHPUnit de Symfony |

## Comment le projet a été créé

```bash
symfony new Junior++Nv2 --version=8.2
cd Junior++Nv2
composer require symfony/http-client symfony/cache symfony/rate-limiter symfony/clock symfony/twig-bundle symfony/asset twig/intl-extra twig/extra-bundle predis/predis
composer require --dev symfony/test-pack symfony/phpunit-bridge symfony/maker-bundle phpstan/phpstan phpstan/extension-installer phpstan/phpstan-symfony friendsofphp/php-cs-fixer
```

`symfony/test-pack` n'apparaît pas dans `composer.json` : Flex le « défait » à l'installation et ajoute ses paquets (PHPUnit, BrowserKit, CssSelector) un par un. Le dossier a un `+` dans son nom, que Composer et Docker Compose refusent : le paquet s'appelle `baptistedev-fullstack/symfony-junior-plus-plus-nv2`, et le projet Compose `junior-plus-plus-nv2`.

Ensuite, chaque fichier que sait produire une commande officielle vient d'elle, puis a été adapté : le contrôleur vient de `make:controller`. Le premier commit de `main` est le squelette que `symfony new` a produit, sans autre changement.

## Durée de vie

`php bin/console about` indique la fin de maintenance de Symfony 8.2 en juillet 2027 : ce n'est pas une version à support long. Redis 8 et PHP 8.5 sont récents, et les digests ci-dessus se renouvellent à la main quand il faut mettre à jour.
