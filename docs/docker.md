# Docker

## L'essentiel

Ce projet lance deux conteneurs, et deux autres le temps d'un contrôle :

| Conteneur | Rôle | Adresse sur votre machine |
|---|---|---|
| `app` | L'application : PHP et le serveur web FrankenPHP, en développement | <http://localhost:8080> |
| `redis` | Les caches, le dernier relevé et les compteurs du limiteur | Un port choisi par Docker, sur `127.0.0.1` seulement |
| `…-prod` | La même image que `app`, en production, lancée et supprimée par [verifier-pannes.sh](../tests/verifier-pannes.sh) | <http://127.0.0.1:8081>, pendant le contrôle |
| `fake-sources` | Un serveur PHP qui imite les quatre API, défini par [tests/fake-sources/compose.yaml](../tests/fake-sources/compose.yaml) | Un port choisi par Docker, pendant le contrôle |

Les termes (image, conteneur, service, montage, volume) sont expliqués dans [le document de Junior-Nv5](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/docker.md).

Le nom du projet Compose, `junior-plus-plus-nv2`, est fixé par la ligne `name:` de [compose.yaml](../compose.yaml) : le `+` du nom du dossier est refusé dans un nom de projet.

## Démarrer et arrêter

```bash
docker compose up -d --build --wait
docker compose ps
docker compose logs app
docker compose exec app php bin/phpunit
docker compose exec redis redis-cli --scan
docker compose down
docker compose down -v
```

Dans l'ordre : démarrer (en reconstruisant l'image, et en attendant que Redis soit prêt), voir les conteneurs, lire le journal de l'application, lancer les tests dans le conteneur, lister les clés Redis, tout arrêter, tout arrêter en supprimant aussi les volumes. `down -v` supprime les volumes nommés (ceux du serveur web). Redis n'a pas de volume (`docker inspect` sur son conteneur donne `Mounts: []`) : ses données, de simples caches, disparaissent avec le conteneur, que `down` supprime déjà.

Il n'y a ni migration, ni fixtures : l'application n'a pas de base de données.

## L'image

```dockerfile
# dunglas/frankenphp:1.14.3-php8.5.14-trixie
FROM dunglas/frankenphp@sha256:844173728f930a0d5ce86a2b75255b32966b57842f2a302c63fa2c13db687ffb
RUN install-php-extensions @composer intl zip pcov
ENV SERVER_NAME=:80
```

- **Le digest** (`@sha256:…`) désigne une image précise, octet pour octet. Une étiquette comme `1.14.3-php8.5.14-trixie` peut être repoussée par l'éditeur : l'image publiée par la CI serait alors construite sur une autre base que celle des contrôles. Le digest est celui de l'**index multi-architecture** : Docker en tire la variante qui convient à la machine.
- **`intl`** sert aux formats et aux dates en français, **`zip`** à Composer, **`pcov`** à la mesure de la couverture des tests. Il n'y a **pas** d'extension `redis` : Predis (en PHP pur) la remplace, voir [la fiche 5](formations/05-cache-applicatif.md).
- **`SERVER_NAME=:80`** : FrankenPHP écoute en HTTP simple sur le port 80, pour n'importe quel nom de domaine. L'image est jointe directement, sans proxy devant (voir [`trusted_proxies`](formations/07-limiter-les-requetes.md#derrière-un-proxy-trusted_proxies) si vous en ajoutez un).
- **Un utilisateur sans privilège, `app`**, créé avec `useradd` : le droit d'écouter sur le port 80 est donné au binaire (`setcap CAP_NET_BIND_SERVICE`), et ses dossiers de travail lui appartiennent. C'est la méthode de la documentation de FrankenPHP pour ne pas tourner en `root`.
- **`composer install`** est exécuté dans l'image, avec les dépendances de développement : c'est une image de formation, voir [plus bas](#une-image-de-formation-pas-de-production).

### L'entrée du conteneur

[docker/entrypoint.sh](../docker/entrypoint.sh) lance [docker/verifier-secrets-prod.php](../docker/verifier-secrets-prod.php), puis passe la main à l'entrée d'origine de FrankenPHP. En `APP_ENV=prod`, le script refuse de démarrer si `APP_SECRET` est vide, ou si elle vaut une valeur écrite dans `.env`, `.env.dev` ou `.env.test` : ces valeurs sont publiques, puisque ces fichiers sont dans le dépôt. L'étape 1 de `verifier-pannes.sh` le vérifie.

## Le montage du projet et les volumes anonymes

[compose.yaml](../compose.yaml) monte le dossier du projet dans le conteneur, puis recouvre deux sous-dossiers :

```yaml
volumes:
  - .:/app
  - /app/vendor
  - /app/var
  - caddy_data:/data
  - caddy_config:/config
```

- `.:/app` : le code que vous modifiez est celui du conteneur, sans reconstruire l'image.
- `/app/vendor` et `/app/var` : des **volumes anonymes** (sans nom, gérés par Docker). Ils cachent le `vendor/` et le `var/` de votre machine : un `vendor/` installé sur macOS contiendrait des binaires qui ne tournent pas sous Linux. Au premier démarrage, Docker y copie ceux de l'image.
- `caddy_data` et `caddy_config` : des volumes nommés, pour les données du serveur web.

**La limite, mesurée.** Un volume anonyme survit à la recréation du conteneur : après `docker compose up -d --build`, le conteneur reçoit **le même `/app/vendor`** qu'avant. Si `composer.lock` a changé, l'image reconstruite contient les nouveaux paquets, mais le conteneur continue de voir les anciens. Essai : un fichier `MARQUEUR` créé dans `/app/vendor`, puis `docker compose up -d --force-recreate app` : il est toujours là. Avec `-V` (`--renew-anon-volumes`), il a disparu, et `vendor/autoload.php` est de nouveau présent. **Après un changement de dépendances, utilisez donc :**

```bash
docker compose up -d --build -V --wait
```

`-V` ne touche ni aux volumes nommés ni à Redis (qui n'a pas de volume).

`compose.override.yaml`, lu automatiquement avec `compose.yaml`, ajoute deux choses pour le développement :

- **`user: root` pour `app`** : le dossier monté appartient à l'utilisateur de votre machine (ou de l'exécuteur GitHub, uid 1001), pas à `app`. Sans `root`, le conteneur ne pourrait pas y créer `var/` ni `.phpunit.cache`. L'image publiée et le conteneur `-prod` tournent, eux, sans privilège.
- **Le port de Redis** publié sur `127.0.0.1` seulement, choisi par Docker : `docker compose port redis 6379` donne l'adresse.

## Le port inutilisé de `.env`

[.env](../.env) donne `REDIS_URL=redis://127.0.0.1:6390`. **Rien n'écoute sur ce port**, volontairement : sans Docker, Redis est absent, et les caches se comportent comme vides ([fiche 5](formations/05-cache-applicatif.md)) au lieu de viser par hasard le Redis d'un autre projet.

- **Dans le conteneur**, [compose.yaml](../compose.yaml) définit `REDIS_URL: redis://redis:6379` : l'adresse du service `redis` sur le réseau Compose, qui l'emporte sur `.env`.
- **Les délais de Redis ne viennent pas de l'adresse** : `REDIS_URL` ne donne que l'hôte et le port. Le délai de connexion et le délai de lecture (0,1 s chacun) sont posés par le service `app.redis` de [services.yaml](../config/services.yaml), donc ils valent pour les trois adresses ci-dessus. Voir [la fiche 6](formations/06-reponse-degradee.md#redis-muet-pas-seulement-coupé).
- **Avec la Symfony CLI** (`symfony serve` sur votre machine, Redis dans Docker), la CLI lit les conteneurs lancés par Compose et fournit le vrai `REDIS_URL`, avec le port aléatoire du moment : `symfony var:export` l'affiche. Utilisez-la pour lancer les commandes (`symfony console …`, `symfony php bin/phpunit`).
- Le port 6390 est sous la plage des ports que le système attribue au hasard (32768 à 60999 sous Linux, 49152 à 65535 sous macOS, relevées sur ces systèmes), où Docker publie ses ports aléatoires, pour qu'une collision soit très improbable. Si un autre programme l'utilise chez vous, changez-le dans `.env.local`.

## L'image publiée sur GHCR

Le job `publish` de la CI ([ci-cd.md](ci-cd.md#le-job-publish)) envoie l'image sur le registre de GitHub, après un `push` sur `main` dont les deux autres jobs sont verts :

```text
ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv2:dev
ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv2:sha-<7 premiers caractères du commit>
```

L'étiquette `dev` désigne la plus récente, `sha-…` un commit précis. Il n'y a **pas** d'étiquette `latest` : ce mot suggère une image prête à l'emploi, ce qu'elle n'est pas. Ces adresses ne répondent qu'une fois le premier `push` sur `main` réussi, et le paquet passé en public (voir [ci-cd.md](ci-cd.md#le-job-publish)).

## Une image de formation, pas de production

Le [Dockerfile](../Dockerfile) le dit en tête et dans son label `org.opencontainers.image.description`. L'image :

- contient les **dépendances de développement** (PHPUnit, PHPStan…) ;
- contient les fichiers `.env` et `.env.dev`, dont l'`APP_SECRET` de développement, **public** ;
- n'a pas de build en plusieurs étapes, donc pas de cache d'application préchauffé ni de `composer install --no-dev --optimize-autoloader` ;
- n'est pas préparée pour un déploiement : ni proxy, ni TLS, ni réglage de `trusted_proxies`.

`tests/verifier-pannes.sh` la lance quand même avec `APP_ENV=prod`, `APP_DEBUG=0` et le mode worker de FrankenPHP, parce que c'est ce qui change le comportement face aux pannes. Cela prouve ce que fait le code en prod ; cela ne fait pas de l'image une image de production. **Une image de production, en plusieurs étapes, vient au niveau Junior++ Nv5.**

## Ce qui n'entre jamais dans l'image

[.dockerignore](../.dockerignore) exclut `.git`, `.github`, `vendor`, `var`, les caches des outils, et surtout les fichiers de secrets : `.env.local*`, `.env.*.local*` et `**/*.decrypt.private*`. Il exclut aussi, par `**/* [0-9]*`, les **copies numérotées** que crée iCloud (`.env.local 3`, `prod.decrypt.private 3.php`) : un nom qui finit autrement échapperait aux règles précédentes. Ce point a été prouvé avec des fichiers leurres au contenu fictif, copiés dans un dossier de travail : avant la règle, les variantes numérotées entraient dans l'image ; après, il ne reste que `.env`, `.env.dev` et `.env.test`, qui sont dans le dépôt.

## L'hôte est contrôlé

Le site n'écoute que sur votre machine (`127.0.0.1`). Cela ne suffit pas : votre navigateur est aussi sur votre machine, et il ouvre des pages venues d'ailleurs.

Une page piégée, sur `pirate.example`, peut changer l'adresse de son propre nom pour `127.0.0.1`. Le navigateur croit rester sur `pirate.example`, mais il parle maintenant à votre site, et la page peut lire ses réponses. Cette attaque s'appelle le **DNS rebinding**.

La défense est simple. Le navigateur écrit dans l'en-tête `Host` le nom qu'il croit visiter. Le fichier [.env](../.env) donne la liste des noms acceptés, et Symfony répond par une erreur 400 à tous les autres :

```dotenv
SYMFONY_TRUSTED_HOSTS='^localhost$,^127\.0\.0\.1$'
```

Chaque nom est une expression régulière : `^` marque le début, `$` la fin, et `\.` un vrai point. Sans `^` ni `$`, `localhost.pirate.example` serait accepté. [TrustedHostsTest](../tests/TrustedHostsTest.php) l'essaie.

Pour voir la différence, quand le site tourne :

```bash
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: pirate.example' http://127.0.0.1:8080/
```

La seconde commande affiche 400. Pour servir le site sous un autre nom, ajoutez ce nom à la variable.
