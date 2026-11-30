# WordPress image with www-data renumbered to the host user's uid/gid, so files WordPress writes
# into bind mounts (ACF JSON, plugins) belong to you and git can update them.
FROM wordpress:7.1.5-php8.5-apache

ARG HOST_UID=1000
ARG HOST_GID=1000

RUN groupmod --non-unique --gid "${HOST_GID}" www-data \
 && usermod --non-unique --uid "${HOST_UID}" --gid "${HOST_GID}" www-data
