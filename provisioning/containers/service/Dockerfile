ARG         PHP_VERSION=8.5.12
# Pinned by digest so a rebuild is the same build. The tag
# php@${PHP_DIGEST} still moves as the image is rebuilt.
ARG        PHP_DIGEST=sha256:eec275cd99580e0a6e103dd343a7c160c86917003f6b9bba2d4c75d82419c683


FROM        php@${PHP_DIGEST} AS builder

COPY        ./_scripts/requirements.sh \
            ./_scripts/install-builder-requirements.sh \
            /scripts/

RUN         /bin/bash -c 'source /scripts/install-builder-requirements.sh'


FROM        php@${PHP_DIGEST}

ARG         OWNER_GID
ARG         OWNER_UID
ARG         PROJECT
# HOST_OS conveys the developer's host OS to install scripts that
# would otherwise misbehave on Docker Desktop for macOS (chown/chmod
# against bind-mounted host paths). Defaults to empty when not passed.
ARG         HOST_OS=

RUN         test -n "${OWNER_GID}" && \
            test -n "${OWNER_UID}" && \
            test -n "${PROJECT}"

ENV         PROJECT_OWNER_GID=${OWNER_GID}
ENV         PROJECT_OWNER_UID=${OWNER_UID}
ENV         HOST_OS=${HOST_OS}

ARG         PROJECT_DIR="${PROJECT:-org.example.api}"

# The socket php-fpm listens on, per service/templates/www.conf.dist. The
# healthcheck below connects to it.
ENV         SERVICE_SOCKET="/var/www/${PROJECT_DIR}/var/run/service.sock"

# The compiled extensions and their .ini files, and nothing else the builder
# needed to produce them.
COPY        --from=builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY        --from=builder /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

COPY        --chown=${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID} \
            ./_scripts \
            /scripts

COPY        --chown=${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID} \
            ./service/templates \
            /templates

RUN         /bin/bash -c 'source /scripts/install-service-requirements.sh'

# Connects to the socket php-fpm serves, which is what "healthy" means here.
# Needs no shell and no process tools, so it survives the move to a base that
# has neither.
HEALTHCHECK CMD ["php", "-r", "exit(@stream_socket_client('unix://' . getenv('SERVICE_SOCKET'), $e, $s, 2) ? 0 : 1);"]

ARG         SERVICE_UID=10001
ARG         SERVICE_GID=101

USER        ${SERVICE_UID}:${SERVICE_GID}

VOLUME      ["/scripts", "/var/www/shared", "/var/www/${PROJECT_DIR}"]

WORKDIR     "/var/www/${PROJECT_DIR}"

# php-fpm's master process reaps its own children and handles SIGTERM, which
# is why the official image runs it as PID 1 too. Exec form, so the run path
# needs no shell: a bash start script whose only job was `php -i` before
# exec'ing php-fpm proved nothing a failing php-fpm would not report itself.
CMD         ["/usr/local/sbin/php-fpm", "--nodaemonize"]
