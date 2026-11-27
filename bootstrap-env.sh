#!/usr/bin/env bash
# bootstrap-env.sh — hardened edition
# Usage:
#   ./bootstrap-env.sh [dev|production|test]
#   ./bootstrap-env.sh prepare [lab|demo|production|reset-demo]
#   dev        — fill missing/weak secrets only, never overwrite existing strong values
#   production — force-regenerate ALL secrets regardless of current value
#   test       — sync .env.testing with .env credentials (DB_PASSWORD, APP_KEY)
#   prepare    — bootstrap prepare/validate bridge that emits shell-consumer outputs
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=ops/lib/common.sh
source "${SCRIPT_DIR}/ops/lib/common.sh"
BOOTSTRAP_COMPOSE_FILE="${BOOTSTRAP_COMPOSE_FILE:-${SCRIPT_DIR}/compose.yaml}"


# shellcheck source=ops/bootstrap-env/prepare.sh
source "${SCRIPT_DIR}/ops/bootstrap-env/prepare.sh"
if [[ "${1:-}" == "prepare" ]]; then
    PREPARE_MODE="${2:-}"
    case "${PREPARE_MODE}" in
        lab|demo|production|reset-demo) ;;
        *)
            echo "Usage: $0 prepare [lab|demo|production|reset-demo]" >&2
            exit 1
            ;;
    esac
    run_pr2a_prepare "${PREPARE_MODE}"
    exit 0
fi

# ─── Mode validation ──────────────────────────────────────────────────────────
MODE="${1:-dev}"
[[ "$MODE" == "dev" || "$MODE" == "production" || "$MODE" == "test" ]] || {
    echo "Usage: $0 [dev|production|test]"
    echo "  dev        — fill missing/weak secrets only"
    echo "  production — force-regenerate ALL secrets (safe deploy)"
    echo "  test       — sync .env.testing with .env credentials"
    exit 1
}
ISSUES=0

# shellcheck source=ops/bootstrap-env/secrets.sh
source "${SCRIPT_DIR}/ops/bootstrap-env/secrets.sh"
# shellcheck source=ops/bootstrap-env/secrets-run.sh
source "${SCRIPT_DIR}/ops/bootstrap-env/secrets-run.sh"
# shellcheck source=ops/bootstrap-env/ports.sh
source "${SCRIPT_DIR}/ops/bootstrap-env/ports.sh"
port_conflict_check

echo ""
echo "── Shared app-plane network ──"
# shellcheck source=ops/bootstrap-env/network.sh
source "${SCRIPT_DIR}/ops/bootstrap-env/network.sh"
sync_app_plane_network_contract

echo ""
echo "── Final audit ──"
# shellcheck source=ops/bootstrap-env/audit.sh
source "${SCRIPT_DIR}/ops/bootstrap-env/audit.sh"
# shellcheck source=ops/bootstrap-env/audit-run.sh
source "${SCRIPT_DIR}/ops/bootstrap-env/audit-run.sh"
