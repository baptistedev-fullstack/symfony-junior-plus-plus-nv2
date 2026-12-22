# 1. Appeler une API externe

## Ce que c'est

Une **API** est un service qu'un autre programme appelle par le réseau. Ici, trois API donnent la météo (Open-Meteo, MET Norway, wttr.in) et une quatrième donne les villes (le géocodage d'Open-Meteo : il transforme « Paris » en identifiant et en coordonnées). Le projet n'a aucune donnée à lui : tout ce qu'il affiche vient d'un appel.

Le **client HTTP** de Symfony (le composant `HttpClient`) envoie ces appels. On ne l'utilise pas directement : on déclare des **clients nommés** (*scoped clients*), c'est-à-dire des clients déjà réglés pour une API, que Symfony range dans le conteneur de services sous un nom (`open_meteo.client`, `metno.client`, `wttr.client`, `geocoding.client`). Le **conteneur de services** est l'objet qui fabrique et distribue les services du projet ; on en réclame un par son nom ou son type.

## Pourquoi ça existe

Trois raisons de ne pas écrire `HttpClient::create()` dans chaque classe :

- **L'adresse de base** (`base_uri`) est écrite une fois. Le code dit `/v1/forecast?...` et le client ajoute `https://api.open-meteo.com`.
- **Les réglages communs** (délais, `User-Agent`, cache, nouvelles tentatives) sont dans la configuration, pas dans les classes. On les change sans toucher au code.
- **Les tests** remplacent ou coupent un client sans que le code le sache : voir [la fiche 8](08-tester-sans-internet.md).

Le `User-Agent` est un en-tête qui dit qui appelle. MET Norway l'exige dans ses conditions d'utilisation : voir [docs/sources.md](../sources.md#met-norway). Tous les appels de ce projet portent le même, qui renvoie vers le dépôt.

## Où le voir dans ce projet

- [config/packages/http_client.yaml](../../config/packages/http_client.yaml) : les quatre clients nommés et leurs réglages.
- [.env](../../.env) : les quatre adresses de base, dans des variables d'environnement.
- [src/Weather/Source/WeatherSource.php](../../src/Weather/Source/WeatherSource.php) : ce que doit faire une source, en deux méthodes.
- [src/Weather/Source/OpenMeteoSource.php](../../src/Weather/Source/OpenMeteoSource.php), [MetNorwaySource.php](../../src/Weather/Source/MetNorwaySource.php) et [WttrSource.php](../../src/Weather/Source/WttrSource.php) : une source par API.
- [src/Weather/Source/Payload.php](../../src/Weather/Source/Payload.php) : la lecture prudente d'un corps reçu.
- [src/City/CityDirectory.php](../../src/City/CityDirectory.php) : le géocodage, appelé avec `getContent(false)`.
- [tests/Weather/Source/WeatherSourceTestCase.php](../../tests/Weather/Source/WeatherSourceTestCase.php) : ce que toute source doit garantir, `User-Agent` compris.

## Comment lire ce code

### Les clients nommés

```yaml
framework:
    http_client:
        default_options:
            timeout: 2
            max_duration: 3
            headers:
                User-Agent: 'symfony-junior-plus-plus-nv2/1.0 (+https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2)'
        scoped_clients:
            open_meteo.client:
                base_uri: '%env(OPEN_METEO_BASE_URI)%'
                caching:
                    cache_pool: weather.http
```

- `default_options` s'applique à **tous** les appels. `timeout` et `max_duration` sont expliqués dans [la fiche 3](03-delais-et-nouvelles-tentatives.md).
- `scoped_clients` crée un client par nom. `caching` ajoute un cache HTTP : [la fiche 4](04-cache-http-et-cache-policy.md).
- `%env(OPEN_METEO_BASE_URI)%` lit une **variable d'environnement** au moment de l'appel : le fichier [.env](../../.env) donne la vraie adresse, et `tests/verifier-pannes.sh` la remplace par celle d'un faux serveur sans rien reconstruire. `php bin/console debug:container --env-vars` montre la colonne « Inlined » à `no` pour ces quatre variables : elles ne sont pas figées dans le conteneur.
- La clé racine s'écrit `framework: http_client:` ici. Depuis Symfony 8.2, le composant a son propre bundle et sa propre clé racine : `framework.http_client` en est un **alias** (CHANGELOG de `symfony/framework-bundle` 8.2 : « Make every `framework.*` key an alias of the configuration of the bundle that provides it »). Les deux écritures sont acceptées ; `debug:config http_client` affiche la configuration sous la clé racine. Les fichiers [cache.yaml](../../config/packages/cache.yaml) et [rate_limiter.yaml](../../config/packages/rate_limiter.yaml) utilisent, eux, la clé racine.

Un service réclame son client par son nom, avec `#[Autowire]` :

```php
public function __construct(
    #[Autowire(service: 'open_meteo.client')]
    private HttpClientInterface $client,
) {
}
```

**Autowire** veut dire « Symfony choisit l'argument tout seul ». Ici le type `HttpClientInterface` ne suffit pas, il existe plusieurs clients : l'attribut dit lequel.

### Une réponse est paresseuse

```php
$response = $this->client->request('GET', $url, [...]);
```

`request()` **rend la main tout de suite**. La requête part, mais le programme ne l'attend pas : `$response` est une promesse. Le programme n'attend qu'au moment de lire :

- `getStatusCode()` et `getHeaders()` attendent les en-têtes ;
- `getContent()` attend le corps, et **lève une exception si le code est 4xx ou 5xx** (`ClientException`, `ServerException`) ;
- `getContent(false)` rend le corps sans lever d'exception sur un code d'erreur.

Un essai sans réseau le montre (`MockHttpClient` est un faux client qui répond ce qu'on lui dit) :

```bash
php -r 'require "vendor/autoload.php"; $c = new Symfony\Component\HttpClient\MockHttpClient(new Symfony\Component\HttpClient\Response\MockResponse("Oups", ["http_code" => 500])); $r = $c->request("GET", "https://exemple.test/"); echo "request() rendue, rien n est encore lu\n"; echo "statut : ", $r->getStatusCode(), "\n"; try { $r->getContent(); } catch (Throwable $e) { echo get_class($e), "\n"; } echo "avec false : ", $r->getContent(false), "\n";'
```

```
request() rendue, rien n est encore lu
statut : 500
Symfony\Component\HttpClient\Exception\ServerException
avec false : Oups
```

Deux conséquences dans le code :

1. **C'est ce qui permet le parallélisme** : [la fiche 2](02-requetes-paralleles.md).
2. **Une réponse en erreur qu'on ne lit jamais lève son exception quand elle est détruite.** C'est pourquoi [WeatherComparator](../../src/Weather/WeatherComparator.php) lit toujours avec `getContent()` et annule (`cancel()`) toute réponse restante dans un `finally`.

### Une source, deux méthodes

[WeatherSource](../../src/Weather/Source/WeatherSource.php) sépare l'envoi et la lecture :

```php
public function request(City $city, ?float $maxDuration = null): ResponseInterface;
public function parse(string $body): Reading;
```

`request()` lance l'appel et **ne lit rien**. `parse()` transforme le corps reçu en `Reading`, le relevé du projet : °C, pourcentage, km/h, heure en UTC. Le comparateur lance les trois `request()`, puis lit. Si `request()` lisait la réponse, il faudrait attendre la première source avant de lancer la deuxième.

Chaque source convertit dans les unités du projet : MET Norway donne le vent en m/s (multiplié par 3,6), wttr.in donne des nombres écrits en chaînes, Open-Meteo donne une heure UTC sans décalage écrit. [docs/sources.md](../sources.md) les compare.

### Lire un corps qu'on ne contrôle pas

Une API peut répondre 200 avec une page HTML d'erreur, ou oublier un champ. [Payload](../../src/Weather/Source/Payload.php) refuse tout ce qui n'est pas plausible : une température hors de -90 à 60 °C, une humidité hors de 0 à 100, un vent hors de 0 à 500 km/h, une heure qui n'est pas une vraie date. Une température illisible lève `UnreadableResponse` (la source est alors traitée comme en panne) ; une humidité ou un vent illisible devient `null`, et la page écrit « non communiqué ». Chaque source a une ligne de test pour cela dans [WeatherSourceTestCase](../../tests/Weather/Source/WeatherSourceTestCase.php) (`testTemperatureBoundsAreInclusive`, `testHumidityOutsideZeroToHundredIsNull`, `testWindOutsideZeroTo500KmhIsNull`).

### Les coordonnées arrondies

`Payload::coordinate()` arrondit à 2 décimales (`48.85`, `2.35`, environ 1 km) avant tout appel météo. Deux avantages : deux visiteurs d'une même ville font **la même requête**, donc partagent le même cache ; et on n'envoie pas plus de précision que nécessaire (MET Norway demande au plus 4 décimales). `testCoordinatesAreRounded` le vérifie pour chaque source.

### Le géocodage lit les erreurs lui-même

[CityDirectory](../../src/City/CityDirectory.php) appelle `getContent(false)` et regarde le code. La raison : un identifiant inconnu donne une **400** avec le message `Location ID not found.`, et ce n'est pas une panne, c'est « cette ville n'existe pas » (une 404 chez nous). Une autre 400 est une vraie erreur. Il faut donc lire le corps avant de décider, ce que `getContent()` empêcherait en levant l'exception.

## À essayer

1. Lisez la configuration résolue : `php bin/console debug:config http_client`.
2. Vérifiez que les adresses ne sont pas figées : `php bin/console debug:container --env-vars | grep BASE_URI`. La dernière colonne est `no`.
3. Lancez l'essai ci-dessus et remplacez `getContent(false)` par `getContent()` avant le dernier `echo` : le script s'arrête sur l'exception.
4. Lancez le test du `User-Agent` : `php bin/phpunit --filter testUserAgentIdentifiesTheProject`. Il lit la configuration, puis l'en-tête réellement envoyé, relevé dans un enregistrement.
5. Dans [OpenMeteoSource.php](../../src/Weather/Source/OpenMeteoSource.php), remplacez `Payload::coordinate($city->latitude)` par `$city->latitude` et lancez `php bin/phpunit --filter testCoordinatesAreRounded`. Remettez la ligne.

## Commandes officielles utilisées

```bash
php bin/console debug:config http_client
php bin/console debug:container --env-vars
```

Documentation officielle : [le composant HttpClient](https://symfony.com/doc/current/http_client.html).

## À retenir

- Un client nommé porte une adresse de base et des réglages ; le code ne connaît que son nom.
- `request()` ne bloque pas ; c'est la lecture (`getContent()`, `getStatusCode()`) qui attend.
- `getContent()` lève sur un 4xx ou 5xx ; `getContent(false)` laisse décider.
- Tout ce qui vient d'une API est vérifié avant d'être affiché : un 200 peut contenir n'importe quoi.
- Les adresses viennent de l'environnement : un test ou un script les redirige vers un faux serveur.
