# Shared install steps. Sourced by install.sh. No top-level side effects.

_install_lib_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/lib"

# shellcheck source=ops/install/lib/contract.sh
source "${_install_lib_dir}/contract.sh"
# shellcheck source=ops/install/lib/mode.sh
source "${_install_lib_dir}/mode.sh"
# shellcheck source=ops/install/lib/env.sh
source "${_install_lib_dir}/env.sh"
# shellcheck source=ops/install/lib/ports.sh
source "${_install_lib_dir}/ports.sh"
# shellcheck source=ops/install/lib/runtime.sh
source "${_install_lib_dir}/runtime.sh"
# shellcheck source=ops/install/lib/admin.sh
source "${_install_lib_dir}/admin.sh"

unset _install_lib_dir
