# Sourced by bootstrap-env.sh. Functions only.

pr2a_contract_file() {
    printf '%s\n' "${SCRIPT_DIR}/ops/bootstrap/contract.json"
}

pr2a_contract_validator() {
    printf '%s\n' "${SCRIPT_DIR}/ops/bootstrap/validate-contract.py"
}

validate_pr2a_contract() {
    python3 "$(pr2a_contract_validator)" "$(pr2a_contract_file)"
}

run_pr2a_prepare() {
    local prepare_mode="$1"
    validate_pr2a_contract

    [[ -f .env.example ]] || { echo "Error: .env.example not found"; exit 1; }
    [[ -f .env ]] || { cp .env.example .env; echo "Created .env from .env.example"; }

    local prepare_script="${SCRIPT_DIR}/ops/bootstrap-env/prepare.py"
    SCRIPT_DIR="${SCRIPT_DIR}" PREPARE_MODE="${prepare_mode}" python3 "${prepare_script}"
}
