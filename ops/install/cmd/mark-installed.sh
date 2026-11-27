# Sourced by install.sh for mode: mark-installed

require_running_container || exit 1
mark_setup_complete
echo "Setup marked as complete."
write_receipt "mark-installed" "true" "false" "true" "false" "false"
print_summary "${SETUP_MODE}"
