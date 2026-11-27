# Sourced by install.sh for mode: test-prepare

prepare_test_environment() {
    require_running_container || return 1

    echo "Setting up testing environment..."
    ./bootstrap-env.sh test

    local postgres_container
    local db_user
    local test_db_name

    postgres_container="$(postgres_container_id)"
    [[ -n "${postgres_container}" ]] || {
        err "Postgres service container could not be resolved from ${INSTALL_COMPOSE_FILE}."
        return 1
    }

    db_user="$(install_env_value DB_USERNAME postgres)"
    test_db_name="$(bt_env_file_value "${ROOT_DIR}/.env.testing" DB_DATABASE 2>/dev/null || true)"
    test_db_name="$(normalize_env_value "${test_db_name}")"
    test_db_name="${test_db_name:-testing}"

    validate_postgres_identifier "DB_USERNAME" "${db_user}" || return 1
    validate_postgres_identifier "DB_DATABASE" "${test_db_name}" || return 1

    echo "Creating testing database..."
    docker exec "${postgres_container}" psql -U "${db_user}" -d postgres -c "CREATE DATABASE ${test_db_name};" 2>/dev/null || echo "  (${test_db_name} database already exists)"

    write_receipt "test-prepare" "true" "false" "false" "false" "false"

    echo ""
    echo "Testing environment ready."
    echo "Run full PostgreSQL tests with: docker exec ${CONTAINER} composer test"
}

prepare_test_environment
