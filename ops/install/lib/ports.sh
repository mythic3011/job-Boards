# Install ports steps. Sourced by ops/install/lib.sh.

check_deps() {
    local missing=()
    local cmd

    for cmd in docker python3 openssl; do
        if ! command -v "${cmd}" >/dev/null 2>&1; then
            missing+=("${cmd}")
        fi
    done

    if ! docker compose version >/dev/null 2>&1; then
        missing+=("docker compose")
    fi

    if [[ "${#missing[@]}" -gt 0 ]]; then
        err "Missing required tools:"
        local entry
        for entry in "${missing[@]}"; do
            err "  ${entry}"
        done
        exit 1
    fi
}

_install_validate_port() {
    local name="$1"
    local value="$2"

    [[ "${value}" =~ ^[0-9]+$ ]] || {
        err "Invalid port for ${name}: '${value}' is not a number"
        return 1
    }

    (( value >= 1 && value <= 65535 )) || {
        err "Invalid port for ${name}: '${value}' is out of range (1-65535)"
        return 1
    }

    return 0
}

install_port_service_name() {
    case "${1:-}" in
        APP_PORT|APP_SSL_PORT)
            printf '%s\n' "nginx"
            ;;
        VITE_PORT)
            printf '%s\n' "laravel.test"
            ;;
        FORWARD_DB_PORT)
            printf '%s\n' "postgres"
            ;;
        FORWARD_REDIS_PORT)
            printf '%s\n' "redis"
            ;;
        *)
            return 1
            ;;
    esac
}

install_service_publishes_host_port() {
    local service="$1"
    local expected_port="$2"

    bt_compose_service_publishes_host_port "${INSTALL_COMPOSE_FILE}" "${service}" "${expected_port}"
}

install_port_owned_by_current_stack() {
    local key="$1"
    local port="$2"
    local service=""

    service="$(install_port_service_name "${key}")" || return 1
    install_service_publishes_host_port "${service}" "${port}"
}

_install_conflict_resolution_mode() {
    local choice="${BT_AUTO_ASSIGN_PORTS:-}"

    if is_choice_yes "${choice}"; then
        printf '%s\n' "auto"
        return 0
    fi

    if is_choice_no "${choice}"; then
        printf '%s\n' "abort"
        return 0
    fi

    if [[ ! -t 0 ]]; then
        err "Port conflicts detected in non-interactive mode."
        err "Set BT_AUTO_ASSIGN_PORTS=true to auto-assign, or fix .env manually."
        return 1
    fi

    printf '%s\n' "prompt"
}

_install_prompt_port_conflict_resolution() {
    local key="$1"
    local old_port="$2"
    shift 2
    local reserved_ports=("$@")
    local choice=""
    local candidate=""

    while true; do
        err "Conflict for ${key}=${old_port}."
        read -r -p "Choose [i]nput a port, [a]uto-assign a free port, or [q]uit: " choice

        case "$(normalized_choice "${choice}")" in
            ""|a|auto)
                if ! bt_find_free_port candidate "${reserved_ports[@]}"; then
                    err "ERROR: No free port found in range 3001-9001 for ${key}."
                    return 1
                fi

                printf '%s\n' "${candidate}"
                return 0
                ;;
            i|input|m|manual)
                read -r -p "Enter a free port for ${key}: " candidate
                _install_validate_port "${key}" "${candidate}" || continue

                if bt_port_is_reserved "${candidate}" "${reserved_ports[@]}"; then
                    err "${candidate} is already reserved by another configured service."
                    continue
                fi

                if bt_port_in_use "${candidate}"; then
                    err "${candidate} is already in use."
                    continue
                fi

                printf '%s\n' "${candidate}"
                return 0
                ;;
            q|quit|abort|n|no)
                err "Aborted."
                return 1
                ;;
            *)
                err "Invalid choice. Enter i, a, or q."
                ;;
        esac
    done
}

check_ports() {
    local -a reserved_port_vars=(PORT:3000)
    local -a port_vars=(
        APP_PORT:80
        APP_SSL_PORT:443
        VITE_PORT:5173
        FORWARD_DB_PORT:5432
        FORWARD_REDIS_PORT:6379
    )

    local -a reserved_ports=()
    local -a blocked_entries=()
    local -a blocked_messages=()
    local -a seen_entries=()

    local entry var default_value port key old_port new_port seen_entry seen_source message

    for entry in "${reserved_port_vars[@]}"; do
        var="${entry%%:*}"
        default_value="${entry##*:}"
        port="$(install_port_value "${var}" "${default_value}")"

        _install_validate_port "${var}" "${port}" || return 1

        seen_source=""
        for seen_entry in "${seen_entries[@]}"; do
            if [[ "${seen_entry%%:*}" == "${port}" ]]; then
                seen_source="${seen_entry#*:}"
                break
            fi
        done
        if [[ -n "${seen_source}" ]]; then
            blocked_entries+=("${var}:${port}")
            blocked_messages+=("  ${var} = ${port} conflicts with ${seen_source}")
            continue
        fi

        if install_port_owned_by_current_stack "${var}" "${port}"; then
            seen_entries+=("${port}:${var}")
            reserved_ports+=("${port}")
            continue
        fi

        if bt_port_in_use "${port}"; then
            blocked_entries+=("${var}:${port}")
            blocked_messages+=("  ${var} = ${port} is already in use")
            continue
        fi

        seen_entries+=("${port}:${var}")
        reserved_ports+=("${port}")
    done

    for entry in "${port_vars[@]}"; do
        var="${entry%%:*}"
        default_value="${entry##*:}"
        port="$(install_port_value "${var}" "${default_value}")"

        _install_validate_port "${var}" "${port}" || return 1

        seen_source=""
        for seen_entry in "${seen_entries[@]}"; do
            if [[ "${seen_entry%%:*}" == "${port}" ]]; then
                seen_source="${seen_entry#*:}"
                break
            fi
        done
        if [[ -n "${seen_source}" ]]; then
            blocked_entries+=("${var}:${port}")
            blocked_messages+=("  ${var} = ${port} conflicts with ${seen_source}")
            continue
        fi

        if install_port_owned_by_current_stack "${var}" "${port}"; then
            seen_entries+=("${port}:${var}")
            reserved_ports+=("${port}")
            continue
        fi

        if bt_port_in_use "${port}"; then
            blocked_entries+=("${var}:${port}")
            blocked_messages+=("  ${var} = ${port} is already in use")
            continue
        fi

        seen_entries+=("${port}:${var}")
        reserved_ports+=("${port}")
    done

    [[ "${#blocked_entries[@]}" -eq 0 ]] && return 0

    echo
    err "Port conflict detected:"
    for message in "${blocked_messages[@]}"; do
        err "${message}"
    done
    echo

    if [[ "${ENV_MODE}" == "production" ]]; then
        err "Production mode does not auto-assign host ports. Fix .env explicitly and retry."
        return 1
    fi

    local resolution_mode=""
    resolution_mode="$(_install_conflict_resolution_mode)" || return 1

    if [[ "${resolution_mode}" == "abort" ]]; then
        err "Aborted. Free the ports or update the relevant variables in .env manually."
        return 1
    fi

    for entry in "${blocked_entries[@]}"; do
        key="${entry%%:*}"
        old_port="${entry##*:}"

        if [[ "${resolution_mode}" == "auto" ]]; then
            if ! bt_find_free_port new_port "${reserved_ports[@]}"; then
                err "ERROR: No free port found in range 3001-9001 for ${key}."
                return 1
            fi
        else
            new_port="$(_install_prompt_port_conflict_resolution "${key}" "${old_port}" "${reserved_ports[@]}")" || return 1
        fi

        echo "  ${key}: ${old_port} -> ${new_port}"
        bt_upsert_env_file_value "${ROOT_DIR}/.env" "${key}" "${new_port}"
        export "${key}=${new_port}"

        reserved_ports+=("${new_port}")
        seen_entries+=("${new_port}:${key}")
    done

    echo
}

package_network_available() {
    app curl -fsS --connect-timeout 5 --max-time 15 \
        https://repo.packagist.org/packages.json -o /dev/null
}

