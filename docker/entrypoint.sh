#!/bin/sh
# Entrée du conteneur : contrôle le secret de prod, puis passe la main à l'entrée d'origine de l'image FrankenPHP.
#
# En prod, APP_SECRET doit venir de l'environnement, jamais de la valeur de dev du dépôt : sinon, refus de démarrer
# (docker/verifier-secrets-prod.php).
set -eu

cd /app

php docker/verifier-secrets-prod.php

exec docker-php-entrypoint "$@"
