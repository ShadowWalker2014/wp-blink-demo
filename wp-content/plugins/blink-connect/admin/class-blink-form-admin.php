<?php
defined('ABSPATH') || exit;

/**
 * Manages Form widget configs for Blink Connect.
 * - Stores named form configs in wp_options.
 * - Exposes GET /wp-json/blink/v1/forms/{handle} for the frontend widget.
 * - Handles AJAX: blink_form_save, blink_form_delete_handle.
 */
class Blink_Form_Admin {

    const OPTION_KEY = 'blink_form_configs';

    // ─── Default config ───────────────────────────────────────────────────────

    public static function default_config(string $handle = 'contact'): array {
        return [
            'title'           => 'Contact Us',
            'submit_text'     => 'Send Message',
            'success_message' => 'Thanks! We\'ll be in touch soon.',
            'table'           => $handle,
            'fields'          => [
                ['name' => 'name',    'label' => 'Name',    'type' => 'text',     'required' => true,  'placeholder' => 'Your name'],
                ['name' => 'email',   'label' => 'Email',   'type' => 'email',    'required' => true,  'placeholder' => 'your@email.com'],
                ['name' => 'message', 'label' => 'Message', 'type' => 'textarea', 'required' => true,  'placeholder' => 'How can we help?'],
            ],
        ];
    }

    // ─── Storage helpers ──────────────────────────────────────────────────────

    public static function get_all(): array {
        $raw = get_option(self::OPTION_KEY, '{}');
        return json_decode($raw, true) ?: [];
    }

    public static function get_config(string $handle): array {
        return self::get_all()[$handle] ?? self::default_config($handle);
    }

    private static function save_all(array $data): void {
        update_option(self::OPTION_KEY, wp_json_encode($data), false);
    }

    // ─── WP REST endpoint ─────────────────────────────────────────────────────

    public function register_rest_route(): void {
        register_rest_route('blink/v1', '/forms/(?P<handle>[a-zA-Z0-9_-]+)', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_config'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function rest_get_config(WP_REST_Request $request): WP_REST_Response {
        $handle = $request->get_param('handle');
        return new WP_REST_Response(self::get_config($handle), 200);
    }

    // ─── AJAX ────────────────────────────────────────────────────────────────

    public function ajax_save(): void {
        check_ajax_referer('blink_form_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $handle = sanitize_text_field($_POST['handle'] ?? 'contact');
        $fields = json_decode(stripslashes($_POST['fields'] ?? '[]'), true) ?: [];

        $config = [
            'title'           => sanitize_text_field($_POST['title']           ?? 'Contact Us'),
            'submit_text'     => sanitize_text_field($_POST['submit_text']     ?? 'Submit'),
            'success_message' => sanitize_text_field($_POST['success_message'] ?? 'Submitted!'),
            'table'           => sanitize_key($_POST['table'] ?? $handle),
            'fields'          => array_map(fn($f) => [
                'name'        => sanitize_key($f['name']        ?? ''),
                'label'       => sanitize_text_field($f['label']       ?? ''),
                'type'        => in_array($f['type'] ?? 'text', ['text','email','tel','textarea','select','number']) ? $f['type'] : 'text',
                'required'    => !empty($f['required']),
                'placeholder' => sanitize_text_field($f['placeholder'] ?? ''),
            ], array_filter($fields, fn($f) => !empty($f['name']))),
        ];

        $all = self::get_all();
        $all[$handle] = $config;
        self::save_all($all);

        // Auto-provision the database table (fires class-blink-db-provision.php hook)
        do_action('blink_form_saved', $config['table'], $config['fields']);

        wp_send_json_success(['handle' => $handle, 'config' => $config]);
    }

    public function ajax_delete_handle(): void {
        check_ajax_referer('blink_form_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $handle = sanitize_text_field($_POST['handle'] ?? '');
        $all = self::get_all();
        unset($all[$handle]);
        self::save_all($all);

        wp_send_json_success(['handles' => array_keys($all)]);
    }

    public function __construct() {
        add_action('rest_api_init',                [$this, 'register_rest_route']);
        add_action('wp_ajax_blink_form_save',       [$this, 'ajax_save']);
        add_action('wp_ajax_blink_form_delete_handle', [$this, 'ajax_delete_handle']);
    }
}
