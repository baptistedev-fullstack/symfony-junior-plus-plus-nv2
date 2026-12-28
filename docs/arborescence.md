# Arborescence du projet

Chaque dossier et fichier suivi par Git, avec son rôle et son origine. La colonne « Origine » dit qui l'a créé : **squelette** veut dire créé par `symfony new` (premier commit de `main`), **recette** veut dire créé par une [recette Flex](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/02-composer-et-flex.md) à l'installation d'un paquet, **généré** veut dire produit par une commande (`make:controller`, Composer), **écrit** veut dire écrit pour ce projet. « Puis modifié » signale un fichier de recette ou généré que le projet a changé.

```text
Junior++Nv2/
├── .github/workflows/    Intégration continue et publication de l'image
├── bin/                  Exécutables du projet
├── config/               Configuration de Symfony
├── docker/               L'entrée du conteneur et son contrôle du secret
├── docs/                 Documentation de formation
├── public/               Le point d'entrée du serveur web et la feuille de style
├── src/                  Code PHP de l'application
├── templates/            Les pages Twig
├── tests/                Tests automatisés et scripts de contrôle
├── var/                  Cache, journaux, couverture (non versionné)
└── vendor/               Dépendances PHP (non versionné)
```

Il n'y a ni base de données, ni dossier `migrations/`, ni JavaScript : toutes les données viennent des API, et ce qu'on garde est dans Redis.

## Racine

| Fichier | Rôle | Origine |
|---|---|---|
| [README.md](../README.md) | Présentation du niveau et démarrage | Écrit |
| [AGENTS.md](../AGENTS.md) | Consignes pour les assistants de code, dont les règles d'écriture de la documentation | Squelette |
| [LICENSE](../LICENSE) | Licence MIT | Écrit |
| [composer.json](../composer.json) | Les dépendances PHP demandées | Squelette, puis complété |
| [composer.lock](../composer.lock) | Les versions exactes installées | Généré par Composer |
| [symfony.lock](../symfony.lock) | Les recettes appliquées | Généré par Flex |
| [Dockerfile](../Dockerfile) | L'image : base épinglée par digest, utilisateur sans privilège, voir [docker.md](docker.md) | Écrit |
| [compose.yaml](../compose.yaml) | Les services `app` et `redis` | Écrit |
| [compose.override.yaml](../compose.override.yaml) | `root` pour le conteneur de développement, et le port de Redis publié sur votre machine seulement | Écrit |
| [.dockerignore](../.dockerignore) | Ce qui n'entre pas dans l'image : `.git`, `vendor`, `var`, les fichiers `.env.local*` et les clés de déchiffrement, y compris les copies numérotées d'iCloud | Écrit |
| [.env](../.env) | Les variables par défaut : `REDIS_URL` et les adresses des quatre API | Squelette, puis modifié |
| [.env.dev](../.env.dev) | Les variables de `dev`, dont un `APP_SECRET` public | Squelette |
| [.env.test](../.env.test) | Les variables de `test` | Recette |
| [.gitignore](../.gitignore) | Ce que Git ne suit pas. La règle des clés de déchiffrement reste en dernière ligne | Squelette |
| [.editorconfig](../.editorconfig) | Le format des fichiers pour les éditeurs | Squelette |
| [.symfony.local.yaml](../.symfony.local.yaml) | Les réglages du serveur local de la Symfony CLI | Squelette |
| [.php-cs-fixer.dist.php](../.php-cs-fixer.dist.php) | Les règles de style | Recette |
| [phpstan.dist.neon](../phpstan.dist.neon) | L'analyse statique, niveau et conteneur de test | Écrit |
| [phpunit.dist.xml](../phpunit.dist.xml) | PHPUnit et l'extension de Symfony qui lit `#[UseRecord]` | Recette, puis modifié |

## `.github/workflows/`

| Fichier | Rôle | Origine |
|---|---|---|
| [ci.yml](../.github/workflows/ci.yml) | Trois jobs : `quality`, `docker`, `publish`. Voir [ci-cd.md](ci-cd.md) | Écrit |

## `bin/` et `docker/`

| Fichier | Rôle | Origine |
|---|---|---|
| [bin/console](../bin/console) | La console Symfony | Squelette |
| [bin/phpunit](../bin/phpunit) | Lance PHPUnit | Recette |
| [docker/entrypoint.sh](../docker/entrypoint.sh) | L'entrée du conteneur : contrôle le secret, puis passe la main à FrankenPHP | Écrit |
| [docker/verifier-secrets-prod.php](../docker/verifier-secrets-prod.php) | Refuse de démarrer en `prod` si `APP_SECRET` manque ou vaut la valeur de développement du dépôt | Écrit |

## `config/`

| Fichier | Rôle | Origine |
|---|---|---|
| [bundles.php](../config/bundles.php) | Les bundles actifs | Squelette, puis complété |
| [services.yaml](../config/services.yaml) | Les services, et en test le garde-fou réseau et la panne simulée | Squelette, puis modifié |
| [routes.yaml](../config/routes.yaml) | Les routes viennent des attributs | Squelette |
| [routes/framework.yaml](../config/routes/framework.yaml) | La route de prévisualisation des pages d'erreur, en dev | Squelette |
| [packages/framework.yaml](../config/packages/framework.yaml) | Le noyau : session, secret, horloge | Squelette |
| [packages/cache.yaml](../config/packages/cache.yaml) | Les pools Redis, et les caches en mémoire en test ([fiche 5](formations/05-cache-applicatif.md)) | Squelette, puis modifié |
| [packages/http_client.yaml](../config/packages/http_client.yaml) | Les quatre clients, les délais, le cache HTTP ([fiches 1 à 4](formations/index.md)) | Écrit |
| [packages/rate_limiter.yaml](../config/packages/rate_limiter.yaml) | Le limiteur `weather` ([fiche 7](formations/07-limiter-les-requetes.md)) | Écrit |
| [packages/routing.yaml](../config/packages/routing.yaml) | Le routeur | Squelette |
| [packages/twig.yaml](../config/packages/twig.yaml) | Twig | Recette |
| [preload.php](../config/preload.php) | Le préchargement de PHP | Squelette |
| [reference.php](../config/reference.php), [schema.json](../config/schema.json) | Toutes les options des bundles, pour les éditeurs : recréés quand le conteneur se reconstruit en `dev` | Généré |

## `src/`

| Fichier | Rôle |
|---|---|
| [Kernel.php](../src/Kernel.php) | Le noyau. Fixe le fuseau de PHP sur UTC |
| [Controller/WeatherController.php](../src/Controller/WeatherController.php) | Les deux routes, la limite de débit. Généré par `make:controller`, puis réécrit |
| [City/City.php](../src/City/City.php) | Une ville : nom, coordonnées, fuseau |
| [City/CityDirectory.php](../src/City/CityDirectory.php) | Chercher et retrouver une ville, avec son cache ([fiche 5](formations/05-cache-applicatif.md)) |
| [City/CityDirectoryUnavailable.php](../src/City/CityDirectoryUnavailable.php) | L'exception « le géocodage ne répond pas » |
| [Weather/WeatherComparator.php](../src/Weather/WeatherComparator.php) | Les deux vagues de requêtes et le repli ([fiches 2, 3 et 6](formations/index.md)) |
| [Weather/Source/WeatherSource.php](../src/Weather/Source/WeatherSource.php) | Le contrat d'une source |
| [Weather/Source/OpenMeteoSource.php](../src/Weather/Source/OpenMeteoSource.php), [MetNorwaySource.php](../src/Weather/Source/MetNorwaySource.php), [WttrSource.php](../src/Weather/Source/WttrSource.php) | Les trois sources : requête, politique de cache, lecture de la réponse ([sources.md](sources.md)) |
| [Weather/Source/Payload.php](../src/Weather/Source/Payload.php) | Les outils communs : lecture JSON, bornes, arrondi |
| [Weather/CacheTag.php](../src/Weather/CacheTag.php) | Le nom de l'étiquette d'un relevé |
| [Weather/Reading.php](../src/Weather/Reading.php) | Un relevé : température, humidité, vent, heure |
| [Weather/LastReadingStore.php](../src/Weather/LastReadingStore.php) | Le dernier relevé, six heures ([fiche 6](formations/06-reponse-degradee.md)) |
| [Weather/SourceResult.php](../src/Weather/SourceResult.php), [SourceStatus.php](../src/Weather/SourceStatus.php), [SourceFailure.php](../src/Weather/SourceFailure.php), [UnreadableResponse.php](../src/Weather/UnreadableResponse.php) | Le résultat d'une source, son état, son échec |
| [Weather/Comparison.php](../src/Weather/Comparison.php) | La comparaison des trois résultats, et l'écart |
| [Controller/.gitignore](../src/Controller/.gitignore) | Un fichier vide, qui garde le dossier dans Git |

## `templates/` et `public/`

| Fichier | Rôle |
|---|---|
| [base.html.twig](../templates/base.html.twig) | La mise en page, le lien d'évitement, le pied de page avec les attributions |
| [weather/index.html.twig](../templates/weather/index.html.twig) | La page d'accueil et les résultats de recherche |
| [weather/city.html.twig](../templates/weather/city.html.twig) | La page d'une ville : trois relevés et l'écart |
| [weather/unavailable.html.twig](../templates/weather/unavailable.html.twig) | La page quand le géocodage ne répond pas (503) |
| [bundles/TwigBundle/Exception/](../templates/bundles/TwigBundle/Exception/) | Les pages d'erreur en français : `error`, `error404`, `error429` |
| [public/index.php](../public/index.php) | Le point d'entrée du serveur web |
| [public/css/app.css](../public/css/app.css) | La feuille de style |

## `tests/`

| Fichier | Rôle |
|---|---|
| [bootstrap.php](../tests/bootstrap.php) | Le démarrage de PHPUnit (recette) |
| [TrustedHostsTest.php](../tests/TrustedHostsTest.php) | Un hôte inconnu est refusé, les deux noms locaux sont acceptés |
| [City/CityDirectoryTest.php](../tests/City/CityDirectoryTest.php) | Le géocodage, rejoué par des enregistrements HAR (dossier [CityDirectoryTest/](../tests/City/CityDirectoryTest/)) |
| [Weather/Source/](../tests/Weather/Source/) | Un test par source, avec un enregistrement réel chacun |
| [Weather/WeatherComparatorTest.php](../tests/Weather/WeatherComparatorTest.php) | Le comparateur : parallélisme, vagues, repli, cache |
| [Weather/WeatherComparatorDurationTest.php](../tests/Weather/WeatherComparatorDurationTest.php) | Les durées, sur de vrais petits serveurs locaux |
| [Weather/LastReadingStoreTest.php](../tests/Weather/LastReadingStoreTest.php), [ComparisonTest.php](../tests/Weather/ComparisonTest.php) | Le dernier relevé, l'écart |
| [Controller/](../tests/Controller/) | Les pages : recherche, ville, erreurs, limite de débit |
| [Support/](../tests/Support/) | Les outils de test : garde-fou réseau, panne simulée, faux serveurs, faux monde |
| [Docs/DocsConsistencyTest.php](../tests/Docs/DocsConsistencyTest.php) | Compare cette documentation au code |
| [fake-sources/](../tests/fake-sources/) | Un serveur qui imite les quatre API, pour l'essai des pannes |
| [verifier-pannes.sh](../tests/verifier-pannes.sh) | Lance la vraie image en prod face à de vraies pannes |
| [verifier-couverture.php](../tests/verifier-couverture.php) | Refuse une couverture sous 90 % |

Les fichiers `.har` (huit enregistrements) sont à côté des tests qui les rejouent : voir [la fiche 8](formations/08-tester-sans-internet.md).

## `docs/`

| Fichier | Rôle |
|---|---|
| [arborescence.md](arborescence.md) | Cette page |
| [versions.md](versions.md) | Les versions et les nouveautés de 8.2 |
| [docker.md](docker.md) | L'image, Compose, les volumes |
| [ci-cd.md](ci-cd.md) | Les trois jobs de la CI |
| [sources.md](sources.md) | Les API : formats, unités, licences |
| [formations/](formations/index.md) | Les huit fiches de formation |
