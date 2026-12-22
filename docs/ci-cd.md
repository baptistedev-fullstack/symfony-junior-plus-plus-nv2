# CI/CD

## L'essentiel

La **CI** (intégration continue) lance les contrôles du projet sur les serveurs de GitHub à chaque `push` sur `main` et à chaque *pull request*. Le **CD** (livraison continue) envoie l'image Docker sur le registre de GitHub quand les contrôles passent. Tout est dans un seul fichier : [.github/workflows/ci.yml](../.github/workflows/ci.yml).

| Job | Quand | Ce qu'il prouve |
|---|---|---|
| `quality` | Toujours | Le code est bien écrit, bien typé, testé à plus de 90 %, sans dépendance connue pour être vulnérable |
| `docker` | Toujours | L'image se construit, les tests passent dedans, et l'application survit à de vraies pannes en prod |
| `publish` | Seulement après un `push` sur `main`, si les deux autres sont verts | L'image est envoyée sur GHCR |

Les termes (workflow, job, étape, runner) sont expliqués dans [le document de Junior-Nv5](https://github.com/baptistedev-fullstack/symfony-junior-nv5/blob/main/docs/ci-cd.md).

**Aucune étape n'appelle les vraies API météo** : les tests refusent le réseau ([fiche 8](formations/08-tester-sans-internet.md)), et l'essai des pannes vise [tests/fake-sources](../tests/fake-sources/).

## Ce qui est commun aux jobs

- `permissions: contents: read` : par défaut, le jeton du workflow ne peut que lire le dépôt. Seul `publish` demande davantage.
- `defaults.run.shell: bash` : GitHub lance alors `bash -eo pipefail`. Sans cela, une commande qui échoue au milieu d'un tube (`a | b`) ne ferait pas échouer l'étape.
- **Les actions sont épinglées par le SHA de leur commit**, avec la version en commentaire (`actions/checkout` 7.0.1, `shivammathur/setup-php` 2.40.0, `actions/cache` 6.1.0). Une étiquette de version peut être déplacée ; un SHA, non. `persist-credentials: false` empêche `checkout` de laisser le jeton dans la configuration de Git.
- `timeout-minutes` : 15 pour `quality`, 20 pour `docker` et `publish`. Une étape qui se bloque ne consomme pas des heures.

## Le job `quality`

Les étapes, dans l'ordre :

| Étape | Commande | Ce qu'elle attrape |
|---|---|---|
| Valider `composer.json` | `composer validate --strict` | Un fichier incohérent |
| Installer | `composer install --no-interaction --prefer-dist` | |
| Linter les YAML | `php bin/console lint:yaml config` | Une erreur de syntaxe |
| Linter le conteneur | `php bin/console lint:container` | Un service dont un argument a un mauvais type |
| Style | `vendor/bin/php-cs-fixer fix --dry-run --diff` | Un fichier mal formaté, sans le modifier |
| Chauffer le cache de test | `APP_ENV=test php bin/console cache:warmup` | (PHPStan lit le conteneur de test, qui doit exister) |
| PHPStan | `vendor/bin/phpstan analyse --no-progress --memory-limit=512M` | Une erreur de type. La limite de mémoire par défaut, 128 Mo, est dépassée |
| Tests | `php bin/phpunit --coverage-clover var/coverage/clover.xml` | Une régression |
| Seuil de couverture | `php tests/verifier-couverture.php var/coverage/clover.xml 90` | Moins de 90 % des lignes de `src/` couvertes |
| Audit | `composer audit` | Une dépendance avec une faille connue |

`pcov` mesure la couverture (plus vite que Xdebug). PHPUnit 13 n'a pas d'option de seuil, d'où le petit script [verifier-couverture.php](../tests/verifier-couverture.php) : il lit le fichier Clover et échoue sous le seuil, ou si le fichier est vide (une mesure vide ne doit jamais passer). Mesure au moment de l'écriture de ce guide : 310 lignes couvertes sur 316, soit 98,10 %.

Le cache de Composer est conservé d'un lancement à l'autre (`actions/cache`), avec le hachage de `composer.lock` pour clé.

## Le job `docker`

```text
docker compose up -d --build --wait
docker compose exec -T app php bin/phpunit
bash tests/verifier-pannes.sh
```

1. Construire l'image et démarrer Redis et l'application, en attendant que Redis soit prêt.
2. **Lancer tous les tests dans le conteneur.** C'est le seul endroit où les tests de durée ([fiche 3](formations/03-delais-et-nouvelles-tentatives.md)) tournent exactement comme chez vous : leurs petits serveurs `127.0.0.1` vivent dans le conteneur.
3. **Essayer de vraies pannes.** [tests/verifier-pannes.sh](../tests/verifier-pannes.sh) lance la même image en production (`APP_ENV=prod`, `APP_DEBUG=0`, mode worker, port 8081) contre `fake-sources` et le Redis du projet, et vérifie dans l'ordre :
   1. un `APP_SECRET` de développement ou vide : la production refuse de démarrer ;
   2. trois sources à 200, puis une seconde visite sans nouvel appel, avec le `User-Agent` exact ;
   3. MET Norway en 500 avec un `Expires` dans une heure : la page répond 200 avec le dernier relevé, puis, quand la source revient, un relevé frais (l'erreur n'a pas été gardée) ;
   4. une source qui renvoie du HTML au lieu du JSON ;
   5. trois sources muettes : une page en moins de 4 secondes ;
   6. trois sources en 500 après 1,8 seconde : moins de 4 secondes ;
   7. Redis qui refuse la connexion, Redis figé (`docker compose pause`), puis Redis arrêté : 200 partout, chaque page en moins de 5 s, et la durée ; Redis figé avec des sources muettes : durée mesurée, sans borne ;
   8. Redis relancé : la 31e requête reçoit une 429.
4. En cas d'échec, afficher les journaux (`docker compose logs`).
5. **Toujours** arrêter les conteneurs, avec `down -v` sur les trois fichiers Compose (dont celui de `fake-sources`).

Chaque contrôle s'affiche, et le premier écart arrête le script avec la valeur attendue et la valeur reçue. Pour le lancer chez vous : Docker démarré, `curl` (7.71 ou plus), `jq` et `awk` installés, puis `bash tests/verifier-pannes.sh`. Il supprime à la fin ce qu'il a créé, et relance Redis s'il l'a arrêté ; il vide les caches de Redis, qu'il remplit de ses propres relevés.

## Le job `publish`

```yaml
publish:
  if: github.event_name == 'push' && github.ref == 'refs/heads/main'
  needs: [quality, docker]
  concurrency:
    group: publish
    cancel-in-progress: false
  permissions:
    contents: read
    packages: write
```

- **`if` et `needs`** : seulement après un `push` sur `main`, et seulement si `quality` et `docker` ont réussi. Une *pull request* ne publie jamais rien.
- **`packages: write`** : le seul endroit du fichier qui écrit. Il permet d'envoyer l'image sur GHCR avec le `GITHUB_TOKEN` du dépôt : pas de mot de passe à stocker.
- **`concurrency`** : un seul envoi à la fois. Sans cela, deux `push` rapprochés pourraient finir dans le désordre et laisser l'étiquette `dev` sur le plus ancien. Un envoi en cours n'est pas interrompu (`cancel-in-progress: false`) ; le plus récent attend, et un envoi plus ancien encore en attente est abandonné.
- **Les étiquettes** : `sha-<7 premiers caractères du commit>` et `dev`, **jamais `latest`** : c'est une image de formation, pas de production ([docker.md](docker.md#une-image-de-formation-pas-de-production)).
- **Les labels** `org.opencontainers.image.*` : `source` relie le paquet GHCR au dépôt ; `revision`, `title`, `url`, `vendor` et `version` remplacent ceux que l'image FrankenPHP aurait hérités.
- Les étapes : se connecter à GHCR (le jeton passe par l'entrée standard, pas sur la ligne de commande), construire, envoyer les deux étiquettes, se déconnecter (même après un échec).

### Récupérer l'image

Une fois le dépôt publié et un premier `push` sur `main` réussi :

```bash
docker pull ghcr.io/baptistedev-fullstack/symfony-junior-plus-plus-nv2:dev
```

Cette commande ne marche qu'après ce premier `push` réussi. Le paquet GHCR est privé à sa création ; il faut le passer en public dans les réglages du paquet pour que `docker pull` marche sans connexion.

### La limite : une image reconstruite, pas celle qui a été testée

`publish` **reconstruit** l'image avec `docker build`, au lieu d'envoyer celle que le job `docker` vient de tester. Les deux sont construites à partir du même commit et de la même base (épinglée par digest), mais elles ne sont pas **la même image, octet pour octet** : `composer install` suit `composer.lock`, donc les paquets PHP sont les mêmes ; mais `install-php-extensions` installe, au moment de la construction, la version alors disponible de Composer et des extensions PHP (`intl`, `zip`, `pcov`), et l'horodatage des couches diffère.

Envoyer l'image testée demanderait de la transmettre entre les jobs (un artefact) ou de l'envoyer d'abord sous une étiquette de test. Le projet ne le fait pas : c'est un choix de simplicité pour un niveau de formation, et une **limite connue**. Ce qui la rend supportable : `composer.lock` fixe les paquets PHP, et la base est épinglée par digest.

## Lire un échec

- Le nom de l'étape rouge dit quel contrôle a échoué ; ouvrez-la. Les étapes de `quality` se rejouent chez vous avec la même commande.
- `PHPStan` échoue en CI mais pas chez vous : avez-vous lancé `APP_ENV=test php bin/console cache:warmup` avant ? PHPStan lit le conteneur de test.
- Le job `docker` échoue sur un test de durée : la machine de GitHub est plus lente que la vôtre. Les marges des tests ([fiche 3](formations/03-delais-et-nouvelles-tentatives.md)) sont larges, mais pas infinies ; relancez le job avant de chercher un bug.
- `verifier-pannes.sh` échoue : lisez sa dernière ligne `ÉCHEC : …`, avec « attendu » et « reçu » ; puis `docker compose logs`, affiché par l'étape suivante.
- `composer audit` échoue : une dépendance a une faille connue. Mettez-la à jour (`composer update <paquet>`), sans contourner le contrôle.
