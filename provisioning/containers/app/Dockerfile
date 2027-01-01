ARG     PHP_VERSION=8.6.1
# Pinned by digest so a rebuild is the same build. The tag
# php@${PHP_DIGEST} still moves as the image is rebuilt.
ARG    PHP_DIGEST=sha256:3afec3b5a1050347a82a9eeaafe48c707a1e877c4413f6d2867120e58b209df8


FROM    php@${PHP_DIGEST} AS builder

# A debugger is for a developer's shell only: BUILD_XDEBUG=1 make build
ARG     BUILD_XDEBUG=0
ENV     BUILD_XDEBUG=${BUILD_XDEBUG}

ENV     BUILD_GD=1

ARG     PHP_BUILD_JOBS=2
ENV     PHP_BUILD_JOBS=${PHP_BUILD_JOBS}

COPY    ./_scripts/requirements.sh \
        ./_scripts/install-builder-requirements.sh \
        /scripts/

RUN     /bin/bash -c 'source /scripts/install-builder-requirements.sh'


FROM    php@${PHP_DIGEST}

ARG     OWNER_GID
ARG     OWNER_UID
ARG     PROJECT
# HOST_OS conveys the developer's host OS to install scripts that
# would otherwise misbehave on Docker Desktop for macOS (chown/chmod
# against bind-mounted host paths). Defaults to empty when not passed.
ARG     HOST_OS=

RUN     test -n "${OWNER_GID}" && \
        test -n "${OWNER_UID}" && \
        test -n "${PROJECT}"

ENV     PROJECT_OWNER_GID=${OWNER_GID}
ENV     PROJECT_OWNER_UID=${OWNER_UID}
ENV     HOST_OS=${HOST_OS}

ARG     PROJECT_DIR="${PROJECT:-org.example.api}"

COPY    --from=builder /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY    --from=builder /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/

# Only what the next step runs, so an edit to the other scripts reuses it.
COPY    --chown=${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID} \
        ./_scripts/requirements.sh \
        ./_scripts/install-app-image-requirements.sh \
        /scripts/

COPY    --from=composer:2.9@sha256:b09bccd91a78fe8a9ab4b33d707b862e8fe54fec17782e32683ad2a69c46867d /usr/bin/composer /usr/bin/composer

RUN     /bin/bash -c 'source /scripts/install-app-image-requirements.sh'

COPY    --chown=${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID} \
        ./_scripts \
        /scripts

COPY    --chown=${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID} \
        ./service/templates \
        /templates

USER    ${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}

VOLUME  ["/scripts", "/var/www/shared", "/var/www/${PROJECT_DIR}"]

WORKDIR "/var/www/${PROJECT_DIR}"

CMD     ["tail", "-F", "/dev/null"]
