#!/usr/bin/env bash
# Runs the deployment's install step in a throwaway container, then checks that
# each account can still do its part with what the step leaves behind.
set -Eeuo pipefail

IMAGE='debian@sha256:8fc23199a66929a35c183c2592c022cd5a99f07fd512fc0e1b9cee4b7329fe2c'

OWNER=1002
GROUP=101
SERVICE=65532
STRANGER=12345

function check_as() {
    local account="${1}" group="${2}" command="${3}" expectation="${4}"

    if setpriv --reuid="${account}" --regid="${group}" --clear-groups bash -c "${command}"; then
        printf 'ok: %s\n' "${expectation}"
        return
    fi

    printf 'FAILED: %s\n' "${expectation}" 1>&2
    failures=$((failures + 1))
}

function inside() {
    local release=/var/www/app
    local templates="${release}/provisioning/containers/service/templates"
    local settings="${release}/.env.local"

    mkdir -p "${templates}" "${release}/var/run" "${release}/bin" "${release}/shared/run" /scripts
    cp /in/_scripts/*.sh /scripts/
    cp /in/service/templates/www.conf.dist "${templates}/"
    ln -s "${templates}" /templates
    touch "${release}/var/run/.gitignore"
    printf '%s\n' APP_SECRET=x GITHUB_API_TOKEN=x PROJECT=app \
        "PROJECT_OWNER_UID=${OWNER}" "PROJECT_OWNER_GID=${GROUP}" > "${settings}"
    chown -R "${OWNER}:${OWNER}" "${release}"

    printf '#!/bin/sh\nprintf "%%s %%s\\n" "$1" "$COMPOSER_AUTH" >> /tmp/composer\n' > /usr/local/bin/composer
    chmod +x /usr/local/bin/composer

    if ! PROJECT=app bash -c 'source /scripts/install-app-requirements.sh' > /tmp/install 2>&1; then
        tail -n 20 /tmp/install 1>&2
        printf 'FAILED: the install step runs to its end\n' 1>&2
        exit 1
    fi
    printf 'ok: the install step runs to its end\n'

    failures=0
    check_as 0 0 "test \"\$(cat /tmp/composer)\" = 'install {\"github-oauth\":{\"github.com\":\"x\"}}'" \
        'the token is handed to the installation alone, and saved nowhere'
    check_as "${SERVICE}" "${GROUP}" "touch ${release}/var/run/s && test \$(stat -c %g ${release}/var/run/s) = ${GROUP}" \
        'the service creates its socket, in the group the proxy reads'
    check_as "${SERVICE}" "${GROUP}" "test -r ${settings}" 'the service reads its settings'
    check_as "${STRANGER}" "${STRANGER}" "! test -r ${settings}" 'no other account reads them'
    check_as "${OWNER}" "${OWNER}" "echo > ${templates}/www.conf" 'the deployment rewrites the pool configuration'
    check_as "${OWNER}" "${OWNER}" "rm -rf ${release}/var/run && ln -sT ../shared/run ${release}/var/run" \
        'the deployment replaces the socket directory'

    test "${failures}" -eq 0
}

if [ "${1:-}" = '--inside' ]; then
    inside
    exit
fi

containers="$(cd "$(dirname "${0}")/.." && pwd)"
docker run --rm --network none --volume "${containers}:/in:ro" "${IMAGE}" \
    bash /in/app/assert-release-handover.sh --inside
