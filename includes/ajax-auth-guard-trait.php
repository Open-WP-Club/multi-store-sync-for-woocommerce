<?php
/**
 * Shared nonce + capability guard for wp_ajax_wc_mss_* handlers.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

trait WC_Multi_Store_Ajax_Auth_Guard {

    /**
     * Verify the AJAX request's nonce and that the current user can manage
     * the plugin. Sends a JSON error and returns false if either check fails.
     *
     * @param string $nonce_action Nonce action name passed to check_ajax_referer()
     * @param string|null $error_message Custom error message; defaults to "Permission denied"
     * @return bool True if the request is authorized
     */
    private static function verify_admin_request(string $nonce_action = 'wc_mss_admin', ?string $error_message = null): bool {
        check_ajax_referer($nonce_action, 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => $error_message ?? __('Permission denied', 'multi-store-sync-for-woocommerce')]);
            return false;
        }

        return true;
    }

    /**
     * AJAX on/off toggle for features that keep an 'enabled' flag in their own option.
     *
     * @param string $option Option name
     * @param array $settings Current settings of that option
     * @param string $enabled_message Translated success message when turned on
     * @param string $disabled_message Translated success message when turned off
     */
    private static function toggle_option_feature(string $option, array $settings, string $enabled_message, string $disabled_message): void {
        check_ajax_referer('wc_mss_admin', 'nonce');
        if (!self::verify_admin_request('wc_mss_admin', __('Unauthorized', 'multi-store-sync-for-woocommerce'))) {
            return;
        }

        $enabled = isset($_POST['enabled']) && is_string($_POST['enabled']) && '1' === sanitize_text_field(wp_unslash($_POST['enabled']));
        $settings['enabled'] = $enabled;
        update_option($option, $settings);

        wp_send_json_success([
            'message' => $enabled ? $enabled_message : $disabled_message,
            'enabled' => $enabled,
        ]);
    }
}
