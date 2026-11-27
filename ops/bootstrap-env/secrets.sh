# Sourced by bootstrap-env.sh. Secret helper functions only.

# ─── Env helpers (safe for all special chars) ─────────────────────────────────
# get_env: always returns empty string on missing key (never exits under set -e)
get_env() {
    grep -m1 "^${1}=" .env 2>/dev/null | cut -d'=' -f2- || true
}

# set_env: atomic read-modify-write — portable across macOS and Linux.
# All logic delegated to Python so we avoid sed delimiter collisions (base64
# contains /+=) and partial-write on crash (write tmp → os.replace is atomic).
set_env() {
    local var="$1" val="$2"
    BOOTSTRAP_ENV_SET_KEY="$var" \
    BOOTSTRAP_ENV_SET_VALUE="$val" \
    python3 - <<'PYEOF'
import re, os, tempfile

var = os.environ['BOOTSTRAP_ENV_SET_KEY']
val = os.environ['BOOTSTRAP_ENV_SET_VALUE']
path = '.env'
target_path = os.path.realpath(path) if os.path.islink(path) else path

with open(target_path, 'r') as f:
    content = f.read()

pattern = r'^' + re.escape(var) + r'=.*$'
if re.search(pattern, content, flags=re.MULTILINE):
    content = re.sub(pattern, var + '=' + val, content, flags=re.MULTILINE)
else:
    content = content.rstrip('\n') + '\n' + var + '=' + val + '\n'

# Write to a sibling tmp file then atomically rename — crash-safe
dir_ = os.path.dirname(os.path.abspath(target_path))
fd, tmp = tempfile.mkstemp(dir=dir_)
try:
    with os.fdopen(fd, 'w') as f:
        f.write(content)
    os.replace(tmp, target_path)   # atomic on POSIX; works on macOS + Linux
except Exception:
    os.unlink(tmp)
    raise
PYEOF
    echo "  ✔ ${var} updated"
}

# ─── Generators ───────────────────────────────────────────────────────────────
gen_secret()  { openssl rand -hex 32; }
gen_app_key() { echo "base64:$(openssl rand -base64 32)"; }
gen_pass()    { openssl rand -base64 48 | tr -d '=+/' | cut -c1-"${1:-32}"; }
gen_db_pass() { gen_pass 32; }
gen_mon_pass(){ gen_pass 24; }

gen_uuid() {
    cat /proc/sys/kernel/random/uuid 2>/dev/null \
    || python3 -c "import uuid; print(uuid.uuid4())" 2>/dev/null \
    || printf '%08x-%04x-4%03x-%04x-%012x\n' \
        $((RANDOM * RANDOM)) $RANDOM $((RANDOM & 0xfff)) \
        $((0x8000 | (RANDOM & 0x3fff))) $((RANDOM * RANDOM * RANDOM))
}

# bt_bcrypt_hash (from common.sh) generates the hash directly — no "user:hash" stripping needed.

# ─── Boolean misconfiguration detection ──────────────────────────────────────
is_misconfigured() {
    local val="$1" var="$2"
    case "$var" in
        SESSION_ENCRYPT)       [[ "$val" != "true"  ]] && return 0 ;;
        APP_DEBUG)             [[ "$val" != "false" ]] && return 0 ;;
        SESSION_SECURE_COOKIE) [[ "$val" != "true"  ]] && return 0 ;;
    esac
    return 1
}

# ─── Variable classification ──────────────────────────────────────────────────
# Secret vars: generated/rotated by this script
is_secret_var() {
    [[ "$1" =~ (SECRET|KEY|TOKEN|PASSWORD)$ ]] && return 0
    [[ "$1" == "APP_KEY" ]] && return 0
    return 1
}

# Identifier vars: human-readable, never randomly generated
is_identifier_var() {
    [[ "$1" == "MONITORING_ADMIN_USERNAME" ]] && return 0
    return 1
}

# Derived vars: produced from other secrets, skip standard weak-check
is_derived_var() {
    [[ "$1" == "MONITORING_PASSWORD_HASH" ]] && return 0
    [[ "$1" == "PROMETHEUS_PASSWORD_HASH" ]] && return 0
    [[ "$1" == "GRAFANA_ADMIN_SECRET_FILE" ]] && return 0
    return 1
}

# Optional override vars: intentionally empty unless an operator provides them
is_optional_var() {
    case "$1" in
        GRAFANA_PASSWORD|PROMETHEUS_PASSWORD|CROWDSEC_ENROLL_KEY) return 0 ;;
    esac
    return 1
}

# AWS credential vars that should remain empty for local stacks
is_local_only_aws_var() {
    [[ "$1" == AWS_* ]] \
    && [[ "$1" != "AWS_DEFAULT_REGION" ]] \
    && [[ "$1" != "AWS_USE_PATH_STYLE_ENDPOINT" ]] \
    && return 0
    return 1
}

# ─── Weak value detection ─────────────────────────────────────────────────────
is_weak() {
    local val="$1" var="$2"

    # Booleans handled by is_misconfigured
    [[ "$var" =~ ^(APP_DEBUG|SESSION_ENCRYPT|SESSION_SECURE_COOKIE|AWS_USE_PATH_STYLE_ENDPOINT)$ ]] && return 1

    # AWS local-stack vars should be empty
    if is_local_only_aws_var "$var"; then
        [[ -n "$val" ]] && return 0
        return 1
    fi

    # Never check derived or identifier vars here
    is_derived_var "$var"    && return 1
    is_identifier_var "$var" && return 1

    [[ -z "$val" ]] && return 0

    if is_secret_var "$var"; then
        local placeholders=(secret password null changeme example default test
                            your_secret your_key replace_me todo)
        local lower_val
        lower_val=$(printf '%s' "$val" | tr '[:upper:]' '[:lower:]')
        for p in "${placeholders[@]}"; do
            [[ "$lower_val" == "$p" ]] && return 0
        done
        if [[ "$var" == "APP_KEY" ]]; then
            [[ ! "$val" =~ ^base64:[A-Za-z0-9+/=]{43,}$ ]] && return 0
        fi
        [[ ${#val} -lt 24 ]] && return 0
    fi

    return 1
}

# bt_is_valid_bcrypt_hash, bt_bcrypt_hash_matches, bt_normalize_compose_dollars,
# bt_escape_compose_dollars — all provided by common.sh (sourced above).

# ─── Per-variable generator ──────────────────────────────────────────────────
generate_for_var() {
    local var="$1" new=""
    case "$var" in
        APP_KEY)              new=$(gen_app_key)  ;;
        DB_PASSWORD)          new=$(gen_db_pass)  ;;
        REDIS_PASSWORD)       new=$(gen_secret)   ;;
        SESSION_SECRET)       new=$(gen_secret)   ;;
        MONITORING_PASSWORD)  new=$(gen_mon_pass) ;;
        GRAFANA_PASSWORD|PROMETHEUS_PASSWORD)
            # Advanced monitoring overrides stay unset unless explicitly provided.
            return ;;
        MONITORING_ADMIN_USERNAME)
            # Identifier: set to 'admin' only if currently empty; never randomize
            local cur
            cur=$(get_env "$var")
            if [[ -z "$cur" ]]; then
                set_env "$var" "admin"
            else
                echo "  ✔ ${var} already set (${cur})"
            fi
            return ;;
        MONITORING_PASSWORD_HASH)
            # Derived — regenerated separately after MONITORING_PASSWORD is set
            return ;;
        CROWDSEC_ENROLL_KEY)
            echo "  ⚠ CROWDSEC_ENROLL_KEY — manual setup required (app.crowdsec.net)"
            return ;;
        AWS_*)
            set_env "$var" ""
            return ;;
        *UUID*)               new=$(gen_uuid)     ;;
        *SECRET*|*KEY*|*TOKEN*|*PASSWORD*) new=$(gen_secret) ;;
    esac
    [[ -n "$new" ]] && set_env "$var" "$new" || true
}

# Compose's own project name: COMPOSE_PROJECT_NAME, otherwise the directory name.
compose_project_name() {
    local name
    name=$(get_env COMPOSE_PROJECT_NAME)
    if [[ -z "$name" ]]; then
        name=$(basename "$PWD")
    fi
    printf '%s' "$name" | tr '[:upper:]' '[:lower:]' | sed 's/[^a-z0-9_-]/-/g'
}

# True when this project's postgres data already exists, including a stopped
# container or a volume left behind by `docker compose down`.
postgres_data_exists() {
    local project volume names
    project=$(compose_project_name)
    volume="${project}_sail-postgres"
    if docker volume inspect "$volume" >/dev/null 2>&1; then
        return 0
    fi
    names=$(docker ps -a \
        --filter "label=com.docker.compose.project=${project}" \
        --filter "label=com.docker.compose.service=postgres" \
        --format '{{.Names}}' 2>/dev/null || true)
    [[ -n "$names" ]]
}

ensure_dev_db_password() {
    local db_pass
    [[ "${MODE:-}" == "dev" ]] || return 0
    db_pass=$(get_env DB_PASSWORD)
    if postgres_data_exists; then
        if [[ -z "$db_pass" ]]; then
            echo "  ✘ DB_PASSWORD is empty, but postgres data already exists" >&2
            return 1
        fi
        if is_weak "$db_pass" "DB_PASSWORD"; then
            echo "  ⚠ DB_PASSWORD is weak, but postgres data already exists — leaving the current password unchanged"
        fi
        verify_postgres_password_if_running || return
        return
    fi
    if is_weak "$db_pass" "DB_PASSWORD"; then
        generate_for_var DB_PASSWORD
    fi
}

verify_postgres_password_if_running() {
    local project line id status db_user db_name db_pass
    project=$(compose_project_name)
    line=$(docker ps -a \
        --filter "label=com.docker.compose.project=${project}" \
        --filter "label=com.docker.compose.service=postgres" \
        --format '{{.ID}} {{.Status}}' 2>/dev/null | head -n 1 || true)
    [[ -z "$line" ]] && return 0
    id=${line%% *}
    status=${line#* }
    case "$status" in
        Up*) ;;
        *) return 0 ;;
    esac
    db_pass=$(get_env DB_PASSWORD)
    db_user=$(get_env DB_USERNAME)
    db_name=$(get_env DB_DATABASE)
    db_user=${db_user:-jobs_user}
    db_name=${db_name:-jobs_boards}
    if ! docker exec -e PGPASSWORD="$db_pass" "$id" \
        psql -U "$db_user" -d "$db_name" -c 'SELECT 1' >/dev/null 2>&1; then
        echo "  ✘ DB_PASSWORD does not match the existing postgres data" >&2
        return 1
    fi
}
