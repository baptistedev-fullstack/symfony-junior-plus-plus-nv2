# 5. Le cache applicatif

## Ce que c'est

[La fiche 4](04-cache-http-et-cache-policy.md) gardait des **réponses HTTP** : le cache décidait seul, d'après des en-têtes. Le **cache applicatif** garde ce que le **code** décide de garder : ici, les villes trouvées par le géocodage et le dernier relevé de chaque source. Le code choisit la clé, la durée, les étiquettes.

L'outil est le **contrat de cache** de Symfony (`Symfony\Contracts\Cache\CacheInterface`, et `TagAwareCacheInterface` quand on veut des étiquettes). Il tient en une méthode :

```php
$value = $cache->get('ma.clé', function (ItemInterface $item): array {
    $item->expiresAfter(3600);

    return calculerLaValeur();
});
```

Si la clé est dans le cache, `get()` rend la valeur **sans appeler la fonction**. Sinon, il appelle la fonction, garde le résultat et le rend. Une seule instruction remplace le motif « lire, tester, calculer, écrire ».

Le cache vit dans **Redis**, une base de données en mémoire, très rapide, partagée par tous les processus du serveur (un cache sur fichiers ne le serait pas entre plusieurs machines). Le client PHP qui lui parle est **Predis**, écrit en PHP pur : l'extension `redis` n'est pas installée partout, notamment pas sur la machine de l'auteur.

## Pourquoi ça existe

- **Le géocodage est lent et stable** : une ville ne change pas de coordonnées. On la garde 24 h, et la page d'une ville ne rappelle le géocodage qu'une fois par jour.
- **Une recherche sans résultat est gardée 5 minutes** : un visiteur qui insiste sur un nom inexistant ne fait pas rappeler l'API à chaque fois, et la faute de frappe corrigée dans les cinq minutes n'est pas pénalisée longtemps.
- **Les caches doivent survivre au processus, et être partagés.** En mode classique (celui de `docker compose up`, le Caddyfile par défaut de l'image), PHP oublie tout à la fin de chaque requête. En mode worker (FrankenPHP garde l'application chargée ; seul `tests/verifier-pannes.sh` l'active, par `FRANKENPHP_CONFIG=worker ./public/index.php 1`), la mémoire de PHP **persiste** d'une requête à l'autre, et Symfony réinitialise seulement ses services marqués `kernel.reset`. Mais cette mémoire appartient à **un** processus (ou un fil) : un autre processus ne la voit pas, et un redémarrage l'efface. Redis est partagé par tous, et survit aux redémarrages de l'application.

## Où le voir dans ce projet

- [config/packages/cache.yaml](../../config/packages/cache.yaml) : les trois pools de ce projet, leurs adaptateurs, et le bloc `when@test`.
- [src/City/CityDirectory.php](../../src/City/CityDirectory.php) : `search()` et `get()`, avec `$cache->get()`.
- [src/Weather/LastReadingStore.php](../../src/Weather/LastReadingStore.php) : le cache du dernier relevé, voir [la fiche 6](06-reponse-degradee.md).
- [composer.json](../../composer.json) : `predis/predis`.
- [.env](../../.env) : `REDIS_URL`, avec le port volontairement inutilisé.
- [compose.yaml](../../compose.yaml) : le service `redis`.
- [tests/City/CityDirectoryTest.php](../../tests/City/CityDirectoryTest.php) : `testSameCityWrittenDifferentlyIsFetchedOnce`, `testOutageThrowsAndIsNotCached`.

## Comment lire ce code

### Les pools

```yaml
cache:
    app: cache.adapter.redis_tag_aware
    default_redis_provider: '%env(REDIS_URL)%'
    pools:
        city.cache:
            adapter: cache.adapter.redis_tag_aware
            tags: true
        weather.http:
            adapter: cache.adapter.redis_tag_aware
            tags: true
        weather.last:
            adapter: cache.adapter.redis
```

Un **pool** est un espace de cache nommé, avec ses propres clés. Trois pools séparent trois usages : on peut vider `weather.http` (`php bin/console cache:pool:clear weather.http`) sans toucher aux villes ni aux derniers relevés, et chacun a son propre préfixe dans Redis.

- **Les adaptateurs** disent comment ranger. `cache.adapter.redis` garde des paires clé-valeur. `cache.adapter.redis_tag_aware` ajoute les **étiquettes** : à chaque entrée, on peut accrocher des mots-clés, et invalider d'un coup toutes les entrées qui portent l'un d'eux. Il range pour cela la relation étiquette → clés dans un Set Redis (`php bin/console debug:container weather.http` le dit : « Stores tag id <> cache id relationship as a Redis Set »).
- **`tags: true`** est obligatoire pour un pool que l'on veut injecter comme `TagAwareCacheInterface`.
- `weather.last` n'a pas d'étiquette : on ne jette jamais un dernier relevé par mot-clé.
- `default_redis_provider: app.redis` dit où est Redis : le service `app.redis` de [services.yaml](../../config/services.yaml), construit à partir de `REDIS_URL` avec un délai de connexion et un délai de lecture de **0,1 s** (voir [la fiche 6](06-reponse-degradee.md#redis-muet-pas-seulement-coupé)). La classe `Predis\Client` y est imposée : sans elle, dès que l'extension PHP `redis` est chargée, Symfony choisit `\Redis`, qui se connecte à la création du service et donne une 500 quand Redis est coupé. La clé racine est `cache:` : depuis Symfony 8.2, le composant Cache a son propre bundle (`CacheBundle`, CHANGELOG de `symfony/cache` 8.2).
- **`predis/predis`** : le projet utilise Predis partout, que l'extension `redis` soit chargée ou non : `app.redis` impose `class: Predis\Client` (voir plus haut).

### Une clé, des étiquettes, une durée

```php
return $this->cache->get('search.'.hash('sha256', $normalized), function (ItemInterface $item) use ($normalized): array {
    $data = $this->fetch('/v1/search', [...]) ?? [];
    ...
    $item->tag('city')->expiresAfter([] === $cities ? self::NOT_FOUND_TTL : self::FOUND_TTL);

    return $cities;
});
```

- **La clé est calculée sur le nom normalisé** : espaces superflus retirés, minuscules. « Lyon », « LYON » et `  lyon ` donnent la même clé, donc le même appel au géocodage. Un test le prouve avec les enregistrements : [testSameCityWrittenDifferentlyIsFetchedOnce](../../tests/City/CityDirectoryTest.php) compte les requêtes sortantes. Une clé de cache ne peut pas contenir n'importe quel caractère ; le `hash()` évite les espaces et les accents.
- **La durée dépend du résultat** : 86 400 s (24 h) pour des villes trouvées, 300 s (5 min) pour une liste vide.
- **Une panne n'est jamais gardée.** Quand le géocodage échoue, `fetch()` lève `CityDirectoryUnavailable` **depuis la fonction** : `get()` n'a rien à stocker, l'exception remonte, et le prochain visiteur retente. [testOutageThrowsAndIsNotCached](../../tests/City/CityDirectoryTest.php) l'exige.
- `$item->tag('city')` accroche l'étiquette `city` : `cache:pool:invalidate-tags city --pool=city.cache` jetterait toutes les villes.

### L'expiration anticipée

Imaginez une entrée populaire qui expire. Au même instant, cent visiteurs la trouvent absente, et cent appels partent vers le géocodage : c'est la **ruée** (*cache stampede*). `get()` limite ce risque de deux façons, sans configuration :

- **L'expiration anticipée.** Le troisième argument de `get()`, `$beta`, vaut 1,0 quand on ne le donne pas (`CacheTrait::doGet()` : `$beta ??= 1.0`). Un peu **avant** l'expiration, un visiteur tiré au sort, avec une probabilité qui monte à l'approche de l'échéance, recalcule la valeur pendant que les autres reçoivent encore l'ancienne. L'entrée est renouvelée sans que personne ne la voie absente. Un `$beta` plus grand recalcule plus tôt ; `INF` force le recalcul.
- **Un verrou de calcul.** `LockRegistry`, dans le composant Cache, fait qu'un seul processus d'une même machine recalcule une clé à la fois : les autres attendent son résultat.

Ce projet ne règle pas `$beta` : sa valeur par défaut suffit, et rien dans le code ne dépend d'elle.

### Redis coupé

La règle du projet : **un cache en panne ne casse jamais une page.** Avec Redis arrêté (essayé à la main, voir plus bas), le journal affiche des avertissements comme :

```
[warning] Failed to fetch key "city.2988507": php_network_getaddresses: getaddrinfo for redis failed: Name or service not known [tcp://redis:6379]
[warning] Failed to save key "city.2988507" of type array: …
```

L'adaptateur traite alors la lecture comme une absence, et l'écriture comme perdue : la fonction de `get()` est appelée, l'API est interrogée, et la page répond. Chaque visite coûte un appel, mais elle répond. Le script `tests/verifier-pannes.sh` le prouve sur l'image de production (étape 7), avec Redis qui **refuse** la connexion, Redis **figé** (`docker compose pause`) puis Redis **arrêté**. Le limiteur de requêtes se comporte autrement : voir [la fiche 7](07-limiter-les-requetes.md#redis-coupé-plus-aucune-limite).

### En test, des caches en mémoire

Le bloc `when@test` de [cache.yaml](../../config/packages/cache.yaml) remplace tous les pools par `cache.adapter.array` : pas de Redis pour lancer les tests, et pas de cache qui survive d'un test à l'autre. Le pool `rate_limiter.test`, sur disque, a une raison particulière : [la fiche 7](07-limiter-les-requetes.md#le-limiteur-en-test).

## À essayer

1. Avec Docker démarré, faites une recherche (<http://localhost:8080/?ville=lyon>), puis regardez la clé :

   ```bash
   docker compose exec redis redis-cli --scan --pattern '*search*'
   ```

   Une seule clé. Cherchez ensuite ` LYON ` (<http://localhost:8080/?ville=%20LYON%20>) et relancez la commande : **toujours une clé**, mesuré avec un Redis vidé au départ (0, puis 1, puis 1).
2. Lisez sa durée de vie restante : `docker compose exec redis redis-cli ttl <la clé>`. Juste après la recherche : `86400`.
3. Listez les pools : `docker compose exec app php bin/console cache:pool:list`. Vous y trouvez `city.cache`, `weather.http` et `weather.last`.
4. Visitez une ville (<http://localhost:8080/ville/2988507>) et listez les derniers relevés : `docker compose exec redis redis-cli --scan --pattern '*last.*'` donne `last.open-meteo.2988507`, `last.met-norway.2988507` et `last.wttr.2988507`. Leur `ttl` est d'environ 21 600 s : 6 heures.
5. Arrêtez Redis (`docker compose stop redis`), rechargez la page de la ville : elle répond 200 avec ses trois relevés. Lisez `docker compose logs app` : les avertissements `Failed to fetch key`. Relancez Redis (`docker compose start redis`).
6. Lancez le test des écritures différentes : `php bin/phpunit --filter testSameCityWrittenDifferentlyIsFetchedOnce`.

## Commandes officielles utilisées

```bash
php bin/console cache:pool:list
php bin/console cache:pool:clear weather.http
php bin/console cache:pool:invalidate-tags city --pool=city.cache
php bin/console debug:container weather.http
```

Documentation officielle : [le composant Cache](https://symfony.com/doc/current/cache.html) et [l'invalidation du cache et les étiquettes](https://symfony.com/doc/current/components/cache/cache_invalidation.html) et [la protection contre la ruée](https://symfony.com/doc/current/cache.html#preventing-cache-stampede).

## À retenir

- `$cache->get($clé, $fonction)` : la valeur du cache, ou la fonction exécutée et gardée.
- Une clé, une durée, des étiquettes : trois décisions que le code prend.
- Une exception dans la fonction n'est pas mise en cache : une panne n'est jamais gardée.
- Normaliser avant de calculer la clé évite de garder cinq fois la même ville.
- Un cache en panne se comporte comme un cache vide, avec un avertissement : la page doit répondre quand même.
- Redis par Predis, pools séparés, étiquettes seulement là où on invalide.
