#!/usr/bin/env bash
# Usage : bash tests/verifier-pannes.sh
#
# La preuve du niveau : de vraies pannes, en prod, sur le vrai serveur. Les tests PHPUnit n'utilisent ni FrankenPHP,
# ni Redis, ni le noyau de prod ; ici, c'est l'image telle qu'elle est construite.
#
# Il lance l'image du service app (docker compose up -d --build --wait doit avoir tourné) dans un conteneur jetable,
# avec APP_ENV=prod, APP_DEBUG=0 et FrankenPHP en mode worker (un seul worker), sur 127.0.0.1:8081, branché sur le
# Redis du projet et sur fake-sources (tests/fake-sources) à la place des quatre API : aucun appel à internet.
# Dans l'ordre :
#   1. un APP_SECRET de dev ou vide : la prod refuse de démarrer ;
#   2. trois sources, 200 ; seconde visite, aucun nouvel appel reçu ; User-Agent exact de tous les appels ;
#   3. cache vidé, MET Norway en 500 avec « Expires » dans une heure : 200 avec le dernier relevé ; puis MET Norway
#      revient à « ok » : la visite suivante montre un relevé frais (l'erreur n'a pas été gardée) ;
#   4. cache vidé, une source en HTML au lieu de JSON : 200, puis retour à la normale ;
#   5. cache vidé, trois sources en « slow » : 200 en moins de 4 s ; puis retour à « ok » ;
#   6. cache vidé, trois sources en 500 après 1,8 s : 200 en moins de 4 s ;
#   7. Redis qui refuse la connexion, Redis figé (docker compose pause : il accepte la connexion et ne répond plus),
#      puis Redis arrêté : 200 sur /, une recherche et une page de ville, chacune en moins de 5 s, et la durée ;
#      Redis figé ET trois sources muettes (slow, puis 500 après 1,8 s) : durée mesurée, sans borne (voir docs/formations/06-reponse-degradee.md, « Redis muet ») ;
#   8. Redis relancé : la limite est de nouveau active (429 à la 31e requête).
#
# Chaque contrôle est affiché. Le premier écart arrête le script (code 1) avec la valeur attendue et la valeur reçue.
# Il supprime à la fin, même après un échec, ce qu'il a créé : les conteneurs de prod, fake-sources, et il relance
# Redis s'il l'a arrêté ou figé. Les caches du projet (Redis) sont vidés : le script les remplit de ses propres relevés.
# Compatible bash 3.2 (macOS) et Ubuntu 24.04. Demande curl 7.71 ou plus, jq et awk.
set -u

port="${PORT_PROD:-8081}"
site="http://127.0.0.1:$port"
agent='symfony-junior-plus-plus-nv2/1.0 (+https://github.com/baptistedev-fullstack/symfony-junior-plus-plus-nv2)'
paris=2988507

# docker compose lit le compose.yaml du projet, d'où que le script soit lancé.
cd "$(dirname "$0")/.." || exit 1

dossier="$(mktemp -d)" || { echo "ÉCHEC : mktemp a échoué." >&2; exit 1; }
conteneurs=()
redis_arrete=''
redis_fige=''
fake=''

dc() {
  docker compose -f compose.yaml -f compose.override.yaml -f tests/fake-sources/compose.yaml "$@"
}

echec() {
  echo "ÉCHEC : $1" >&2
  shift
  for ligne in "$@"; do
    echo "  $ligne" >&2
  done
  exit 1
}

verifier() {
  [ "$3" = "$2" ] || echec "$1" "attendu : $2" "reçu    : $3"
  echo "OK : $1 -> $2"
}

# Le code de sortie reste celui du script, sauf si le nettoyage échoue après un succès.
nettoyer() {
  code=$?
  trap '' INT TERM HUP
  trap - EXIT
  for c in ${conteneurs[@]+"${conteneurs[@]}"}; do
    # Déjà supprimé par le script lui-même (étape 1, étape 7a) : rien à faire.
    docker inspect "$c" > /dev/null 2>&1 || continue
    [ "$code" -eq 0 ] || { echo "--- journaux de $c" >&2; docker logs --tail 20 "$c" >&2 2>&1; }
    docker rm -f -v "$c" > /dev/null 2>&1 || { echo "ÉCHEC : le conteneur $c n'a pas pu être supprimé." >&2; [ "$code" -ne 0 ] || code=1; }
  done
  if [ -n "$redis_fige" ]; then
    dc unpause redis > /dev/null 2>&1 || { echo "ÉCHEC : Redis n'a pas pu être dégelé." >&2; [ "$code" -ne 0 ] || code=1; }
  fi
  if [ -n "$redis_arrete" ]; then
    dc start redis > /dev/null 2>&1 || { echo "ÉCHEC : Redis n'a pas pu être relancé." >&2; [ "$code" -ne 0 ] || code=1; }
  fi
  if [ -n "$fake" ]; then
    dc rm -sf -v fake-sources > /dev/null 2>&1 || { echo "ÉCHEC : fake-sources n'a pas pu être supprimé." >&2; [ "$code" -ne 0 ] || code=1; }
  fi
  rm -rf "$dossier"
  exit "$code"
}
trap nettoyer EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
trap 'exit 129' HUP

aleatoire() {
  od -An -N16 -tx1 /dev/urandom | tr -d ' \n'
}

# Un nombre de secondes est-il inférieur à une borne ? (awk : bash 3.2 ne calcule pas en décimal.)
moins_de() {
  awk -v a="$1" -v b="$2" 'BEGIN { exit !(a < b) }'
}

echo "== Préparation =="
app="$(dc ps -q app)"
[ -n "$app" ] || echec "le service app ne tourne pas : lancez d'abord docker compose up -d --build --wait."
image="$(docker inspect --format '{{.Config.Image}}' "$app")" || echec "l'image du service app est introuvable."
reseau="$(docker inspect --format '{{range $nom, $r := .NetworkSettings.Networks}}{{$nom}} {{end}}' "$app" | cut -d ' ' -f 1)"
projet="$(docker inspect --format '{{index .Config.Labels "com.docker.compose.project"}}' "$app")"
# Le conteneur de l'étape 7a publie le port suivant.
for port_occupe in "$port" "$((port + 1))"; do
  if (exec 3<> "/dev/tcp/127.0.0.1/$port_occupe") 2> /dev/null; then
    echec "le port $port_occupe est déjà pris : relancez avec PORT_PROD=<autre port> (le script utilise aussi le port suivant)."
  fi
done

dc up -d --wait fake-sources > /dev/null || echec "fake-sources n'a pas démarré."
fake=1
adresse="$(dc port fake-sources 8000)"
fake_url="http://${adresse/0.0.0.0/127.0.0.1}"
# Chaque source a son processus, qui ne traite qu'une requête à la fois : après un « slow » (5 s), il faut attendre.
attendre_slow() {
  echo "    (attente de 6 s : le « slow » dort encore côté fake-sources)"
  sleep 6
}
curl --silent --show-error --fail --max-time 5 -X POST "$fake_url/_reset" > /dev/null || echec "fake-sources ne répond pas ($fake_url)."
# Les caches du projet viennent peut-être d'un autre lancement : « aucun nouvel appel à la seconde visite » ne prouve rien
# si la première visite a été servie par le cache.
dc exec -T redis redis-cli FLUSHALL > /dev/null || echec "Redis n'a pas pu être vidé."

# Lance un conteneur de prod : lancer <nom> <port publié ou vide> <REDIS_URL> [variables…]
lancer() {
  nom="$1"; publie="$2"; redis="$3"; shift 3
  docker rm -f -v "$nom" > /dev/null 2>&1
  # Le nom est noté avant « docker run » : si le port est pris, Docker a déjà créé le conteneur, et le nettoyage doit le connaître.
  conteneurs+=("$nom")
  options=()
  [ -z "$publie" ] || options+=(--publish "127.0.0.1:$publie:80")
  docker run --detach --name "$nom" --network "$reseau" ${options[@]+"${options[@]}"} \
    --env APP_ENV=prod --env APP_DEBUG=0 --env "APP_SECRET=$(aleatoire)" --env "REDIS_URL=$redis" \
    --env GEOCODING_BASE_URI=http://fake-sources:8001 --env OPEN_METEO_BASE_URI=http://fake-sources:8002 \
    --env METNO_BASE_URI=http://fake-sources:8003 --env WTTR_BASE_URI=http://fake-sources:8004 \
    --env 'FRANKENPHP_CONFIG=worker ./public/index.php 1' \
    "$@" "$image" > /dev/null || echec "le conteneur $nom n'a pas démarré."
}

attendre() {
  curl --silent --retry 20 --retry-delay 2 --retry-all-errors --max-time 10 -o /dev/null "$1/" \
    || echec "$1 ne répond pas."
}

echo "== 1. Le secret de prod =="
secret_dev="$(sed -n 's/^APP_SECRET=//p' .env.dev | head -n 1)"
[ -n "$secret_dev" ] || echec "APP_SECRET est absent de .env.dev."
for cas in "valeur de développement:$secret_dev" "vide:"; do
  libelle="${cas%%:*}"
  valeur="${cas#*:}"
  refus="$projet-refus"
  docker rm -f -v "$refus" > /dev/null 2>&1
  conteneurs+=("$refus")
  docker run --detach --name "$refus" --network "$reseau" --env APP_ENV=prod --env "APP_SECRET=$valeur" "$image" > /dev/null \
    || echec "le conteneur du refus n'a pas été lancé."
  for _ in $(seq 1 30); do
    [ "$(docker inspect --format '{{.State.Running}}' "$refus")" = false ] && break
    sleep 1
  done
  etat="$(docker inspect --format '{{.State.Running}} {{.State.ExitCode}}' "$refus")"
  journal="$(docker logs "$refus" 2>&1)"
  docker rm -f -v "$refus" > /dev/null
  verifier "prod avec un APP_SECRET $libelle : arrêt en erreur" "false 1" "$etat"
  case "$journal" in
    *'démarrage en prod refusé'*) echo "OK : prod avec un APP_SECRET $libelle : message de refus" ;;
    *) echec "prod avec un APP_SECRET $libelle : message de refus" "attendu : démarrage en prod refusé" "reçu    : $journal" ;;
  esac
done

nom="$projet-prod"
lancer "$nom" "$port" 'redis://redis:6379'
attendre "$site"
verifier "utilisateur du serveur, sans privilège" "app" "$(docker exec "$nom" id -un)"
verifier "environnement du serveur" "prod 0" "$(docker exec "$nom" sh -c 'echo "$APP_ENV $APP_DEBUG"')"

# visite <chemin> [adresse de base] -> statut dans $statut, durée en secondes dans $duree, corps dans $dossier/corps.
visite() {
  retour="$(curl --silent --show-error --max-time 30 -D "$dossier/entetes" -o "$dossier/corps" -w '%{http_code} %{time_total}' "${2:-$site}$1")" \
    || echec "curl a échoué (code $?) pour : GET $1"
  statut="${retour% *}"
  duree="${retour#* }"
}

mode() {
  curl --silent --show-error --fail --max-time 5 -X POST "$fake_url/_mode/$1/$2" > /dev/null || echec "mode $1/$2 refusé par fake-sources."
}

tout_en() {
  for source in open-meteo met-norway wttr; do
    mode "$source" "$1"
  done
}

# Nombre de requêtes reçues par fake-sources : appels [source].
appels() {
  curl --silent --show-error --fail --max-time 5 "$fake_url/_log" | jq --arg s "${1:-}" '[.[] | select($s == "" or .source == $s)] | length'
}

vider_cache() {
  docker exec "$nom" php bin/console cache:pool:clear weather.http --no-interaction > /dev/null || echec "weather.http n'a pas pu être vidé."
}

nombre() {
  grep -o -- "$1" "$dossier/corps" | wc -l | tr -d ' '
}

page_ville() {
  visite "/ville/$paris"
}

echo "== 2. Trois sources, puis la seconde visite =="
visite "/?ville=paris"
verifier "recherche « paris » : statut" 200 "$statut"
verifier "recherche « paris » : lien vers la ville" 1 "$(nombre "/ville/$paris")"
verifier "recherche d'une ville inconnue : statut" 200 "$(visite '/?ville=zzzz'; echo "$statut")"
page_ville
verifier "page de ville : statut" 200 "$statut"
verifier "page de ville : trois relevés frais" 3 "$(nombre 'Relevé de')"
verifier "page de ville : aucune source injoignable" 0 "$(nombre 'Source injoignable')"
avant="$(appels)"
page_ville
verifier "seconde visite : statut" 200 "$statut"
verifier "seconde visite : aucun nouvel appel reçu par fake-sources" "$avant" "$(appels)"
for source in geocoding open-meteo met-norway wttr; do
  [ "$(appels "$source")" -ge 1 ] || echec "fake-sources n'a reçu aucun appel de la source $source."
done
verifier "User-Agent exact de tous les appels" "[\"$agent\"]" \
  "$(curl --silent --fail --max-time 5 "$fake_url/_log" | jq -c '[.[].user_agent] | unique')"

echo "== 3. MET Norway en 500 avec « Expires » dans une heure =="
mode met-norway 500
en_tetes="$(curl --silent --max-time 5 -D - -o /dev/null "$fake_url/weatherapi/locationforecast/2.0/compact?lat=48.85&lon=2.35" | tr -d '\r')"
case "$en_tetes" in
  *'HTTP/1.1 500'*) ;;
  *) echec "MET Norway devait répondre 500" "reçu : $en_tetes" ;;
esac
case "$en_tetes" in
  *'Expires:'*) echo "OK : la 500 de MET Norway porte un en-tête Expires" ;;
  *) echec "la 500 de MET Norway devait porter un en-tête Expires" "reçu : $en_tetes" ;;
esac
vider_cache
avant="$(appels met-norway)"
page_ville
verifier "MET Norway en 500 : statut" 200 "$statut"
verifier "MET Norway en 500 : dernier relevé affiché" 1 "$(nombre 'Source injoignable, dernier relevé de')"
verifier "MET Norway en 500 : les deux autres sources fraîches" 2 "$(nombre 'Relevé de')"
[ "$(appels met-norway)" -gt "$avant" ] || echec "MET Norway en 500 : fake-sources n'a reçu aucun nouvel appel."
echo "OK : MET Norway en 500 : durée de la page : ${duree} s"
mode met-norway ok
avant="$(appels met-norway)"
page_ville
verifier "MET Norway revenu à ok, cache non vidé : statut" 200 "$statut"
verifier "MET Norway revenu à ok : trois relevés frais" 3 "$(nombre 'Relevé de')"
verifier "MET Norway revenu à ok : aucune source injoignable" 0 "$(nombre 'Source injoignable')"
[ "$(appels met-norway)" -gt "$avant" ] || echec "MET Norway revenu à ok : l'erreur a été gardée en cache, aucun nouvel appel."
echo "OK : MET Norway revenu à ok : un nouvel appel reçu, relevé frais"

echo "== 4. Une source qui répond une page HTML =="
vider_cache
mode wttr garbage
page_ville
verifier "wttr.in en HTML : statut" 200 "$statut"
verifier "wttr.in en HTML : dernier relevé affiché" 1 "$(nombre 'Source injoignable, dernier relevé de')"
mode wttr ok
avant="$(appels wttr)"
page_ville
verifier "wttr.in revenu à ok : trois relevés frais" 3 "$(nombre 'Relevé de')"
[ "$(appels wttr)" -gt "$avant" ] || echec "wttr.in revenu à ok : la page HTML a été gardée en cache."

echo "== 5. Trois sources muettes (slow) =="
vider_cache
tout_en slow
page_ville
verifier "trois sources en slow : statut" 200 "$statut"
moins_de "$duree" 4 || echec "trois sources en slow : la page doit répondre en moins de 4 s" "durée : $duree s"
echo "OK : trois sources en slow : $duree s (moins de 4 s)"
verifier "trois sources en slow : dernier relevé de chaque source" 3 "$(nombre 'Source injoignable, dernier relevé de')"
attendre_slow
tout_en ok
page_ville
verifier "retour à ok : trois relevés frais" 3 "$(nombre 'Relevé de')"
verifier "retour à ok : aucune source injoignable" 0 "$(nombre 'Source injoignable')"

echo "== 6. Trois sources en 500 après 1,8 s =="
vider_cache
tout_en slow500
page_ville
verifier "500 après 1,8 s sur les trois sources : statut" 200 "$statut"
moins_de "$duree" 4 || echec "500 après 1,8 s : la page doit répondre en moins de 4 s" "durée : $duree s"
echo "OK : 500 après 1,8 s sur les trois sources : $duree s (moins de 4 s)"
verifier "500 après 1,8 s : dernier relevé de chaque source" 3 "$(nombre 'Source injoignable, dernier relevé de')"
tout_en ok
vider_cache
page_ville
verifier "retour à ok : trois relevés frais" 3 "$(nombre 'Relevé de')"

# Les trois pages de l'étape Redis : /, une recherche, une page de ville.
trois_pages() {
  site_essai="${1:-$site}"
  for chemin in "/" "/?ville=paris" "/ville/$paris"; do
    visite "$chemin" "$site_essai"
    verifier "$2 : GET $chemin" 200 "$statut"
    echo "    durée : $duree s"
    # Redis coupé, il n'y a pas de cache : la page de ville montre trois relevés frais, pas seulement un statut 200.
    [ "$chemin" != "/ville/$paris" ] || verifier "$2 : page de ville : trois relevés frais" 3 "$(nombre 'Relevé de')"
    moins_de "$duree" 5 || echec "$2 : GET $chemin a pris $duree s (plus de 5 s)" \
      "les délais de connexion et de lecture de Redis (service app.redis, config/services.yaml) manquent ou sont trop longs"
  done
}

echo "== 7a. Redis refuse la connexion (le nom se résout, rien n'écoute) =="
refuse="$projet-redis-refuse"
lancer "$refuse" "$((port + 1))" 'redis://fake-sources:6379'
attendre "http://127.0.0.1:$((port + 1))"
trois_pages "http://127.0.0.1:$((port + 1))" "Redis qui refuse la connexion"
docker rm -f -v "$refuse" > /dev/null

echo "== 7b. Redis figé (docker compose pause : connexion acceptée, aucune réponse) =="
dc pause redis > /dev/null || echec "Redis n'a pas pu être figé."
redis_fige=1
trois_pages "$site" "Redis figé"
echo "-- Redis figé ET trois sources muettes : durée mesurée, sans borne"
tout_en slow500
page_ville
verifier "Redis figé et trois sources en 500 après 1,8 s : statut" 200 "$statut"
echo "OK : Redis figé et trois sources en 500 après 1,8 s : $duree s (mesure, sans borne : voir docs/formations/06-reponse-degradee.md)"
tout_en slow
page_ville
verifier "Redis figé et trois sources en slow : statut" 200 "$statut"
echo "OK : Redis figé et trois sources en slow : $duree s (mesure, sans borne : voir docs/formations/06-reponse-degradee.md)"
tout_en ok
dc unpause redis > /dev/null || echec "Redis n'a pas pu être dégelé."
redis_fige=''
attendre_slow
visite "/ville/$paris"
verifier "Redis dégelé : page de ville" 200 "$statut"
moins_de "$duree" 2 || echec "Redis dégelé : la page de ville doit répondre en moins de 2 s" "durée : $duree s"
verifier "Redis dégelé : trois relevés frais" 3 "$(nombre 'Relevé de')"

echo "== 7c. Redis arrêté (le nom DNS n'existe plus) =="
dc stop redis > /dev/null || echec "Redis n'a pas pu être arrêté."
redis_arrete=1
trois_pages "$site" "Redis arrêté"

echo "== 8. Redis relancé : la limite revient =="
dc start redis > /dev/null || echec "Redis n'a pas pu être relancé."
for _ in $(seq 1 30); do
  [ "$(docker inspect --format '{{.State.Health.Status}}' "$(dc ps -q redis)")" = healthy ] && break
  sleep 1
done
redis_arrete=''
verifier "Redis relancé : santé" healthy "$(docker inspect --format '{{.State.Health.Status}}' "$(dc ps -q redis)")"
# Le quota de la minute en cours (les recherches de l'étape 2 et de l'étape 7) ne compte pas : repartir de zéro.
dc exec -T redis redis-cli FLUSHALL > /dev/null || echec "Redis n'a pas pu être vidé."
codes=''
for i in $(seq 1 31); do
  visite "/ville/$paris"
  codes="$codes $statut"
done
verifier "30 requêtes à 200, la 31e à 429" "$(printf '200 %.0s' $(seq 1 30))429" "${codes# }"
verifier "429 : en-tête Retry-After présent" 1 "$(grep -ic '^retry-after:' "$dossier/entetes")"

echo "OK : les pannes de sources et de Redis sont tolérées en prod."
