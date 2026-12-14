<?php
// Loaded only by WP-CLI in the disposable compatibility site.
if (!defined('WP_CLI') || !WP_CLI) exit;

// Trustpilot 3.28 checks the plugins screen's per-plugin nonce even in CLI.
// Supply the same authenticated action context as wp-admin during its hooks.
WP_CLI::add_hook('after_wp_load', static function () {
    foreach (['activate', 'deactivate'] as $action) {
        add_action($action . '_plugin', static function ($file) use ($action) {
            if ($file !== 'trustpilot-reviews/wc_trustpilot.php') return;
            if (!current_user_can($action . '_plugin', $file)) {
                WP_CLI::error('The test administrator cannot ' . $action . ' Trustpilot.');
            }
            $_REQUEST['plugin'] = $file;
            $_REQUEST['_wpnonce'] = wp_create_nonce($action . '-plugin_' . $file);
        }, 1);
    }
});
