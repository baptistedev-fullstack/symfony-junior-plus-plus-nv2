# 4. Le cache HTTP et `CachePolicy`

## Ce que c'est

Un **cache HTTP** garde la réponse d'un appel pour ne pas le refaire. Il se décide avec les **en-têtes de cache** que le serveur envoie :

- `Cache-Control: max-age=600` : « cette réponse reste valable 600 secondes » ;
- `Expires: <date>` : « elle reste valable jusqu'à cette date » ;
- `Last-Modified: <date>` : « elle a été produite à cette date » ;
- `Cache-Control: stale-if-error=N` : « en cas d'erreur de ma part, tu peux ressortir une réponse périmée pendant N secondes ».

Le client HTTP de Symfony sait le faire lui-même : le décorateur `CachingHttpClient` (un **décorateur** enveloppe un objet pour lui ajouter un comportement, sans le modifier) range les réponses dans un cache et les ressert tant qu'elles sont valables. On l'active par `caching:` dans la configuration d'un client nommé.

Quand le serveur n'envoie aucun en-tête, ou n'envoie pas le bon, Symfony 8.2 offre une option nouvelle : `extra.cache_policy`. C'est une fonction qu'on passe à `request()`. Elle reçoit un objet **`CachePolicy`**, avec lequel on pose des **étiquettes** (*tags*, des mots-clés accrochés à l'entrée de cache) et, si on le veut, une durée de vie imposée.

## Pourquoi ça existe

Les trois sources ne se comportent pas de la même façon (en-têtes relevés dans les enregistrements de [tests/Weather/Source](../../tests/Weather/Source/), et dans [docs/sources.md](../sources.md)) :

| Source | En-têtes de cache | Durée de garde |
|---|---|---|
| Open-Meteo | aucun | 600 s, **imposée par le code** |
| MET Norway | `Expires` et `Last-Modified` | celle de `Expires` |
| wttr.in | `Cache-Control: public, max-age=600` | 600 s |

Ne pas garder les réponses voudrait dire rappeler trois API à chaque rechargement : plus lent, et impoli (MET Norway demande de ne jamais répéter une requête avant la date de `Expires`, voir [docs/sources.md](../sources.md#met-norway)). Les étiquettes servent à **jeter une entrée précise** : toutes les réponses d'une source pour une ville portent la même étiquette, `weather-{source}-{ville}`.

## Où le voir dans ce projet

- [config/packages/http_client.yaml](../../config/packages/http_client.yaml) : `caching: cache_pool: weather.http`.
- [config/packages/cache.yaml](../../config/packages/cache.yaml) : le pool `weather.http`, un cache **avec étiquettes** dans Redis.
- [src/Weather/Source/OpenMeteoSource.php](../../src/Weather/Source/OpenMeteoSource.php) : une politique qui impose 600 s, **seulement pour un 200**.
- [src/Weather/Source/MetNorwaySource.php](../../src/Weather/Source/MetNorwaySource.php) et [WttrSource.php](../../src/Weather/Source/WttrSource.php) : une politique qui ne pose que l'étiquette.
- [src/Weather/CacheTag.php](../../src/Weather/CacheTag.php) : la seule classe qui écrit `weather-{clé}-{id}`.
- [src/Weather/WeatherComparator.php](../../src/Weather/WeatherComparator.php) : `forget()`, qui jette l'entrée d'une source en échec.
- [tests/Weather/Source/OpenMeteoSourceTest.php](../../tests/Weather/Source/OpenMeteoSourceTest.php) : `testASuccessIsCachedTenMinutes` et `testAnErrorIsNeverCached`.
- [tests/Weather/WeatherComparatorTest.php](../../tests/Weather/WeatherComparatorTest.php) : `testAnAnsweredFailureInvalidatesTheHttpCacheTag`, `testAnErrorCarryingCacheHeadersDoesNotBlockTheRecoveredSource`.
- [tests/verifier-pannes.sh](../../tests/verifier-pannes.sh) : l'étape 3, une 500 qui porte `Expires`, essayée sur le vrai serveur.

## Comment lire ce code

### La politique d'Open-Meteo

```php
'extra' => ['cache_policy' => static function (CachePolicy $policy, int $statusCode) use ($tag): void {
    $policy->tag($tag);
    if (200 === $statusCode) {
        $policy->expiresAfter(self::TTL);
    }
}]
```

La fonction est appelée **une fois les en-têtes connus**, avec la politique, le code HTTP et les en-têtes (`(CachePolicy $policy, int $statusCode, array $headers)`). Ici, deux choses :

- `tag($tag)` accroche l'étiquette ;
- `expiresAfter(600)` impose 600 s, puisqu'Open-Meteo n'envoie rien.

`expiresAfter()` est documenté dans `vendor/symfony/http-client/CachePolicy.php` : il garde la réponse pour la durée donnée, « whatever its cache directives say » (quoi que disent ses directives de cache). La phrase est à lire deux fois.

### Le piège : la 500 gardée

Sans la condition `if (200 === $statusCode)`, `expiresAfter(600)` s'applique **à toute réponse**, une erreur comprise. Une 500 serait gardée dix minutes. Le serveur se rétablit, mais le cache continue de servir la 500 : la source paraît en panne alors qu'elle va bien. Les notes de départ le disent : « une 500 a été resservie depuis le cache une fois le serveur rétabli ».

Le code de `CachingHttpClient` (`vendor/symfony/http-client/CachingHttpClient.php`) le confirme : quand la politique a imposé une durée, le contrôle qui décide si un code de statut est « cacheable » n'est plus consulté (le commentaire du code dit : « a forced TTL stores the response whatever its directives say »).

Le test [testAnErrorIsNeverCached](../../tests/Weather/Source/OpenMeteoSourceTest.php) fige la bonne conduite : une 500, puis le serveur revient, et la seconde requête voit le 200. Remplacez `if (200 === $statusCode)` par `if (true)` et il échoue :

```
1) App\Tests\Weather\Source\OpenMeteoSourceTest::testAnErrorIsNeverCached
Failed asserting that 500 is identical to 200.
```

### Les erreurs qui portent des en-têtes de cache

MET Norway et wttr.in n'imposent rien : ils envoient `Expires` ou `max-age`, et la politique ne fait que poser l'étiquette. Mais une **erreur** peut elle aussi porter ces en-têtes. Le `CachingHttpClient` accepte de garder une réponse de n'importe quel code qui annonce clairement sa durée de validité (`isServerResponseCacheable()` rend vrai quand `hasExplicitFreshness()` l'est), une 500 comprise. Deux faits mesurés au cours du projet :

1. Avec `getContent(false)` (le corps lu sans lever d'exception), la 500 est bien gardée ; avec `getContent()`, qui lève, le corps n'est pas consommé et rien n'est écrit. Le comparateur lit avec `getContent()` : en pratique, la 500 n'est pas gardée.
2. Par défense, [WeatherComparator::forget()](../../src/Weather/WeatherComparator.php) **jette l'étiquette** de la source à chaque échec : sur une réponse en erreur (4xx ou 5xx), et sur un 200 illisible, que le cache a gardé lui aussi. La source rétablie sera donc réinterrogée. Un autre lecteur, un autre transport ou une évolution du client pourraient changer le fait n° 1 ; `forget()` n'en dépend pas.

La preuve sur le vrai serveur est l'étape 3 de `verifier-pannes.sh` : MET Norway répond 500 avec un `Expires` dans une heure, la page montre le dernier relevé, puis la source revient à `ok` **sans vider le cache** : la visite suivante affiche trois relevés frais, et le serveur factice a reçu un nouvel appel.

### Ce que le cache HTTP ne fait pas : servir une entrée périmée en cas de panne

Quand une entrée est périmée et que la source tombe, `CachingHttpClient` ne la ressert que si **la réponse d'origine** portait `stale-if-error` (`evaluateCacheFreshness()` rend `StaleButUsable`). Aucune des trois sources n'en envoie. Une entrée expirée est donc perdue, et la page n'aurait plus rien à montrer. D'où un **second cache**, qui garde le dernier relevé lisible : [la fiche 6](06-reponse-degradee.md).

### Un cache différent en test

En test, `weather.http` est un cache en mémoire ([cache.yaml](../../config/packages/cache.yaml), bloc `when@test`). Avec Redis, une réponse déjà gardée **n'appellerait pas le client**, et l'enregistreur de réponses ne verrait rien : voir [la fiche 8](08-tester-sans-internet.md).

## À essayer

1. Lancez les deux tests de cache : `php bin/phpunit tests/Weather/Source/OpenMeteoSourceTest.php --filter 'testASuccessIsCachedTenMinutes|testAnErrorIsNeverCached'`.
2. **Reproduisez le piège.** Dans [OpenMeteoSource.php](../../src/Weather/Source/OpenMeteoSource.php), remplacez `if (200 === $statusCode) {` par `if (true) {`, relancez `php bin/phpunit tests/Weather/Source/OpenMeteoSourceTest.php` : `testAnErrorIsNeverCached` échoue. Remettez la ligne.
3. Avec Docker démarré, visitez une ville (<http://localhost:8080/ville/2988507>), puis regardez les étiquettes dans Redis :

   ```bash
   docker compose exec redis redis-cli --scan --pattern '*weather-*'
   ```

   Résultat : trois clés, `…tagsweather-met-norway-2988507`, `…tagsweather-wttr-2988507` et `…tagsweather-open-meteo-2988507` (le préfixe est propre à votre installation).
4. Jetez l'entrée d'une source :

   ```bash
   docker compose exec app php bin/console cache:pool:invalidate-tags weather-wttr-2988507 --pool=weather.http
   docker compose exec redis redis-cli --scan --pattern '*weather-wttr*'
   ```

   La commande répond `[OK] Successfully invalidated cache tags.` et la clé de wttr.in a disparu : le prochain chargement rappelle wttr.in, les deux autres restent en cache.
5. Avec Docker, `bash tests/verifier-pannes.sh` : lisez l'étape 3.

## Commandes officielles utilisées

```bash
php bin/console cache:pool:invalidate-tags <étiquette> --pool=weather.http
php bin/console cache:pool:clear weather.http
php bin/console debug:container weather.http
```

Documentation officielle : [le cache du client HTTP](https://symfony.com/doc/current/http_client.html#caching-requests-and-responses) (voir aussi [la personnalisation](https://symfony.com/doc/current/http_client.html#customizing-how-responses-are-cached)) et le `CHANGELOG.md` de `symfony/http-client`, dans `vendor/` (section 8.2 : « Add the `extra.cache_policy` option to `CachingHttpClient` to tag cached responses and force their lifetime »).

## À retenir

- Un cache HTTP se règle par les en-têtes du serveur ; quand ils manquent, `extra.cache_policy` impose une durée.
- **`expiresAfter()` ignore le code de statut** : sans condition, il garde aussi les erreurs. Ne l'appeler que pour un 200.
- Les étiquettes (`weather-{source}-{ville}`) permettent de jeter l'entrée d'une source, pas tout le cache.
- Une erreur ou un 200 illisible peut rester en cache : le comparateur jette l'étiquette à chaque échec.
- Le cache HTTP ne ressert pas une entrée périmée, sauf `stale-if-error` : le dernier relevé a donc son propre cache.
