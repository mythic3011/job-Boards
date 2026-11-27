# Sourced by install.sh for mode: reset-demo

reset_demo_action() {
    local admin_email
    local admin_name
    local admin_password

    confirm_or_abort "reset-demo wipes the local database and reseeds demo data. Continue?" || return 1
    admin_email="$(admin_email_input)" || return 1
    admin_name="$(admin_name_input)" || return 1
    admin_password="$(admin_password_input)" || return 1
    prepare_runtime_inputs
    start_containers
    enter_maintenance
    app php artisan migrate:fresh --force
    run_headless_install "${admin_email}" "${admin_name}" "${admin_password}"
    build_assets
    refresh_application_caches
    leave_maintenance
    write_receipt "reset-demo" "true" "true" "true" "true" "true"
    print_summary "${SETUP_MODE}"
}

reset_demo_action
