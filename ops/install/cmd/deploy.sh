# Sourced by install.sh for mode: deploy

deploy_action() {
    prepare_runtime_inputs
    start_containers
    enter_maintenance
    app php artisan migrate --force
    seed_roles
    build_assets
    refresh_application_caches
    leave_maintenance
    write_receipt "deploy" "true" "true" "false" "false" "false"
    print_summary "${SETUP_MODE}"
}

deploy_action
