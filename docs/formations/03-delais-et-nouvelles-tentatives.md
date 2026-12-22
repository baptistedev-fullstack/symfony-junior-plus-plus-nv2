# 3. Délais et nouvelles tentatives

## Ce que c'est

Quand on dépend d'un service qu'on ne contrôle pas, trois questions se posent, dans cet ordre :

1. **Combien de temps accepte-t-on d'attendre ?** Ce sont les **délais** : `timeout` et `max_duration`.
2. **Que fait-on quand l'appel échoue ?** Le **réessayer** une fois (une **nouvelle tentative**, *retry* en anglais), ou y renoncer.
3. **Au pire, combien de temps la page peut-elle durer ?** C'est le **pire cas**, et il se calcule : il ne se devine pas.

Cette fiche est celle du niveau où le code a été **faux une première fois**. Le plan écrit au départ disait : « `max_duration` borne le total ». C'était faux, des mesures l'ont montré, et la correction a demandé deux essais. L'histoire est dans [Une erreur, et sa correction](#une-erreur-et-sa-correction) ; elle vaut mieux qu'un cours.

## Pourquoi ça existe

Un visiteur qui attend 30 secondes une page de météo part. Un service qui ne répond pas ne dit pas qu'il est en panne : il se tait. Sans délai, l'appel attend jusqu'à la limite de PHP ou du serveur web, et la page entière avec lui. La spécification de ce projet est : **la page répond en moins de 4 secondes, même si les trois sources sont en panne**, et elle montre alors le dernier relevé connu (voir [la fiche 6](06-reponse-degradee.md)).

## Où le voir dans ce projet

- [config/packages/http_client.yaml](../../config/packages/http_client.yaml) : `timeout: 2`, `max_duration: 3`, et `retry_failed` sur le seul géocodage.
- [src/Weather/WeatherComparator.php](../../src/Weather/WeatherComparator.php) : les deux vagues, `RETRY_WINDOW_SECONDS`, `TOTAL_SECONDS`, `RETRY_PAUSE_MICROSECONDS`.
- [src/Weather/SourceFailure.php](../../src/Weather/SourceFailure.php) : une panne et son drapeau `retryable`.
- [src/Weather/Source/Payload.php](../../src/Weather/Source/Payload.php) : `maxDuration()`, qui passe la durée restante à la seconde vague.
- [tests/Weather/WeatherComparatorDurationTest.php](../../tests/Weather/WeatherComparatorDurationTest.php) : les durées, sur de vrais serveurs locaux.
- [tests/Weather/WeatherComparatorTest.php](../../tests/Weather/WeatherComparatorTest.php) : `testOnlyServerAndTransportFailuresAreRetriedOnce`, `testTheSecondWaveHasTheRemainingTimeAndStartsOnlyTheFailedSources`.
- [tests/Support/fake-source-router.php](../../tests/Support/fake-source-router.php) : les modes de panne des faux serveurs (muet, 500 lent, 429, goutte-à-goutte).
- [tests/verifier-pannes.sh](../../tests/verifier-pannes.sh) : les étapes 5 et 6, sur le vrai serveur.

## Comment lire ce code

### `timeout` contre `max_duration`

```yaml
default_options:
    timeout: 2
    max_duration: 3
```

| Réglage | Ce qu'il mesure | Ce qu'il coupe |
|---|---|---|
| `timeout: 2` | Le silence : au plus 2 s sans recevoir **aucun octet** | Un serveur muet |
| `max_duration: 3` | Le temps total de la requête, de l'envoi à la fin du corps | Tout, y compris un serveur qui répond lentement mais sans s'arrêter |

La définition vient de `HttpClientInterface` (`vendor/symfony/http-client-contracts/HttpClientInterface.php`) : `timeout` est « l'idle timeout » (le délai d'inactivité), `max_duration` est « le temps d'exécution maximal de la requête et de la réponse dans leur ensemble ».

Pourquoi les deux ? Un serveur « goutte-à-goutte » envoie un octet toutes les 100 ms, sans fin. Il ne se tait jamais : `timeout` ne se déclenche pas. Seul `max_duration` l'arrête. Le faux serveur de test `drip` fait exactement cela, et `testEveryFailureAnswersInUnderFourSeconds` vérifie que la page rend la main en moins de 4 s.

Un serveur muet, lui, est coupé par `timeout` : à 2 s, avant les 3 s de `max_duration`. C'est pourquoi trois sources muettes donnent une page en 2 s environ (2,006 s à l'étape 5 de `verifier-pannes.sh`).

**À ne pas confondre** : une exception de délai (`TimeoutException`) n'est **jamais** retentée. Le code du client (`vendor/symfony/http-client/RetryableHttpClient.php`) la laisse passer sans consulter la stratégie : `$chunk->isTimeout()` rend le morceau tel quel. Attendre 2 s de plus un serveur qui s'est tu 2 s ne servirait à rien.

### Ce qui est retenté, et ce qui ne l'est pas

Une nouvelle tentative a un coût (du temps) et un risque (insister auprès d'un service qui demande de souffler). La règle du projet :

| Ce qui s'est passé | Retenté ? | Pourquoi |
|---|---|---|
| Erreur 5xx (500, 502, 503…) | Oui, une fois | Panne souvent passagère |
| Erreur de transport (connexion refusée, coupée) | Oui, une fois | Idem |
| Délai dépassé | Non | Voir plus haut |
| 429 (trop de requêtes) | **Non, jamais** | Le serveur demande d'attendre ; l'en-tête `Retry-After` peut dire 8 s ou plus |
| Autre 4xx (404, 403…) | Non | Redemander ne change rien |
| 200 avec un contenu illisible | Non | Idem |

Ce tableau est écrit dans le code : `SourceFailure::$retryable` est vrai pour une 5xx et une erreur de transport, faux pour le reste. [testOnlyServerAndTransportFailuresAreRetriedOnce](../../tests/Weather/WeatherComparatorTest.php) compte les appels reçus pour six types de panne.

Le géocodage, lui, garde la nouvelle tentative automatique du client (`retry_failed`) : un seul appel, rien à additionner.

```yaml
geocoding.client:
    base_uri: '%env(GEOCODING_BASE_URI)%'
    retry_failed:
        max_retries: 1
        delay: 200
```

`max_retries: 1` : une seule nouvelle tentative. `delay: 200` : 200 millisecondes de pause avant elle. Par défaut, Symfony réessaie sur les codes 423, 425, 429, 500, 502, 503, 504, 507 et 510 pour une requête `GET`, et sur une erreur de transport (`GenericRetryStrategy::DEFAULT_RETRY_STATUS_CODES`). Si le serveur envoie `Retry-After`, **cette durée remplace** `delay` (`RetryableHttpClient::getDelayFromHeader()`).

### Les deux vagues

Pour les trois sources météo, le code de [WeatherComparator](../../src/Weather/WeatherComparator.php) fait lui-même ce que `retry_failed` ferait, mais en parallèle :

1. **Première vague.** Les trois requêtes partent ; les réponses sont lues dans l'ordre. Chacune est bornée par `max_duration: 3` **depuis son départ**. Tout ce qui échoue est noté, avec son drapeau `retryable`.
2. **Seconde vague**, seulement si **deux conditions** sont réunies : au moins une source est tombée en panne « retentable », et la première vague a pris **moins de 1,5 s** (`RETRY_WINDOW_SECONDS`). Alors, après une pause unique de 200 ms, **toutes les sources retentables repartent ensemble**, avec `max_duration` égal à 3,5 s moins le temps déjà écoulé (`TOTAL_SECONDS`). Elles sont lues à leur tour.

Le plafond de 3,5 s est donc tenu par construction : la seconde vague ne dispose que de ce qui reste.

Un cas que ce choix assume : **une source en erreur rapide n'est pas relancée si une autre a été lente.** Si l'une répond 500 en 0,1 s et qu'une autre met 2 s à se taire, la première vague a pris 2 s, plus de 1,5 s : plus de seconde vague. La source en 500 reste « en panne », et la page montre son dernier relevé. C'est le prix de la borne.

### Le pire cas

| Étape | Durée maximale | D'où elle vient |
|---|---|---|
| Une source, une requête | 3 s | `max_duration: 3` |
| Première vague (trois sources) | 3 s | Les trois requêtes partent ensemble ; chacune a ses 3 s |
| Seconde vague | 3,5 s au total, première vague comprise | `TOTAL_SECONDS` moins le temps écoulé |
| Les trois sources, toutes pannes confondues | **3,5 s** | Mesuré plus bas : de 0 à 3,0 s selon la panne |

Ce chiffre est celui du **comparateur**, donc des sources météo. La page d'une ville ajoute, **la première fois seulement**, l'appel au géocodage (la ville est ensuite gardée 24 h). Celui-ci a ses propres délais : au plus 3 s par tentative, deux tentatives et 200 ms de pause. C'est une borne calculée d'après la configuration, pas une mesure ; un géocodage muet, lui, est coupé à 2 s et donne une page « service indisponible » sans appeler les sources.

## Une erreur, et sa correction

C'est le meilleur sujet de ce niveau : trois essais, dont deux ont été écartés.

### Premier essai : `retry_failed` sur les trois sources

Le plan disait de mettre `retry_failed` (une nouvelle tentative, 200 ms de pause) sur chaque client météo, avec `max_duration: 3`, puis de lire les trois réponses dans l'ordre. La justification : « `max_duration` borne le total ».

Ce n'est pas vrai. `max_duration` borne **une** requête. Or une réponse n'est **retentée que lorsqu'on la lit** : `RetryableHttpClient` décide de réessayer au moment où il traite les morceaux de la réponse (c'est le même caractère paresseux que dans [la fiche 1](01-appeler-une-api-externe.md#une-réponse-est-paresseuse)). Pendant qu'on lit la première source, la panne de la deuxième est déjà arrivée mais n'a pas été vue : sa nouvelle tentative ne démarre qu'après. **Les nouvelles tentatives s'additionnent.**

Les mesures, sur de vrais serveurs locaux avec le vrai client (les trois lignes viennent de la relecture de la tâche, puis ont été **refaites** en remettant `retry_failed` sur les trois clients et en lançant `WeatherComparatorDurationTest`) :

| Panne simulée, trois sources | Mesure de la relecture | Refaite pour ce guide | Cible |
|---|---|---|---|
| 500 après 1,8 s | 5,39 s | 5,38 s | moins de 4 s |
| 500 rapide, puis muette à la nouvelle tentative | 6,63 s | 6,58 s | moins de 4 s |
| 429 avec `Retry-After: 8` | 9,03 s | 9,01 s | moins de 4 s |

La page pouvait donc durer 9 s quand la spécification en promettait 4. Les tests écrits avant la correction étaient rouges avec ces durées. Aucun test n'avait mesuré une durée : ils comptaient des statuts.

### Deuxième essai : lire à tour de rôle, avec une échéance commune

La première correction faisait avancer les trois réponses ensemble : une boucle qui écoutait chaque réponse 50 ms à la fois, avec une échéance de 3,5 s pour toutes. Les durées devenaient bonnes : 3,0 à 3,1 s pour tous les cas.

Il a pourtant été abandonné, pour trois raisons :

- **Elle abîmait le cache HTTP.** Avec un gros corps (45 Ko, reçu par blocs de 15 Ko), le cache HTTP ne gardait plus la réponse : le second appel de `compare()` **rappelait les sources** alors que le cache aurait dû répondre. La seconde visite coûtait de nouveau un appel.
- **Elle s'appuyait sur une méthode que Symfony marque `@internal`** (réservée à son propre usage, donc libre de changer sans prévenir), `AsyncResponse::stream()`, avec un client « passe-plat » factice pour la contourner.
- **Une source au goutte-à-goutte gardait la main** et affamait les autres : une revue de sécurité l'a démontré. Une réponse qui envoie encore des données à l'échéance était retirée de la liste sans être annulée, puis `getContent()` l'attendait, jusqu'à `max_duration`.

### Troisième essai : deux vagues

Plutôt que de réparer la lecture, on a changé la question. La nouvelle tentative n'a pas besoin d'être automatique : elle est **décidée par le code**, une fois, pour toutes les sources, quand on sait combien de temps il reste. D'où les deux vagues décrites plus haut : deux boucles simples, aucune API interne, et un plafond calculé.

Les mesures après correction (`compare()` seul, vrais serveurs locaux, rapport de la tâche, puis le script de pannes sur l'image de production) :

| Panne simulée, trois sources | Avant (`retry_failed`) | Après (deux vagues) | Appels reçus par source |
|---|---|---|---|
| Muettes | 2,01 s | 2,02 s (et 2,006 s au script, étape 5) | 1 |
| 500 après 1,8 s | 5,38 s | 1,82 s (et 1,809 s au script, étape 6) | 1 |
| 500 rapide, puis muettes | 6,58 s | 2,22 s | 2 |
| 429 avec `Retry-After: 8` | 9,01 s | 0,00 s | 1 |
| Goutte-à-goutte, sans fin | non mesuré | 3,00 s | 1 |
| 500 rapide, puis 200 | non mesuré | environ 0,2 s | exactement 2 |

Le cas « 500 après 1,8 s » montre le prix de la méthode : la première vague a pris 1,8 s, plus que 1,5 s, donc **aucune seconde vague**, et la page se contente du dernier relevé. C'est volontaire. Retenter après 1,8 s aurait laissé 1,7 s : trop peu pour qu'une nouvelle tentative ait une chance, et beaucoup pour retarder la page.

Le nombre d'appels reçus est prouvé du côté des faux serveurs (`FakeSourceServers::requestCount()`), pas supposé.

### Ce qu'on retient de cette histoire

1. **Une phrase du plan n'est pas une mesure.** « `max_duration` borne le total » semblait évident. Il a fallu des serveurs qui répondent mal, pas des fausses réponses instantanées, pour le voir.
2. **Une option « pratique » peut avoir un effet caché.** `retry_failed` est paresseuse comme tout le client ; elle ne peut pas être additionnée sans qu'on sache à quel moment elle agit.
3. **La première correction n'est pas toujours la bonne.** Elle tenait les durées, mais coûtait le cache et dépendait d'une API interne. La bonne forme était plus simple.
4. **Les durées s'écrivent dans les tests.** `WeatherComparatorDurationTest` exige moins de 4 s pour cinq pannes, **et** le nombre d'appels, **et** un processeur peu occupé pendant l'attente.

## À essayer

1. Lancez les durées : `php bin/phpunit tests/Weather/WeatherComparatorDurationTest.php` (une vingtaine de secondes : chaque panne attend vraiment).
2. **Refaites l'erreur.** Dans [http_client.yaml](../../config/packages/http_client.yaml), ajoutez sous `open_meteo.client`, `metno.client` et `wttr.client` :

   ```yaml
   retry_failed:
       max_retries: 1
       delay: 200
   ```

   Relancez le test précédent : trois cas échouent (`compare() a pris 5.38 s`, `6.58 s`, `9.01 s` chez l'auteur). Retirez les lignes.
3. **Desserrez les délais.** Mettez `timeout: 10` et `max_duration: 10` : quatre cas échouent, avec `compare() a pris 10.01 s` pour les sources muettes. Avec `timeout: 10` seul, les tests passent encore, car `max_duration: 3` coupe à 3 s : le silence n'est plus coupé à 2 s, mais à 3 s.
4. Changez `RETRY_WINDOW_SECONDS` dans [WeatherComparator.php](../../src/Weather/WeatherComparator.php) de `1.5` à `2.5` et relancez le test des durées : « 500 après 1,8 s : pas de seconde vague » échoue (`Failed asserting that 2 is identical to 1` : la source a reçu deux appels au lieu d'un). Avec `0.5`, rien n'échoue : aucun test ne distingue 0,5 de 1,5, seule la borne haute est prouvée. Remettez `1.5`.
5. Avec Docker, `bash tests/verifier-pannes.sh` rejoue les durées sur l'image de production : les étapes 5 et 6 affichent `2.006… s` et `1.809… s`.

## Commandes officielles utilisées

```bash
php bin/phpunit tests/Weather/WeatherComparatorDurationTest.php
php bin/console debug:config http_client
```

Documentation officielle : [les délais](https://symfony.com/doc/current/http_client.html#dealing-with-network-timeouts) et [les nouvelles tentatives](https://symfony.com/doc/current/http_client.html#retry-failed-requests).

## À retenir

- `timeout` coupe le silence, `max_duration` coupe le total ; il faut les deux.
- Un délai dépassé et une 429 ne sont jamais retentés ; une 5xx et une erreur de transport le sont, une fois.
- Une nouvelle tentative automatique n'agit qu'à la lecture : plusieurs, lues en série, s'additionnent.
- Le pire cas se **calcule** (ici 3,5 s pour les sources) et se **mesure** sur de vrais serveurs, avec le vrai client.
- Une correction qui tient les chiffres peut être mauvaise : celle de la lecture à tour de rôle abîmait le cache et reposait sur une API interne.
