#!/usr/bin/env bash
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
        libpq-dev \
        libsodium-dev \
        unzip \
        wget
}

function install_service_runtime_packages() {
    apt_install service \
        ca-certificates \
        libicu72 \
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
        libpq5 \
        libsodium23 \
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
      docker-php-ext-install \
          bcmath \
          intl \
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

# Built in the builder stage and copied only into the app image: a debugger
# has no business in the image that serves the public.
function build_xdebug() {
    local xdebug_logfile=/tmp/install_xdebug.log

    if (
      # 3.5.x is the first xdebug line with PHP 8.5 support (3.4.7 was the
      # last 3.4.x; building it against PHP 8.5 fails at the ZEND_MODULE_API
      # check). Bump to a 3.5.x release when raising the base PHP version.
      version=3.5.1
      wget https://github.com/xdebug/xdebug/archive/${version}.zip \
      --output-document /tmp/${version}.zip
      cd /tmp || exit
      unzip /tmp/${version}.zip
      cd xdebug-${version} || exit
      phpize .
      ./configure --with-php-config="$(which php-config)"
      make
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
    local required_extensions=(bcmath curl intl mbstring pcntl pdo_pgsql pdo_sqlite sodium)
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

function install_app_requirements() {
    local project_dir
    project_dir="/var/www/${PROJECT}"

    rm -f "${project_dir}/bin/behat"
    rm -f "${project_dir}/bin/doctrine"
    rm -f "${project_dir}/bin/doctrine-dbal"
    rm -f "${project_dir}/bin/doctrine-migrations"
    rm -f "${project_dir}/bin/google-cloud-batch"
    rm -f "${project_dir}/bin/jp.php"
    rm -f "${project_dir}/bin/patch-type-declarations"
    rm -f "${project_dir}/bin/php-parse"
    rm -f "${project_dir}/bin/phpunit"
    rm -f "${project_dir}/bin/simple-phpunit"
    rm -f "${project_dir}/bin/sql-formatter"
    rm -f "${project_dir}/bin/var-dump-server"
    rm -f "${project_dir}/bin/yaml-lint"
    rm -rf "${project_dir}"'/vendor'

    local APP_SECRET
    local GITHUB_API_TOKEN
    local PROJECT
    local PROJECT_OWNER_UID
    local PROJECT_OWNER_GID

    source "${project_dir}/.env.local"

    if [ -z "${APP_SECRET}" ];
    then

        printf 'A %s is expected as %s ("%s").%s' 'non-empty string' 'environment variable' 'APP_SECRET' $'\n'

        kill -s TERM $install_requirements_pid

    fi

    if [ -z "${GITHUB_API_TOKEN}" ];
    then

        printf 'A %s is expected as %s ("%s").%s' 'non-empty string' 'environment variable' 'GITHUB_API_TOKEN' $'\n'

        kill -s TERM $install_requirements_pid

    fi

    if [ -z "${PROJECT}" ];
    then

        printf 'A %s is expected as %s ("%s").%s' 'non-empty string' 'environment variable' 'PROJECT' $'\n'

        kill -s TERM $install_requirements_pid

    fi

    if [ -z "${PROJECT_OWNER_UID}" ];
    then

        printf 'A %s is expected as %s ("%s").%s' 'non-empty numeric' 'system user uid' 'PROJECT_OWNER_UID' $'\n'

        kill -s TERM $install_requirements_pid

    fi

    if [ -z "${PROJECT_OWNER_GID}" ];
    then

        printf 'A %s is expected as %s ("%s").%s' 'non-empty numeric' 'system user gid' 'PROJECT_OWNER_GID' $'\n'

        kill -s TERM $install_requirements_pid

    fi

    # [Command line github-oauth](https://getcomposer.org/doc/articles/authentication-for-private-packages.md#command-line-github-oauth)
    composer config -g github-oauth.github.com "${GITHUB_API_TOKEN}"

    composer install \
        --prefer-dist \
        --no-dev \
        --no-interaction \
        --classmap-authoritative

    chown --verbose -R "${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}" /scripts

    chmod     o-rwx /scripts
    chmod -R ug+rx  /scripts
    chmod -R  u+w   /scripts

    # The socket php-fpm will create has to be reachable by the proxy, which
    # finds it by group. fpm sets the group itself, but only to one it belongs
    # to, and it cannot set the owner at all unless it already is that owner —
    # so the directory carries the group instead, with setgid, and the socket
    # inherits it whoever fpm runs as.
    \mkdir --parents "${project_dir}/var/run"
    \chown "${service_uid}:${PROJECT_OWNER_GID}" "${project_dir}/var/run"
    \chmod 2770 "${project_dir}/var/run"
    printf '%s.%s' 'Successfully prepared the socket directory' $'\n'

    if [ ! -e '/templates/www.conf.dist' ];
    then
        echo 'Missing configuration file.'

        return 1
    fi

    # php-fpm runs as the service's uid, not as the code's owner.
    local service_uid
    service_uid="${SERVICE_UID:-10001}"

    \cat '/templates/www.conf.dist' | \
    \sed -E 's/__SERVICE__/'"${PROJECT}"'/g' | \
    \sed -E 's/__SERVICE_UID__/'"${service_uid}"'/g' | \
    \sed -E 's/__UID__/'"${PROJECT_OWNER_UID}"'/g' | \
    \sed -E 's/__GID__/'"${PROJECT_OWNER_GID}"'/g' \
    > "${project_dir}/provisioning/containers/service/templates/www.conf" && \
    printf '%s.%s' 'Successfully copied php-fpm template' $'\n'

    echo '--- BEGIN ---'
    \cat '/templates/www.conf'
    echo '--- END ---'

    if [ ! -d "${project_dir}/.git" ];
    then

        rm --recursive --force --verbose "${project_dir}/.git"

    fi

    find "${project_dir}"  \
    -maxdepth 1 \
    -executable \
    -readable \
    -type d \
    -not -path "${project_dir}"'/provisioning/volumes' \
    -not -path "${project_dir}"'/public/emoji-data' \
    -exec sh -c "$(cat <<"EOF"
        \chown --recursive $2:$3  "$1" && \
        \chmod --recursive og-rwx "$1" && \
        \chmod --recursive  g+rx  "$1"
EOF
    )" shell {} "${PROJECT_OWNER_UID}" "${PROJECT_OWNER_GID}" \; && \
        printf '%s.%s' 'Successfully changed directories permissions' $'\n'

    find "${project_dir}" \
    -maxdepth 2 \
    -type d \
    -executable \
    -readable \
    -regex '.+/var.+' \
    -regex '.+/src/Media/Resources/.+.b64' \
    -not -path "${project_dir}"'/var/log' \
    -exec sh -c '\chmod --recursive ug+w "$1"' shell {} \; && \
        printf '%s.%s' 'Successfully made var directories writable' $'\n'

    find "${project_dir}" \
    -type f \
    -readable \
    -not -path "${project_dir}"'/var' \
    -not -path "${project_dir}"'/provisioning/volumes' \
    -not -path "${project_dir}"'/public/emoji-data' \
    -exec sh -c "$(cat <<"SCRIPT"
        \chown $2:$3  "$1" && \
        \chmod og-rwx "$1" && \
        \chmod  g+r   "$1"
SCRIPT
    )" shell {} "${PROJECT_OWNER_UID}" "${PROJECT_OWNER_GID}" \; && \
        printf '%s.%s' 'Successfully changed files permissions' $'\n'

    find "${project_dir}"  \
    -type f \
    -not -path "${project_dir}"'/bin' \
    -not -path "${project_dir}"'/provisioning/volumes' \
    -not -path "${project_dir}"'/public/emoji-data' \
    -exec sh -c "$(cat <<"SCRIPT"
        \chown --recursive $2:$3 "$1" && \
        \chmod --recursive ug+x  "$1"
SCRIPT
    )" shell {} "${PROJECT_OWNER_UID}" "${PROJECT_OWNER_GID}" \; && \
        printf '%s.%s' 'Successfully changed binaries permissions' $'\n'
}

set -Eeuo pipefail

