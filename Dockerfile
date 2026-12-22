# ATTENTION : image de formation (dev), pas une image de production.
# Elle contient les dépendances de développement et les valeurs de .env et de .env.dev (dont l'APP_SECRET de
# développement, public). compose.yaml la lance en dev. tests/verifier-pannes.sh lance la même image en prod
# (APP_ENV=prod, APP_DEBUG=0, mode worker de FrankenPHP) pour essayer de vraies pannes de sources et de Redis.
# L'image de production multi-étapes vient à un niveau suivant.
#
# En prod, docker/entrypoint.sh refuse de démarrer si APP_SECRET manque ou vaut la valeur de dev du dépôt.
# Base épinglée par digest (l'index multi-architecture) : une étiquette peut être repoussée, et l'image publiée par
# le job publish serait alors construite sur une autre base que celle des contrôles. L'étiquette correspondante :
# dunglas/frankenphp:1.13.5-php8.5.12-trixie
FROM dunglas/frankenphp@sha256:7e73a27eb7712a5b4073b92f8f0dec91e9400138604b76cc791589faaa6a639c

LABEL org.opencontainers.image.description="Image de formation (dev), pas une image de production" \
      org.opencontainers.image.licenses="MIT"

# intl : formats et dates en français. zip : installation des paquets par Composer. pcov : mesure de la couverture.
RUN install-php-extensions @composer intl zip pcov

# Un utilisateur sans privilège, selon la documentation de FrankenPHP (« Running as a Non-Root User ») : le droit
# d'écouter sur le port 80 donné au binaire, l'écriture dans les dossiers de Caddy et dans /app (COPY --chown ne
# change pas le propriétaire du dossier lui-même).
ARG USER=app
RUN useradd --create-home "$USER" \
    && setcap CAP_NET_BIND_SERVICE=+eip /usr/local/bin/frankenphp \
    && chown -R "$USER:$USER" /config/caddy /data/caddy \
    && install -d -o "$USER" -g "$USER" /app

# HTTP simple sur le port 80, pour n'importe quel nom de domaine : l'image est jointe directement, sans proxy.
ENV SERVER_NAME=:80

WORKDIR /app

COPY --chown=$USER:$USER . /app

USER $USER

RUN composer install --no-interaction --prefer-dist

# Avant le serveur : le secret de prod contrôlé, puis l'entrée d'origine de l'image.
ENTRYPOINT ["/app/docker/entrypoint.sh"]
CMD ["--config", "/etc/frankenphp/Caddyfile", "--adapter", "caddyfile"]
