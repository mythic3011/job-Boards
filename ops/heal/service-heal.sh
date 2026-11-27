#!/bin/sh
# Revive labeled jobs-board services after a short outage.
# Docker's unless-stopped policy does not start a container again after
# `docker stop` or `docker kill` while the daemon stays up, and it does not
# restart a container that is still running but unhealthy.
# This process only starts or restarts containers carrying
# dev.jobs-boards.heal=true. It does not create containers or change config.
# Stop this process before maintenance that must stay down.
set -eu

interval="${HEAL_INTERVAL_SECONDS:-10}"
cooldown="${HEAL_COOLDOWN_SECONDS:-30}"
state_dir="${HEAL_STATE_DIR:-/tmp/jobs-boards-heal}"
label_filter="${HEAL_LABEL:-dev.jobs-boards.heal=true}"

is_uint() {
    case "$1" in
        ''|*[!0-9]*) return 1 ;;
    esac
}

is_id() {
    case "$1" in
        *[!A-Za-z0-9_.-]*) return 1 ;;
        '') return 1 ;;
    esac
}

is_uint "$interval" || {
    echo "heal: invalid interval" >&2
    exit 2
}
is_uint "$cooldown" || {
    echo "heal: invalid cooldown" >&2
    exit 2
}

mkdir -p "$state_dir"
chmod 700 "$state_dir"

now_epoch() {
    date +%s
}

cooled_down() {
    last_file="$state_dir/$1"
    if [ ! -f "$last_file" ]; then
        return 0
    fi
    last=$(cat "$last_file" 2>/dev/null || echo 0)
    is_uint "$last" || return 0
    now=$(now_epoch)
    if [ $((now - last)) -ge "$cooldown" ]; then
        return 0
    fi
    return 1
}

mark_action() {
    now_epoch > "$state_dir/$1"
}

safe_name() {
    docker inspect -f '{{.Name}}' "$1" 2>/dev/null | sed 's|^/||' | tr -cd 'A-Za-z0-9_.-'
}

already_seen() {
    grep -qx "$1" "$seen_file" 2>/dev/null
}

act_on() {
    action="$1"
    container_id="$2"
    reason="$3"
    if ! is_id "$container_id"; then
        return 0
    fi
    if already_seen "$container_id"; then
        return 0
    fi
    printf '%s\n' "$container_id" >> "$seen_file"
    name=$(safe_name "$container_id")
    if [ -z "$name" ]; then
        name="$container_id"
    fi
    if [ "$name" = "jobs-boards-service-heal" ]; then
        return 0
    fi
    if ! cooled_down "$container_id"; then
        return 0
    fi
    echo "heal: ${action} ${name} reason=${reason}"
    if docker "$action" "$container_id" >/dev/null; then
        mark_action "$container_id"
    else
        echo "heal: failed ${action} ${name}" >&2
    fi
}

heal_once() {
    seen_file="$state_dir/.seen-pass"
    : > "$seen_file"
    ids=$(docker ps -aq --filter "label=${label_filter}" --filter status=exited; docker ps -aq --filter "label=${label_filter}" --filter status=dead)
    for container_id in $ids; do
        act_on start "$container_id" exited
    done
    unhealthy=$(docker ps -aq --filter "label=${label_filter}" --filter health=unhealthy)
    for container_id in $unhealthy; do
        act_on restart "$container_id" unhealthy
    done
}

while true; do
    heal_once || echo "heal: pass failed" >&2
    if [ "${HEAL_ONCE:-0}" = "1" ]; then
        exit 0
    fi
    sleep "$interval"
done
