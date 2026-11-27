# Sourced by install.sh for mode: ssl-switch

ssl_switch_action() {
    local target_mode=""

    target_mode="$(ssl_switch_target_mode)" || return 1
    export SSL_MODE="${target_mode}"

    BT_STATE_DIR="${INSTALL_BT_STATE_DIR}" \
    BT_RUNTIME_DIR="${INSTALL_BT_STATE_DIR}/runtime" \
    BT_ROOT_ENV_FILE="${ROOT_DIR}/.env" \
    BT_COMPOSE_APP_FILE="${INSTALL_COMPOSE_FILE}" \
    BT_NGINX_CONTAINER="${NGINX_CONTAINER}" \
    SSL_MODE="${target_mode}" \
    "${ROOT_DIR}/ops/bootstrap/bootstrap-nginx-ssl.sh" switch

    if bt_compose_service_running "${INSTALL_COMPOSE_FILE}" nginx; then
        if ! curl -kfsS --max-time 10 "$(app_up_url)" >/dev/null; then
            err "HTTPS health probe failed after ssl-switch at $(app_up_url)"
            return 1
        fi
    fi

    persist_ssl_env_overrides

    write_receipt "ssl-switch" "true" "false" "false" "false" "false"
    print_summary "${SETUP_MODE}"
}

ssl_switch_action
