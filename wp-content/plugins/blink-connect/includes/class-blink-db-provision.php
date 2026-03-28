<?php
defined('ABSPATH') || exit;

/**
 * Auto-provisions Blink database tables when forms are saved.
 * Uses the secret key server-side — never exposes it to the browser.
 *
 * Flow:
 *   1. Admin saves a form config → ajax_save_form triggers provision
 *   2. Frontend form gets "no such table" 500 → calls blink_ensure_table AJAX
 *      → PHP provisions via secret key → JS retries the insert
 */
class Blink_Db_Provision {

    // Standard tables every Blink Connect site needs
    const STANDARD_TABLES = [
        'user_images'       => [['name'=>'url'],['name'=>'storage_path'],['name'=>'prompt'],['name'=>'mode']],
        'contacts'          => [['name'=>'name'],['name'=>'email'],['name'=>'message']],
        'survey_responses'  => [['name'=>'survey_id'],['name'=>'answers'],['name'=>'completed']],
        'agent_chats'       => [['name'=>'title'],['name'=>'model'],['name'=>'messages'],['name'=>'created_at']],
    ];

    public function __construct() {
        // Auto-provision when a form config is saved in admin
        add_action('blink_form_saved', [$this, 'provision_from_form_config'], 10, 2);

        // Auto-provision all standard tables when credentials are saved
        add_action('updated_option', [$this, 'on_option_updated'], 10, 3);

        // AJAX: provision all standard tables (manual trigger from admin)
        add_action('wp_ajax_blink_provision_all', [$this, 'ajax_provision_all']);

        // Endpoint for frontend to trigger provisioning (when 500 "no such table" occurs)
        add_action('wp_ajax_blink_ensure_table',        [$this, 'ajax_ensure_table']);
        add_action('wp_ajax_nopriv_blink_ensure_table', [$this, 'ajax_ensure_table']);

        // Server-side form submission proxy — uses secret key so RLS never applies.
        add_action('wp_ajax_blink_form_submit',        [$this, 'ajax_form_submit']);
        add_action('wp_ajax_nopriv_blink_form_submit', [$this, 'ajax_form_submit']);
    }

    // ─── Provision all standard tables ───────────────────────────────────────

    public function provision_all_tables(): array {
        $results = [];
        foreach (self::STANDARD_TABLES as $table => $fields) {
            $r = $this->create_table($table, $fields);
            $results[$table] = $r['error'] ? 'error: ' . $r['error'] : 'ok';
        }
        return $results;
    }

    // Fires after any option update — provision when secret key is set
    public function on_option_updated(string $option, $old, $new): void {
        if ($option !== 'blink_secret_key') return;
        if (empty($new)) return;
        // Only provision if project ID is also configured
        if (!Blink_Config::get('blink_project_id')) return;
        $this->provision_all_tables();
    }

    // AJAX: manual provision trigger from admin settings page
    public function ajax_provision_all(): void {
        check_ajax_referer('blink_provision_all', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);
        if (!Blink_Config::is_configured()) wp_send_json_error('Plugin not configured — add Project ID and Secret Key first.', 400);

        $results = $this->provision_all_tables();
        $errors  = array_filter($results, fn($v) => str_starts_with($v, 'error'));
        if ($errors) {
            wp_send_json_error(['results' => $results, 'message' => 'Some tables failed to provision.']);
        }
        wp_send_json_success(['results' => $results, 'message' => 'All tables provisioned.']);
    }

    // ─── Provision table from form config ────────────────────────────────────

    public function provision_from_form_config(string $table, array $fields): void {
        if (!Blink_Config::get('blink_secret_key')) return;
        $this->create_table($table, $fields);
    }

    // ─── AJAX: called by frontend on "no such table" error ───────────────────

    public function ajax_ensure_table(): void {
        // Require a logged-in user OR allow public (nonce still checked)
        check_ajax_referer('blink_ensure_table', 'nonce');

        $table  = sanitize_key($_POST['table'] ?? '');
        $fields = json_decode(stripslashes($_POST['fields'] ?? '[]'), true) ?: [];

        if (!$table) wp_send_json_error('Table name required', 400);

        if (!Blink_Config::get('blink_secret_key')) {
            wp_send_json_error('Secret key not configured — add it in Blink Connect → Settings to enable auto-provisioning', 503);
        }

        $result = $this->create_table($table, $fields);

        if ($result['error']) {
            wp_send_json_error($result['error'], 500);
        }
        wp_send_json_success(['table' => $table, 'provisioned' => true]);
    }

    // ─── Core: CREATE TABLE IF NOT EXISTS via Blink SQL endpoint ─────────────

    public function create_table(string $table, array $fields = []): array {
        $project_id = Blink_Config::get('blink_project_id');

        // Build column definitions from field names
        $cols = ['id TEXT PRIMARY KEY'];
        $seen = ['id' => true];
        foreach ($fields as $field) {
            $col = sanitize_key($field['name'] ?? '');
            if (!$col || isset($seen[$col])) continue;
            $seen[$col] = true;
            $type = ($field['type'] ?? 'text') === 'number' ? 'REAL' : 'TEXT';
            $cols[] = "{$col} {$type}";
        }
        // user_id: blink-apis injects this automatically on authenticated inserts (RLS).
        // Must exist in every table or authenticated form submissions will fail.
        if (!isset($seen['user_id'])) $cols[] = 'user_id TEXT';
        if (!isset($seen['created_at'])) $cols[] = 'created_at TEXT';

        $ddl = "CREATE TABLE IF NOT EXISTS {$table} (" . implode(', ', $cols) . ")";
        $res  = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", ['query' => $ddl]);
        if ($res['error']) return ['error' => $res['error']];

        // If the table already existed (IF NOT EXISTS skipped creation), ensure
        // the user_id column is present via a safe ALTER TABLE.
        $alter = "ALTER TABLE {$table} ADD COLUMN user_id TEXT";
        Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", ['query' => $alter]);
        // Ignore errors from ALTER — fails silently if column already exists.

        return ['error' => null, 'sql' => $ddl];
    }

    // ─── AJAX: server-side form submit proxy ─────────────────────────────────

    public function ajax_form_submit(): void {
        check_ajax_referer('blink_form_submit', 'nonce');

        $table  = sanitize_key($_POST['table'] ?? '');
        $fields = json_decode(stripslashes($_POST['fields'] ?? '{}'), true);

        if (!$table || !is_array($fields)) {
            wp_send_json_error('Invalid form data', 400);
        }

        $project_id = Blink_Config::get('blink_project_id');

        // Sanitize each field value
        $clean = [];
        foreach ($fields as $key => $val) {
            $clean[sanitize_key($key)] = sanitize_textarea_field($val);
        }
        // Add a server-generated ID and timestamp
        $clean['id']         = 'sub_' . substr(md5(uniqid('', true)), 0, 12);
        $clean['created_at'] = current_time('Y-m-d H:i:s');

        // Use secret key (service token) → RLS is bypassed, no user_id column needed
        $secret = Blink_Config::get('blink_secret_key');

        if ($secret) {
            // Server-side path: call blink-apis with service token
            $res = $this->insert_row($table, $clean, $secret, $project_id);
            if ($res['error']) {
                // Table missing — provision it then retry once
                if (stripos($res['error'], 'no such table') !== false) {
                    $provision = $this->create_table($table);
                    if ($provision['error']) {
                        wp_send_json_error('Database setup failed: ' . $provision['error'], 500);
                    }
                    $res = $this->insert_row($table, $clean, $secret, $project_id);
                }
                if ($res['error']) {
                    wp_send_json_error($res['error'], 500);
                }
            }
            wp_send_json_success(['id' => $clean['id'], 'via' => 'server']);
        } else {
            // No secret key — return the sanitized data for client-side insert
            wp_send_json_success(['fallback' => true, 'data' => $clean]);
        }
    }

    private function insert_row(string $table, array $data, string $secret, string $project_id): array {
        $url  = Blink_Config::get_api_base() . "/api/db/{$project_id}/rest/v1/{$table}/";
        $res  = wp_remote_post($url, [
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $secret,
                'Prefer'        => 'return=minimal',
            ],
            'body'    => wp_json_encode($data),
            'timeout' => 15,
        ]);

        if (is_wp_error($res)) return ['error' => $res->get_error_message()];

        $status = wp_remote_retrieve_response_code($res);
        if ($status >= 400) {
            $body = json_decode(wp_remote_retrieve_body($res), true);
            return ['error' => $body['details'] ?? $body['error'] ?? "HTTP {$status}"];
        }
        return ['error' => null];
    }

    // ─── Helper: provision nonce for use in frontend config ──────────────────

    public static function get_nonce(): string {
        return wp_create_nonce('blink_ensure_table');
    }

    public static function get_submit_nonce(): string {
        return wp_create_nonce('blink_form_submit');
    }
}
