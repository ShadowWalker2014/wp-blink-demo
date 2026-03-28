<?php
defined('ABSPATH') || exit;

/**
 * Manages Image Generator widget configs for Blink Connect.
 * - Stores named image gen configs in wp_options.
 * - Exposes GET /wp-json/blink/v1/image-gen/{handle} for the frontend widget.
 * - Handles AJAX: blink_image_save, blink_image_delete_handle.
 */
class Blink_Image_Admin {

    const OPTION_KEY = 'blink_image_configs';

    // ─── Default config for a new handle ─────────────────────────────────────

    public static function default_config(): array {
        return [
            'title'       => 'AI Image Generator',
            'placeholder' => 'Describe the image you want...',
        'model'       => 'fal-ai/gemini-25-flash-image',
        'style_presets' => [
                ['label' => 'Realistic',    'suffix' => ', photorealistic, high detail, 8k'],
                ['label' => 'Illustration', 'suffix' => ', vector illustration, flat design'],
                ['label' => 'Oil Painting', 'suffix' => ', oil on canvas, masterpiece style'],
            ],
        ];
    }

    // ─── Storage helpers ──────────────────────────────────────────────────────

    public static function get_all(): array {
        $raw = get_option(self::OPTION_KEY, '{}');
        return json_decode($raw, true) ?: [];
    }

    public static function get_config(string $handle): array {
        return self::get_all()[$handle] ?? self::default_config();
    }

    private static function save_all(array $data): void {
        update_option(self::OPTION_KEY, wp_json_encode($data), false);
    }

    // ─── WP REST endpoint ─────────────────────────────────────────────────────

    public function register_rest_route(): void {
        register_rest_route('blink/v1', '/image-gen/(?P<handle>[a-zA-Z0-9_-]+)', [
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
        check_ajax_referer('blink_image_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $handle  = sanitize_text_field($_POST['handle'] ?? 'default');
        $presets = json_decode(stripslashes($_POST['presets'] ?? '[]'), true) ?: [];

        $config = [
            'title'         => sanitize_text_field($_POST['title']       ?? 'AI Image Generator'),
            'placeholder'   => sanitize_text_field($_POST['placeholder'] ?? 'Describe the image you want...'),
            'model'         => sanitize_text_field($_POST['model']        ?? 'fal-ai/gemini-25-flash-image'),
            'style_presets' => array_map(fn($p) => [
                'label'  => sanitize_text_field($p['label']  ?? ''),
                'suffix' => sanitize_text_field($p['suffix'] ?? ''),
            ], $presets),
        ];

        $all = self::get_all();
        $all[$handle] = $config;
        self::save_all($all);

        wp_send_json_success(['handle' => $handle, 'config' => $config]);
    }

    public function ajax_delete_handle(): void {
        check_ajax_referer('blink_image_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $handle = sanitize_text_field($_POST['handle'] ?? '');
        $all = self::get_all();
        unset($all[$handle]);
        self::save_all($all);

        wp_send_json_success(['handles' => array_keys($all)]);
    }

    public function __construct() {
        add_action('rest_api_init',                  [$this, 'register_rest_route']);
        add_action('wp_ajax_blink_image_save',        [$this, 'ajax_save']);
        add_action('wp_ajax_blink_image_delete_handle', [$this, 'ajax_delete_handle']);
    }
}
