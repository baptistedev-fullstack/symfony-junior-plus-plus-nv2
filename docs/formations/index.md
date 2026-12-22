# Guide de formation : Junior++ Nv2

Ce guide accompagne la lecture du code. Vous n'avez rien à écrire : ouvrez chaque fiche à côté des fichiers qu'elle cite et suivez les liens. Chaque fiche propose quelques essais à faire soi-même, la plupart sans réseau.

Ce niveau est un site de comparaison météo. Il n'a ni base de données, ni compte, ni JavaScript : toutes ses données viennent d'API qu'il appelle (Open-Meteo, MET Norway, wttr.in, et le géocodage d'Open-Meteo pour trouver les villes). Le sujet est ce que cela impose : attendre, réessayer, garder en cache, tomber en panne sans tomber avec elle, se protéger des abus, et tester tout cela sans internet.

## Ce que vous saurez expliquer à la fin

- Pourquoi un client HTTP rend la main avant d'avoir la réponse, et comment cela permet d'appeler trois API à la fois.
- Pourquoi la page prend le temps de la source la plus lente, pas la somme des trois, avec les chiffres.
- La différence entre `timeout` et `max_duration`, ce qui est retenté ou non, et comment se calcule le pire cas d'une page.
- Pourquoi `retry_failed` sur trois sources donnait des pages de 9 secondes, et ce qui l'a remplacé.
- Comment un cache HTTP décide, pourquoi `expiresAfter()` garde une erreur si on n'y prend pas garde, et à quoi servent les étiquettes.
- Ce que fait `$cache->get()`, et pourquoi une panne ne doit jamais y être gardée.
- Pourquoi le dernier relevé a son propre cache, et pourquoi un relevé de plus de 6 heures est refusé.
- Pourquoi la clé par défaut d'un limiteur laisse le contourner, et ce que `lock_factory: null` fait vraiment.
- Comment tester du code qui appelle des API sans jamais les appeler, et pourquoi réenregistrer un HAR se relit.

## Ordre de lecture

Chaque fiche suit le même plan : ce que c'est, pourquoi ça existe, où le voir dans ce projet, comment lire ce code, à essayer, les commandes officielles utilisées, à retenir.

| Ordre | Fiche | Question à laquelle elle répond |
|---|---|---|
| 1 | [Appeler une API externe](01-appeler-une-api-externe.md) | Comment le projet parle-t-il aux API, et qu'est-ce qu'une réponse paresseuse ? |
| 2 | [Des requêtes en parallèle](02-requetes-paralleles.md) | Pourquoi trois appels ne coûtent-ils pas trois fois plus ? |
| 3 | [Délais et nouvelles tentatives](03-delais-et-nouvelles-tentatives.md) | Combien de temps attendre, que réessayer, et combien dure la page au pire ? |
| 4 | [Le cache HTTP et `CachePolicy`](04-cache-http-et-cache-policy.md) | Comment ne pas rappeler une API, sans garder une erreur ? |
| 5 | [Le cache applicatif](05-cache-applicatif.md) | Comment le code garde-t-il ce qu'il décide de garder, dans Redis ? |
| 6 | [La réponse dégradée](06-reponse-degradee.md) | Que montre la page quand une source ou Redis tombe ? |
| 7 | [Limiter les requêtes](07-limiter-les-requetes.md) | Comment empêcher un visiteur d'épuiser nos fournisseurs ? |
| 8 | [Tester sans internet](08-tester-sans-internet.md) | Comment tester sans appeler les API, et sans se mentir ? |

Les fiches 1 à 3 racontent un appel sur le réseau ; les fiches 4 à 6, ce qu'on garde et ce qu'on montre quand il échoue ; la 7, la protection ; la 8, la preuve. Lisez la 3 avec le plus d'attention : c'est celle où le code a d'abord été faux.

Pour les licences, les formats et les conditions de chaque API : [docs/sources.md](../sources.md).

## Le parcours d'un `GET /ville/{id}` dans le code

Suivons `GET /ville/2988507` (Paris), de l'arrivée de la requête à la page, une fois que Redis est vide.

### Le routage et la limite

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 1 | [public/index.php](../../public/index.php) | L'entrée : elle charge [Kernel.php](../../src/Kernel.php), qui fixe le fuseau de PHP sur UTC avant de démarrer |
| 2 | [config/routes.yaml](../../config/routes.yaml) | Les routes viennent des attributs `#[Route]` des contrôleurs |
| 3 | [src/Controller/WeatherController.php](../../src/Controller/WeatherController.php) | `app_city` : `/ville/{id}`, avec `requirements` : un entier de 1 à 10 chiffres. `0` ou du texte : pas de route, 404 |
| 4 | `vendor/symfony/http-kernel/EventListener/RateLimitAttributeListener.php` | Avant le contrôleur : calcule la clé par `clientKey()`, consomme un jeton, refuse en 429 si la limite est atteinte |
| 5 | [config/packages/rate_limiter.yaml](../../config/packages/rate_limiter.yaml) | 30 par minute, fenêtre glissante, comptés dans Redis |
| 6 | [templates/bundles/TwigBundle/Exception/error429.html.twig](../../templates/bundles/TwigBundle/Exception/error429.html.twig) | La page de la 429 |

Voir [la fiche 7](07-limiter-les-requetes.md).

### La ville

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 7 | [WeatherController::city()](../../src/Controller/WeatherController.php) | Un identifiant au-delà de 2 147 483 647 (un `Int32`) donne 404 **avant tout appel réseau** |
| 8 | [src/City/CityDirectory.php](../../src/City/CityDirectory.php) | `get($id)` : `$cache->get('city.'.$id, …)` dans le pool `city.cache` (24 h) ; sinon, un appel au géocodage |
| 9 | [config/packages/http_client.yaml](../../config/packages/http_client.yaml) | `geocoding.client` : l'adresse de base et la seule nouvelle tentative automatique du projet |
| 10 | [src/City/City.php](../../src/City/City.php) | La ville : nom, région, pays, coordonnées, **fuseau horaire** |

Géocodage en panne : [CityDirectoryUnavailable](../../src/City/CityDirectoryUnavailable.php), puis une 503 avec un message, jamais une 500 ([unavailable.html.twig](../../templates/weather/unavailable.html.twig)). Identifiant inconnu : 404. Voir [la fiche 5](05-cache-applicatif.md).

### Les trois sources

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 11 | [src/Weather/WeatherComparator.php](../../src/Weather/WeatherComparator.php) | `compare()` : première vague, les trois requêtes partent puis sont lues ; seconde vague seulement si la première a été rapide |
| 12 | [src/Weather/Source/OpenMeteoSource.php](../../src/Weather/Source/OpenMeteoSource.php), [MetNorwaySource.php](../../src/Weather/Source/MetNorwaySource.php), [WttrSource.php](../../src/Weather/Source/WttrSource.php) | `request()` : l'URL, avec des coordonnées arrondies à 2 décimales, et la politique de cache |
| 13 | [config/packages/http_client.yaml](../../config/packages/http_client.yaml) | `caching:` : le cache HTTP est entre le code et le réseau, dans le pool `weather.http` |
| 14 | `vendor/symfony/http-client/CachingHttpClient.php` | Une réponse encore valable est rendue **sans appel** ; sinon la requête part |
| 15 | [WeatherComparator::read()](../../src/Weather/WeatherComparator.php) | `getContent()`, puis `parse()` de la source, puis le refus d'un relevé de plus de 6 h |
| 16 | [src/Weather/Source/Payload.php](../../src/Weather/Source/Payload.php) | Les bornes : température, humidité, vent, date |
| 17 | [src/Weather/LastReadingStore.php](../../src/Weather/LastReadingStore.php) | `save()` : le relevé frais est copié dans `weather.last` pour six heures |

Voir les fiches [1](01-appeler-une-api-externe.md), [2](02-requetes-paralleles.md), [3](03-delais-et-nouvelles-tentatives.md) et [4](04-cache-http-et-cache-policy.md).

### Quand une source échoue

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 18 | [WeatherComparator::read()](../../src/Weather/WeatherComparator.php) | Une erreur HTTP, un délai, un corps illisible : `SourceFailure`, et l'étiquette du cache HTTP est jetée (`forget()`) |
| 19 | [WeatherComparator::resultOf()](../../src/Weather/WeatherComparator.php) | La panne est journalisée (sans URL ni coordonnées), puis le dernier relevé est cherché : `Stale` ou `Unavailable` |
| 20 | [src/Weather/SourceResult.php](../../src/Weather/SourceResult.php) | Le résultat d'une source ; il refuse les combinaisons incohérentes |

Voir [la fiche 6](06-reponse-degradee.md).

### La page

| Étape | Fichier | Ce qu'il faut y regarder |
|---|---|---|
| 21 | [src/Weather/Comparison.php](../../src/Weather/Comparison.php) | `temperatureGap()` : l'écart, sur les relevés frais seulement |
| 22 | [templates/weather/city.html.twig](../../templates/weather/city.html.twig) | L'heure est affichée dans le fuseau de la ville (`date('G \\h i', city.timezone)`), les nombres en français |
| 23 | [templates/base.html.twig](../../templates/base.html.twig) | La mise en page, le lien d'évitement, et le pied de page : l'attribution exigée par les licences |
| 24 | `vendor/symfony/http-kernel/EventListener/RateLimitAttributeListener.php` | `onKernelResponse()` : les en-têtes `X-RateLimit-*` sont ajoutés à la réponse |

Ce parcours est rejoué par [CityPageTest](../../tests/Controller/CityPageTest.php) (les pages, avec des sources fabriquées), [WeatherComparatorTest](../../tests/Weather/WeatherComparatorTest.php) (le comparateur), [WeatherComparatorDurationTest](../../tests/Weather/WeatherComparatorDurationTest.php) (les durées, sur de vrais serveurs locaux), puis sur le vrai serveur par [verifier-pannes.sh](../../tests/verifier-pannes.sh).

## Déjà vu aux niveaux précédents

Ces sujets ne sont pas réexpliqués ici. Rouvrez la fiche correspondante si un point vous échappe.

| Sujet | Fiche | Ce qui sert dans ce niveau |
|---|---|---|
| HTTP et la requête | [Débutant Nv1 : 01-http-et-requete.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/01-http-et-requete.md) | Les méthodes, les en-têtes et les codes |
| Configuration et environnements | [Débutant Nv1 : 06-configuration-et-environnements.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/06-configuration-et-environnements.md) | `.env`, `.env.local`, `.env.test`, les variables `%env()%` |
| Twig | [Débutant Nv1 : 05-twig.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv1/blob/main/docs/formations/05-twig.md) | Les gabarits des pages |
| Les services et l'injection | [Débutant Nv2 : 02-injection-de-dependances.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv2/blob/main/docs/formations/02-injection-de-dependances.md) | `#[Autowire]`, les services de `config/services.yaml` |
| Les tests et les doublures | [Débutant Nv2 : 07-tests-unitaires-et-doublures.md](https://github.com/baptistedev-fullstack/symfony-debutant-nv2/blob/main/docs/formations/07-tests-unitaires-et-doublures.md) | Les fausses sources et `MockHttpClient` |
| REST : verbes et codes | [Junior Nv5 : 01-rest-verbes-et-codes.md](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/formations/01-rest-verbes-et-codes.md) | 200, 400, 404, 429, 500, 503 |
| Docker | [Junior Nv5 : docker.md](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/docker.md) | Image, conteneur, service, montage, volume |
| Les commandes de la console | [Junior Nv4 : 06-commandes-console.md](https://github.com/baptistedev-fullstack/symfony-junior-nv4/blob/main/docs/formations/06-commandes-console.md) | Les commandes `bin/console` des essais |
| Un limiteur, déjà rencontré | [Junior++ Nv1 : 04-jwt-avec-lexik.md](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv1/blob/main/docs/formations/04-jwt-avec-lexik.md) | `login_throttling` : un limiteur de connexion, avec un verrou ; ici, pas de verrou, voir la fiche 7 |

## Pour essayer

Voir le site tourner aide à lire le code. Démarrez-le comme l'explique [le README](../../README.md#démarrage-avec-docker), puis suivez la partie « À essayer » de chaque fiche. Trois conseils :

- **L'application appelle les vraies API** en dehors des tests. Chaque visite d'une ville nouvelle fait quelques appels, avec un `User-Agent` qui renvoie vers ce dépôt. Soyez raisonnable : le cache existe pour cela.
- Pour repartir de zéro côté cache : `docker compose exec redis redis-cli FLUSHALL`. Cela efface aussi les compteurs du limiteur.
- Après un essai qui modifie un fichier du projet, `git status` et `git diff` montrent ce qu'il reste à remettre en place (`git checkout <fichier>`). Ne commitez jamais un `.env.local` : Git l'ignore, et la fiche 6 en crée un pour un essai.

Quand vous avez fini, arrêtez tout. `down -v` supprime aussi les volumes :

```bash
docker compose down -v
```
