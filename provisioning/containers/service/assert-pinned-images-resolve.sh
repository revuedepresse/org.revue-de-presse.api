#!/usr/bin/env bash
# Every base image the recipe pins must still exist in the registry.
#
# It reads the digests out of the recipe the build actually uses and asks the
# registry for each one, so it cannot pass while the build cannot run: a digest
# the registry has pruned answers "manifest unknown" however right the file looks.
set -euo pipefail

recipe="${1:-$(dirname -- "$0")/Dockerfile.dhi}"

[ -f "${recipe}" ] || { printf 'no recipe at %s\n' "${recipe}" >&2; exit 2; }

registry="$(sed -n 's/^ARG  *DHI_REGISTRY=//p' "${recipe}" | head -n 1)"
[ -n "${registry}" ] || { printf '%s names no registry\n' "${recipe}" >&2; exit 2; }

missing=''

while read -r digest; do

    [ -n "${digest}" ] || continue

    if ! docker manifest inspect "${registry}/php@${digest}" >/dev/null 2>&1; then
        missing="${missing}${missing:+ }${digest}"
    fi

done <<DIGESTS
$(sed -n 's/^ARG  *DHI_[A-Z]*_DIGEST=//p' "${recipe}")
DIGESTS

if [ -n "${missing}" ]; then

    printf 'The registry did not answer for what %s pins:\n' "${recipe}" >&2
    printf '  %s\n' ${missing} >&2
    printf '%s\n' \
        'Either they were pruned and want re-pinning, or this machine is not' \
        'signed in: the package is private, and an unauthenticated inspect' \
        'answers the same way for a digest that is perfectly present.' \
        "Sign in with: docker login ${registry%%/*}" >&2

    exit 1

fi

printf 'Every pinned base image still resolves.\n'
