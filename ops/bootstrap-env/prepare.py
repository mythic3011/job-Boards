from __future__ import annotations

import json
import os
import secrets
import tempfile
import base64
from pathlib import Path


def parse_env_file(path: Path) -> dict[str, str]:
    values: dict[str, str] = {}
    if not path.exists():
        return values
    for raw_line in path.read_text(encoding="utf-8").splitlines():
        line = raw_line.strip()
        if not line or line.startswith("#") or "=" not in raw_line:
            continue
        key, value = raw_line.split("=", 1)
        key = key.strip()
        if key:
            values[key] = value
    return values


def atomic_write(path: Path, content: str, mode: int) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    fd, tmp_name = tempfile.mkstemp(prefix=".tmp-", dir=path.parent)
    tmp_path = Path(tmp_name)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as handle:
            handle.write(content)
            handle.flush()
            try:
                os.fsync(handle.fileno())
            except OSError:
                pass
        os.chmod(tmp_path, mode)
        os.replace(tmp_path, path)
        try:
            dir_fd = os.open(path.parent, os.O_RDONLY)
            try:
                os.fsync(dir_fd)
            finally:
                os.close(dir_fd)
        except OSError:
            pass
    finally:
        if tmp_path.exists():
            tmp_path.unlink(missing_ok=True)


def shell_quote(value: str) -> str:
    if "\n" in value or "\r" in value:
        raise SystemExit("newline-bearing values cannot be written to compat.shell.env")
    return "'" + value.replace("'", "'\\''") + "'"


def random_app_key() -> str:
    return "base64:" + base64.b64encode(secrets.token_bytes(32)).decode("ascii")


def random_secret_hex() -> str:
    return secrets.token_hex(32)


def is_valid_laravel_app_key(value: str) -> bool:
    if not value.startswith("base64:"):
        return False

    encoded = value[len("base64:"):]
    try:
        decoded = base64.b64decode(encoded, validate=True)
    except Exception:
        return False

    return len(decoded) == 32


root = Path(os.environ["SCRIPT_DIR"])
resolved_root = root.resolve()
mode = os.environ["PREPARE_MODE"]
contract = json.loads((root / "ops/bootstrap/contract.json").read_text(encoding="utf-8"))
env_file = parse_env_file(root / ".env")

allowed_overrides = set(contract["allowedOverrides"])
protected_values = set(contract["protectedCanonicalValues"])
mode_defaults = contract["modeDefaults"][mode]
injected_keys = {
    item.strip()
    for item in os.environ.get("BT_BOOTSTRAP_INJECTED_KEYS", "").split(",")
    if item.strip()
}


def env_override(key: str) -> str | None:
    if key not in allowed_overrides:
        return None
    if key not in injected_keys:
        return None
    return os.environ.get(key)


def resolve_value(key: str, *, default: str = "", protected: bool = False) -> str:
    env_value = env_override(key)
    file_value = env_file.get(key)
    if protected and env_value and file_value and env_value != file_value:
        raise SystemExit(f"conflicting values for protected key {key}")
    if env_value:
        return env_value
    if file_value:
        return file_value
    return default


state_dir_raw = resolve_value("STATE_DIR", default=mode_defaults["STATE_DIR"], protected=True)
state_dir = Path(state_dir_raw)
if not state_dir.is_absolute():
    state_dir = root / state_dir
state_dir = state_dir.resolve()

runtime_dir = state_dir / "runtime"
rendered_dir = state_dir / "rendered"
persisted_state_path = runtime_dir / contract["outputFilenames"]["persistedState"]
compat_shell_env_path = runtime_dir / contract["outputFilenames"]["compatShellEnv"]

persisted_state: dict[str, str] = {}
if persisted_state_path.exists():
    persisted_state = json.loads(persisted_state_path.read_text(encoding="utf-8"))


def resolve_generated_secret(key: str, generator, validator=None) -> str:
    env_value = env_override(key)
    file_value = env_file.get(key)
    persisted_value = persisted_state.get(key)
    approved_values_raw = [value for value in (env_value, file_value, persisted_value) if value]
    approved_values = approved_values_raw
    if validator is not None:
        approved_values = [value for value in approved_values_raw if validator(value)]

    if len(set(approved_values)) > 1:
        raise SystemExit(f"conflicting values for protected key {key}")
    if approved_values:
        return approved_values[0]

    if approved_values_raw and mode == "production":
        raise SystemExit(f"invalid value for protected key {key}")

    if mode == "production":
        raise SystemExit(f"missing required production secret {key}")
    return generator()


def env_path_value(path: Path) -> str:
    try:
        return path.resolve().relative_to(root).as_posix()
    except ValueError:
        return str(path)


def repo_display_path(path: Path) -> str:
    resolved_path = path.resolve()
    try:
        return resolved_path.relative_to(resolved_root).as_posix()
    except ValueError:
        return str(resolved_path)


app_domain_default = mode_defaults.get("APP_DOMAIN", "")
app_domain = resolve_value("APP_DOMAIN", default=app_domain_default, protected=True)
admin_email = resolve_value("ADMIN_EMAIL", default="", protected=False)
app_env = mode_defaults.get("APP_ENV", "production")

if mode == "production":
    install_guard_enabled = resolve_value("INSTALL_GUARD_ENABLED", default="true", protected=False)
    install_allowed_ips = resolve_value("INSTALL_ALLOWED_IPS", default="", protected=False)
    install_token = resolve_value("INSTALL_TOKEN", default="", protected=False)
else:
    install_guard_enabled = "false"
    install_allowed_ips = ""
    install_token = ""

app_key = resolve_generated_secret("APP_KEY", random_app_key, validator=is_valid_laravel_app_key)
app_previous_keys = resolve_value("APP_PREVIOUS_KEYS", default="", protected=True)
monitoring_password = resolve_generated_secret("MONITORING_PASSWORD", random_secret_hex)
session_secret = resolve_generated_secret("SESSION_SECRET", random_secret_hex)
db_password = resolve_generated_secret("DB_PASSWORD", random_secret_hex)

grafana_secret_file = runtime_dir / "grafana-admin-secret"
prometheus_web_config_file = rendered_dir / "prometheus.web-config.yml"
grafana_datasources_file = rendered_dir / "grafana.datasources.yml"

atomic_write(grafana_secret_file, monitoring_password, 0o600)
atomic_write(persisted_state_path, json.dumps({
    "APP_KEY": app_key,
    "MONITORING_PASSWORD": monitoring_password,
    "SESSION_SECRET": session_secret,
    "DB_PASSWORD": db_password,
}, indent=2) + "\n", 0o600)

compat_values = {
    "APP_DOMAIN": app_domain,
    "APP_URL": f"https://{app_domain}" if app_domain else "",
    "APP_ENV": app_env,
    "ADMIN_EMAIL": admin_email,
    "STATE_DIR": env_path_value(state_dir),
    "BT_STATE_DIR": env_path_value(state_dir),
    "BT_RUNTIME_DIR": env_path_value(runtime_dir),
    "INSTALL_GUARD_ENABLED": install_guard_enabled,
    "INSTALL_ALLOWED_IPS": install_allowed_ips,
    "INSTALL_TOKEN": install_token,
    "APP_KEY": app_key,
    "APP_PREVIOUS_KEYS": app_previous_keys,
    "DB_PASSWORD": db_password,
    "MONITORING_PASSWORD": monitoring_password,
    "SESSION_SECRET": session_secret,
    "PROMETHEUS_WEB_CONFIG_FILE": env_path_value(prometheus_web_config_file),
    "GRAFANA_DATASOURCES_FILE": env_path_value(grafana_datasources_file),
    "GRAFANA_ADMIN_SECRET_FILE": env_path_value(grafana_secret_file),
}

rendered_lines = []
rendered_lines.extend([
    "# Generated file: compat.shell.env",
    "# Purpose: shell-safe runtime compatibility exports for the app and obs bootstrap flows.",
    f"# Repo path: {repo_display_path(compat_shell_env_path)}",
    f"# Absolute path at generation time: {compat_shell_env_path}",
    "# Regenerate via: ./bootstrap-env.sh prepare <lab|demo|production|reset-demo>",
    "",
])
for key, value in compat_values.items():
    rendered_lines.append(f"{key}={shell_quote(value)}")
atomic_write(compat_shell_env_path, "\n".join(rendered_lines) + "\n", 0o600)

print(f"Bootstrap prepare/validate completed for {mode}.")
print(f"compat.shell.env: {compat_shell_env_path}")
print("Prepared runtime compatibility outputs.")
