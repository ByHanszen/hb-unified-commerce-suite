#!/usr/bin/env bash
set -Eeuo pipefail

: "${WP_PATH:=/tmp/wordpress}"
result_dir="/tmp/hb-compatibility"
mkdir -p "$result_dir"
summary="$result_dir/summary.md"
failures=0
skipped=0

cat > "$summary" <<'MARKDOWN'
# HB Unified Commerce Suite compatibility report

The public plugins are downloaded from WordPress.org at their latest available version. The QLS locator uses its official public release unless a private URL is configured. Other private ZIPs require their configured secret.

| Plugin | Source | Version | Result |
|---|---|---:|---|
MARKDOWN

# In auto mode WP-CLI runs plugin commands as wp-admin. An onboarding
# redirect (e.g. WP 2FA) can terminate these commands with status 0 and
# no output. Use CLI context throughout and verify the loaded stack separately.
plugin_action() {
    wp --context=cli plugin "$@" --path="$WP_PATH" --user=compat-admin \
        --require="$GITHUB_WORKSPACE/tests/compatibility/activation-context.php"
}

clean_test_plugins() {
    plugin_action deactivate --all >/dev/null

    while IFS= read -r plugin; do
        case "$plugin" in
            hb-unified-commerce-suite|woocommerce)
                ;;
            *)
                wp --context=cli plugin delete "$plugin" --path="$WP_PATH" >/dev/null 2>&1 || true
                ;;
        esac
    done < <(wp --context=cli plugin list --field=name --path="$WP_PATH")

    wp --context=cli plugin activate woocommerce --path="$WP_PATH" >/dev/null
    wp --context=cli plugin activate hb-unified-commerce-suite --path="$WP_PATH" >/dev/null
    : > "$WP_PATH/wp-content/debug.log"
}

install_prerequisites() {
    local prerequisites="${1:-}"
    [[ -z "$prerequisites" ]] && return 0

    IFS=',' read -ra deps <<< "$prerequisites"
    for dep in "${deps[@]}"; do
        [[ -z "$dep" || "$dep" == "woocommerce" ]] && continue
        if ! wp --context=cli plugin is-installed "$dep" --path="$WP_PATH"; then
            wp --context=cli plugin install "$dep" --path="$WP_PATH"
        fi
        wp --context=cli plugin activate "$dep" --path="$WP_PATH"
    done
}

record() {
    local name="$1"
    local source="$2"
    local version="$3"
    local result="$4"
    printf '| %s | %s | %s | %s |\n' "$name" "$source" "${version:-n/a}" "$result" >> "$summary"
}

run_smoke() {
    bash "$GITHUB_WORKSPACE/tests/compatibility/smoke-test.sh" "$@"
}

test_public_plugin() {
    local name="$1"
    local slug="$2"
    local prerequisites="$3"
    local safe_name
    safe_name="$(printf '%s' "$slug" | LC_ALL=C tr -c '[:alnum:]_.-' '-')"
    local log="$result_dir/public-${safe_name}.log"

    (
        set -Eeuo pipefail
        clean_test_plugins
        echo "Testing $name ($slug)"
        install_prerequisites "$prerequisites"

        if [[ "$slug" != "woocommerce" ]]; then
            wp --context=cli plugin install "$slug" --force --path="$WP_PATH"
            plugin_action activate "$slug"
            wp --context=cli plugin is-active "$slug" --path="$WP_PATH"
        fi

        wp --context=cli plugin activate hb-unified-commerce-suite --path="$WP_PATH"
        run_smoke "$name" "$slug"
    ) >"$log" 2>&1

    local status=$?
    local version="n/a"
    if wp --context=cli plugin is-installed "$slug" --path="$WP_PATH"; then
        version="$(wp --context=cli plugin get "$slug" --field=version --path="$WP_PATH" 2>/dev/null || echo unknown)"
    fi

    if [[ "$status" -eq 0 ]]; then
        record "$name" "WordPress.org" "$version" "PASS"
    else
        failures=$((failures + 1))
        record "$name" "WordPress.org" "$version" "FAIL"
        echo "::error title=Plugin compatibility failed::$name failed. See $(basename "$log")."
        cat "$log"
    fi
}

download_private_zip() {
    local url="$1"
    local destination="$2"

    if [[ -n "${PRIVATE_PLUGIN_DOWNLOAD_TOKEN:-}" ]]; then
        curl --fail --location --retry 3 \
            --header "Authorization: Bearer ${PRIVATE_PLUGIN_DOWNLOAD_TOKEN}" \
            "$url" --output "$destination"
    else
        curl --fail --location --retry 3 "$url" --output "$destination"
    fi
}

test_private_plugin() {
    local name="$1"
    local url_variable="$2"
    local prerequisites="$3"
    local url="${!url_variable:-}"

    local source="private ZIP"
    if [[ "$url_variable" == QLS_SERVICEPOINT_ZIP_URL && -z "$url" ]]; then
        source="QLS public ZIP"
        url="https://knowledge.qls.nl/hubfs/qlsgroup-woocommerce-service-points-v1.3.zip"
    fi
    if [[ -z "$url" ]]; then
        skipped=$((skipped + 1))
        record "$name" "private ZIP" "n/a" "SKIPPED — missing \`$url_variable\`"
        return 0
    fi

    local safe_name
    safe_name="$(echo "$url_variable" | tr '[:upper:]_' '[:lower:]-')"
    local archive="/tmp/hb-${safe_name}.zip"
    local log="$result_dir/private-${safe_name}.log"

    (
        set -Eeuo pipefail
        clean_test_plugins
        echo "Testing $name from $url_variable"
        install_prerequisites "$prerequisites"

        mapfile -t before_plugins < <(wp --context=cli plugin list --field=name --path="$WP_PATH" | sort)
        # Do not send the private download credential to the public distribution.
        if [[ "$source" == "QLS public ZIP" ]]; then
            curl --fail --location --retry 2 --max-time 60 "$url" --output "$archive"
        else
            download_private_zip "$url" "$archive"
        fi

        [[ -s "$archive" ]] || {
            echo "Downloaded ZIP is empty."
            exit 1
        }

        wp --context=cli plugin install "$archive" --force --path="$WP_PATH"

        mapfile -t after_plugins < <(wp --context=cli plugin list --field=name --path="$WP_PATH" | sort)
        mapfile -t new_plugins < <(comm -13 \
            <(printf '%s\n' "${before_plugins[@]}") \
            <(printf '%s\n' "${after_plugins[@]}"))

        if [[ "${#new_plugins[@]}" -eq 0 ]]; then
            package_folder="$(unzip -Z1 "$archive" | awk -F/ 'NF > 1 {print $1; exit}')"
            [[ -n "$package_folder" ]] || {
                echo "Could not determine the installed plugin directory."
                exit 1
            }
            new_plugins=("$package_folder")
        fi

        for plugin in "${new_plugins[@]}"; do
            wp --context=cli plugin activate "$plugin" --path="$WP_PATH"
            wp --context=cli plugin is-active "$plugin" --path="$WP_PATH"
        done

        wp --context=cli plugin activate hb-unified-commerce-suite --path="$WP_PATH"
        run_smoke "$name" "${new_plugins[@]}"
        printf '%s\n' "${new_plugins[@]}" > "$result_dir/${safe_name}.installed-plugins"
    ) >"$log" 2>&1

    local status=$?
    rm -f "$archive"
    local version="unknown"
    if [[ -f "$result_dir/${safe_name}.installed-plugins" ]]; then
        first_plugin="$(head -n 1 "$result_dir/${safe_name}.installed-plugins")"
        version="$(wp --context=cli plugin get "$first_plugin" --field=version --path="$WP_PATH" 2>/dev/null || echo unknown)"
    fi

    if [[ "$status" -eq 0 ]]; then
        record "$name" "$source" "$version" "PASS"
    else
        failures=$((failures + 1))
        record "$name" "$source" "$version" "FAIL"
        echo "::error title=Premium plugin compatibility failed::$name failed. See $(basename "$log")."
        cat "$log"
    fi
}

test_public_stack() {
    local log="$result_dir/combined-public-stack.log"

    (
        set -Eeuo pipefail
        clean_test_plugins
        stack=()
        while IFS='|' read -r name slug prerequisites; do
            [[ -z "$name" || "$name" == \#* ]] && continue
            stack+=("$slug")
            install_prerequisites "$prerequisites"
            if [[ "$slug" != "woocommerce" ]]; then
                wp --context=cli plugin install "$slug" --force --path="$WP_PATH"
            fi
        done < "$GITHUB_WORKSPACE/tests/compatibility/public-plugins.txt"

        # CookieYes and other onboarding redirects may exit the current CLI
        # process after activation. Keep all plugins enabled, but give each
        # its own process and verify the whole list together in a fresh boot.
        for slug in "${stack[@]}"; do
            [[ "$slug" == woocommerce ]] && continue
            plugin_action activate "$slug"
        done
        run_smoke "Combined public plugin stack" "${stack[@]}"
    ) >"$log" 2>&1

    local status=$?
    if [[ "$status" -eq 0 ]]; then
        record "Combined public plugin stack" "WordPress.org" "latest" "PASS"
    else
        failures=$((failures + 1))
        record "Combined public plugin stack" "WordPress.org" "latest" "FAIL"
        echo "::error title=Combined compatibility failed::The combined public plugin stack failed."
        cat "$log"
    fi
}

set +e

while IFS='|' read -r name slug prerequisites; do
    [[ -z "$name" || "$name" == \#* ]] && continue
    test_public_plugin "$name" "$slug" "$prerequisites"
done < "$GITHUB_WORKSPACE/tests/compatibility/public-plugins.txt"

while IFS='|' read -r name url_variable prerequisites; do
    [[ -z "$name" || "$name" == \#* ]] && continue
    test_private_plugin "$name" "$url_variable" "$prerequisites"
done < "$GITHUB_WORKSPACE/tests/compatibility/private-plugins.txt"

test_public_stack

set -e

cat "$summary" >> "$GITHUB_STEP_SUMMARY"

echo
cat "$summary"
echo
echo "Failures: $failures"
echo "Skipped private plugins: $skipped"

if [[ "$failures" -gt 0 ]]; then
    exit 1
fi
