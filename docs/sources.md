# Les sources de données

Ce projet n'a pas de base de données : tout vient de quatre appels à trois services publics. Cette page dit, pour chacun, ce qu'il renvoie, dans quelles unités, sous quelle licence, à quelles conditions, et ce que le projet fait pour les respecter.

Les licences et conditions ont été lues sur les sites de chaque service pendant la rédaction de ce guide (décembre 2026). **Elles peuvent changer** : relisez-les avant tout usage autre que l'apprentissage.

Tous les appels portent le même `User-Agent`, écrit dans [config/packages/http_client.yaml](../config/packages/http_client.yaml) : `symfony-junior-plus-plus-nv2/1.0 (+https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2)`. Il dit qui appelle, et renvoie vers ce dépôt, sans adresse électronique.

## En un coup d'œil

| | Open-Meteo | MET Norway | wttr.in |
|---|---|---|---|
| Rôle dans le projet | Relevé, et géocodage | Relevé | Relevé |
| Format | JSON | JSON | JSON, servi en `text/plain` |
| Température | `°C` | `°C` | `°C`, en chaîne |
| Vent | `km/h` (demandé) | `m/s`, converti en km/h | `km/h`, en chaîne |
| Humidité | `%` | `%` | `%`, en chaîne |
| Heure du relevé | UTC, sans décalage écrit | UTC, avec `Z` | UTC, sans date |
| En-têtes de cache | aucun | `Expires`, `Last-Modified` | `Cache-Control: public, max-age=600` |
| Licence des données | CC BY 4.0 | NLOD 2.0 et CC BY 4.0 | aucune licence de données annoncée |
| Clé d'API | non | non | non |

Les unités du projet sont toujours les mêmes, quelle que soit la source : `°C`, `km/h`, `%`, heures en UTC. La conversion est faite dans chaque classe de [src/Weather/Source](../src/Weather/Source/), pas dans le gabarit, et chaque valeur passe par [Payload](../src/Weather/Source/Payload.php), qui rejette ce qui sort de bornes plausibles. La page affiche ensuite l'heure du relevé dans le fuseau de la ville.

Les enregistrements des tests ([tests/Weather/Source](../tests/Weather/Source/)) sont de vraies réponses de chaque service, pour Paris.

## Open-Meteo

- **Site** : <https://open-meteo.com/>
- **Appel du projet** : `GET /v1/forecast?latitude=48.85&longitude=2.35&current=temperature_2m,relative_humidity_2m,wind_speed_10m&wind_speed_unit=kmh`, lu par [OpenMeteoSource](../src/Weather/Source/OpenMeteoSource.php).
- **Format** : JSON. Les valeurs sont dans l'objet `current` ; `current.time` est en UTC, **sans** décalage écrit (« 2026-12-22T01:30 ») : le code lui ajoute l'UTC lui-même. Les enregistrements montrent `content-type: application/json; charset=utf-8`, et aucun en-tête de cache.
- **Unités** : `°C`, `%` et, parce que le projet le demande (`wind_speed_unit=kmh`), des `km/h`.
- **Licence** : les données sont sous **CC BY 4.0** : réutilisables avec attribution. Le pied de page de [base.html.twig](../templates/base.html.twig) cite Open-Meteo avec la licence et un lien.
- **Conditions** : l'offre gratuite est réservée à un **usage non commercial**. Les limites annoncées sont de 10 000 appels par jour, 5 000 par heure et 600 par minute, par adresse IP. L'API de géocodage n'a pas de conditions propres : elle suit celles du reste du service. Un usage commercial demande un abonnement.
- **Ce que fait le projet** : la réponse n'a aucun en-tête de cache, donc le cache HTTP ne la garde pas de lui-même ; [OpenMeteoSource](../src/Weather/Source/OpenMeteoSource.php) impose 600 s (10 minutes) par `extra.cache_policy`, pour les réponses 200 seulement ([fiche 4](formations/04-cache-http-et-cache-policy.md)).

### Le géocodage d'Open-Meteo

- **Appels** : `GET https://geocoding-api.open-meteo.com/v1/search?name=…&count=5&language=fr` et `GET /v1/get?id=…&language=fr`, lus par [CityDirectory](../src/City/CityDirectory.php).
- **Particularités vérifiées par les enregistrements** : un nom introuvable donne une réponse 200 **sans** clé `results` (et c'est aussi le cas d'un nom d'un seul caractère). Un identifiant inconnu donne une **400** « Location ID not found. », comme un identifiant plus grand qu'un entier 32 bits : le code les traduit en « ville inconnue », jamais en panne. Voir [la fiche 5](formations/05-cache-applicatif.md).
- **Des lieux sans fuseau horaire** : pour certains pays et continents (relevé le 22/12/2026 : « Europe », « Canada », « États-Unis », « Russie »), la vraie API n'envoie pas la clé `timezone`. Sans fuseau, la page ne saurait pas afficher l'heure locale : [CityDirectory](../src/City/CityDirectory.php) **ignore** ce lieu dans une recherche (les autres résultats restent) et le traite comme inconnu (404) pour `/ville/{id}`. Il fait de même d'un fuseau vide ou inconnu de PHP. Une réponse autrement illisible reste une panne (503). Conséquence : « Canada » n'est pas proposé, ce qui convient à une recherche de ville.
- **Licence et conditions** : celles d'Open-Meteo, ci-dessus.

## MET Norway

- **Site** : <https://api.met.no/> (le service de données de l'Institut météorologique norvégien).
- **Appel du projet** : `GET /weatherapi/locationforecast/2.0/compact?lat=48.85&lon=2.35`, lu par [MetNorwaySource](../src/Weather/Source/MetNorwaySource.php).
- **Format** : JSON. Le tableau `properties.timeseries[]` contient des **prévisions**, une par heure ou davantage ; chacune a `data.instant.details.air_temperature`, `relative_humidity` et `wind_speed`. La première entrée peut dater de plus d'une heure : le code prend la plus proche de maintenant.
- **Unités** : `°C`, `%`, et un vent en **`m/s`**, que le code multiplie par 3,6 pour obtenir des `km/h`.
- **À savoir** : c'est une **prévision pour l'heure**, pas une mesure. Les deux autres sources donnent plutôt un relevé observé ; l'écart affiché compare donc des choses de nature un peu différente.
- **Licence** : **NLOD 2.0** (licence norvégienne de données ouvertes) et **CC BY 4.0**. L'attribution demandée est de la forme « Données de MET Norway » ; le pied de page de [base.html.twig](../templates/base.html.twig) la donne, avec les deux licences.
- **Conditions d'utilisation** :
  - un `User-Agent` qui **identifie** l'application est obligatoire ;
  - moins de 20 requêtes par seconde ;
  - respecter l'en-tête `Expires`, et utiliser `If-Modified-Since` ;
  - **tronquer les coordonnées à 4 décimales au plus** (5 décimales ou plus donnent une 403 pour les produits récents).
- **Ce que fait le projet** : il arrondit les coordonnées à 2 décimales ([Payload::coordinate()](../src/Weather/Source/Payload.php)), ce qui suffit pour la ville et garde un cache efficace ; le cache HTTP suit `Expires` ([MetNorwaySource](../src/Weather/Source/MetNorwaySource.php) pose seulement l'étiquette) ; la réponse enregistrée porte `last-modified` et `expires`. Le HAR a été relu avant publication : un en-tête qui contenait une adresse interne a été retiré ([fiche 8](formations/08-tester-sans-internet.md)).

## wttr.in

- **Site** : <https://wttr.in/>
- **Appel du projet** : `GET /48.85,2.35?format=j1`, lu par [WttrSource](../src/Weather/Source/WttrSource.php).
- **Format** : JSON, mais servi avec `content-type: text/plain; charset=utf-8` : [Payload::object()](../src/Weather/Source/Payload.php) lit le corps comme du JSON sans regarder le type. Dans `current_condition[0]`, `temp_C`, `humidity` et `windspeedKmph` sont des **chaînes** (« 7 », « 82 »), converties en nombres par [Payload](../src/Weather/Source/Payload.php) ; `observation_time` (« 11:29 PM ») est en UTC et **sans date** : si l'heure obtenue est dans le futur, c'est celle de la veille. **Limite** : sans date, un relevé vieux de plus de 24 h paraît récent (« 11:29 PM » est lu comme l'heure d'hier ou d'aujourd'hui, jamais d'avant-hier), et la règle des 6 h ne peut pas le refuser.
- **Unités** : `°C`, `%`, `km/h`.
- **Licence** : le code de wttr.in est sous Apache 2.0. **Aucune licence n'est annoncée pour les données** ; le pied de page cite donc le service sans licence, avec un lien.
- **Conditions** : aucune limite chiffrée n'est annoncée. Le projet recommande lui-même un intervalle raisonnable, et un autre point d'accès (`wttr.is`) pour les scripts. Le service est tenu par une seule personne, et plus fragile que les deux autres.
- **Ce que fait le projet** : la réponse envoie `Cache-Control: public, max-age=600`, que le cache HTTP suit : [WttrSource](../src/Weather/Source/WttrSource.php) pose seulement l'étiquette du cache, pas de durée.

## Ce que l'on peut raisonnablement faire de ces données

Ce projet est un exercice d'apprentissage : peu d'appels, un cache qui les espace, un limiteur qui protège les fournisseurs ([fiche 7](formations/07-limiter-les-requetes.md)). Il **n'est pas** fait pour une exploitation commerciale (voir les conditions d'Open-Meteo) ni pour une charge importante. Si vous vous en servez comme base d'un vrai service, reprenez les conditions de chaque source, et vérifiez en particulier l'attribution.
