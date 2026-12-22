# 6. La réponse dégradée

## Ce que c'est

Une **réponse dégradée** est une réponse moins bonne que prévu, mais utile : la page s'affiche, avec ce qu'on a. Le contraire est de tout casser (une page d'erreur) dès qu'une dépendance tombe.

Ce projet en connaît trois niveaux. Chaque source a l'un de ces trois états, que le code appelle `SourceStatus` :

| État | Ce que la page écrit | Quand |
|---|---|---|
| `Fresh` (frais) | « Relevé de 5 h 00 (heure locale) » | La source a répondu, et le relevé a moins de 6 h |
| `Stale` (ancien) | « Source injoignable, dernier relevé de 5 h 00 (heure locale) » | La source ne répond pas, mais on garde un relevé valable |
| `Unavailable` (indisponible) | « Indisponible » | La source ne répond pas, et on n'a rien de valable |

Si les trois sont indisponibles, la page de la ville répond quand même **200** et dit : « Aucune source ne répond pour le moment. Réessayez dans quelques minutes. »

## Pourquoi ça existe

Parce que ce service est **une page qui dépend de trois autres services**. Chacun tombe de temps en temps : si la page tombait avec chacun, elle serait indisponible presque aussi souvent que les trois ensemble : bien plus souvent que la plus fragile des trois. Les visiteurs préfèrent un relevé de 5 h 00 marqué « dernier relevé » à une erreur.

Cela demande un endroit où garder ce dernier relevé. Le cache HTTP de [la fiche 4](04-cache-http-et-cache-policy.md) ne le fait pas : une entrée **périmée** n'est pas resservie quand la source échoue (sauf `stale-if-error`, qu'aucune des trois sources n'envoie). D'où un **second cache**, `weather.last`, propre au projet : à chaque relevé frais, on écrit une copie, pour six heures.

## Où le voir dans ce projet

- [src/Weather/SourceStatus.php](../../src/Weather/SourceStatus.php), [SourceResult.php](../../src/Weather/SourceResult.php) et [Comparison.php](../../src/Weather/Comparison.php) : les états, un résultat par source, l'écart.
- [src/Weather/LastReadingStore.php](../../src/Weather/LastReadingStore.php) : le second cache.
- [src/Weather/WeatherComparator.php](../../src/Weather/WeatherComparator.php) : `read()` écrit, `resultOf()` lit le repli.
- [templates/weather/city.html.twig](../../templates/weather/city.html.twig) : les trois cas à l'écran.
- [config/packages/cache.yaml](../../config/packages/cache.yaml) : le pool `weather.last`.
- [tests/Weather/LastReadingStoreTest.php](../../tests/Weather/LastReadingStoreTest.php) et [WeatherComparatorTest.php](../../tests/Weather/WeatherComparatorTest.php) : les cas limites.
- [tests/Support/BrokenCachePool.php](../../tests/Support/BrokenCachePool.php) : un cache dont tout appel échoue, comme Redis coupé.
- [tests/Controller/CityPageTest.php](../../tests/Controller/CityPageTest.php) : `testPageAnswersWithASourceCut`, `testPageAnswersWithEverySourceCut`.

## Comment lire ce code

### Un résultat qui ne peut pas mentir

```php
if (SourceStatus::Unavailable === $status && null !== $reading) { throw new \InvalidArgumentException(...); }
if (SourceStatus::Unavailable !== $status && null === $reading) { throw new \InvalidArgumentException(...); }
```

[SourceResult](../../src/Weather/SourceResult.php) refuse deux incohérences dans son constructeur : une source indisponible avec un relevé, ou une source fraîche ou ancienne sans relevé. Le gabarit peut donc écrire `result.reading is null` sans se demander si l'état dit autre chose. Une règle écrite dans le type vaut mieux qu'une règle écrite dans la tête de ceux qui l'utilisent.

### Le dernier relevé : un tableau, pas un objet

```php
$item->set(['temperature' => ..., 'humidity' => ..., 'wind' => ..., 'observedAt' => $reading->observedAt->getTimestamp()]);
$item->expiresAfter(self::MAX_AGE_SECONDS);
```

Le cache garde un tableau de nombres, pas un objet `Reading` : un objet sérialisé dépendrait du nom et de la forme de la classe, et un cache ancien relu après une mise à jour du code planterait. À la lecture, [LastReadingStore::find()](../../src/Weather/LastReadingStore.php) **revalide** chaque champ (un nombre fini, un entier pour l'humidité, une date entière). Une valeur corrompue donne `null`, pas une exception : treize valeurs corrompues sont essayées par `testACorruptedValueGivesNull`.

### Six heures, comptées depuis l'heure du relevé

`MAX_AGE_SECONDS` vaut 21 600 (6 h). **Elles se comptent depuis l'heure du relevé, pas depuis son enregistrement.** Le cache garde l'entrée six heures à partir du moment où on l'écrit ; mais un relevé écrit alors qu'il a déjà quatre heures ne doit pas rester utilisable six heures de plus. Lire le cache ne rajeunit donc pas un relevé : `find()` recalcule son âge à partir de l'heure d'observation. `testReadingTheCacheDoesNotRejuvenateAReading` le fige.

Un relevé en **avance** sur l'horloge (MET Norway donne une prévision pour l'heure, wttr.in peut avoir quelques minutes d'écart) a un âge négatif. Il est valable : `testAReadingSlightlyAheadOfTheClockIsValid`.

L'heure vient de `symfony/clock` (`ClockInterface`), pas de `time()` ni de `new \DateTimeImmutable()`. Les tests fixent donc l'heure avec une `MockClock` : sans cela, un test écrit avec une date en dur échouerait dès que six heures auraient passé.

### Le relevé de plus de 6 h est refusé

Le même seuil s'applique à un relevé **frais** : une source qui répond 200, mais avec un relevé daté de plus de six heures (une station tombée en panne il y a longtemps), n'est pas affichée comme fraîche.

```php
if ($this->lastReadings->isTooOld($reading)) {
    throw new UnreadableResponse('Le relevé a plus de 6 h.');
}
```

Il est traité comme une **panne** : l'étiquette du cache HTTP est jetée, et la page affiche le dernier relevé valable, ou « Indisponible ». Entre cinq heures cinquante-neuf et six heures une, tout change : `testAFreshReadingJustUnderSixHoursOldIsKept` et `testAReadingOlderThanSixHoursIsRefusedAsAFailure` encadrent la frontière.

Le coût est connu : wttr.in prend parfois ses relevés d'une station lente, qui peut être « indisponible » alors qu'elle répond. Entre « plus de 6 h » et « récent », la page écrit l'heure du relevé : le visiteur juge lui-même.

### L'écart ne compte que les relevés frais

```php
if (SourceStatus::Fresh === $result->status && null !== $result->reading) { ... }
```

[Comparison::temperatureGap()](../../src/Weather/Comparison.php) fait la différence entre la température la plus haute et la plus basse des relevés **frais**. Il rend `null` à moins de deux. Un ancien relevé ne dit rien de l'instant présent : l'inclure fausserait la comparaison, qui est le but de la page. Dans ce cas, le gabarit écrit « moins de deux sources à jour, il ne peut pas être calculé ». Avec deux sources fraîches de 5 et 8 °C et un ancien relevé de 7 °C, l'écart affiché est 3,0 °C : l'ancien relevé est ignoré ([CityPageTest](../../tests/Controller/CityPageTest.php), `testPageAnswersWithASourceCut`).

### Quand le cache lui-même tombe

[LastReadingStore](../../src/Weather/LastReadingStore.php) attrape les exceptions de son cache (`\Exception`) : une écriture perdue donne un avertissement au journal, une lecture impossible donne `null`. **Mais** il relance une `\LogicException`, qui désigne une erreur de programmation (une clé de cache invalide, par exemple) : on ne veut pas la cacher sous un avertissement. Le comparateur a la même règle pour l'invalidation des étiquettes. `testALogicExceptionFromACacheIsNeverSwallowed` et `testABrokenLastReadingCacheDoesNotBreakTheComparison` couvrent les deux.

Redis coupé et une source en panne en même temps : le dernier relevé est perdu aussi. La source est alors « Indisponible ». C'est un cas de panne double, et la page répond encore.

### Redis muet, pas seulement coupé

Un Redis **arrêté** ou qui **refuse** la connexion échoue tout de suite : la page répond. Un Redis **muet** est bien pire : un réseau qui perd les paquets, un processus figé, un conteneur en pause. La connexion est acceptée (ou attend), puis plus rien ne vient. Sans réglage, Symfony attend **30 s** la connexion et **sans limite** chaque lecture (`RedisTrait::$defaultConnectionOptions` : `timeout` 30, `read_timeout` 0). Une page fait une trentaine d'accès à Redis : mesuré sur l'image en prod avec `docker pause`, une page de ville n'a pas répondu en 60 s, jusqu'à l'erreur `MaxExecutionTimeError` et au redémarrage du worker.

La correction : [config/services.yaml](../../config/services.yaml) construit la connexion (`app.redis`) avec `RedisAdapter::createConnection()` et deux options, `timeout: 0.1` et `read_timeout: 0.1`, que `RedisTrait` passe à Predis sous les noms `timeout` et `read_write_timeout` ; [cache.yaml](../../config/packages/cache.yaml) en fait le `default_redis_provider`. Les délais sont **dans la configuration**, pas dans `REDIS_URL` : Compose et la Symfony CLI fournissent chacun leur propre `REDIS_URL`, sans délai. [tests/Cache/RedisTimeoutTest.php](../../tests/Cache/RedisTimeoutTest.php) prouve que les deux délais s'appliquent, y compris sous une autre `REDIS_URL`.

Mesuré avec `docker compose pause redis` (étape 7b de `tests/verifier-pannes.sh`), sources saines : `/` 0,002 s, une recherche 0,5 s, une page de ville 3,8 s. Chaque accès perd jusqu'à 0,1 s ; la page de ville en fait environ 35. Sans les délais, la même étape échoue (aucune réponse en 30 s).

**La limite : Redis muet et sources lentes ensemble.** Les attentes s'additionnent, et la promesse « moins de 4 s » ne tient plus. Mesuré : Redis figé et les trois sources en 500 après 1,8 s, une page de ville met **4,6 s** ; avec les trois sources muettes (`slow`), 3,5 s. Le code ne cesse pas d'appeler Redis après le premier échec : un « disjoncteur » le ferait, mais il ajouterait de l'état à retenir, et le projet s'en passe. Un Redis distant très lent serait aussi vu comme absent (délai de 0,1 s).

### La ville ne se trouve pas

Si le géocodage tombe pendant l'affichage d'une page de ville non gardée en cache, il n'y a pas de ville à afficher : la page répond **503** avec un message en français (`weather/unavailable.html.twig`), jamais une 500. Une panne n'est pas gardée en cache : [testGeocodingOutageOnACityIs503NotA500](../../tests/Controller/CityPageTest.php).

## À essayer

1. Lancez les tests du second cache : `php bin/phpunit tests/Weather/LastReadingStoreTest.php`.
2. **Coupez MET Norway pour de vrai.** Avec Docker démarré et une ville déjà visitée (<http://localhost:8080/ville/2988507>), écrivez un faux `.env.local` (il est ignoré par Git et ne doit jamais être commité) :

   ```bash
   printf 'METNO_BASE_URI=http://127.0.0.1:9\n' > .env.local
   docker compose exec app php bin/console cache:pool:clear weather.http
   curl -s http://localhost:8080/ville/2988507 | grep -o 'Source injoignable, dernier relevé de [^(]*(heure locale)'
   rm .env.local
   ```

   Résultat chez l'auteur : la page répond 200, avec `Source injoignable, dernier relevé de 5 h 00 (heure locale)` pour MET Norway et deux relevés frais. Le port 9 n'écoute rien. La commande `cache:pool:clear` vide le cache HTTP : sans elle, MET Norway serait resservi par ce cache.
3. Coupez Redis : `docker compose stop redis`, rechargez la page : elle répond 200 avec trois relevés frais (aucun cache, donc trois vrais appels). Relancez-le : `docker compose start redis`.
4. **Cassez le repli.** Dans [WeatherComparator::read()](../../src/Weather/WeatherComparator.php), retirez l'appel à `$this->lastReadings->save(...)`, puis lancez `php bin/phpunit tests/Weather/WeatherComparatorTest.php` : trois tests échouent, dont `testACutSourceShowsItsLastReading`. Remettez la ligne.
5. `bash tests/verifier-pannes.sh` (avec Docker démarré) joue la même coupure sur l'image de production : étapes 3 à 7.

## Commandes officielles utilisées

```bash
php bin/phpunit tests/Weather/LastReadingStoreTest.php
docker compose exec app php bin/console cache:pool:clear weather.http
docker compose exec redis redis-cli --scan --pattern '*last.*'
```

Documentation officielle : [le composant Clock](https://symfony.com/doc/current/components/clock.html).

## À retenir

- Une source en panne devient « ancien relevé » ou « indisponible » : la page répond 200.
- Le dernier relevé a son propre cache, car le cache HTTP ne ressert pas une entrée périmée.
- Six heures se comptent depuis l'heure du relevé, pas depuis son enregistrement ; au-delà, même un relevé frais est refusé.
- L'écart de température ne compte que les relevés frais.
- Un cache en panne ne casse rien, mais une erreur de programmation (`LogicException`) n'est pas avalée.
