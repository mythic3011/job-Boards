# Sourced by install.sh for mode: seed-admin

seed_admin() {
    require_running_container || return 1
    seed_roles

    local admin_email
    local admin_name
    local admin_password

    admin_email="$(admin_email_input)" || return 1
    admin_name="$(admin_name_input)" || return 1
    admin_password="$(admin_password_input)" || return 1

    printf '%s' "${admin_password}" | docker exec -i \
        "${CONTAINER}" \
        php artisan admin:create \
        --email="${admin_email}" \
        --name="${admin_name}" \
        --password-file=php://stdin

    app php artisan optimize:clear
    write_receipt "seed-admin" "true" "false" "false" "true" "false"
    echo "Admin bootstrap completed for ${admin_email}."
}

seed_admin
print_summary "${SETUP_MODE}"
