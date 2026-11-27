# Sourced by bootstrap-env.sh. App-plane network function only.

sync_app_plane_network_contract() {
    local compose_file="${SCRIPT_DIR}/compose.obs.yml"
    local current resolved

    bt_preload_compose_app_plane_network "${compose_file}"
    resolved="${BT_APP_PLANE_NETWORK_NAME:-}"

    if [[ -z "${resolved}" ]]; then
        resolved="$(bt_default_app_plane_network_name)"
        export BT_APP_PLANE_NETWORK_NAME="${resolved}"
    fi

    current="$(get_env BT_APP_PLANE_NETWORK_NAME)"
    if [[ "${current}" != "${resolved}" ]]; then
        set_env "BT_APP_PLANE_NETWORK_NAME" "${resolved}"
    else
        echo "  ✔ BT_APP_PLANE_NETWORK_NAME already set (${resolved})"
    fi
}
