# Symfony Junior++ Nv2 : un agrégateur météo qui appelle d'autres API

Douzième niveau du parcours de formation Symfony, et deuxième du palier Junior++. Le projet est un site de comparaison : on cherche une ville, et la page de la ville affiche, côte à côte, le relevé de trois sources météo (Open-Meteo, MET Norway et wttr.in), avec l'écart de température entre elles.

Le but n'est pas la météo, mais **ce qu'il faut savoir quand une application dépend d'API qu'elle ne contrôle pas** :

- **appeler** une API externe avec le client HTTP de Symfony, et le faire pour trois sources **en parallèle** ;
- **borner** le temps d'attente, décider ce qui mérite une nouvelle tentative, et savoir combien de temps la page peut durer au pire ;
- **garder en cache** les réponses (cache HTTP, puis cache applicatif dans Redis) sans garder une erreur par mégarde ;
- **répondre quand même** quand une source tombe, ou quand Redis tombe : un dernier relevé, pas une page d'erreur (sauf si le géocodage d'une ville absente du cache est en panne : une 503 avec un message) ;
- **limiter** les requêtes de chaque visiteur ;
- **tester sans internet**, avec des réponses enregistrées une fois pour toutes.

Le projet n'a ni base de données, ni compte, ni JavaScript. Ce dépôt se lit : le code d'un côté, la documentation de l'autre. Commencez par [le guide de formation](docs/formations/index.md).

## Prérequis

- Avoir suivi le [niveau précédent](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv1) (API Platform et JWT), ou connaître les routes, les services, Twig et les tests de Symfony : ils ne sont pas réexpliqués ici.
- Docker avec Docker Compose. C'est tout ce qu'il faut pour la première façon de démarrer.
- `curl`, pour parler à l'application, et `jq` pour le script de contrôle des pannes.
- Pour la seconde façon : PHP 8.5.12 ou plus avec l'extension `intl`, Composer et la [Symfony CLI](https://symfony.com/download). Docker reste utile pour Redis.
- Une connexion à internet pour **utiliser** l'application : elle appelle les vraies API. Les tests, eux, n'en ont jamais besoin.

## Démarrage avec Docker

```bash
git clone https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2.git
cd symfony-junior-plus-plus-nv2
docker compose up -d --build --wait
```

Cette commande construit l'image, démarre l'application et Redis, puis attend qu'ils soient prêts (`--wait`). Redis est une base en mémoire où l'application garde ses caches : voir [la fiche 5](docs/formations/05-cache-applicatif.md).

L'application répond sur <http://localhost:8080>. Cette adresse n'est accessible que depuis votre machine. Cherchez une ville, ouvrez un résultat, puis rechargez la page : elle n'appelle plus les sources, elle lit ses caches.

```bash
curl -s 'http://localhost:8080/?ville=paris' | grep -o 'href="/ville/[0-9]*"' | head -n 2
curl -s -D - -o /dev/null http://localhost:8080/ville/2988507
```

La seconde commande affiche les en-têtes de la réponse, dont `X-Ratelimit-Remaining` (les noms d'en-têtes ne distinguent pas les majuscules : Symfony l'écrit `X-RateLimit-Remaining`, le serveur le renvoie en `X-Ratelimit-Remaining`), le nombre de requêtes qu'il vous reste dans la minute.

Les tests, dans le conteneur :

```bash
docker compose exec app php bin/phpunit
```

Pour tout arrêter :

```bash
docker compose down
```

`docker compose down -v` supprime en plus les volumes. Après un changement de `composer.lock`, utilisez `docker compose up -d --build -V`, sinon le conteneur garde l'ancien dossier `vendor` : voir [docs/docker.md](docs/docker.md#le-montage-du-projet-et-les-volumes-anonymes).

## Démarrage avec la Symfony CLI

Ici, PHP tourne sur votre machine. Docker ne sert qu'à Redis.

```bash
composer install
docker compose up -d --wait redis
symfony serve -d
```

`symfony server:status` donne l'adresse (souvent <http://127.0.0.1:8000>). La Symfony CLI trouve le port que Docker a choisi pour Redis et le donne à l'application (`REDIS_URL`). Sans elle, l'adresse vient de [.env](.env), dont le port est [volontairement inutilisé](docs/docker.md#le-port-inutilisé-de-env) : Redis est alors absent, et l'application répond quand même, **sans cache et sans limite de requêtes**. Ne « réparez » pas cela en écrivant `6379` : ce port appartient souvent à un autre projet.

Les tests n'ont pas besoin de Redis :

```bash
php bin/phpunit
```

Pour arrêter :

```bash
symfony server:stop
docker compose down
```

## L'image publiée

Après chaque fusion sur `main`, la CI publie l'image sur GHCR :

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv2:dev
```

Elle porte les étiquettes `dev` et `sha-<commit>`, jamais `latest` : **c'est une image de formation, pas une image de production**. Elle tourne sans `root` et refuse de démarrer en production avec le secret du dépôt. Voir [docs/docker.md](docs/docker.md#limage-publiée-sur-ghcr) et [docs/ci-cd.md](docs/ci-cd.md#le-job-publish).

## Ce que fait l'application

| Route | Méthodes | Chemin | Rôle |
|---|---|---|---|
| `app_home` | `GET`, `HEAD` | `/` | Le formulaire ; avec `?ville=paris`, la liste des villes trouvées |
| `app_city` | `GET`, `HEAD` | `/ville/{id}` | La comparaison des trois sources pour une ville ; `{id}` est l'identifiant du géocodage d'Open-Meteo |

Un test, [DocsConsistencyTest](tests/Docs/DocsConsistencyTest.php), compare ce tableau au routeur (`php bin/console debug:router`). La route interne `_preview_error` n'est pas listée.

Les trois sources sont décrites, avec leur licence et leurs conditions d'usage, dans [docs/sources.md](docs/sources.md). La page d'attribution exigée par ces licences est le pied de page de chaque page ([base.html.twig](templates/base.html.twig)).

## Les contrôles de qualité

```bash
php bin/phpunit
php bin/console cache:warmup --env=test
vendor/bin/phpstan analyse --memory-limit=512M
vendor/bin/php-cs-fixer check
```

Dans l'ordre : lancer les tests, préparer le cache de test que PHPStan lit, chercher des erreurs dans le code sans l'exécuter, vérifier la mise en forme.

La couverture demande l'extension `pcov`, présente dans l'image Docker :

```bash
docker compose exec app php bin/phpunit --coverage-clover var/coverage/clover.xml
docker compose exec app php tests/verifier-couverture.php var/coverage/clover.xml 90
```

Un script essaie de **vraies pannes** sur l'application démarrée avec Docker :

```bash
bash tests/verifier-pannes.sh
```

Il lance la même image **en production**, sur le port 8081, face à de faux serveurs de sources (aucun appel à internet) : une source en erreur, une réponse illisible, trois sources muettes, Redis refusé, figé (`docker compose pause`) puis coupé, puis la limite de requêtes. Il dure environ une minute et vide les caches Redis du projet. Voir [la CI](docs/ci-cd.md#le-job-docker).

## Limites connues

Elles sont assumées à ce niveau. Chacune renvoie à l'endroit où elle est expliquée.

**La limite de requêtes :**

- **Sans verrou, une rafale simultanée peut dépasser un peu la limite.** Le limiteur lit son compteur puis l'écrit : deux requêtes qui arrivent au même instant peuvent lire la même valeur. Voir [la fiche 7](docs/formations/07-limiter-les-requetes.md#sans-verrou-une-rafale-peut-dépasser-la-limite).
- **Derrière un proxy, il faut régler `trusted_proxies`.** Sinon tous les visiteurs ont l'adresse du proxy et se partagent un seul quota ; et si le réglage est trop large, un visiteur peut falsifier son adresse. Le projet ne le règle pas : il ne sait pas où il sera déployé. Voir [la fiche 7](docs/formations/07-limiter-les-requetes.md#derrière-un-proxy-trusted_proxies).
- **Redis coupé, plus aucune limite.** Le compteur est dans Redis : sans lui, chaque requête repart de zéro. C'est un choix (la page répond) et non un oubli. Voir [la fiche 7](docs/formations/07-limiter-les-requetes.md#redis-coupé-plus-aucune-limite).
- **`lock_factory: null` est sans effet aujourd'hui** : `symfony/lock` n'est pas installé. La ligne protège le jour où quelqu'un l'ajoute. Voir [la fiche 7](docs/formations/07-limiter-les-requetes.md#lock_factory-null-ce-que-la-ligne-fait-vraiment).

**Les pannes :**

- **Redis muet et sources lentes ensemble dépassent 4 s.** Chaque accès à un Redis figé perd jusqu'à 0,1 s (délai posé dans `config/services.yaml`) : mesuré, une page de ville met 3,8 s avec des sources saines, 4,6 s si les trois sources répondent 500 après 1,8 s. Voir [la fiche 6](docs/formations/06-reponse-degradee.md#redis-muet-pas-seulement-coupé).
- **Le géocodage en panne donne une 503 avec un message** pour une ville absente du cache (recherche ou page de ville), jamais une 500. Voir [la fiche 6](docs/formations/06-reponse-degradee.md#la-ville-ne-se-trouve-pas).

**Les données :**

- **Un lieu sans fuseau horaire n'est pas proposé.** La vraie API n'en donne pas à certains pays et continents (« Europe », « Canada ») : ils sont ignorés dans la recherche, et leur page répond 404. Voir [docs/sources.md](docs/sources.md#le-géocodage-dopen-meteo).
- **Un relevé wttr.in de plus de 24 h paraît récent** : l'heure arrive sans date. Voir [docs/sources.md](docs/sources.md#wttrin).

- **MET Norway donne une prévision pour l'heure, pas une mesure.** Les deux autres sources donnent une observation. L'écart entre les trois compare donc des choses un peu différentes. Voir [docs/sources.md](docs/sources.md#met-norway).
- **Les conditions gratuites d'Open-Meteo excluent un usage commercial.** Ce projet est un support de formation. Voir [docs/sources.md](docs/sources.md#open-meteo).
- **wttr.in n'a pas de licence claire pour ses données** et ne publie ni limite ni conditions. Voir [docs/sources.md](docs/sources.md#wttrin).
- **Un relevé de plus de 6 heures est refusé**, même s'il vient d'arriver : une station qui n'a rien relevé depuis longtemps ne décrit plus le présent. Voir [la fiche 6](docs/formations/06-reponse-degradee.md#le-relevé-de-plus-de-6-h-est-refusé).
- **Une source en erreur rapide n'est pas relancée si une autre a été lente.** La seconde vague de requêtes n'a lieu que si la première a pris moins de 1,5 s. Voir [la fiche 3](docs/formations/03-delais-et-nouvelles-tentatives.md#les-deux-vagues).

**L'image et la CI :**

- **L'image publiée n'est pas une image de production** : outils de développement, fichiers `.env` du dépôt, mode `dev` par défaut, HTTP simple. Voir [docs/docker.md](docs/docker.md#une-image-de-formation-pas-de-production). L'image de production arrive en Junior++Nv5.
- **Le job `publish` reconstruit l'image** au lieu d'envoyer celle que le job `docker` a testée. Voir [docs/ci-cd.md](docs/ci-cd.md#la-limite--une-image-reconstruite-pas-celle-qui-a-été-testée).
- **`up --build` garde l'ancien `vendor`** après un changement de `composer.lock` : il faut ajouter `-V`. Voir [docs/docker.md](docs/docker.md#le-montage-du-projet-et-les-volumes-anonymes).

## Documentation

| Document | Contenu |
|---|---|
| [docs/formations/index.md](docs/formations/index.md) | L'ordre de lecture et le parcours d'un `GET /ville/{id}`, fichier par fichier |
| [1. Appeler une API externe](docs/formations/01-appeler-une-api-externe.md) | Clients nommés, `base_uri`, `User-Agent`, réponses paresseuses |
| [2. Des requêtes en parallèle](docs/formations/02-requetes-paralleles.md) | Pourquoi la page prend le temps de la source la plus lente, mesures à l'appui |
| [3. Délais et nouvelles tentatives](docs/formations/03-delais-et-nouvelles-tentatives.md) | `timeout` contre `max_duration`, ce qui est retenté, le pire cas, et l'erreur de la lecture à tour de rôle |
| [4. Le cache HTTP et `CachePolicy`](docs/formations/04-cache-http-et-cache-policy.md) | En-têtes de cache, étiquettes, le piège de la 500 gardée |
| [5. Le cache applicatif](docs/formations/05-cache-applicatif.md) | `$cache->get()`, étiquettes, expiration anticipée, Redis et Predis |
| [6. La réponse dégradée](docs/formations/06-reponse-degradee.md) | Le dernier relevé, pourquoi un second cache, les pannes de Redis |
| [7. Limiter les requêtes](docs/formations/07-limiter-les-requetes.md) | Fenêtre glissante, clé, en-têtes, `lock_factory: null`, `trusted_proxies` |
| [8. Tester sans internet](docs/formations/08-tester-sans-internet.md) | HAR, `#[UseRecord]`, réenregistrer, garde-fou, `fake-sources` |
| [docs/sources.md](docs/sources.md) | Format, unité, licence et conditions de chaque API |
| [docs/arborescence.md](docs/arborescence.md) | Chaque dossier et fichier du projet |
| [docs/versions.md](docs/versions.md) | PHP, Symfony, chaque paquet et chaque image |
| [docs/docker.md](docs/docker.md) | Les conteneurs, l'entrée, l'utilisateur sans privilège, l'image publiée |
| [docs/ci-cd.md](docs/ci-cd.md) | Chaque étape de la CI, et la publication sur GHCR |

## Navigation dans le parcours

- Niveau précédent : [symfony-junior-plus-plus-nv1](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv1), une API de catalogue avec API Platform et JWT.
- Niveau suivant : [symfony-junior-plus-plus-nv3](https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv3), un suivi de tickets avec le composant Workflow.
- Il n'y a pas de test dans un navigateur ici : le site n'a pas de JavaScript. Les tests de bout en bout avec Panther arrivent en Junior++Nv4.

## Licence

MIT, voir [LICENSE](LICENSE). Les données météo affichées ont leurs propres licences : voir [docs/sources.md](docs/sources.md).
