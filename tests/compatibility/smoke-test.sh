#!/usr/bin/env bash
set -Eeuo pipefail

label="${1:-Compatibility smoke test}"
: "${WP_PATH:=/tmp/wordpress}"

debug_log="$WP_PATH/wp-content/debug.log"
touch "$debug_log"

# Verify the real runtime in one normal WordPress boot with every plugin loaded.
# The explicit marker also catches early termination with a zero exit status.
expected_plugins=(woocommerce hb-unified-commerce-suite "${@:2}")
marker="$(HB_EXPECTED_PLUGINS="${expected_plugins[*]}" wp eval '
    if (!defined("HB_UCS_VERSION") || !defined("HB_UCS_PLUGIN_FILE")) {
        WP_CLI::error("HB Unified Commerce Suite did not load.");
    }
    $installed = get_file_data(HB_UCS_PLUGIN_FILE, ["version" => "Version"]);
    if (!$installed["version"] || $installed["version"] !== HB_UCS_VERSION) {
        WP_CLI::error("Installed and loaded HB versions differ.");
    }
    $active = [];
    foreach (get_option("active_plugins", []) as $file) {
        $slug = dirname($file) === "." ? basename($file, ".php") : dirname($file);
        if (is_file(WP_PLUGIN_DIR . "/" . $file)) $active[] = $slug;
    }
    $missing = array_diff(explode(" ", getenv("HB_EXPECTED_PLUGINS")), $active);
    if ($missing) WP_CLI::error("Missing active plugins: " . implode(", ", $missing));
    if (!class_exists("WooCommerce")) WP_CLI::error("WooCommerce did not load.");
    echo "HB Unified Commerce Suite loaded: " . HB_UCS_VERSION . PHP_EOL;
    echo "HB_COMPAT_OK";
' --path="$WP_PATH")"
if [[ "${marker##*$'\n'}" != HB_COMPAT_OK ]]; then
    echo "::error::WordPress exited before the compatibility checks finished."
    exit 1
fi
printf '%s\n' "${marker%HB_COMPAT_OK}"

if grep -Eiq 'PHP (Fatal error|Parse error)|Uncaught (Error|TypeError|ValueError)|Allowed memory size .* exhausted' "$debug_log"; then
    echo "::error title=${label}::A fatal PHP error was written to wp-content/debug.log"
    cat "$debug_log"
    exit 1
fi

echo "Smoke test passed: $label"
