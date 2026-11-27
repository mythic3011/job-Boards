# Install env steps. Sourced by ops/install/lib.sh.

normalized_choice() {
    printf '%s' "${1:-}" | tr '[:upper:]' '[:lower:]'
}

is_choice_yes() {
    case "$(normalized_choice "${1:-}")" in
        y|yes|1|true) return 0 ;;
        *) return 1 ;;
    esac
}

is_choice_no() {
    case "$(normalized_choice "${1:-}")" in
        n|no|0|false) return 0 ;;
        *) return 1 ;;
    esac
}

should_save_credentials() {
    is_choice_yes "${INSTALL_SAVE_CREDS:-false}"
}

compose_file_display() {
    local compose_file="${INSTALL_COMPOSE_FILE}"

    if [[ "${compose_file}" == "${ROOT_DIR}/"* ]]; then
        printf './%s\n' "${compose_file#"${ROOT_DIR}"/}"
        return 0
    fi

    printf '%s\n' "${compose_file}"
}

app() {
    docker exec "${CONTAINER}" "$@"
}

nginx_app() {
    docker exec "${NGINX_CONTAINER}" "$@"
}

compose_local() {
    BT_STATE_DIR="${INSTALL_BT_STATE_DIR}" \
    BT_RUNTIME_DIR="${INSTALL_BT_STATE_DIR}/runtime" \
    bt_compose "$INSTALL_COMPOSE_FILE" "$@"
}

wait_for() {
    local label="$1" max_attempts="$2"
    shift 2

    local attempts=0
    local elapsed=0
    printf '%s ' "${label}"
    until "$@" &>/dev/null; do
        attempts=$((attempts + 1))
        elapsed=$((attempts * 2))
        if [[ "${attempts}" -ge "${max_attempts}" ]]; then
            echo ""
            err "${label} timed out after ${elapsed}s."
            exit 1
        fi
        printf '.'
        sleep 2
    done
    echo " done (${elapsed}s)"
}

normalize_env_value() {
    local raw="${1:-}"

    raw="${raw//$'\r'/}"
    raw="${raw%%#*}"
    raw="${raw#"${raw%%[![:space:]]*}"}"
    raw="${raw%"${raw##*[![:space:]]}"}"

    if [[ "${#raw}" -ge 2 ]]; then
        case "${raw}" in
            \"*\"|\'*\')
                if [[ "${raw:0:1}" == "${raw:${#raw}-1:1}" ]]; then
                    raw="${raw:1:${#raw}-2}"
                fi
                ;;
        esac
    fi

    printf '%s' "${raw}"
}

binding_host() {
    local binding="$1"
    local host="localhost"

    if [[ "${binding}" == *:* ]]; then
        host="${binding%:*}"
    fi

    case "${host}" in
        0.0.0.0|::|'')
            host="localhost"
            ;;
    esac

    printf '%s\n' "${host}"
}

binding_port() {
    local binding="$1"

    if [[ "${binding}" == *:* ]]; then
        printf '%s\n' "${binding##*:}"
        return 0
    fi

    printf '%s\n' "${binding}"
}

install_env_value() {
    local key="$1"
    local default_value="${2:-}"
    local raw

    raw="$(bt_env_file_value "${ROOT_DIR}/.env" "${key}" 2>/dev/null || true)"
    raw="$(normalize_env_value "${raw}")"

    if [[ -n "${raw}" ]]; then
        printf '%s\n' "${raw}"
        return 0
    fi

    printf '%s\n' "${default_value}"
}

install_binding_value() {
    local key="$1"
    local default_value="$2"
    install_env_value "${key}" "${default_value}"
}

install_port_value() {
    local key="$1"
    local default_value="$2"
    local binding

    binding="$(install_binding_value "${key}" "${default_value}")"
    binding_port "${binding}"
}

validate_postgres_identifier() {
    local label="$1"
    local value="$2"

    if [[ ! "${value}" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then
        err "Invalid PostgreSQL identifier for ${label}: ${value}"
        return 1
    fi

    return 0
}

app_url() {
    local binding
    local host
    local port

    binding="$(install_binding_value APP_SSL_PORT 443)"
    host="$(binding_host "${binding}")"
    port="$(binding_port "${binding}")"

    if [[ "${port}" == "443" ]]; then
        printf 'https://%s\n' "${host}"
        return 0
    fi

    printf 'https://%s:%s\n' "${host}" "${port}"
}

app_up_url() {
    printf '%s/up\n' "$(app_url)"
}

headless_install_app_url() {
    local explicit="${INSTALL_APP_URL:-}"
    local configured=""

    if [[ -n "${explicit}" ]]; then
        printf '%s\n' "${explicit}"
        return 0
    fi

    configured="$(install_env_value APP_URL '')"
    configured="$(normalize_env_value "${configured}")"

    if [[ -n "${configured}" ]]; then
        printf '%s\n' "${configured}"
        return 0
    fi

    app_url
}

container_is_running() {
    docker exec "${CONTAINER}" true &>/dev/null
}

require_running_container() {
    if container_is_running; then
        return 0
    fi

    err "Container '${CONTAINER}' is not running."
    err "Start containers first, or run: $0 full ${ENV_MODE}"
    return 1
}

confirm_or_abort() {
    local prompt="$1"

    if is_choice_yes "${INSTALL_ASSUME_YES:-}"; then
        return 0
    fi

    if is_choice_no "${INSTALL_ASSUME_YES:-}"; then
        err "Aborted."
        return 1
    fi

    if [[ ! -t 0 ]]; then
        err "Refusing interactive prompt in non-interactive mode: ${prompt}"
        return 1
    fi

    local answer=""
    read -r -p "${prompt} [y/N] " answer
    if ! is_choice_yes "${answer}"; then
        err "Aborted."
        return 1
    fi

    return 0
}

