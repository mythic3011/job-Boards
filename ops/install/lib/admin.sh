# Install admin steps. Sourced by ops/install/lib.sh.

admin_email_input() {
    local default_email="${INSTALL_ADMIN_EMAIL:-admin@example.com}"
    local value="${INSTALL_ADMIN_EMAIL:-}"

    if [[ -n "${value}" ]]; then
        printf '%s\n' "${value}"
        return 0
    fi

    if [[ ! -t 0 ]]; then
        printf '%s\n' "${default_email}"
        return 0
    fi

    read -r -p "Admin email [${default_email}]: " value
    printf '%s\n' "${value:-${default_email}}"
}

admin_name_input() {
    local default_name="${INSTALL_ADMIN_NICKNAME:-System Administrator}"
    local value="${INSTALL_ADMIN_NICKNAME:-}"

    if [[ -n "${value}" ]]; then
        printf '%s\n' "${value}"
        return 0
    fi

    if [[ ! -t 0 ]]; then
        printf '%s\n' "${default_name}"
        return 0
    fi

    read -r -p "Admin name [${default_name}]: " value
    printf '%s\n' "${value:-${default_name}}"
}

admin_password_input() {
    local value="${INSTALL_ADMIN_PASSWORD:-}"
    local password_file="${INSTALL_ADMIN_PASSWORD_FILE:-}"

    if [[ -n "${password_file}" ]]; then
        [[ -r "${password_file}" ]] || {
            err "Admin password file [${password_file}] is not readable."
            return 1
        }
        value="$(<"${password_file}")"
    fi

    if [[ -n "${value}" ]]; then
        printf '%s\n' "${value}"
        return 0
    fi

    if [[ ! -t 0 ]]; then
        err "Admin password is required in non-interactive mode."
        err "Set INSTALL_ADMIN_PASSWORD or INSTALL_ADMIN_PASSWORD_FILE."
        return 1
    fi

    while true; do
        local first=""
        local second=""
        read -r -s -p "Admin password (min 12 chars): " first
        echo ""
        if [[ "${#first}" -lt 12 ]]; then
            err "Password must be at least 12 characters."
            continue
        fi

        read -r -s -p "Confirm password: " second
        echo ""
        if [[ "${first}" != "${second}" ]]; then
            err "Passwords do not match."
            continue
        fi

        printf '%s\n' "${first}"
        return 0
    done
}

run_headless_install() {
    local admin_email="$1"
    local admin_name="$2"
    local admin_password="$3"
    local credential_mode="none"
    local credential_file=""
    local app_name
    local local_app_url
    local timezone

    app_name="${INSTALL_APP_NAME:-$(install_env_value APP_NAME 'Jobs Boards')}"
    local_app_url="$(headless_install_app_url)"
    timezone="${INSTALL_TIMEZONE:-Asia/Hong_Kong}"

    if should_save_credentials; then
        mkdir -p "${INSTALL_OUTPUT_DIR}"
        credential_mode="json"
        credential_file="${INSTALL_OUTPUT_DIR}/headless-install-$(date +%Y%m%d-%H%M%S).json"
    fi

    if [[ "${credential_mode}" == "json" ]]; then
        printf '%s' "${admin_password}" | docker exec -i \
            "${CONTAINER}" \
            php artisan install:headless \
            --admin-email="${admin_email}" \
            --admin-password-file=php://stdin \
            --admin-name="${admin_name}" \
            --app-name="${app_name}" \
            --app-url="${local_app_url}" \
            --timezone="${timezone}" \
            --install-demo-data \
            --credential-output=json > "${credential_file}"
        chmod 600 "${credential_file}"
        echo "Bootstrap credentials saved to ${credential_file}"
    else
        printf '%s' "${admin_password}" | docker exec -i \
            "${CONTAINER}" \
            php artisan install:headless \
            --admin-email="${admin_email}" \
            --admin-password-file=php://stdin \
            --admin-name="${admin_name}" \
            --app-name="${app_name}" \
            --app-url="${local_app_url}" \
            --timezone="${timezone}" \
            --install-demo-data \
            --credential-output=none
    fi
}

postgres_container_id() {
    bt_compose_service_container_id "${INSTALL_COMPOSE_FILE}" postgres
}
