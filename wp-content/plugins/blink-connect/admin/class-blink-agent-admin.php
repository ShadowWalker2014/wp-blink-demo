<?php
defined('ABSPATH') || exit;

/**
 * Agent configuration admin page.
 * Stores system prompt, model list, default model, and enabled tools.
 * Exposes GET /wp-json/blink/v1/agent-config for the frontend.
 */
class Blink_Agent_Admin {

    const OPTION_KEY = 'blink_agent_config';

    const DEFAULT_MODELS = [
        'google/gemini-3-flash'         => 'Gemini 3 Flash',
        'anthropic/claude-sonnet-4.6'   => 'Claude Sonnet 4.6',
        'openai/gpt-5.2'                => 'GPT-5.2',
        'google/gemini-2.5-flash-lite'  => 'Gemini 2.5 Flash Lite',
        'minimax/minimax-m2.5'          => 'MiniMax M2.5',
        'zai/glm-4.7'                   => 'GLM-4.7',
        'alibaba/qwen3.5-flash'         => 'Qwen 3.5 Flash',
    ];

    const DEFAULT_TOOLS = [
        'web_search'     => 'Web Search',
        'fetch_url'      => 'Fetch URL',
        'run_code'       => 'Run Code (Python)',
        'generate_image' => 'Generate Image',
        'generate_video' => 'Generate Video',
    ];

    const DEFAULT_SYSTEM = "You are a helpful AI research agent. You can search the web, fetch URLs, generate images and videos, and execute code. Always be thorough, cite sources, and explain your reasoning step by step. When generating visuals, create compelling and highly relevant content.";

    // ─── Storage ─────────────────────────────────────────────────────────────

    public static function get(): array {
        $raw = get_option(self::OPTION_KEY, '{}');
        $cfg = json_decode($raw, true) ?: [];
        return array_merge([
            'system'        => self::DEFAULT_SYSTEM,
            'default_model' => 'google/gemini-3-flash',
            'models'        => array_keys(self::DEFAULT_MODELS),
            'tools'         => array_keys(self::DEFAULT_TOOLS),
        ], $cfg);
    }

    private static function save(array $cfg): void {
        update_option(self::OPTION_KEY, wp_json_encode($cfg), false);
    }

    // ─── REST endpoint ────────────────────────────────────────────────────────

    public function register_rest_routes(): void {
        register_rest_route('blink/v1', '/agent-config', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_config'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function rest_get_config(): WP_REST_Response {
        $cfg = self::get();
        return new WP_REST_Response([
            'system'        => $cfg['system'],
            'default_model' => $cfg['default_model'],
            'models'        => $cfg['models'],
            'tools'         => $cfg['tools'],
            'model_labels'  => self::DEFAULT_MODELS,
            'tool_labels'   => self::DEFAULT_TOOLS,
        ], 200);
    }

    // ─── Admin AJAX ──────────────────────────────────────────────────────────

    public function ajax_save(): void {
        check_ajax_referer('blink_agent_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $system        = sanitize_textarea_field($_POST['system']        ?? self::DEFAULT_SYSTEM);
        $default_model = sanitize_text_field($_POST['default_model']     ?? 'google/gemini-3-flash');
        $models        = array_map('sanitize_text_field', (array)($_POST['models'] ?? []));
        $tools         = array_map('sanitize_text_field', (array)($_POST['tools']  ?? []));

        // Ensure at least one model/tool
        if (empty($models)) $models = array_keys(self::DEFAULT_MODELS);
        if (empty($tools))  $tools  = array_keys(self::DEFAULT_TOOLS);

        // Ensure default_model is in models list
        if (!in_array($default_model, $models)) $default_model = $models[0];

        self::save(compact('system', 'default_model', 'models', 'tools'));
        wp_send_json_success(['saved' => true]);
    }

    // ─── Render ───────────────────────────────────────────────────────────────

    public function render(): void {
        $cfg   = self::get();
        $nonce = wp_create_nonce('blink_agent_nonce');
        $ajax  = admin_url('admin-ajax.php');
        ?>
        <div class="wrap blink-wrap" style="max-width:760px">
            <h1>Blink Connect — AI Agent</h1>
            <p class="blink-desc">Configure the AI Agent demo. Set the system prompt, available models, and enabled tools.</p>

            <div id="blink-agent-msg" style="margin-bottom:12px"></div>

            <!-- System Prompt -->
            <h2 style="font-size:15px;font-weight:600;margin:24px 0 8px">System Prompt</h2>
            <textarea id="agent-system" rows="5" style="width:100%;font-size:13px;font-family:inherit"
                placeholder="Instructions for the AI agent..."><?php echo esc_textarea($cfg['system']); ?></textarea>
            <p class="description">The agent's instructions. Tells it how to behave, what it's for, its personality.</p>

            <!-- Models -->
            <h2 style="font-size:15px;font-weight:600;margin:24px 0 8px">Available Models</h2>
            <p class="description" style="margin-bottom:12px">Check models to show in the model picker on the demo page.</p>
            <table class="wp-list-table widefat fixed" style="max-width:600px">
                <thead><tr><th style="width:36px"></th><th>Model ID</th><th>Label</th><th>Default?</th></tr></thead>
                <tbody>
                <?php foreach (self::DEFAULT_MODELS as $id => $label): ?>
                <tr>
                    <td><input type="checkbox" name="models[]" value="<?php echo esc_attr($id); ?>"
                        <?php checked(in_array($id, $cfg['models'])); ?> /></td>
                    <td><code style="font-size:12px"><?php echo esc_html($id); ?></code></td>
                    <td><?php echo esc_html($label); ?></td>
                    <td><label><input type="radio" name="default_model" value="<?php echo esc_attr($id); ?>"
                        <?php checked($cfg['default_model'], $id); ?> /> Default</label></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <!-- Tools -->
            <h2 style="font-size:15px;font-weight:600;margin:24px 0 8px">Enabled Tools</h2>
            <table class="wp-list-table widefat fixed" style="max-width:500px">
                <thead><tr><th style="width:36px"></th><th>Tool</th><th>Description</th></tr></thead>
                <tbody>
                <?php foreach (self::DEFAULT_TOOLS as $id => $label): ?>
                <tr>
                    <td><input type="checkbox" name="tools[]" value="<?php echo esc_attr($id); ?>"
                        <?php checked(in_array($id, $cfg['tools'])); ?> /></td>
                    <td><code style="font-size:12px"><?php echo esc_html($id); ?></code></td>
                    <td><?php echo esc_html($label); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <p style="margin-top:24px">
                <button class="button button-primary" id="blink-agent-save-btn">Save Agent Settings</button>
            </p>

            <div class="blink-shortcode-hint" style="margin-top:24px">
                <strong>Add the agent to a page:</strong> Insert the <strong>Blink AI Agent</strong> block in the Gutenberg editor, or use:<br>
                <code>[blink_agent]</code>
            </div>
        </div>

        <script>
        (function($) {
            var nonce   = <?php echo wp_json_encode($nonce); ?>;
            var ajaxUrl = <?php echo wp_json_encode($ajax); ?>;

            $('#blink-agent-save-btn').on('click', function() {
                var btn    = $(this).prop('disabled', true).text('Saving…');
                var models = $('input[name="models[]"]:checked').map(function() { return this.value; }).get();
                var tools  = $('input[name="tools[]"]:checked').map(function() { return this.value; }).get();
                var defMod = $('input[name="default_model"]:checked').val()
                          || $('input[name="default_model"]').first().val();

                $.post(ajaxUrl, {
                    action:        'blink_agent_save',
                    nonce:         nonce,
                    system:        $('#agent-system').val(),
                    default_model: defMod,
                    models:        models,
                    tools:         tools,
                }, function(res) {
                    btn.prop('disabled', false).text('Save Agent Settings');
                    if (res.success) {
                        $('#blink-agent-msg').html('<div class="notice notice-success inline" style="margin:0"><p>Settings saved!</p></div>');
                        setTimeout(function() { $('#blink-agent-msg').html(''); }, 3000);
                    } else {
                        $('#blink-agent-msg').html('<div class="notice notice-error inline" style="margin:0"><p>' + (res.data || 'Error') + '</p></div>');
                    }
                });
            });
        })(jQuery);
        </script>
        <?php
    }

    public function __construct() {
        add_action('rest_api_init',            [$this, 'register_rest_routes']);
        add_action('wp_ajax_blink_agent_save', [$this, 'ajax_save']);
    }
}
