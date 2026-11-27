# Sourced by install.sh for mode: verify

verify_combined_stack() {
    require_running_container || return 1

    local status=0
    local nginx_state="unknown"
    local postgres_state="unknown"
    local redis_state="unknown"

    if bt_compose_service_healthy "${INSTALL_COMPOSE_FILE}" nginx; then
        nginx_state="healthy"
    else
        nginx_state="unhealthy"
        status=1
    fi

    if bt_compose_service_healthy "${INSTALL_COMPOSE_FILE}" postgres; then
        postgres_state="healthy"
    else
        postgres_state="unhealthy"
        status=1
    fi

    if bt_compose_service_healthy "${INSTALL_COMPOSE_FILE}" redis; then
        redis_state="healthy"
    else
        redis_state="unhealthy"
        status=1
    fi

    if curl -kfsS --max-time 10 "$(app_up_url)" >/dev/null; then
        :
    else
        err "HTTPS health probe failed at $(app_up_url)"
        status=1
    fi

    echo "nginx: ${nginx_state}"
    echo "postgres: ${postgres_state}"
    echo "redis: ${redis_state}"

    write_receipt "verify" "true" "false" "false" "false" "false"
    return "${status}"
}

verify_combined_stack
print_summary "${SETUP_MODE}"
