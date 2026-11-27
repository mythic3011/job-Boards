#!/usr/bin/env bash
set -euo pipefail

# Usage:
#   ./install.sh [bootstrap|up|deploy|reset|reset-demo|seed-admin|mark-installed|test-prepare|verify] [dev|production]
#   ./install.sh ssl-switch <self-signed|cloudflare-origin|letsencrypt|custom> [dev|production]
#
# Backward-compatible aliases:
#   full       -> deploy
#   quick      -> reset
#   setupAdmin -> seed-admin
#   skip       -> mark-installed
#   test       -> test-prepare
#
# Safe defaults:
# - non-destructive modes never call migrate:fresh
# - destructive modes require explicit confirmation
# - secrets are never printed to stdout by this script
# - credentials are only saved when INSTALL_SAVE_CREDS=true

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INSTALL_BT_STATE_DIR="${INSTALL_BT_STATE_DIR:-${ROOT_DIR}/.blue-team-vm}"
INSTALL_COMPOSE_FILE="${INSTALL_COMPOSE_FILE:-${ROOT_DIR}/compose.yaml}"
INSTALL_ASSUME_YES="${INSTALL_ASSUME_YES:-}"
INSTALL_SAVE_CREDS="${INSTALL_SAVE_CREDS:-false}"
INSTALL_OUTPUT_DIR="${INSTALL_OUTPUT_DIR:-${INSTALL_BT_STATE_DIR}/runtime/install-artifacts}"
CONTAINER="jobs-boards-laravel.test"
NGINX_CONTAINER="jobs-boards-nginx"

# shellcheck source=ops/lib/common.sh
source "${ROOT_DIR}/ops/lib/common.sh"
# shellcheck source=ops/install/lib.sh
source "${ROOT_DIR}/ops/install/lib.sh"

cd "${ROOT_DIR}"

RAW_MODE="${1-}"
RAW_ARG_2="${2-}"
RAW_ARG_3="${3-}"
SETUP_MODE="${RAW_MODE:-full}"
INSTALL_SSL_SWITCH_TARGET="${INSTALL_SSL_SWITCH_TARGET:-}"
ENV_MODE="${INSTALL_ENV_MODE:-dev}"


if [[ -z "${RAW_MODE}" ]]; then
    if [[ ! -t 0 ]]; then
        err "$(contract_json_get 'migrationMessageKeys.nonInteractiveNoArg')"
        usage
        exit 1
    fi

    handle_pr3_runtime_invocation "$(prompt_pr2a_mode)"
fi

if [[ "${RAW_MODE}" == "lab" || "${RAW_MODE}" == "demo" || "${RAW_MODE}" == "production" ]]; then
    handle_pr3_runtime_invocation "${RAW_MODE}" "${RAW_ARG_2:-}"
fi

if [[ "${RAW_MODE}" == "ssl-switch" ]]; then
    INSTALL_SSL_SWITCH_TARGET="${RAW_ARG_2:-${INSTALL_SSL_SWITCH_TARGET:-}}"
    ENV_MODE="${RAW_ARG_3:-${INSTALL_ENV_MODE:-dev}}"
else
    ENV_MODE="${RAW_ARG_2:-${INSTALL_ENV_MODE:-dev}}"
fi


CANONICAL_MODE="$(canonical_mode "${SETUP_MODE}")" || {
    usage
    exit 1
}

[[ "${ENV_MODE}" == "dev" || "${ENV_MODE}" == "production" ]] || {
    usage
    exit 1
}

export WWWUSER="${WWWUSER:-$(id -u)}"
export WWWGROUP="${WWWGROUP:-$(id -g)}"


check_deps


cmd_file="${ROOT_DIR}/ops/install/cmd/${CANONICAL_MODE}.sh"
if [[ ! -f "${cmd_file}" ]]; then
    err "Missing install command: ${CANONICAL_MODE}"
    exit 1
fi
# shellcheck source=/dev/null
source "${cmd_file}"
