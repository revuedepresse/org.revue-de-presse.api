#!/usr/bin/env bash
set -Eeuo pipefail

trap "exit 1" TERM
export install_requirements_pid=$$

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

    # php-fpm runs as the service's uid, not as the code's owner.
    local service_uid
    service_uid="${SERVICE_UID:-10001}"

    # Secrets first: nothing after this may leave them readable by everyone.
    \chown "${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}" "${project_dir}/.env.local"
    \chmod 0640 "${project_dir}/.env.local"

    # For this process only: `composer config` would write the token in the release.
    local -x COMPOSER_AUTH
    COMPOSER_AUTH="$(printf '{"github-oauth":{"github.com":"%s"}}' "${GITHUB_API_TOKEN}")"

    composer install \
        --prefer-dist \
        --no-dev \
        --no-interaction \
        --classmap-authoritative

    unset COMPOSER_AUTH

    chown --verbose -R "${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}" /scripts

    chmod     o-rwx /scripts
    chmod -R ug+rx  /scripts
    chmod -R  u+w   /scripts

    # The socket php-fpm will create has to be reachable by the proxy, which
    # finds it by group. fpm sets the group itself, but only to one it belongs
    # to, and it cannot set the owner at all unless it already is that owner —
    # so the directory carries the group instead, with setgid, and the socket
    # inherits it whoever fpm runs as. It stays the code owner's to replace.
    \mkdir --parents "${project_dir}/var/run"
    \chown "${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}" "${project_dir}/var/run"
    \chmod 2770 "${project_dir}/var/run"
    printf '%s.%s' 'Successfully prepared the socket directory' $'\n'

    if [ ! -e '/templates/www.conf.dist' ];
    then
        echo 'Missing configuration file.'

        return 1
    fi

    \cat '/templates/www.conf.dist' | \
    \sed -E 's/__SERVICE__/'"${PROJECT}"'/g' | \
    \sed -E 's/__SERVICE_UID__/'"${service_uid}"'/g' | \
    \sed -E 's/__UID__/'"${PROJECT_OWNER_UID}"'/g' | \
    \sed -E 's/__GID__/'"${PROJECT_OWNER_GID}"'/g' \
    > "${project_dir}/provisioning/containers/service/templates/www.conf" && \
    \chown "${PROJECT_OWNER_UID}:${PROJECT_OWNER_GID}" "${project_dir}/provisioning/containers/service/templates/www.conf" && \
    printf '%s.%s' 'Successfully copied php-fpm template' $'\n'

    echo '--- BEGIN ---'
    \cat '/templates/www.conf'
    echo '--- END ---'

    if [ ! -d "${project_dir}/.git" ];
    then

        rm --recursive --force --verbose "${project_dir}/.git"

    fi
}

set -Eeuo pipefail
