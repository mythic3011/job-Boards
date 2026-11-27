# Sourced by bootstrap-env.sh. Runs the secret bootstrap body.

[[ -f .env.example ]] || { echo "Error: .env.example not found"; exit 1; }
[[ -f .env ]] || { cp .env.example .env; echo "Created .env from .env.example"; }

# ─── Test mode ────────────────────────────────────────────────────────────────
if [[ "$MODE" == "test" ]]; then
    echo ""
    echo "═══════════════════════════════════════"
    echo " Test Environment Sync"
    echo "═══════════════════════════════════════"

    APP_KEY=$(get_env APP_KEY)
    DB_PASSWORD=$(get_env DB_PASSWORD)

    [[ -z "$APP_KEY"    ]] && { echo "  ✘ APP_KEY not found in .env — run './bootstrap-env.sh dev' first"; exit 1; }
    [[ -z "$DB_PASSWORD" ]] && { echo "  ✘ DB_PASSWORD not found in .env — run './bootstrap-env.sh dev' first"; exit 1; }

    # NOTE: .env.testing reuses APP_KEY (required for consistent encryption) and
    # DB_PASSWORD (required for the shared ephemeral test container).
    # If your CI uses isolated containers, inject separate credentials there instead.
    cat > .env.testing <<EOF
APP_NAME=Laravel
APP_ENV=testing
APP_KEY=${APP_KEY}
APP_DEBUG=true
APP_URL=http://localhost

DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=testing
DB_USERNAME=jobs_user
DB_PASSWORD=${DB_PASSWORD}

CACHE_STORE=array
SESSION_DRIVER=array
QUEUE_CONNECTION=sync
MAIL_MAILER=array

INSTALL_ALLOWED_IPS=
INSTALL_TOKEN=

BCRYPT_ROUNDS=4
EOF

    echo "  ✔ .env.testing synced"
    echo ""
    echo "✔ Test environment ready"
    exit 0
fi

# ─── Detect running postgres (dev only) ──────────────────────────────────────
# Check by compose project label rather than image name to avoid false positives
# from unrelated postgres containers.
POSTGRES_RUNNING=false
if [[ "$MODE" == "dev" ]]; then
    PROJECT_NAME=$(get_env COMPOSE_PROJECT_NAME)
    PROJECT_NAME="${PROJECT_NAME:-jobboard}"
    if docker ps \
        --filter "label=com.docker.compose.project=${PROJECT_NAME}" \
        --filter "label=com.docker.compose.service=postgres" \
        --format '{{.Names}}' 2>/dev/null | grep -q .; then
        POSTGRES_RUNNING=true
    fi
fi

echo ""
echo "═══════════════════════════════════════"
echo " Security Bootstrap — ${MODE} mode"
echo "═══════════════════════════════════════"

if [[ "$MODE" == "production" ]]; then
    echo ""
    echo "⚠ Production mode: all secrets will be regenerated."
    BACKUP_DATE=$(date -u +%Y%m%d-%H%M%S 2>/dev/null || date +%Y%m%d-%H%M%S)
    cp .env ".env.backup.${BACKUP_DATE}"
    echo "  Existing .env backed up to .env.backup.${BACKUP_DATE}"
fi

# ── 1. Boolean security settings ──────────────────────────────────────────────
echo ""
echo "── Boolean security settings ──"

while IFS= read -r line; do
    [[ "$line" =~ ^#.*$|^$ ]] && continue
    [[ "$line" =~ ^([A-Z_][A-Z0-9_]*)= ]] || continue
    var="${BASH_REMATCH[1]}"
    val=$(get_env "$var")
    if is_misconfigured "$val" "$var"; then
        case "$var" in
            SESSION_ENCRYPT|SESSION_SECURE_COOKIE) set_env "$var" "true"  ;;
            APP_DEBUG)                             set_env "$var" "false" ;;
        esac
    fi
done < .env.example

if [[ "$MODE" == "production" ]]; then
    set_env "APP_ENV"   "production"
    set_env "APP_DEBUG" "false"
    set_env "LOG_LEVEL" "error"
fi

# ── 2. Secret generation ───────────────────────────────────────────────────────
echo ""
echo "── Secret generation ──"

while IFS= read -r line; do
    [[ "$line" =~ ^#.*$|^$ ]] && continue
    [[ "$line" =~ ^([A-Z_][A-Z0-9_]*)= ]] || continue
    var="${BASH_REMATCH[1]}"

    is_derived_var "$var" && continue  # handled separately

    val=$(get_env "$var")

    if [[ "$MODE" == "production" ]] && is_secret_var "$var"; then
        generate_for_var "$var"
    elif is_weak "$val" "$var"; then
        if [[ "$var" == "DB_PASSWORD" && "$POSTGRES_RUNNING" == "true" ]]; then
            echo "  ⚠ DB_PASSWORD is weak but project postgres is running — skipping (fix manually)"
        else
            generate_for_var "$var"
        fi
    fi
done < .env.example

if is_weak "$(get_env APP_KEY)" "APP_KEY"; then
    generate_for_var APP_KEY
fi

# ── 3. Monitoring credentials ──────────────────────────────────────────────────
echo ""
echo "── Monitoring credentials ──"

MONITORING_PASSWORD_VAL=$(get_env MONITORING_PASSWORD)
if [[ "$MODE" == "production" ]] || is_weak "$MONITORING_PASSWORD_VAL" "MONITORING_PASSWORD"; then
    set_env "MONITORING_PASSWORD" "$(gen_mon_pass)"
    MPW=$(get_env MONITORING_PASSWORD)
else
    MPW="$MONITORING_PASSWORD_VAL"
    echo "  ✔ MONITORING_PASSWORD already set"
fi

# Identifier — only set if absent, never randomize
MONITORING_USER=$(get_env MONITORING_ADMIN_USERNAME)
if [[ -z "$MONITORING_USER" ]]; then
    set_env "MONITORING_ADMIN_USERNAME" "admin"
    MONITORING_USER="admin"
else
    echo "  ✔ MONITORING_ADMIN_USERNAME already set (${MONITORING_USER})"
fi

# Bcrypt hash — regenerate if missing, invalid, stale, or production mode
EXISTING_HASH_RAW=$(get_env MONITORING_PASSWORD_HASH)
EXISTING_HASH=$(bt_normalize_compose_dollars "$EXISTING_HASH_RAW")
HASH_MISMATCH=false
if [[ -n "$EXISTING_HASH" ]] && bt_is_valid_bcrypt_hash "$EXISTING_HASH"; then
    if ! bt_bcrypt_hash_matches "$EXISTING_HASH" "$MPW"; then
        HASH_MISMATCH=true
    fi
fi

if [[ -z "$EXISTING_HASH" ]] || ! bt_is_valid_bcrypt_hash "$EXISTING_HASH" || [[ "$MODE" == "production" ]] || [[ "$HASH_MISMATCH" == "true" ]]; then
    echo "  Generating bcrypt hash for MONITORING_PASSWORD..."
    HASH=$(bt_bcrypt_hash "$MONITORING_USER" "$MPW") \
        && set_env "MONITORING_PASSWORD_HASH" "$(bt_escape_compose_dollars "$HASH")" \
        || echo "  ✘ bcrypt hash generation failed — set MONITORING_PASSWORD_HASH manually"
else
    EXPECTED_ESCAPED_HASH=$(bt_escape_compose_dollars "$EXISTING_HASH")
    if [[ "$EXISTING_HASH_RAW" != "$EXPECTED_ESCAPED_HASH" ]]; then
        set_env "MONITORING_PASSWORD_HASH" "$EXPECTED_ESCAPED_HASH"
        echo "  ✔ MONITORING_PASSWORD_HASH normalized for Docker Compose"
    else
        echo "  ✔ MONITORING_PASSWORD_HASH already valid"
    fi
fi

# Prometheus password hash — derive from an explicit override or the canonical monitoring password
PROMETHEUS_SOURCE_KEY="PROMETHEUS_PASSWORD"
PROMETHEUS_PW=$(get_env PROMETHEUS_PASSWORD)
if [[ -z "$PROMETHEUS_PW" ]]; then
    PROMETHEUS_SOURCE_KEY="MONITORING_PASSWORD"
    PROMETHEUS_PW="$MPW"
fi

if [[ -n "$PROMETHEUS_PW" ]]; then
    EXISTING_PROM_HASH_RAW=$(get_env PROMETHEUS_PASSWORD_HASH)
    EXISTING_PROM_HASH=$(bt_normalize_compose_dollars "$EXISTING_PROM_HASH_RAW")
    PROM_HASH_MISMATCH=false
    if [[ -n "$EXISTING_PROM_HASH" ]] && bt_is_valid_bcrypt_hash "$EXISTING_PROM_HASH"; then
        if ! bt_bcrypt_hash_matches "$EXISTING_PROM_HASH" "$PROMETHEUS_PW"; then
            PROM_HASH_MISMATCH=true
        fi
    fi

    if [[ -z "$EXISTING_PROM_HASH" ]] || ! bt_is_valid_bcrypt_hash "$EXISTING_PROM_HASH" || [[ "$MODE" == "production" ]] || [[ "$PROM_HASH_MISMATCH" == "true" ]]; then
        echo "  Generating bcrypt hash for PROMETHEUS_PASSWORD_HASH from ${PROMETHEUS_SOURCE_KEY}..."
        HASH=$(bt_bcrypt_hash "admin" "$PROMETHEUS_PW") \
            && set_env "PROMETHEUS_PASSWORD_HASH" "$(bt_escape_compose_dollars "$HASH")" \
            || echo "  ✘ bcrypt hash generation failed — set PROMETHEUS_PASSWORD_HASH manually"
    else
        EXPECTED_PROM_ESCAPED_HASH=$(bt_escape_compose_dollars "$EXISTING_PROM_HASH")
        if [[ "$EXISTING_PROM_HASH_RAW" != "$EXPECTED_PROM_ESCAPED_HASH" ]]; then
            set_env "PROMETHEUS_PASSWORD_HASH" "$EXPECTED_PROM_ESCAPED_HASH"
            echo "  ✔ PROMETHEUS_PASSWORD_HASH normalized for Docker Compose"
        else
            echo "  ✔ PROMETHEUS_PASSWORD_HASH already valid"
        fi
    fi
else
    echo "  ⚠ no monitoring password source available — skipping PROMETHEUS_PASSWORD_HASH generation"
fi

# Grafana admin secret file — materialize from an explicit override or the canonical monitoring password
GRAFANA_SOURCE_KEY="GRAFANA_PASSWORD"
GRAFANA_SECRET_VALUE=$(get_env GRAFANA_PASSWORD)
if [[ -z "$GRAFANA_SECRET_VALUE" ]]; then
    GRAFANA_SOURCE_KEY="MONITORING_PASSWORD"
    GRAFANA_SECRET_VALUE="$MPW"
fi

GRAFANA_SECRET_FILE=$(get_env GRAFANA_ADMIN_SECRET_FILE)
if [[ -z "$GRAFANA_SECRET_FILE" ]]; then
    BOOTSTRAP_BT_STATE_DIR="$(get_env BT_STATE_DIR)"
    GRAFANA_SECRET_FILE="$(BT_STATE_DIR="${BOOTSTRAP_BT_STATE_DIR}" bt_config_resolve_key GRAFANA_ADMIN_SECRET_FILE)"
    set_env "GRAFANA_ADMIN_SECRET_FILE" "${GRAFANA_SECRET_FILE}"
fi

if [[ -n "$GRAFANA_SECRET_VALUE" ]]; then
    mkdir -p "$(dirname "${GRAFANA_SECRET_FILE}")"
    CURRENT_GRAFANA_SECRET="$(cat "${GRAFANA_SECRET_FILE}" 2>/dev/null || true)"
    if [[ ! -f "${GRAFANA_SECRET_FILE}" ]] || [[ "$MODE" == "production" ]] || [[ "${CURRENT_GRAFANA_SECRET}" != "${GRAFANA_SECRET_VALUE}" ]]; then
        printf '%s' "${GRAFANA_SECRET_VALUE}" > "${GRAFANA_SECRET_FILE}"
        chmod 600 "${GRAFANA_SECRET_FILE}"
        echo "  ✔ GRAFANA_ADMIN_SECRET_FILE materialized from ${GRAFANA_SOURCE_KEY}"
    else
        echo "  ✔ GRAFANA_ADMIN_SECRET_FILE already matches ${GRAFANA_SOURCE_KEY}"
    fi
else
    echo "  ⚠ no monitoring password source available — skipping GRAFANA_ADMIN_SECRET_FILE materialization"
fi

# Session secret — server-side only, never exposed to frontend
SESSION_SECRET_VAL=$(get_env SESSION_SECRET)
if [[ -z "$SESSION_SECRET_VAL" || "$MODE" == "production" ]]; then
    set_env "SESSION_SECRET" "$(gen_secret)"
else
    echo "  ✔ SESSION_SECRET already set"
fi

# ── 4. Frontend public config (no secrets) ────────────────────────────────────
FRONTEND_ENV="docker/auth-service/frontend/.env"
if [[ -d "docker/auth-service/frontend" ]]; then
    echo ""
    echo "── Frontend public config ──"
    # Only public, non-secret vars. SESSION_SECRET stays server-side.
    cat > "$FRONTEND_ENV" <<'EOF'
VITE_AUTH_VERIFY=/monitoring/auth/verify
VITE_AUTH_CHECK=/monitoring/auth/check
VITE_REDIRECT_DEFAULT=/monitoring/grafana/
EOF
    echo "  ✔ docker/auth-service/frontend/.env written (public vars only)"
fi

# ── 5. Port conflict auto-fix ─────────────────────────────────────────────────
echo ""
echo "── Port conflict check ──"
