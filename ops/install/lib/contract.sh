# Install contract steps. Sourced by ops/install/lib.sh.

contract_file() {
    printf '%s\n' "${ROOT_DIR}/ops/bootstrap/contract.json"
}

contract_validator() {
    printf '%s\n' "${ROOT_DIR}/ops/bootstrap/validate-contract.py"
}

ensure_contract_reader() {
    if command -v python3 >/dev/null 2>&1; then
        return 0
    fi

    if command -v jq >/dev/null 2>&1; then
        return 0
    fi

    err "Missing contract reader dependency. Install python3 or jq."
    exit 1
}

validate_install_contract() {
    ensure_contract_reader
    if command -v python3 >/dev/null 2>&1; then
        python3 "$(contract_validator)" "$(contract_file)"
        return 0
    fi

    jq empty "$(contract_file)" >/dev/null
}

contract_json_get() {
    local path_expression="$1"
    ensure_contract_reader
    if command -v python3 >/dev/null 2>&1; then
        python3 - "$(contract_file)" "${path_expression}" <<'PY'
import json
import sys

payload = json.load(open(sys.argv[1], encoding="utf-8"))
value = payload
for part in sys.argv[2].split('.'):
    value = value[part]
if isinstance(value, bool):
    print("true" if value else "false")
elif isinstance(value, (dict, list)):
    print(json.dumps(value))
else:
    print(value)
PY
        return 0
    fi

    jq -r ".${path_expression}" "$(contract_file)"
}

