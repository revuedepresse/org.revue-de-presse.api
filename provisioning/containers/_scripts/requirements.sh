#!/usr/bin/env bash
# Building the images only: any edit here recompiles the PHP extensions.
# What a deployment runs is in deploy-requirements.sh.
set -Eeuo pipefail

trap "exit 1" TERM
export install_requirements_pid=$$

function add_system_user_group() {
    if [ $(cat /etc/group | grep "${PROJECT_OWNER_GID}" -c) -eq 0 ]; then
        groupadd \
            --gid "${PROJECT_OWNER_GID}" \
            service
    fi

    if [ $(cat /etc/passwd | grep "${PROJECT_OWNER_UID}" -c) -eq 0 ]; then
        useradd \
            --shell /usr/sbin/nologin \
            --uid ${PROJECT_OWNER_UID} \
            --gid ${PROJECT_OWNER_GID} \
            --no-user-group \
            --no-create-home \
            service
    fi
}

function apt_install() {
    local logfile="/tmp/apt_install_${1}.log"
    shift

    if ! (
      apt-get update --quiet
      apt-get install --assume-yes --quiet --no-install-recommends "$@"
    ) > "${logfile}" 2>&1; then
        printf '%s%s' '❌ Failed to install required system packages — apt log:' $'\n' 1>&2
        cat "${logfile}" 1>&2
        kill -s TERM "${install_requirements_pid}"
        return 1
    fi

    rm -rf /var/lib/apt/lists/*
    printf '%s%s' '✅ Installed system packages successfully.' $'\n' 1>&2
}

# Builder stage only. Nothing installed here reaches a shipped image.
function install_build_toolchain() {
    apt_install toolchain \
        build-essential \
        ca-certificates \
        gcc \
        libicu-dev \
        libjpeg62-turbo-dev \
        libonig-dev \
        libpng-dev \
        libpq-dev \
        libsodium-dev \
        libwebp-dev \
        unzip \
        wget
}

function install_service_runtime_packages() {
    apt_install service \
        ca-certificates \
        libicu72 \
        libonig5 \
        libpq5 \
        libsodium23
}

# The app container runs composer install at deploy time, so it keeps the
# toolbox that needs: composer itself, git for git-sourced requirements, and
# unzip for the rest.
function install_app_packages() {
    apt_install app \
        ca-certificates \
        git \
        libicu72 \
        libjpeg62-turbo \
        libonig5 \
        libpng16-16 \
        libpq5 \
        libsodium23 \
        libwebp7 \
        libwebpdemux2 \
        libwebpmux3 \
        unzip
}

# The official PHP base images ship gcc-12, cpp-12 and make, so a runtime
# stage that merely declines to install a toolchain still inherits one. Both
# shipped images drop it.
function purge_base_build_tools() {
    local logfile=/tmp/purge_base_build_tools.log

    if ! (
      apt-get purge --assume-yes --quiet cpp-12 gcc-12 make
      apt-get autoremove --assume-yes --purge --quiet
      apt-get clean
      rm -rf /var/lib/apt/lists/*
    ) > "${logfile}" 2>&1; then
        printf '%s%s' '❌ Failed to purge the base image build tools — apt log:' $'\n' 1>&2
        cat "${logfile}" 1>&2
        kill -s TERM "${install_requirements_pid}"
        return 1
    fi
    printf '%s%s' '✅ Purged the build tools the base image ships.' $'\n' 1>&2
}

function build_php_extensions() {
    local php_ext_logfile=/tmp/install_php_extensions.log

    # NOTE: do NOT call `docker-php-ext-enable opcache` — since PHP 8.x
    # (and confirmed on php:8.5-fpm-bookworm) Zend OPcache is STATICALLY
    # compiled into PHP itself; there is no `opcache.so` to enable, and
    # the call fails with "'opcache' does not exist", aborting the
    # whole step. OPcache shows up under `[Zend Modules]` in `php -m`
    # automatically.
    if ! (
      docker-php-ext-install -j"${PHP_BUILD_JOBS:-2}" \
          bcmath \
          intl \
          mbstring \
          pcntl \
          pdo_pgsql \
          sodium
    ) > "${php_ext_logfile}" 2>&1; then
        printf '%s%s' '❌ Failed to install PHP extensions — docker-php-ext-install log:' $'\n' 1>&2
        cat "${php_ext_logfile}" 1>&2
        kill -s TERM "${install_requirements_pid}"
        return 1
    fi
    printf '%s%s' '✅ Built PHP extensions successfully.' $'\n' 1>&2
}

# Reads the pictures the sketches are made from. Only the app image has it: the
# image that serves the public never unpacks a picture.
function build_gd() {
    local gd_logfile=/tmp/install_gd.log

    if ! (
      docker-php-ext-configure gd --with-jpeg --with-webp
      docker-php-ext-install -j"${PHP_BUILD_JOBS:-2}" gd
    ) > "${gd_logfile}" 2>&1; then
        printf '%s%s' '❌ Failed to install the gd extension — log:' $'\n' 1>&2
        cat "${gd_logfile}" 1>&2
        kill -s TERM "${install_requirements_pid}"
        return 1
    fi
    printf '%s%s' '✅ Built the gd extension successfully.' $'\n' 1>&2
}

# Built in the builder stage and copied only into the app image: a debugger
# has no business in the image that serves the public.
function build_xdebug() {
    local xdebug_logfile=/tmp/install_xdebug.log

    if (
      # Xdebug refuses to configure against a PHP minor its line predates:
      # 3.5.x stops at 8.5, 3.6.x is the first to accept 8.6.
      version=3.6.0alpha1
      wget https://github.com/xdebug/xdebug/archive/${version}.zip \
      --output-document /tmp/${version}.zip
      cd /tmp || exit
      unzip /tmp/${version}.zip
      cd xdebug-${version} || exit
      phpize .
      ./configure --with-php-config="$(which php-config)"
      make -j"${PHP_BUILD_JOBS:-2}"
      make install
    ) > "${xdebug_logfile}" 2>&1;
    then
        printf '%s%s' '✅ Built XDebug extension successfully.' $'\n' 1>&2
    else
        printf '%s%s' '⚠️ Could not build XDebug extension — build log (non-fatal, no image loads xdebug by default):' $'\n' 1>&2
        cat "${xdebug_logfile}" 1>&2
    fi
}

# Runs in a SHIPPED stage, never in the builder: it is the only thing that
# proves the runtime libraries copied alongside the extension objects are the
# ones they actually need. A missing library fails the build here instead of
# the first request in production.
#
# On failure we dump everything diagnostic (php -m output and exit code,
# conf.d directory listing) to stderr so the build log carries enough context
# to debug remotely without re-running.
function assert_php_extensions() {
    # pdo_sqlite is bundled with the base rather than built here, but the test
    # suite runs on sqlite:///:memory:, so it is a real dependency and the
    # purge above could take it away. Asserted for that reason.
    local required_extensions=(bcmath curl intl mbstring pcntl pdo_pgsql pdo_sqlite sodium "$@")
    local php_modules_capture=/tmp/php-m-modules.txt
    local php_modules_exit
    php -m > "${php_modules_capture}" 2>&1
    php_modules_exit=$?

    local missing=()
    for ext in "${required_extensions[@]}"; do
        if ! grep -qiE "^${ext}$" "${php_modules_capture}"; then
            missing+=("${ext}")
        fi
    done

    if [ "${#missing[@]}" -gt 0 ]; then
        {
            printf '\n'
            printf '❌ Required PHP extensions not loaded: %s\n' "${missing[*]}"
            printf '\n--- php -m exit code: %d ---\n' "${php_modules_exit}"
            printf '\n--- php -m output (stdout+stderr) ---\n'
            cat "${php_modules_capture}"
            printf '\n--- /usr/local/etc/php/conf.d/ ---\n'
            ls -la /usr/local/etc/php/conf.d/ 2>&1
            printf '\n--- /usr/local/lib/php/extensions/ ---\n'
            ls -la /usr/local/lib/php/extensions/ 2>&1
        } 1>&2
        kill -s TERM "${install_requirements_pid}"
        return 1
    fi
    printf '%s%s' '✅ All required PHP extensions verified in the shipped image.' $'\n' 1>&2
}

# The builder stage. Everything it installs is thrown away with the stage;
# only the compiled extension objects are copied out.
function install_builder_requirements() {
    install_build_toolchain
    build_php_extensions

    if [ "${BUILD_GD:-0}" = '1' ]; then
        build_gd
    fi

    # Only when the stage is building for the app image. Left out, xdebug.so
    # would sit in the same extension directory the service image copies.
    if [ "${BUILD_XDEBUG:-0}" = '1' ]; then
        build_xdebug
    fi
}

# The image that serves the public. No compiler, no headers, no composer, no
# git, no debugger.
function install_service_image_requirements() {
    add_system_user_group
    install_service_runtime_packages
    purge_base_build_tools
    assert_php_extensions

    # Docker Desktop on macOS bind-mounts /start.sh through gRPC-FUSE /
    # virtiofs; chown/chmod against it either no-op or surface confusing
    # errors. Skip when the host is Darwin and trust the COPY --chown=…
    # already performed in the Dockerfile.
    if [ -e /start.sh ] && [ "${HOST_OS:-}" != "Darwin" ];
    then

          chown \
              --verbose \
              "${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}" \
              /start.sh

          chmod \
              --verbose \
              ug+x \
              /start.sh

    fi

    mkdir \
        --verbose \
        --parents \
        "/var/www/${PROJECT}"
}

# The image the deploy runs composer in, so it keeps composer, git and unzip.
function install_app_image_requirements() {
    add_system_user_group
    install_app_packages
    purge_base_build_tools
    assert_php_extensions gd

    # Docker Desktop on macOS bind-mounts /start.sh through gRPC-FUSE /
    # virtiofs; chown/chmod against it either no-op or surface confusing
    # errors. Skip when the host is Darwin and trust the COPY --chown=…
    # already performed in the Dockerfile.
    if [ -e /start.sh ] && [ "${HOST_OS:-}" != "Darwin" ];
    then

          chown \
              --verbose \
              "${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}" \
              /start.sh

          chmod \
              --verbose \
              ug+x \
              /start.sh

    fi

    mkdir \
        --verbose \
        --parents \
        "/var/www/${PROJECT}"
}

set -Eeuo pipefail

