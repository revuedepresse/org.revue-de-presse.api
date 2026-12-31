#!/usr/bin/env bash
set -Eeuo pipefail

source '/scripts/deploy-requirements.sh'

install_app_requirements

set +Eeuo pipefail
