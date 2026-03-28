<?php
defined('ABSPATH') || exit;

class Blink_Config {
    private static $defaults = [
        'blink_project_id'       => '',
        'blink_publishable_key'  => '',
        'blink_secret_key'       => '',
        'blink_default_chat_model' => 'google/gemini-2.0-flash-lite',
        'blink_chat_enabled'     => '1',
        'blink_image_gen_enabled' => '1',
        'blink_form_enabled'     => '1',
    ];

    public static function get($key) {
        return get_option($key, self::$defaults[$key] ?? '');
    }

    public static function set($key, $value) {
        update_option($key, sanitize_text_field($value));
    }

    public static function is_configured() {
        return !empty(self::get('blink_project_id'));
    }

    public static function get_frontend_config() {
        if (!self::is_configured()) return null;
        return [
            'projectId'      => self::get('blink_project_id'),
            'publishableKey' => self::get('blink_publishable_key'),
            'sdkUrl'         => BLINK_SDK_CDN,
            // Provision endpoint — PHP holds the secret key, JS never sees it
            'defaultChatModel' => self::get('blink_default_chat_model') ?: 'google/gemini-2.0-flash-lite',
            'provisionAjax'  => admin_url('admin-ajax.php'),
            'provisionNonce' => class_exists('Blink_Db_Provision') ? Blink_Db_Provision::get_nonce() : '',
            'submitNonce'    => class_exists('Blink_Db_Provision') ? Blink_Db_Provision::get_submit_nonce() : '',
            'surveySubmitNonce' => wp_create_nonce('blink_survey_submit'),
        ];
    }

    public static function get_all_keys() {
        return array_keys(self::$defaults);
    }

    public static function get_api_base(): string {
        return 'https://blink-apis-production.up.railway.app';
    }

    /**
     * Make an authenticated server-side call to blink-apis using the secret key.
     * Returns ['data' => ..., 'error' => ..., 'status' => int].
     */
    public static function api_call(string $method, string $path, array $body = []): array {
        $secret = self::get('blink_secret_key');
        $project_id = self::get('blink_project_id');
        if (!$secret || !$project_id) {
            return ['data' => null, 'error' => 'Secret key and project ID required', 'status' => 400];
        }

        $url = self::get_api_base() . $path;
        $args = [
            'method'  => strtoupper($method),
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $secret,
            ],
            'timeout' => 20,
        ];
        if (!empty($body)) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            return ['data' => null, 'error' => $response->get_error_message(), 'status' => 500];
        }

        $status = wp_remote_retrieve_response_code($response);
        $raw    = wp_remote_retrieve_body($response);
        $data   = json_decode($raw, true);
        $error  = ($status >= 400) ? ($data['error'] ?? $data['message'] ?? 'API error ' . $status) : null;

        return ['data' => $data, 'error' => $error, 'status' => $status];
    }
}
