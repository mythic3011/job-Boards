# Sourced by install.sh for mode: reset

reset_action() {
    confirm_or_abort "Reset mode wipes the local database. Continue?" || return 1
    prepare_runtime_inputs
    start_containers
    enter_maintenance
    app php artisan migrate:fresh --force
    seed_roles
    build_assets
    refresh_application_caches
    leave_maintenance
    write_receipt "reset" "true" "true" "false" "false" "true"
    print_summary "${SETUP_MODE}"
}

reset_action
