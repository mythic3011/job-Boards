# Sourced by bootstrap-env.sh. Runs the final audit.

while IFS= read -r line; do
    [[ "$line" =~ ^#.*$|^$ ]] && continue
    [[ "$line" =~ ^([A-Z_][A-Z0-9_]*)= ]] || continue
    var="${BASH_REMATCH[1]}"
    val=$(get_env "$var")
    audit_env_var "$var" "$val"
done < .env.example

if [[ "$MODE" == "production" ]]; then
    echo ""
    echo "── Production-only checks ──"
    APP_ENV_VAL=$(get_env APP_ENV)
    LOG_LEVEL_VAL=$(get_env LOG_LEVEL)

    [[ "$APP_ENV_VAL" == "production" ]] \
        && echo "  ✔ APP_ENV=production" \
        || { echo "  ✘ APP_ENV must be 'production' (currently: '${APP_ENV_VAL}')"; ISSUES=$((ISSUES+1)); }

    [[ "$LOG_LEVEL_VAL" == "error" || "$LOG_LEVEL_VAL" == "warning" ]] \
        && echo "  ✔ LOG_LEVEL=${LOG_LEVEL_VAL}" \
        || { echo "  ✘ LOG_LEVEL should be 'error' in production (currently: '${LOG_LEVEL_VAL}')"; ISSUES=$((ISSUES+1)); }

    CROWDSEC_KEY=$(get_env CROWDSEC_ENROLL_KEY)
    [[ -z "$CROWDSEC_KEY" ]] \
        && echo "  ⚠ CROWDSEC_ENROLL_KEY not set — set manually from app.crowdsec.net" \
        || echo "  ✔ CROWDSEC_ENROLL_KEY set"
fi

echo ""
if [[ $ISSUES -gt 0 ]]; then
    echo "⚠ ${ISSUES} issue(s) remaining — review manually"
    exit 1
else
    echo "✔ All security checks passed"
    if [[ "$MODE" == "production" ]]; then
        echo ""
        echo "Next steps:"
        echo "  1. Set CROWDSEC_ENROLL_KEY manually if using CrowdSec Console"
        echo "  2. Distribute new DB_PASSWORD to any external DB connections"
        echo "  3. Restart all services: docker compose down && docker compose up -d"
        echo "  4. Delete .env.backup.* after verifying deployment"
    fi
fi
