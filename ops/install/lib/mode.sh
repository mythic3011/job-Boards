# Install mode steps. Sourced by ops/install/lib.sh.

err() {
    printf '%s\n' "$*" >&2
}

warn() {
    err "WARNING: $*"
}

usage() {
    cat <<'EOF'
Usage:
  ./install.sh lab
  ./install.sh demo
  ./install.sh production
  ./install.sh reset-demo
  ./install.sh
  ./install.sh [bootstrap|up|deploy|reset|reset-demo|seed-admin|mark-installed|test-prepare|verify] [dev|production]
  ./install.sh ssl-switch <self-signed|cloudflare-origin|letsencrypt|custom> [dev|production]

PR3:
  lab/demo/production run bootstrap prepare/validate and runtime bridge apply.
  reset-demo remains an explicit separate command.
  No-arg interactive mode requires a TTY.

  bootstrap      Prepare .env defaults, obs runtime artifacts, and local port checks
  up             Build and start the combined local stack
  deploy         Non-destructive local deploy path (migrate --force, build assets)
  reset          Destructive local reset (migrate:fresh + roles only)
  reset-demo     Destructive local reset followed by headless demo install
  seed-admin     Create a post-install admin account without printing secrets
  ssl-switch     Hot-switch nginx SSL mode and gracefully reload nginx
  mark-installed Mark setup complete only
  test-prepare   Sync .env.testing and create the testing database
  verify         Verify the combined local stack health

Aliases:
  full -> deploy
  quick -> reset
  setupAdmin -> seed-admin
  skip -> mark-installed
  test -> test-prepare
EOF
}

prompt_pr2a_mode() {
    local choice=""

    while true; do
        printf '%s\n' "Select deployment mode:" >&2
        printf '%s\n' "  1) lab" >&2
        printf '%s\n' "  2) demo" >&2
        printf '%s\n' "  3) production" >&2
        read -r -p "> " choice
        case "${choice}" in
            1|lab) printf '%s\n' "lab"; return 0 ;;
            2|demo) printf '%s\n' "demo"; return 0 ;;
            3|production) printf '%s\n' "production"; return 0 ;;
            *) err "Invalid choice."; ;;
        esac
    done
}

run_pr2a_prepare_only() {
    local mode="$1"

    validate_install_contract
    ./bootstrap-env.sh prepare "${mode}"
    printf '%s\n' "$(contract_json_get 'migrationMessageKeys.prepareOnly')"
    if [[ "${mode}" == "reset-demo" ]]; then
        printf '%s\n' "$(contract_json_get 'migrationMessageKeys.resetDemoValidateOnlyStop')"
    fi
}

run_pr3_runtime_bridge_apply() {
    local mode="$1"

    validate_install_contract
    ./bootstrap-env.sh prepare "${mode}"

    BT_STATE_DIR="${INSTALL_BT_STATE_DIR}" \
    BT_RUNTIME_DIR="${INSTALL_BT_STATE_DIR}/runtime" \
    BT_ROOT_ENV_FILE="${ROOT_DIR}/.env" \
    BT_COMPOSE_APP_FILE="${ROOT_DIR}/compose.app.yml" \
    BT_COMPOSE_OBS_FILE="${ROOT_DIR}/compose.obs.yml" \
    "${ROOT_DIR}/ops/bootstrap/bootstrap-app.sh" apply

    BT_STATE_DIR="${INSTALL_BT_STATE_DIR}" \
    BT_RUNTIME_DIR="${INSTALL_BT_STATE_DIR}/runtime" \
    BT_ROOT_ENV_FILE="${ROOT_DIR}/.env" \
    BT_COMPOSE_APP_FILE="${ROOT_DIR}/compose.app.yml" \
    BT_COMPOSE_OBS_FILE="${ROOT_DIR}/compose.obs.yml" \
    "${ROOT_DIR}/ops/bootstrap/bootstrap-obs.sh" apply

    printf '%s\n' "PR3 runtime bridge apply completed for mode: ${mode}"
}

handle_pr2a_invocation() {
    local mode="$1"
    local extra_arg="${2:-}"

    if [[ -n "${extra_arg}" ]]; then
        err "$(contract_json_get 'migrationMessageKeys.legacy_demo_production_blocked')"
        usage
        exit 1
    fi

    run_pr2a_prepare_only "${mode}"
    exit 0
}

handle_pr3_runtime_invocation() {
    local mode="$1"
    local extra_arg="${2:-}"

    if [[ -n "${extra_arg}" ]]; then
        if [[ "${mode}" == "demo" && "${extra_arg}" == "production" ]]; then
            err "$(contract_json_get 'migrationMessageKeys.legacy_demo_production_blocked')"
        else
            err "Unsupported extra argument for mode '${mode}': ${extra_arg}"
        fi
        usage
        exit 1
    fi

    run_pr3_runtime_bridge_apply "${mode}"
    exit 0
}

canonical_mode() {
    case "${1:-}" in
        bootstrap|up|deploy|reset|reset-demo|seed-admin|ssl-switch|mark-installed|test-prepare|verify)
            printf '%s\n' "$1"
            ;;
        full)
            printf '%s\n' "deploy"
            ;;
        quick)
            printf '%s\n' "reset"
            ;;
        setupAdmin)
            printf '%s\n' "seed-admin"
            ;;
        skip)
            printf '%s\n' "mark-installed"
            ;;
        test)
            printf '%s\n' "test-prepare"
            ;;
        *)
            return 1
            ;;
    esac
}

