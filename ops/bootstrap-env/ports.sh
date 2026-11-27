# Sourced by bootstrap-env.sh. Port conflict functions only.

bootstrap_port_service_name() {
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

bootstrap_binding_port() {
    local binding="$1"

    if [[ "${binding}" == *:* ]]; then
        printf '%s\n' "${binding##*:}"
        return 0
    fi

    printf '%s\n' "${binding}"
}

bootstrap_rewrite_binding_port() {
    local binding="$1"
    local port="$2"

    if [[ "${binding}" == *:* ]]; then
        printf '%s:%s\n' "${binding%:*}" "${port}"
        return 0
    fi

    printf '%s\n' "${port}"
}

bootstrap_port_owned_by_current_stack() {
    local key="$1"
    local port="$2"
    local service=""

    service="$(bootstrap_port_service_name "${key}")" || return 1
    bt_compose_service_publishes_host_port "${BOOTSTRAP_COMPOSE_FILE}" "${service}" "${port}"
}

bootstrap_port_conflict_resolution_mode() {
    local choice="${BT_AUTO_ASSIGN_PORTS:-}"

    if [[ "${choice}" =~ ^([Tt][Rr][Uu][Ee]|1|[Yy]([Ee][Ss])?)$ ]]; then
        printf '%s\n' "auto"
        return 0
    fi

    if [[ "${choice}" =~ ^([Ff][Aa][Ll][Ss][Ee]|0|[Nn]([Oo])?)$ ]]; then
        printf '%s\n' "abort"
        return 0
    fi

    if [[ ! -t 0 ]]; then
        echo "  ✘ Port conflicts detected in non-interactive mode — set BT_AUTO_ASSIGN_PORTS=true or fix .env manually." >&2
        return 1
    fi

    printf '%s\n' "prompt"
}

bootstrap_prompt_port_conflict_resolution() {
    local var="$1"
    local current="$2"
    shift 2
    local reserved_ports=("$@")
    local choice=""
    local candidate=""

    while true; do
        printf '%s\n' "  ! ${var}=${current} conflicts with another listener." >&2
        read -r -p "    Choose [i]nput a port, [a]uto-assign a free port, or [q]uit: " choice

        case "${choice,,}" in
            ""|a|auto)
                if ! bt_find_free_port candidate "${reserved_ports[@]}"; then
                    echo "  ✘ ${var}: no free port found in 3001-9001" >&2
                    return 1
                fi

                printf '%s\n' "${candidate}"
                return 0
                ;;
            i|input|m|manual)
                read -r -p "    Enter a free port for ${var}: " candidate
                if [[ ! "${candidate}" =~ ^[0-9]+$ ]] || (( candidate < 1 || candidate > 65535 )); then
                    echo "  ✘ ${var}: '${candidate}' is not a valid port" >&2
                    continue
                fi

                if bt_port_is_reserved "${candidate}" "${reserved_ports[@]}"; then
                    echo "  ✘ ${var}: ${candidate} is already reserved by another configured service" >&2
                    continue
                fi

                if bt_port_in_use "${candidate}"; then
                    echo "  ✘ ${var}: ${candidate} is already in use" >&2
                    continue
                fi

                printf '%s\n' "${candidate}"
                return 0
                ;;
            q|quit|abort|n|no)
                echo "  ✘ ${var}: aborted by user" >&2
                return 1
                ;;
            *)
                echo "  ✘ Invalid choice. Enter i, a, or q." >&2
                ;;
        esac
    done
}

_check_port_var() {
    local var="$1" default="$2"
    shift 2

    local current current_port new_port new_binding reason="" resolution_mode=""
    local -a reserved_ports=( "$@" )
    current=$(get_env "$var")
    current="${current:-$default}"
    current_port="$(bootstrap_binding_port "${current}")"

    if bt_port_is_reserved "$current_port" "${reserved_ports[@]}"; then
        reason="conflicted with another defined port"
    elif bootstrap_port_owned_by_current_stack "$var" "$current_port"; then
        reason=""
    elif bt_port_in_use "$current_port"; then
        reason="was in use"
    fi

    if [[ -n "${reason}" ]]; then
        resolution_mode="$(bootstrap_port_conflict_resolution_mode)" || {
            ISSUES=$((ISSUES + 1))
            return 0
        }

        case "${resolution_mode}" in
            auto)
                if ! bt_find_free_port new_port "${reserved_ports[@]}"; then
                    echo "  ✘ ${var}: port ${current} ${reason} — no free port found in 3001-9001"
                    ISSUES=$((ISSUES + 1))
                    return 0
                fi
                ;;
            abort)
                echo "  ✘ ${var}: port ${current} ${reason} — resolve it manually or set BT_AUTO_ASSIGN_PORTS=true"
                ISSUES=$((ISSUES + 1))
                return 0
                ;;
            prompt)
                new_port="$(bootstrap_prompt_port_conflict_resolution "${var}" "${current}" "${reserved_ports[@]}")" || {
                    ISSUES=$((ISSUES + 1))
                    return 0
                }
                ;;
        esac

        new_binding="$(bootstrap_rewrite_binding_port "${current}" "${new_port}")"
        set_env "$var" "$new_binding"
        echo "  ✔ ${var}: ${current} → ${new_binding} (${reason}, reassigned)"
    else
        [[ -z "$(get_env "$var")" ]] && set_env "$var" "$current"
        echo "  ✔ ${var}=${current}"
    fi
}

port_conflict_check() {
    local -a reserved_port_vars=( PORT:3000 )
    local -a port_vars=( APP_PORT:80 APP_SSL_PORT:443 VITE_PORT:5173 FORWARD_DB_PORT:5432 FORWARD_REDIS_PORT:6379 )
    local -a reserved_ports=()
    local entry var default current

    for entry in "${reserved_port_vars[@]}"; do
        var="${entry%%:*}"
        default="${entry##*:}"
        current=$(get_env "$var")
        current="${current:-$default}"
        reserved_ports+=("$(bootstrap_binding_port "${current}")")
    done

    for entry in "${port_vars[@]}"; do
        var="${entry%%:*}"
        default="${entry##*:}"
        _check_port_var "$var" "$default" "${reserved_ports[@]}"
        current=$(get_env "$var")
        current="${current:-$default}"
        reserved_ports+=("$(bootstrap_binding_port "${current}")")
    done
}
