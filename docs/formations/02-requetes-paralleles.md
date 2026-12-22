# 2. Des requêtes en parallèle

## Ce que c'est

Deux façons d'appeler trois API :

- **en série** : appeler la première, attendre sa réponse, appeler la deuxième, attendre, appeler la troisième ;
- **en parallèle** : lancer les trois appels, puis attendre les réponses.

PHP n'a pas de fils d'exécution ici, et le projet n'en crée pas. Le parallélisme vient du client HTTP : quand il attend une réponse, il fait avancer **toutes** les requêtes en cours (au bas niveau, c'est un seul appel système qui surveille plusieurs connexions). Il suffit donc de **lancer** toutes les requêtes avant de **lire** la première réponse. C'est la raison d'être des réponses paresseuses vues dans [la fiche 1](01-appeler-une-api-externe.md#une-réponse-est-paresseuse).

## Pourquoi ça existe

En série, la page dure la **somme** des durées des trois sources. En parallèle, elle dure celle de **la plus lente**. Avec trois sources fiables, la différence se compte en dixièmes de seconde ; avec des sources qui ne répondent pas, elle se compte en secondes.

Les mesures de ce projet :

| Mesure | En série | En parallèle |
|---|---|---|
| Trois serveurs locaux qui répondent chacun en 0,5 s (essai ci-dessous) | 1,54 s | 0,51 s |
| Trois sources muettes, avec `timeout: 2` | 6,02 s (mesuré en cassant le code, voir « À essayer ») | 2,01 s (`tests/verifier-pannes.sh`, étape 5) |
| Les vraies API, depuis la machine de l'auteur, le 22 décembre 2026 | environ 530 ms (143 + 190 + 196) | 210 ms |

La dernière ligne vient des notes de l'auteur au début du projet : trois appels séparés de 143, 190 et 196 ms, et 210 ms pour les trois ensemble. Elle dépend du réseau ; les deux autres se refont chez vous.

## Où le voir dans ce projet

- [src/Weather/WeatherComparator.php](../../src/Weather/WeatherComparator.php) : la méthode `wave()`, qui lance puis lit.
- [src/Weather/Source/WeatherSource.php](../../src/Weather/Source/WeatherSource.php) : `request()` lance, `parse()` lit.
- [tests/Weather/WeatherComparatorTest.php](../../tests/Weather/WeatherComparatorTest.php) : `testAllRequestsStartBeforeAnyIsRead`.
- [tests/Weather/WeatherComparatorDurationTest.php](../../tests/Weather/WeatherComparatorDurationTest.php) : la durée sur de vrais serveurs locaux.
- [tests/Support/FakeSourceServers.php](../../tests/Support/FakeSourceServers.php) : les serveurs locaux (un processus `php -S` par source).
- [tests/verifier-pannes.sh](../../tests/verifier-pannes.sh) : l'étape 5, trois sources muettes.

## Comment lire ce code

### Lancer, puis lire

```php
$started = [];
foreach ($sources as $index => $source) {
    try {
        $started[$index] = $source->request($city, $maxDuration);
        $responses[] = $started[$index];
    } catch (ExceptionInterface $e) {
        $started[$index] = new SourceFailure($e::class, $e instanceof TransportExceptionInterface);
    }
}

$outcomes = [];
foreach ($sources as $index => $source) {
    $outcomes[$index] = $started[$index] instanceof SourceFailure ? $started[$index] : $this->read($source, $city, $started[$index]);
}
```

(Extrait de `wave()`, abrégé.) La première boucle lance les trois requêtes : elle ne dure pratiquement rien. La seconde les lit dans l'ordre fixe des sources. Quand elle lit la première, les deux autres continuent d'avancer : au moment de lire la deuxième, sa réponse est souvent déjà arrivée.

Le `try` de la première boucle attrape les erreurs qui surviennent **au lancement** (une adresse mal formée, par exemple), pas celles du réseau, qui n'apparaissent qu'à la lecture.

### Le cas du cache

Une réponse servie par le cache HTTP (voir [la fiche 4](04-cache-http-et-cache-policy.md)) est déjà complète : la lire est instantané. Le parallélisme ne sert que pour les vrais appels.

### Ce que le parallélisme ne fait pas

Lire dans l'ordre veut dire qu'une première source lente retarde **la lecture** des suivantes, pas leur **appel**. Si la première met 2 s et que les deux autres répondent en 0,1 s, la page dure 2 s : le temps de la plus lente, toujours. Ce n'est pas un défaut, c'est la propriété cherchée. Ce que ça ne permet pas, c'est de relancer une source tombée en erreur pendant qu'on en attend une autre : [la fiche 3](03-delais-et-nouvelles-tentatives.md) explique pourquoi c'est le sujet délicat.

### Prouver le parallélisme

Un test qui mesure le temps serait fragile. [testAllRequestsStartBeforeAnyIsRead](../../tests/Weather/WeatherComparatorTest.php) regarde l'**ordre** : trois fausses sources écrivent `request:a`, `parse:a`… dans un journal, et le test exige trois `request:` avant le premier `parse:`. Les durées sont, elles, vérifiées sur de vrais serveurs locaux par [WeatherComparatorDurationTest](../../tests/Weather/WeatherComparatorDurationTest.php) : trois processus `php -S` démarrés par le test, avec le vrai client HTTP, et **aucun appel à internet**.

## À essayer

1. Mesurez la différence vous-même. Enregistrez ce routeur sous le nom `routeur.php`, dans un dossier hors du projet :

   ```php
   <?php
   usleep(500000); header('Content-Type: text/plain'); echo "ok\n";
   ```

   Lancez trois serveurs : `for p in 18901 18902 18903; do php -S 127.0.0.1:$p routeur.php >/dev/null 2>&1 & done`. Puis ce script, depuis la racine du projet (il charge `vendor/autoload.php`) :

   ```php
   <?php
   require 'vendor/autoload.php';
   $client = Symfony\Component\HttpClient\HttpClient::create();
   $urls = ['http://127.0.0.1:18901/', 'http://127.0.0.1:18902/', 'http://127.0.0.1:18903/'];
   $t = hrtime(true);
   foreach ($urls as $u) { $client->request('GET', $u)->getContent(); }
   printf("en série : %.2f s\n", (hrtime(true) - $t) / 1e9);
   $t = hrtime(true);
   $r = []; foreach ($urls as $u) { $r[] = $client->request('GET', $u); }
   foreach ($r as $x) { $x->getContent(); }
   printf("en parallèle : %.2f s\n", (hrtime(true) - $t) / 1e9);
   ```

   Résultat mesuré pour ce guide : `en série : 1.54 s`, puis `en parallèle : 0.51 s`. Arrêtez les serveurs ensuite (`kill %1 %2 %3`, ou `pkill -f 'php -S 127.0.0.1:189'`).
2. Lancez le test d'ordre : `php bin/phpunit --filter testAllRequestsStartBeforeAnyIsRead`.
3. **Cassez le parallélisme.** Dans `wave()`, lisez la réponse tout de suite après l'avoir lancée (appelez `$this->read(...)` dans la première boucle, à la place de la seconde). Le test d'ordre échoue : `request:a, parse:a, request:b`… au lieu de trois `request:` d'abord. Lancez ensuite `php bin/phpunit tests/Weather/WeatherComparatorDurationTest.php` : `compare()` prend 6,02 s pour trois sources muettes, au lieu de 2 s (relevé le 22 décembre 2026 en cassant le code ainsi : trois fois les 2 s de `timeout`). Remettez le code (`git checkout src/Weather/WeatherComparator.php`).
4. Regardez les appels reçus par chaque faux serveur en lisant `requestCount()` dans [FakeSourceServers](../../tests/Support/FakeSourceServers.php), puis dans quels tests il sert.

## Commandes officielles utilisées

```bash
php bin/phpunit --filter testAllRequestsStartBeforeAnyIsRead
php bin/phpunit tests/Weather/WeatherComparatorDurationTest.php
```

Documentation officielle : [les réponses du client HTTP et leur lecture](https://symfony.com/doc/current/http_client.html#processing-responses).

## À retenir

- Le parallélisme tient en une règle : **lancer toutes les requêtes, puis lire**.
- La page dure le temps de la source la plus lente, pas la somme.
- Lire une réponse fait avancer toutes les autres ; l'ordre de lecture n'est pas l'ordre d'arrivée.
- Le test qui prouve le parallélisme regarde un ordre d'événements ; les durées se mesurent sur de vrais serveurs locaux.
