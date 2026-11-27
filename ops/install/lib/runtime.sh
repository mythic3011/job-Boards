# Install runtime steps. Sourced by ops/install/lib.sh.

ensure_php_dependencies() {
    if docker exec "${CONTAINER}" test -f /var/www/html/vendor/autoload.php; then
        return 0
    fi

    if package_network_available; then
        echo "Installing composer dependencies..."
        app composer install --no-interaction --prefer-dist
        return 0
    fi

    err "ERROR: local vendor/ is missing and package network access is unavailable."
    err "Run composer install with network access, or restore vendor/ before retrying."
    exit 1
}

prepare_obs_runtime() {
    local state_dir="${INSTALL_BT_STATE_DIR}"
    local runtime_dir="${state_dir}/runtime"
    local generated_env="${runtime_dir}/obs.generated.env"

    echo "Preparing obs runtime artifacts..."
    BT_STATE_DIR="${state_dir}" \
    BT_RUNTIME_DIR="${runtime_dir}" \
    BT_COMPOSE_OBS_FILE="${ROOT_DIR}/compose.obs.yml" \
    "${ROOT_DIR}/ops/bootstrap/bootstrap-obs.sh" prepare

    bt_export_env_file "${generated_env}"
}

persist_ssl_env_overrides() {
    local env_file="${ROOT_DIR}/.env"
    local key

    for key in \
        SSL_MODE \
        SSL_CERT_DOMAIN \
        SSL_CERT_ALT_NAMES \
        SSL_SELF_SIGNED_ALT_NAMES \
        SSL_CLOUDFLARE_ORIGIN_CERT_FILE \
        SSL_CLOUDFLARE_ORIGIN_KEY_FILE \
        SSL_CLOUDFLARE_ORIGIN_CERT \
        SSL_CLOUDFLARE_ORIGIN_KEY \
        SSL_ACME_CLIENT \
        SSL_ACME_EMAIL \
        SSL_ACME_CA \
        SSL_ACME_FORCE_RENEW \
        SSL_LETSENCRYPT_CHALLENGE \
        SSL_CERTBOT_CREDENTIALS_FILE \
        SSL_CUSTOM_CERT_PATH \
        SSL_CUSTOM_CA_BUNDLE_PATH \
        SSL_CUSTOM_KEY_PATH \
        CF_Token \
        CF_Zone_ID
    do
        if [[ -n "${!key+x}" ]]; then
            bt_upsert_env_file_value "${env_file}" "${key}" "${!key}"
        fi
    done
}

prepare_nginx_ssl_runtime() {
    persist_ssl_env_overrides

    local state_dir="${INSTALL_BT_STATE_DIR}"
    local runtime_dir="${state_dir}/runtime"
    local target_mode="${SSL_MODE:-$(install_env_value SSL_MODE self-signed)}"

    BT_STATE_DIR="${state_dir}" \
    BT_RUNTIME_DIR="${runtime_dir}" \
    BT_ROOT_ENV_FILE="${ROOT_DIR}/.env" \
    BT_COMPOSE_APP_FILE="${INSTALL_COMPOSE_FILE}" \
    BT_NGINX_CONTAINER="${NGINX_CONTAINER}" \
    SSL_MODE="${target_mode}" \
    "${ROOT_DIR}/ops/bootstrap/bootstrap-nginx-ssl.sh" prepare
}

prepare_runtime_inputs() {
    ./bootstrap-env.sh "${ENV_MODE}"
    prepare_nginx_ssl_runtime
    prepare_obs_runtime
}

ssl_switch_target_mode() {
    local target="${INSTALL_SSL_SWITCH_TARGET:-}"

    case "${target}" in
        self-signed|cloudflare-origin|letsencrypt|custom)
            printf '%s\n' "${target}"
            ;;
        *)
            err "ssl-switch requires one of: self-signed, cloudflare-origin, letsencrypt, custom"
            return 1
            ;;
    esac
}

start_containers() {
    if ! container_is_running; then
        check_ports
        echo "Building laravel.test image..."
        compose_local build laravel.test
        echo "Starting containers..."
        compose_local up -d
        wait_for "Container starting" 30 docker exec "${CONTAINER}" true
    elif ! docker exec "${CONTAINER}" php -r 'exit((getenv("APP_KEY") ?: "") === "" ? 1 : 0);'; then
        echo "Reloading laravel.test so it picks up APP_KEY..."
        compose_local up -d --force-recreate --no-deps laravel.test
        wait_for "Container starting" 30 docker exec "${CONTAINER}" true
    fi

    ensure_php_dependencies
    wait_for "Container ready" 60 app php artisan --version
}

build_assets() {
    app npm ci
    app npm run build
}

refresh_application_caches() {
    app php artisan optimize:clear
}

enter_maintenance() {
    app php artisan down || true
}

leave_maintenance() {
    app php artisan up || true
}

seed_roles() {
    app php artisan db:seed --class=RolePermissionSeeder --force
}

mark_setup_complete() {
    if ! app php artisan tinker --execute="exit(App\Models\Setting::isSetupCompleted() ? 0 : 1);" &>/dev/null; then
        app php artisan tinker --execute="App\Models\Setting::markSetupCompleted();"
    fi
}

write_receipt() {
    local action="$1"
    local compose_up="$2"
    local migrations_applied="$3"
    local setup_completed="$4"
    local admin_bootstrap_completed="$5"
    local destructive_mode="$6"
    local receipt_path="${INSTALL_BT_STATE_DIR}/runtime/install.receipt.json"

    mkdir -p "$(dirname "${receipt_path}")"

    python3 - "${receipt_path}" "${action}" "${ENV_MODE}" "${compose_up}" "${migrations_applied}" "${setup_completed}" "${admin_bootstrap_completed}" "${destructive_mode}" <<'PY'
from datetime import datetime, timezone
import json
import sys

receipt_path, action, env_mode, compose_up, migrations_applied, setup_completed, admin_bootstrap_completed, destructive_mode = sys.argv[1:]

def as_bool(value: str) -> bool:
    return value.lower() in {"1", "true", "yes", "y"}

payload = {
    "action": action,
    "env_mode": env_mode,
    "compose_up": as_bool(compose_up),
    "migrations_applied": as_bool(migrations_applied),
    "setup_completed": as_bool(setup_completed),
    "admin_bootstrap_completed": as_bool(admin_bootstrap_completed),
    "destructive_mode": as_bool(destructive_mode),
    "completed_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"),
}

with open(receipt_path, "w", encoding="utf-8") as handle:
    json.dump(payload, handle, indent=2)
    handle.write("\n")
PY
}

print_summary() {
    local mode="$1"
    local compose_file
    compose_file="$(compose_file_display)"
    local ps_cmd
    local logs_cmd

    if [[ "${INSTALL_COMPOSE_FILE}" == "${ROOT_DIR}/compose.yaml" ]]; then
        ps_cmd="docker compose ps"
        logs_cmd="docker compose logs"
    else
        ps_cmd="docker compose -f ${compose_file} ps"
        logs_cmd="docker compose -f ${compose_file} logs"
    fi

    echo ""
    echo "======================================="
    echo " Done: ${mode}"
    echo "======================================="
    echo "  App:        $(app_url)"
    echo "  Monitoring: $(app_url)/monitoring/grafana/"
    echo "  Receipt:    ${INSTALL_BT_STATE_DIR}/runtime/install.receipt.json"
    echo ""
    echo "  ${ps_cmd}   — check service health"
    echo "  ${logs_cmd} — view logs"
    echo ""
}

