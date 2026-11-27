# Sourced by bootstrap-env.sh. Audit functions only.

audit_secret() {
    local var="$1"
    local val
    val=$(get_env "$var")
    if is_weak "$val" "$var" || is_misconfigured "$val" "$var"; then
        echo "  ✘ ${var} — weak or misconfigured"
        ISSUES=$((ISSUES + 1))
    else
        echo "  ✔ ${var} — ok (len: ${#val})"
    fi
}

audit_bcrypt() {
    local var="$1"
    local val
    val=$(bt_normalize_compose_dollars "$(get_env "$var")")
    if bt_is_valid_bcrypt_hash "$val"; then
        echo "  ✔ ${var} — valid bcrypt hash"
    else
        echo "  ✘ ${var} — missing or invalid bcrypt hash"
        ISSUES=$((ISSUES + 1))
    fi
}

audit_identifier() {
    local var="$1"
    local val
    val=$(get_env "$var")
    if [[ -n "$val" ]]; then
        echo "  ✔ ${var} — set (${val})"
    else
        echo "  ✘ ${var} — not set"
        ISSUES=$((ISSUES + 1))
    fi
}

audit_optional_secret() {
    local var="$1"
    local val
    val=$(get_env "$var")
    if [[ -z "$val" ]]; then
        echo "  - ${var} — not set (advanced override inactive)"
        return 0
    fi

    if is_weak "$val" "$var" || is_misconfigured "$val" "$var"; then
        echo "  ✘ ${var} — weak or misconfigured"
        ISSUES=$((ISSUES + 1))
    else
        echo "  ✔ ${var} — ok (len: ${#val})"
    fi
}

audit_secret_file() {
    local var="$1"
    local path
    path=$(get_env "$var")
    if [[ -n "$path" && -r "$path" ]]; then
        echo "  ✔ ${var} — readable file (${path})"
    else
        echo "  ✘ ${var} — missing or unreadable file"
        ISSUES=$((ISSUES + 1))
    fi
}

audit_inactive_local_stack_secret() {
    local var="$1"
    echo "  - ${var} — not audited (local stack feature inactive)"
}

audit_env_var() {
    local var="$1"
    local val="${2:-}"

    if [[ "$var" == "GRAFANA_ADMIN_SECRET_FILE" ]]; then
        audit_secret_file "$var"
    elif is_local_only_aws_var "$var"; then
        audit_inactive_local_stack_secret "$var"
    elif is_derived_var "$var"; then
        audit_bcrypt "$var"
    elif is_identifier_var "$var"; then
        audit_identifier "$var"
    elif is_optional_var "$var"; then
        audit_optional_secret "$var"
    elif is_secret_var "$var"; then
        audit_secret "$var"
    elif is_misconfigured "$val" "$var"; then
        audit_secret "$var"
    fi
}
