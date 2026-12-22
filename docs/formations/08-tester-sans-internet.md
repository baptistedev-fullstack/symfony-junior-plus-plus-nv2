# 8. Tester sans internet

## Ce que c'est

Ce projet dépend de quatre API qu'on ne contrôle pas. Un test qui les appelle pour de vrai est lent, échoue quand le réseau ou l'API ont un mauvais jour, peut dépasser une limite d'appels, et donne un résultat différent chaque heure (la météo change). La règle du projet est stricte : **aucun test n'appelle internet**, ni sur votre machine, ni dans la CI.

Trois outils la rendent tenable :

- **Les enregistrements** : on appelle la vraie API **une fois**, à la main, et on garde l'échange dans un fichier **HAR** (*HTTP Archive*, un format JSON standard qui décrit des requêtes et leurs réponses). Les tests rejouent ce fichier.
- **Un garde-fou** : un test qui oublie son enregistrement échoue, au lieu d'appeler le vrai réseau sans rien dire.
- **De faux serveurs**, pour ce qu'un enregistrement ne sait pas faire : une source muette, lente, qui répond 500.

## Pourquoi ça existe

L'enregistrement **fige** une réponse réelle, avec ses vrais en-têtes et son vrai format : les tests des sources lisent du vrai JSON d'Open-Meteo, du vrai MET Norway, du vrai wttr.in, et pas ce que l'auteur imagine qu'ils renvoient. Mais il ne sait que **rejouer** : pour fabriquer une panne (un délai dépassé, une 500 avec un `Expires`), il faut autre chose.

## Où le voir dans ce projet

- [phpunit.dist.xml](../../phpunit.dist.xml) : l'extension `SymfonyExtension`, qui lit `#[UseRecord]`.
- [tests/City/CityDirectoryTest.php](../../tests/City/CityDirectoryTest.php) et [tests/Weather/Source](../../tests/Weather/Source/) : les tests qui rejouent, et leurs fichiers `.har` à côté.
- [tests/Support/NetworkGuardHttpClient.php](../../tests/Support/NetworkGuardHttpClient.php) : le garde-fou.
- [tests/Support/OutageHttpClient.php](../../tests/Support/OutageHttpClient.php) : couper une source dans un test rejoué.
- [config/services.yaml](../../config/services.yaml) : le bloc `when@test`, où les deux sont branchés.
- [tests/Support/FakeSourceServers.php](../../tests/Support/FakeSourceServers.php) et [fake-source-router.php](../../tests/Support/fake-source-router.php) : de vrais petits serveurs `php -S`, pour mesurer des durées.
- [tests/fake-sources/router.php](../../tests/fake-sources/router.php) et [compose.yaml](../../tests/fake-sources/compose.yaml) : l'imitation des quatre API pour [verifier-pannes.sh](../../tests/verifier-pannes.sh).
- [tests/Support/FakeWorld.php](../../tests/Support/FakeWorld.php) : les réponses fabriquées pour les tests de pages.

## Comment lire ce code

### `#[UseRecord]`, et d'où il vient

```php
use Symfony\Bridge\PhpUnit\Attribute\UseRecord;

#[UseRecord]
public function testUnknownNameGivesAnEmptyList(): void
```

**Attention à l'origine.** `#[UseRecord]` vient de **`symfony/phpunit-bridge`** (CHANGELOG 8.2 : « Add the `#[UseRecord]` attribute, the `SYMFONY_HTTP_RECORDER` env var… »), pas de `symfony/http-client`. Ce dernier fournit `RecorderHttpClient`, le client qui lit et écrit les fichiers HAR (nouveau en 8.2 lui aussi) ; il est branché tout seul quand `framework.test` est vrai. Le pont PHPUnit fournit l'attribut et l'extension qui configure le fichier de chaque test. Les deux sont nécessaires.

L'extension est déclarée par [phpunit.dist.xml](../../phpunit.dist.xml) :

```xml
<extensions>
    <bootstrap class="Symfony\Bridge\PhpUnit\SymfonyExtension">
```

**Où est le fichier ?** `#[UseRecord]` sans argument cherche, à côté du fichier de test, `<NomDeLaClasse>/<nomDeLaMéthode>.har` : [CityDirectoryTest.php](../../tests/City/CityDirectoryTest.php) rejoue `tests/City/CityDirectoryTest/testUnknownNameGivesAnEmptyList.har`. Avec un fournisseur de données, c'est `<méthode>@<jeu>.har`. `#[UseRecord('Autre/fichier.har')]` désigne un fichier précis, relatif au dossier du test : [testOutageThrowsAndIsNotCached](../../tests/City/CityDirectoryTest.php) réutilise ainsi le fichier d'un autre test, sans le dupliquer.

**Sans fichier, le test échoue** (l'attribut dit : « failing on a miss »). Essayé en déplaçant le fichier :

```
PHPUnit test runner warning: No recorded response for GET https://geocoding-api.open-meteo.com/v1/search?name=xqzzyx&count=5&language=fr … run the test with SYMFONY_HTTP_RECORDER=missing to record it.
App\City\CityDirectoryUnavailable: Le géocodage ne répond pas : No HAR file found at "…/testUnknownNameGivesAnEmptyList.har" …
```

Les quatre modes de `SYMFONY_HTTP_RECORDER` (`RecorderMode`) :

| Valeur | Effet |
|---|---|
| (vide) | **Rejeu** : le fichier est lu ; une requête absente échoue sans toucher le réseau |
| `missing` | Rejeu, et **enregistre seulement** ce que le fichier ne contient pas encore |
| `record` | **Réécrit** les fichiers des tests lancés : appelle les vraies API |
| `passthrough` | Ignore l'enregistrement : appelle le vrai réseau sans rien écrire |

Un rejeu ressert la même réponse **autant de fois** que le code la demande. « Une seule requête partie » ne se prouve donc pas avec un HAR : [OutageHttpClient::requests()](../../tests/Support/OutageHttpClient.php) garde la liste des appels reçus, et `testSameCityWrittenDifferentlyIsFetchedOnce` l'utilise.

### Le piège : un test sans `#[UseRecord]` appelle le vrai réseau

`#[UseRecord]` est un **choix du test**. Un test qui n'en porte pas n'est pas rejoué ni vérifié : son client HTTP appelle le vrai réseau, **sans rien dire**. C'est le contraire de ce qu'on veut. Le projet branche donc un garde-fou :

```yaml
App\Tests\Support\NetworkGuardHttpClient:
    decorates: http_client.transport
    decoration_priority: 200
    arguments: ['@.inner']
```

`http_client.transport` est le client qui parle vraiment au réseau. Le recorder le décore (priorité 100), et le garde-fou aussi, **à l'intérieur** (priorité 200 : plus la priorité est haute, plus le décorateur est près du client réel). Donc :

- un appel **rejoué** par le recorder n'atteint jamais le garde-fou ;
- un appel qui **sortirait vraiment** passe par lui, et il lève une `LogicException` : `Appel réseau interdit en test : GET https://…`.

Essayé : retirer `#[UseRecord]` du test précédent donne exactement ce message. Seuls passent l'enregistrement (`record` ou `missing`) et l'adresse `127.0.0.1` (les faux serveurs locaux). [NetworkGuardTest](../../tests/Support/NetworkGuardTest.php) refuse aussi `localhost`, `[::1]`, `127.0.0.2` et `127.0.0.1.example.com` : seul le texte exact `127.0.0.1` est admis.

Le cache du test est en mémoire (`cache.adapter.array`) : avec Redis, une réponse déjà gardée ne passerait pas par le client, et l'enregistreur ne verrait rien.

### Couper une source dans un test rejoué

[OutageHttpClient](../../tests/Support/OutageHttpClient.php) est décoré à la priorité 50, **à l'extérieur** du recorder : il répond avant lui. Un test écrit `OutageHttpClient::cut('api.met.no', fn () => new MockResponse('', ['http_code' => 500]))`, et seule cette source tombe ; le reste est rejoué. Il compte aussi les appels reçus, et se remet à zéro par `forgetCuts()` dans `tearDown()`. (Son nom n'est pas `reset()` : ce nom serait appelé par le noyau entre deux requêtes et effacerait les coupures en pleine requête, une erreur rencontrée pendant le projet.)

### De vrais serveurs pour les durées

Un enregistrement ne sait pas être lent. Les tests de durée ([fiche 3](03-delais-et-nouvelles-tentatives.md)) lancent de vrais petits serveurs : `FakeSourceServers` démarre un `php -S 127.0.0.1:<port libre>` par source, avec un routeur qui sait être muet, lent, goutte-à-goutte, répondre 500 ou 429. Le garde-fou les laisse passer, car ils sont sur `127.0.0.1`. Aucun appel à internet.

### `fake-sources`, pour l'image de production

[tests/verifier-pannes.sh](../../tests/verifier-pannes.sh) lance la **vraie image**, en production. Elle ne passe pas par PHPUnit : ni recorder, ni garde-fou. Ses quatre `*_BASE_URI` visent `fake-sources`, un conteneur PHP défini dans [tests/fake-sources/compose.yaml](../../tests/fake-sources/compose.yaml) qui imite les quatre API, avec les **mêmes en-têtes de cache** que les vraies (`Expires` et `Last-Modified` pour MET Norway, `max-age=600` pour wttr.in, rien pour Open-Meteo). Sans eux, « la seconde visite n'appelle personne » échouerait à tort. On lui dit comment répondre : `POST /_mode/met-norway/500`. Il garde un journal (`GET /_log`) des appels reçus, avec leur `User-Agent`, ce qui prouve du côté du serveur que l'en-tête est exact et que le cache a servi.

## Réenregistrer un HAR : le relire et le nettoyer

Un fichier HAR est un **document publié** : il est dans le dépôt, donc visible de tous. Il contient l'URL appelée, les en-têtes envoyés (le `User-Agent`), les en-têtes et le corps reçus.

Le recorder masque tout seul les **identifiants courants** (`DefaultRedactor` : `Authorization`, `Cookie`, `Set-Cookie`, `X-Api-Key`, les paramètres `token`, `api_key`, `password`…, remplacés par `[REDACTED]`). **Il ne masque pas ce qu'il ne connaît pas.** Au premier enregistrement, la réponse de MET Norway contenait un en-tête `x-backend-host` dont la valeur était l'adresse IP d'un serveur interne, déguisée par des tirets bas (quatre nombres séparés par `_`). Aucun masque par défaut ne la reconnaît ; elle a été **retirée à la main** du fichier avant publication.

Donc **réenregistrer, c'est aussi relire**. Après chaque enregistrement :

1. **Lister les en-têtes** : `jq -r '.log.entries[].response.headers[].name' <fichier.har> | sort -u`. Un nom inconnu, ou qui ressemble à un nom de machine, mérite un coup d'œil.
2. **Chercher des adresses et des courriels** : `grep -nE '([0-9]{1,3}\.){3}[0-9]{1,3}|[A-Za-z0-9._-]+@[A-Za-z0-9.-]+\.[a-z]{2,}' <fichier.har>`. Les huit fichiers du dépôt ne donnent rien.
3. **Lire les en-têtes envoyés** : le `User-Agent` doit être celui du projet, sans adresse électronique.
4. **Retirer à la main** ce qui n'a rien à faire dans un dépôt public, puis relancer les tests : ils doivent passer sans le réseau.

La relecture rattrape aussi un piège de sens. Les tests de sources ont écrit en dur ce qu'ils lisaient dans l'enregistrement : `MetNorwaySourceTest` attend `7.2` °C et une `MockClock` réglée sur `01:37:22`, l'heure de l'enregistrement. **Réenregistrer change ces valeurs** : il faut mettre à jour les attentes et l'horloge du test.

Essayé pour ce guide, sur le plus petit fichier (une requête de géocodage) :

```bash
SYMFONY_HTTP_RECORDER=record php bin/phpunit --filter testUnknownNameGivesAnEmptyList
git diff --stat
```

Le test passe, et `git diff` montre quatre lignes changées : l'heure de la requête (`startedDateTime`), l'en-tête `date`, une durée en millisecondes dans un en-tête et le `generationtime_ms` du corps. Le contenu de la réponse, lui, n'a pas bougé. Le fichier a été remis à l'état du dépôt ensuite (`git checkout tests/City`).

Une limite à connaître : **un enregistrement est une photo**. Si une API change son format, les tests rejoués continuent de passer avec l'ancien. Seul un nouvel enregistrement, relu, le fait voir.

## À essayer

1. Prouvez que les tests de sources n'ont pas besoin du réseau, en lui coupant l'accès par un proxy qui n'existe pas : `HTTPS_PROXY=http://127.0.0.1:1 HTTP_PROXY=http://127.0.0.1:1 php bin/phpunit tests/City tests/Weather/Source`. Résultat chez l'auteur : `OK (124 tests, 388 assertions)`.
2. **Retirez le fichier d'un test** : `mv tests/City/CityDirectoryTest/testUnknownNameGivesAnEmptyList.har /tmp/` puis `php bin/phpunit --filter testUnknownNameGivesAnEmptyList`. Le test échoue avec « No recorded response ». Remettez le fichier.
3. **Retirez `#[UseRecord]`** de ce test : l'échec est `Appel réseau interdit en test`. Remettez l'attribut.
4. Lisez les en-têtes d'un enregistrement : `jq -r '.log.entries[].response.headers[].name' tests/Weather/Source/MetNorwaySourceTest/testParsesARealResponse.har | sort -u`. Il n'y a plus de `x-backend-host`.
5. Rejouez-le : `SYMFONY_HTTP_RECORDER=missing php bin/phpunit --filter testUnknownNameGivesAnEmptyList` ne change rien (le fichier est complet). Réenregistrer demande `record`, qui **appelle la vraie API** : faites-le à la main, en connaissance de cause, puis `git diff`.
6. Avec Docker, lancez `bash tests/verifier-pannes.sh` et lisez, dans `tests/fake-sources/router.php`, ce que chaque mode (`ok`, `slow`, `500`, `slow500`, `garbage`) renvoie.

## Commandes officielles utilisées

```bash
SYMFONY_HTTP_RECORDER=missing php bin/phpunit --filter <test>
SYMFONY_HTTP_RECORDER=record php bin/phpunit --filter <test>
php bin/phpunit
```

Documentation officielle : [tester le client HTTP](https://symfony.com/doc/current/http_client.html#testing).

## À retenir

- `#[UseRecord]` vient de `symfony/phpunit-bridge` ; `RecorderHttpClient` vient de `symfony/http-client`.
- Un test sans `#[UseRecord]` appelle le vrai réseau sans rien dire : le garde-fou le transforme en échec.
- Sans fichier HAR, un test rejoué échoue.
- Un enregistrement est un document public : le relire et le nettoyer fait partie de l'enregistrer.
- Une panne ne s'enregistre pas : elle se fabrique, par une coupure dans le test, un vrai petit serveur, ou `fake-sources`.
