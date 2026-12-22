# 7. Limiter les requêtes

## Ce que c'est

Un **limiteur de débit** (*rate limiter*) compte les requêtes de chaque visiteur et en refuse certaines quand il en fait trop. Ici : **30 requêtes par minute et par adresse IP**, pour la recherche et les pages de ville ensemble. La 31e reçoit une erreur **429** (« trop de requêtes »).

Pourquoi limiter ? Chaque page de ville peut déclencher quatre appels à des API qui ne sont pas à nous (le géocodage et les trois sources). Un visiteur qui parcourt `/ville/1`, `/ville/2`… épuiserait nos quotas chez elles, et nous ferait bloquer. La limite protège **nos fournisseurs**, et à travers eux l'application.

## Pourquoi ça existe

- Open-Meteo applique des limites par adresse IP (voir [docs/sources.md](../sources.md#open-meteo)) ; MET Norway demande de rester sous 20 requêtes par seconde ([docs/sources.md](../sources.md#met-norway)). Un seul visiteur trop actif ne doit pas nous les faire dépasser.
- Un site ouvert au public finit par être parcouru par des programmes. Sans limite, la seule défense est la panne.

## Où le voir dans ce projet

- [config/packages/rate_limiter.yaml](../../config/packages/rate_limiter.yaml) : le limiteur `weather`.
- [src/Controller/WeatherController.php](../../src/Controller/WeatherController.php) : `#[RateLimit]` sur les deux routes, `clientKey()` et `hasSearch()`.
- [templates/bundles/TwigBundle/Exception/error429.html.twig](../../templates/bundles/TwigBundle/Exception/error429.html.twig) : la page de la 429, en français.
- [tests/Controller/RateLimitTest.php](../../tests/Controller/RateLimitTest.php) : les sept cas.
- [tests/Support/WeatherWebTestCase.php](../../tests/Support/WeatherWebTestCase.php) : le cache du limiteur, vidé avant chaque test.
- [tests/verifier-pannes.sh](../../tests/verifier-pannes.sh) : l'étape 8, 30 requêtes à 200 puis une 429, sur l'image de production.
- [config/packages/framework.yaml](../../config/packages/framework.yaml) : l'endroit où se règle `trusted_proxies` (voir plus bas).

## Comment lire ce code

### La fenêtre glissante

```yaml
rate_limiter:
    weather:
        policy: sliding_window
        limit: 30
        interval: '1 minute'
        lock_factory: null
```

- `policy: sliding_window` : la **fenêtre glissante**. Le compte regarde la minute écoulée **et** la précédente, pondérée. Exemple de la classe `SlidingWindowLimiter` : « la fenêtre précédente a reçu 8 requêtes, on est à 25 % de la fenêtre actuelle, avec 3 requêtes : le compte est (75 % × 8) + 3 = 9 ». Elle évite la rafale de la **fenêtre fixe** (on épuise le quota à 0 h 59, il revient à 1 h 00 : deux fois 30 requêtes en deux secondes).
- `limit: 30`, `interval: '1 minute'` : la limite.
- Une requête refusée **ne consomme rien** : la 31e ne repousse pas la 32e.

### La clé : un seul quota par visiteur

Par défaut, `#[RateLimit]` compte par **adresse IP et chemin** (le commentaire de la classe `RateLimit` le dit : « null means client IP, or its /64 network for IPv6, + path »). Chaque `/ville/{id}` aurait alors **son propre quota** de 30, et un programme qui parcourt `/ville/1`, `/ville/2`… ne serait jamais limité. C'est le contournement à fermer.

```php
#[Route('/ville/{id}', name: 'app_city', requirements: ['id' => '[1-9]\d{0,9}'], methods: ['GET', 'HEAD'])]
#[RateLimit('weather', key: self::clientKey(...), exposeHeaders: true)]
public function city(int $id): Response
```

La clé est écrite explicitement, par `clientKey()` : l'adresse IP seule, jamais le chemin. Pour IPv6, c'est le **réseau /64** (`IpUtils::anonymize($ip, 0, 8)`), comme le fait Symfony par défaut : un abonné reçoit en général tout un /64, et changer d'adresse à l'intérieur ne doit pas redonner un quota. `self::clientKey(...)` est la syntaxe de PHP 8.1 pour **une fonction passée comme valeur** (*first-class callable*).

Les tests de [RateLimitTest](../../tests/Controller/RateLimitTest.php) vérifient chaque propriété :

| Test | Ce qu'il prouve |
|---|---|
| `testTheLimitIsSharedAcrossCities` | `/ville/1`, `/ville/2`… partagent le quota |
| `testTheSearchAndTheCitiesShareTheSameQuota` | La recherche et les villes partagent le même |
| `testHeadAndUrlVariantsCountInTheSameQuota` | `HEAD`, `/ville/7?x=n` et `/?ville=a&x=1` comptent aussi |
| `testAnotherAddressHasItsOwnQuota` | Deux adresses ne se gênent pas |
| `testAnIpv6NetworkSharesItsQuota` | Un /64 partage un quota |
| `testTheEmptyFormIsNotLimited` | Le formulaire vide ne coûte rien |
| `testHeadersAreExposed` | Les en-têtes sont là |

Retirez `key: self::clientKey(...)` de la route de la ville : cinq de ces tests échouent (essayé).

### Ce qui est nouveau en 8.2

Deux arguments de `#[RateLimit]` sont ajoutés par le CHANGELOG de `symfony/http-kernel` 8.2 (« Add the `$exposeHeaders` and `$if` arguments to `#[RateLimit]` »). Le même CHANGELOG permet aussi d'écrire des repères `{name}` dans la clé, pour lire les attributs de la requête : le projet ne s'en sert pas.

- **`exposeHeaders: true`** : la réponse porte `X-RateLimit-Limit` (30), `X-RateLimit-Remaining` (ce qu'il reste) et `X-RateLimit-Reset` (l'instant de remise à zéro, en secondes Unix).
- **`if:`** : la limite ne s'applique que si la fonction rend vrai. `hasSearch()` est vrai quand `?ville=` n'est pas vide : **le formulaire vide, affiché sans recherche, ne consomme rien**.

Le projet donne aussi à `key:` une fonction (`\Closure`), `self::clientKey(...)` : ce n'est **pas** une nouveauté de la 8.2, l'attribut `#[RateLimit]` accepte une chaîne, une expression ou une `Closure` depuis son arrivée en 8.1. Une nouveauté 8.2 y touche pourtant : la classe `RateLimit` précise une conséquence (CHANGELOG 8.2 : les jetons sont consommés avant la résolution des arguments quand la clé ne les lit pas) : les jetons sont consommés « dès que le contrôleur est connu, avant la résolution de ses arguments, **sauf si** `$key` ou `$if` les lit (une `Closure`, ou une expression qui utilise `args`) ». Ici la clé est une `Closure` : le décompte se fait donc après la résolution des arguments, un peu plus tard. Cela n'a pas de conséquence visible, mais l'explique si vous lisez le code de `RateLimitAttributeListener`.

Un essai réel, avec Redis vidé, 31 requêtes sur `/ville/2147483648` (un identifiant impossible : 404 sans appel aux sources, mais compté) :

```
404 404 404 … (30 fois) … 429
```

Puis `curl -s -D - -o /dev/null http://localhost:8080/ville/1` (Symfony écrit `X-RateLimit-*` ; les noms d'en-têtes ne distinguent pas les majuscules, et le serveur les renvoie en `X-Ratelimit-*`) :

```
HTTP/1.1 429 Too Many Requests
Cache-Control: private
Retry-After: 61
X-Ratelimit-Limit: 30
X-Ratelimit-Remaining: 0
X-Ratelimit-Reset: 1797910124
```

`Retry-After` (le nombre de secondes à attendre) vient de l'exception `TooManyRequestsHttpException`. `Cache-Control: private` est posé par le listener : une page limitée ne doit pas être gardée par un cache partagé.

### `lock_factory: null`, ce que la ligne fait vraiment

Le limiteur fait deux gestes : **lire** le compteur, puis **l'écrire**. Entre les deux, une autre requête peut passer. Un **verrou** (*lock*) fait attendre la seconde jusqu'à ce que la première ait fini : c'est le rôle de `symfony/lock`.

Les faits, relevés dans `vendor/symfony/rate-limiter/RateLimiterBundle.php` et vérifiés par essai :

1. `lock_factory` vaut `auto` par défaut : un verrou est branché **si le service `lock.factory` existe**, c'est-à-dire si `symfony/lock` est installé et configuré (`DefaultLockFactoryPass`).
2. **`symfony/lock` n'est pas installé dans ce projet.** Donc, avec ou sans la ligne, aujourd'hui, aucun verrou. **`lock_factory: null` est sans effet.** Un essai l'a prouvé : retirer la ligne ne fait échouer aucun des sept tests de `RateLimitTest`, et l'étape Redis de `verifier-pannes.sh` passe aussi (essai de la tâche 5 du projet).
3. La ligne protège **le jour où quelqu'un ajoute `symfony/lock`** avec un verrou dans Redis. Alors, avec `auto`, Redis coupé ferait échouer l'acquisition du verrou (`LockAcquiringException`) et la page répondrait **500**. Essayé pendant le projet : avec `symfony/lock` installé et un `LOCK_DSN` Redis, l'étape Redis de `verifier-pannes.sh` échoue (« Redis arrêté : GET /?ville=paris, attendu 200, reçu 500 »). Avec `lock_factory: null`, le verrou n'est pas branché, et la page répond 200.

La ligne est donc **défensive**, et le commentaire de [rate_limiter.yaml](../../config/packages/rate_limiter.yaml) le dit. Elle coûte un choix, nommé juste après.

### Sans verrou, une rafale peut dépasser la limite

Sans verrou, deux requêtes qui arrivent **au même instant** lisent chacune « 29 » avant que l'une n'écrive « 30 » : toutes deux sont acceptées. Une rafale simultanée peut donc dépasser la limite d'un peu (quelques requêtes, pas des centaines). C'est le prix de répondre quand Redis tombe. Pour un limiteur de protection, c'est acceptable ; pour un limiteur qui facture ou qui garantit une exclusivité, ce ne le serait pas.

### Redis coupé, plus aucune limite

Le compteur est dans Redis (le pool `cache.rate_limiter`, qui suit le cache de l'application). Redis arrêté, le limiteur ne retrouve rien et ne sait plus écrire : **chaque requête repart de zéro**. Mesuré avec Redis arrêté : la page répond 200, avec `X-Ratelimit-Remaining: 29` à chaque requête. La limite ne protège plus rien tant que Redis est absent.

C'est un compromis explicite : mieux vaut une page sans limite qu'une page en erreur. Mais c'est une **limite connue** : si Redis tombe pendant une attaque, rien ne la freine. Le script `verifier-pannes.sh` essaie les deux sens : étape 7, Redis coupé, la page répond ; étape 8, Redis revenu, la 31e requête reçoit une 429 avec `Retry-After`.

### Derrière un proxy, `trusted_proxies`

Le visiteur est identifié par `$request->getClientIp()`. Par défaut, Symfony lit l'adresse de la connexion TCP (`REMOTE_ADDR`) et **ignore** l'en-tête `X-Forwarded-For`, où un proxy écrit l'adresse d'origine. Deux situations :

- **L'application est derrière un proxy ou un répartiteur de charge, et rien n'est réglé** : toutes les requêtes semblent venir du proxy, donc **tous les visiteurs partagent un seul quota de 30 par minute**. Le site paraît en panne dès que quelques visiteurs sont là.
- **Le réglage est trop large** (on déclare « tout le monde » de confiance) : un visiteur peut écrire lui-même un `X-Forwarded-For` faux, **changer d'adresse à chaque requête**, et contourner la limite.

La bonne réponse dépend du déploiement : déclarer **seulement** l'adresse ou le réseau du proxy. Symfony lit `framework.trusted_proxies` ou, à défaut, la variable d'environnement `SYMFONY_TRUSTED_PROXIES` (`Configuration.php` de FrameworkBundle), avec `trusted_headers` ou `SYMFONY_TRUSTED_HEADERS` pour dire quels en-têtes croire. **Le projet ne règle ni l'un ni l'autre** : il ne sait pas où il sera déployé. Quiconque le déploie derrière un proxy doit le faire : la documentation est [ici](https://symfony.com/doc/current/deployment/proxies.html).

### Le limiteur en test

Le noyau de test vide les caches en mémoire entre deux requêtes : le compteur serait perdu à chaque fois, et aucune limite ne s'atteindrait. En test, le limiteur utilise donc le pool `rate_limiter.test`, un cache **sur disque** ([cache.yaml](../../config/packages/cache.yaml), bloc `when@test`), que `WeatherWebTestCase::setUp()` vide avant chaque test. Les essais passent par de vraies requêtes HTTP vers le noyau, pas par une simulation du limiteur.

## À essayer

1. Avec Docker démarré, regardez les en-têtes : `curl -s -D - -o /dev/null http://localhost:8080/ville/2988507 | grep -i x-ratelimit`. Rechargez : `Remaining` baisse de 1.
2. Épuisez la limite sans appeler aucune API, avec un identifiant impossible : `for i in $(seq 1 31); do curl -s -o /dev/null -w "%{http_code} " http://localhost:8080/ville/2147483648; done; echo`. Trente fois `404`, puis `429`. Videz Redis pour recommencer : `docker compose exec redis redis-cli FLUSHALL`.
3. Une requête `HEAD` compte aussi : `curl -s -I -o /dev/null -D - http://localhost:8080/ville/2147483648 | grep -i remaining`.
4. Le formulaire vide ne coûte rien : `curl -s -D - -o /dev/null 'http://localhost:8080/?ville=' | grep -ic x-ratelimit` rend `0`.
5. Retirez `key: self::clientKey(...)` du `#[RateLimit]` de la ville, puis `php bin/phpunit tests/Controller/RateLimitTest.php` : cinq échecs. Remettez la ligne.
6. Arrêtez Redis (`docker compose stop redis`), puis relancez l'essai 2 : trente et une réponses `404`, jamais de 429. Relancez Redis (`docker compose start redis`).

## Commandes officielles utilisées

```bash
php bin/console debug:config rate_limiter
php bin/console debug:router
php bin/phpunit tests/Controller/RateLimitTest.php
```

Documentation officielle : [le limiteur de débit](https://symfony.com/doc/current/rate_limiter.html) et [les proxys de confiance](https://symfony.com/doc/current/deployment/proxies.html).

## À retenir

- Un limiteur compte par **clé** ; la clé par défaut (IP + chemin) laisse contourner la limite par les chemins. Écrire la clé explicitement.
- `exposeHeaders` et `if` sont les deux nouveautés de 8.2 utilisées ici ; la clé en `Closure` existe depuis 8.1.
- `lock_factory: null` est sans effet tant que `symfony/lock` est absent ; elle protège si on l'ajoute.
- Sans verrou, une rafale simultanée dépasse un peu ; Redis coupé, il n'y a plus de limite ; derrière un proxy, il faut régler `trusted_proxies`.
