ARG     PHP_VERSION=8.5.12
# Pinned by digest so a rebuild is the same build. The tag
# php@${PHP_DIGEST} still moves as the image is rebuilt.
ARG    PHP_DIGEST=sha256:050713ce008e2360ea9dc96e1f9a075690132388d917fc3552806f7a7be6f2a0


FROM    php@${PHP_DIGEST} AS builder

# This image is where the deploy runs composer and where a developer opens a
# shell, so its builder also produces xdebug. The service image's builder does
# not, which is why this is a build argument rather than a default.
ARG     BUILD_XDEBUG=1
ENV     BUILD_XDEBUG=${BUILD_XDEBUG}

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

COPY    --chown=${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID} \
        ./_scripts \
        /scripts

COPY    --chown=${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID} \
        ./service/templates \
        /templates

COPY    --from=composer:2.9 /usr/bin/composer /usr/bin/composer

RUN     /bin/bash -c 'source /scripts/install-app-image-requirements.sh'

USER    ${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}

VOLUME  ["/scripts", "/var/www/shared", "/var/www/${PROJECT_DIR}"]

WORKDIR "/var/www/${PROJECT_DIR}"

CMD     ["tail", "-F", "/dev/null"]
