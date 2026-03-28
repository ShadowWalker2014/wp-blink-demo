<?php
defined('ABSPATH') || exit;

/**
 * Typeform-style survey builder for Blink Connect.
 * Stores surveys in wp_options, provisions DB tables, proxies submissions.
 */
class Blink_Survey_Admin {

    const OPTION_KEY = 'blink_surveys';

    const QUESTION_TYPES = [
        'short_text'      => 'Short Text',
        'long_text'       => 'Long Text',
        'email'           => 'Email',
        'single_choice'   => 'Single Choice',
        'multiple_choice' => 'Multiple Choice',
        'rating'          => 'Rating (Stars)',
        'yes_no'          => 'Yes / No',
    ];

    // ─── Storage ─────────────────────────────────────────────────────────────

    public static function get_all(): array {
        $raw = get_option(self::OPTION_KEY, '{}');
        return json_decode($raw, true) ?: [];
    }

    public static function get_survey(string $id): ?array {
        return self::get_all()[$id] ?? null;
    }

    private static function save_all(array $data): void {
        update_option(self::OPTION_KEY, wp_json_encode($data), false);
    }

    private static function gen_id(): string {
        return 'svr_' . substr(md5(uniqid('', true)), 0, 8);
    }

    public static function table_name(string $survey_id): string {
        return 'survey_' . preg_replace('/[^a-z0-9]/i', '_', $survey_id) . '_responses';
    }

    // ─── REST endpoints ───────────────────────────────────────────────────────

    public function register_rest_routes(): void {
        register_rest_route('blink/v1', '/survey/(?P<id>[a-zA-Z0-9_-]+)', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_survey'],
            'permission_callback' => '__return_true',
        ]);
        // List all surveys (for block editor dropdown)
        register_rest_route('blink/v1', '/surveys', [
            'methods'             => 'GET',
            'callback'            => function() {
                $all = self::get_all();
                $list = array_map(fn($s) => [
                    'id'        => $s['id'],
                    'title'     => $s['title'],
                    'questions' => $s['questions'] ?? [],
                ], array_values($all));
                return new WP_REST_Response($list, 200);
            },
            'permission_callback' => '__return_true',
        ]);
    }

    public function rest_get_survey(WP_REST_Request $request): WP_REST_Response {
        $id     = $request->get_param('id');
        $survey = self::get_survey($id);
        if (!$survey) return new WP_REST_Response(['error' => 'Survey not found'], 404);
        return new WP_REST_Response($survey, 200);
    }

    // ─── AJAX: save survey ────────────────────────────────────────────────────

    public function ajax_save(): void {
        check_ajax_referer('blink_survey_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $raw = json_decode(stripslashes($_POST['survey'] ?? '{}'), true);
        if (!$raw) wp_send_json_error('Invalid survey data', 400);

        $id = sanitize_key($raw['id'] ?? '') ?: self::gen_id();

        $questions = [];
        foreach ((array)($raw['questions'] ?? []) as $q) {
            $type = in_array($q['type'] ?? '', array_keys(self::QUESTION_TYPES)) ? $q['type'] : 'short_text';
            $clean = [
                'id'          => sanitize_key($q['id'] ?? ('q_' . substr(md5(uniqid()), 0, 6))),
                'type'        => $type,
                'title'       => sanitize_text_field($q['title'] ?? ''),
                'description' => sanitize_text_field($q['description'] ?? ''),
                'required'    => !empty($q['required']),
                'placeholder' => sanitize_text_field($q['placeholder'] ?? ''),
            ];
            if (in_array($type, ['single_choice', 'multiple_choice'])) {
                $clean['choices'] = array_map('sanitize_text_field', (array)($q['choices'] ?? []));
            }
            if ($type === 'rating') {
                $clean['max'] = max(2, min(10, intval($q['max'] ?? 5)));
            }
            if ($type === 'yes_no') {
                $clean['yes_label'] = sanitize_text_field($q['yes_label'] ?? 'Yes');
                $clean['no_label']  = sanitize_text_field($q['no_label']  ?? 'No');
            }
            $questions[] = $clean;
        }

        $theme = $raw['theme'] ?? [];
        $survey = [
            'id'               => $id,
            'title'            => sanitize_text_field($raw['title'] ?? 'My Survey'),
            'description'      => sanitize_text_field($raw['description'] ?? ''),
            'welcome_title'    => sanitize_text_field($raw['welcome_title'] ?? 'Welcome!'),
            'welcome_subtitle' => sanitize_text_field($raw['welcome_subtitle'] ?? ''),
            'thank_you_title'  => sanitize_text_field($raw['thank_you_title'] ?? 'Thank you!'),
            'thank_you_message'=> sanitize_text_field($raw['thank_you_message'] ?? 'Your response has been recorded.'),
            'button_text'      => sanitize_text_field($raw['button_text'] ?? 'Start Survey'),
            'submit_text'      => sanitize_text_field($raw['submit_text'] ?? 'Submit'),
            'theme' => [
                'primary_color'      => sanitize_hex_color($theme['primary_color'] ?? '') ?: '',
                'bg_color'           => sanitize_hex_color($theme['bg_color']    ?? '') ?: '',
                'text_color'         => sanitize_hex_color($theme['text_color']  ?? '') ?: '',
            ],
            'questions'   => $questions,
            'table'       => self::table_name($id),
            'created_at'  => $raw['created_at'] ?? current_time('Y-m-d H:i:s'),
            'updated_at'  => current_time('Y-m-d H:i:s'),
        ];

        $all = self::get_all();
        $all[$id] = $survey;
        self::save_all($all);

        // Auto-provision the responses table (log error but don't block save)
        $prov = $this->provision_survey_table($survey['table']);
        if ($prov['error']) {
            error_log('[Blink Survey] Table provision failed for ' . $survey['table'] . ': ' . $prov['error']);
        }

        wp_send_json_success(['id' => $id, 'survey' => $survey]);
    }

    // ─── AJAX: delete survey ──────────────────────────────────────────────────

    public function ajax_delete(): void {
        check_ajax_referer('blink_survey_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $id  = sanitize_key($_POST['id'] ?? '');
        $all = self::get_all();
        unset($all[$id]);
        self::save_all($all);

        wp_send_json_success(['id' => $id]);
    }

    // ─── AJAX: submit survey (PHP proxy → bypasses RLS) ───────────────────────

    public function ajax_submit(): void {
        check_ajax_referer('blink_survey_submit', 'nonce');

        $survey_id = sanitize_key($_POST['survey_id'] ?? '');
        $answers   = json_decode(stripslashes($_POST['answers'] ?? '{}'), true);

        if (!$survey_id || !is_array($answers)) {
            wp_send_json_error('Invalid data', 400);
        }

        // Sanitize each answer value to prevent stored XSS
        $clean_answers = [];
        foreach ($answers as $k => $v) {
            $key = sanitize_key($k);
            if (!$key) continue;
            if (is_array($v)) {
                $clean_answers[$key] = array_map('sanitize_text_field', $v);
            } else {
                $clean_answers[$key] = sanitize_textarea_field($v);
            }
        }
        // Limit payload size to prevent bloat
        $payload = wp_json_encode($clean_answers);
        if (strlen($payload) > 65536) {
            wp_send_json_error('Submission too large', 400);
        }

        $project_id = Blink_Config::get('blink_project_id');
        $secret     = Blink_Config::get('blink_secret_key');
        $table      = self::table_name($survey_id);

        $row = [
            'id'         => 'res_' . bin2hex(random_bytes(8)),
            'survey_id'  => $survey_id,
            'answers'    => $payload,
            'created_at' => current_time('Y-m-d H:i:s'),
        ];

        if ($secret) {
            $url = Blink_Config::get_api_base() . "/api/db/{$project_id}/rest/v1/{$table}/";
            $res = wp_remote_post($url, [
                'headers' => [
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $secret,
                    'Prefer'        => 'return=minimal',
                ],
                'body'    => wp_json_encode($row),
                'timeout' => 15,
            ]);

            if (is_wp_error($res)) {
                wp_send_json_error($res->get_error_message(), 500);
            }

            $status = wp_remote_retrieve_response_code($res);
            if ($status >= 400) {
                $body = json_decode(wp_remote_retrieve_body($res), true);
                $err  = $body['details'] ?? $body['error'] ?? "HTTP {$status}";
                // If table missing, provision and retry
                if (stripos($err, 'no such table') !== false) {
                    $prov = $this->provision_survey_table($table);
                    if ($prov['error']) {
                        wp_send_json_error('Table provision failed: ' . $prov['error'], 500);
                    }
                    $res2 = wp_remote_post($url, [
                        'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $secret, 'Prefer' => 'return=minimal'],
                        'body'    => wp_json_encode($row), 'timeout' => 15,
                    ]);
                    if (is_wp_error($res2) || wp_remote_retrieve_response_code($res2) >= 400) {
                        wp_send_json_error('Database error after provisioning', 500);
                    }
                } else {
                    wp_send_json_error($err, 500);
                }
            }

            wp_send_json_success(['id' => $row['id']]);
        } else {
            // No secret — return data for client-side SDK fallback
            wp_send_json_success(['fallback' => true, 'table' => $table, 'data' => $row]);
        }
    }

    // ─── Provision table ─────────────────────────────────────────────────────

    public function provision_survey_table(string $table): array {
        $project_id = Blink_Config::get('blink_project_id');
        if (!Blink_Config::get('blink_secret_key') || !$project_id) return ['error' => 'Not configured'];

        $ddl = "CREATE TABLE IF NOT EXISTS {$table} (id TEXT PRIMARY KEY, survey_id TEXT, answers TEXT, created_at TEXT)";
        $res = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", ['query' => $ddl]);
        return $res['error'] ? ['error' => $res['error']] : ['error' => null];
    }

    // ─── Admin page render ────────────────────────────────────────────────────

    public function render(): void {
        $surveys = self::get_all();
        $nonce   = wp_create_nonce('blink_survey_nonce');
        $ajax    = admin_url('admin-ajax.php');
        // No dead $submit_nonce here — frontend nonce comes from Blink_Config::get_frontend_config()
        ?>
        <div class="wrap" id="blink-survey-admin" style="max-width:1300px;margin-right:20px">
        <style>
        #blink-survey-admin *{box-sizing:border-box}
        #blink-survey-admin{font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;font-size:13px}
        .bsa-header{display:flex;align-items:center;justify-content:space-between;margin:0 0 20px;padding-bottom:16px;border-bottom:1px solid #e2e4e7}
        .bsa-header h1{margin:0;font-size:20px;font-weight:700}
        /* Survey list */
        .bsa-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px;margin-top:8px}
        .bsa-card{background:#fff;border:1px solid #e2e4e7;border-radius:10px;padding:20px;position:relative;transition:box-shadow .15s}
        .bsa-card:hover{box-shadow:0 4px 16px rgba(0,0,0,.08)}
        .bsa-card-title{font-size:15px;font-weight:700;color:#1d2327;margin:0 0 6px}
        .bsa-card-meta{font-size:12px;color:#888;margin-bottom:14px}
        .bsa-card-actions{display:flex;gap:6px;flex-wrap:wrap}
        /* Editor */
        #bsa-editor{display:none;background:#fff;border:1px solid #e2e4e7;border-radius:10px;overflow:hidden}
        .bsa-editor-top{display:flex;align-items:center;gap:12px;padding:14px 20px;border-bottom:1px solid #e2e4e7;background:#f8f9fa}
        .bsa-editor-body{display:grid;grid-template-columns:280px 1fr 320px;min-height:600px}
        /* Question list */
        .bsa-qlist{border-right:1px solid #e2e4e7;background:#f8f9fa;overflow-y:auto;max-height:700px}
        .bsa-qlist-header{padding:12px 14px;font-size:11px;font-weight:600;text-transform:uppercase;letter-spacing:.05em;color:#888;border-bottom:1px solid #e2e4e7}
        .bsa-qitem{padding:10px 14px;cursor:pointer;border-bottom:1px solid #f0f0f1;display:flex;align-items:center;gap:8px;transition:background .1s}
        .bsa-qitem:hover{background:#f0f0f2}
        .bsa-qitem.active{background:#eff6ff;border-left:3px solid #2271b1}
        .bsa-qitem-num{width:22px;height:22px;border-radius:50%;background:#e2e4e7;font-size:11px;font-weight:700;display:flex;align-items:center;justify-content:center;flex-shrink:0;color:#444}
        .bsa-qitem.active .bsa-qitem-num{background:#2271b1;color:#fff}
        .bsa-qitem-info{flex:1;min-width:0}
        .bsa-qitem-title{font-size:12.5px;font-weight:600;color:#1d2327;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
        .bsa-qitem-type{font-size:11px;color:#888}
        .bsa-qitem-del{width:22px;height:22px;background:none;border:none;color:#ccc;cursor:pointer;font-size:16px;display:flex;align-items:center;justify-content:center;border-radius:4px;flex-shrink:0}
        .bsa-qitem-del:hover{color:#ef4444;background:#fee2e2}
        .bsa-add-q{padding:12px 14px;border-top:1px solid #e2e4e7}
        .bsa-add-q select{width:100%;margin-bottom:6px;padding:6px 8px;border:1px solid #ddd;border-radius:6px;font-size:12px}
        /* Question editor panel */
        .bsa-qeditor{padding:20px;border-right:1px solid #e2e4e7;overflow-y:auto;max-height:700px}
        .bsa-qeditor-empty{display:flex;align-items:center;justify-content:center;height:100%;color:#aaa;font-size:14px;text-align:center;padding:40px}
        .bsa-field{margin-bottom:16px}
        .bsa-field label{display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px}
        .bsa-field input,.bsa-field textarea,.bsa-field select{width:100%;padding:8px 10px;border:1.5px solid #e2e4e7;border-radius:7px;font-size:13px;font-family:inherit;outline:none;transition:border-color .12s}
        .bsa-field input:focus,.bsa-field textarea:focus,.bsa-field select:focus{border-color:#2271b1}
        .bsa-choice-row{display:flex;gap:6px;margin-bottom:6px;align-items:center}
        .bsa-choice-row input{flex:1;padding:7px 10px;border:1px solid #e2e4e7;border-radius:6px;font-size:12.5px}
        .bsa-choice-del{background:none;border:none;color:#ccc;cursor:pointer;font-size:18px;line-height:1;padding:0 4px}
        .bsa-choice-del:hover{color:#ef4444}
        .bsa-toggle-row{display:flex;align-items:center;justify-content:space-between;padding:8px 0}
        .bsa-toggle-row label{font-size:13px;color:#374151}
        /* Survey settings panel */
        .bsa-settings{padding:20px;overflow-y:auto;max-height:700px;background:#fafafa}
        .bsa-settings h3{font-size:13px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#888;margin:0 0 14px}
        .bsa-color-row{display:flex;align-items:center;gap:8px;margin-bottom:10px}
        .bsa-color-row label{font-size:12.5px;color:#374151;width:120px;flex-shrink:0}
        .bsa-color-row input[type=color]{width:36px;height:28px;border:1px solid #e2e4e7;border-radius:5px;cursor:pointer;padding:2px}
        .bsa-color-row input[type=text]{flex:1;padding:5px 8px;border:1px solid #e2e4e7;border-radius:5px;font-size:12px;font-family:monospace}
        /* Buttons */
        .bsa-btn{display:inline-flex;align-items:center;gap:5px;padding:7px 14px;border-radius:7px;font-size:12.5px;font-weight:500;cursor:pointer;border:1px solid #e2e4e7;background:#fff;color:#374151;transition:all .12s;font-family:inherit;text-decoration:none}
        .bsa-btn:hover{border-color:#9ca3af;background:#f9fafb}
        .bsa-btn-primary{background:#2271b1;color:#fff;border-color:#2271b1}
        .bsa-btn-primary:hover{background:#1b5e92}
        .bsa-btn-success{background:#059669;color:#fff;border-color:#059669}
        .bsa-btn-success:hover{background:#047857}
        .bsa-btn-danger{color:#dc2626;border-color:#fca5a5;background:#fff5f5}
        .bsa-btn-danger:hover{background:#fee2e2}
        .bsa-btn-sm{padding:4px 10px;font-size:11.5px}
        /* Shortcode hint */
        .bsa-embed{background:#f0f6ff;border:1px solid #c3d8ed;border-radius:7px;padding:12px 14px;font-size:12.5px;margin-top:10px}
        .bsa-embed code{background:#e0eeff;padding:2px 6px;border-radius:3px}
        /* Toast */
        #bsa-toast{position:fixed;bottom:24px;right:24px;z-index:99999;display:flex;flex-direction:column;gap:8px;pointer-events:none}
        .bsa-toast{background:#09090b;color:#fafafa;padding:10px 16px;border-radius:8px;font-size:13px;font-weight:500;box-shadow:0 4px 16px rgba(0,0,0,.2);animation:bsaToastIn .2s ease both}
        .bsa-toast.success{background:#14532d}
        .bsa-toast.error{background:#7f1d1d}
        @keyframes bsaToastIn{from{opacity:0;transform:translateY(8px)}}
        </style>

        <!-- Toast -->
        <div id="bsa-toast"></div>

        <!-- Header -->
        <div class="bsa-header">
            <h1>Blink Connect — Surveys</h1>
            <button class="bsa-btn bsa-btn-primary" id="bsa-new-btn">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                Create Survey
            </button>
        </div>

        <!-- Survey List -->
        <div id="bsa-list">
            <?php if (empty($surveys)): ?>
            <div style="text-align:center;padding:60px 20px;color:#888">
                <div style="font-size:40px;margin-bottom:12px">📋</div>
                <strong style="font-size:15px;color:#374151">No surveys yet</strong>
                <p style="margin:8px 0 0">Create your first Typeform-style survey to get started.</p>
            </div>
            <?php else: ?>
            <div class="bsa-grid">
                <?php foreach ($surveys as $s): ?>
                <div class="bsa-card">
                    <div class="bsa-card-title"><?php echo esc_html($s['title']); ?></div>
                    <div class="bsa-card-meta"><?php echo count($s['questions']); ?> questions · Created <?php echo esc_html(date('M j, Y', strtotime($s['created_at']))); ?></div>
                    <div class="bsa-card-actions">
                        <button class="bsa-btn bsa-btn-sm bsa-btn-primary bsa-edit-btn" data-id="<?php echo esc_attr($s['id']); ?>">Edit</button>
                        <a href="<?php echo esc_url(get_permalink(get_page_by_path('survey-' . $s['id'])) ?: site_url('/survey/?id=' . $s['id'])); ?>" target="_blank" class="bsa-btn bsa-btn-sm">Preview ↗</a>
                        <button class="bsa-btn bsa-btn-sm bsa-delete-btn bsa-btn-danger" data-id="<?php echo esc_attr($s['id']); ?>">Delete</button>
                    </div>
                    <div class="bsa-embed" style="margin-top:12px">
                        <strong>Embed:</strong><br>
                        <code>[blink_survey id="<?php echo esc_attr($s['id']); ?>"]</code><br>
                        <code>[blink_survey id="<?php echo esc_attr($s['id']); ?>" mode="popup"]</code>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- Editor (hidden by default, shown when editing) -->
        <div id="bsa-editor" style="margin-top:20px">
            <div class="bsa-editor-top">
                <button class="bsa-btn" id="bsa-back-btn">← Surveys</button>
                <input type="text" id="bsa-survey-title" placeholder="Survey Title" style="flex:1;padding:8px 12px;border:1.5px solid #e2e4e7;border-radius:7px;font-size:14px;font-weight:600;outline:none">
                <button class="bsa-btn bsa-btn-success" id="bsa-save-btn">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><polyline points="17 21 17 13 7 13 7 21"/><polyline points="7 3 7 8 15 8"/></svg>
                    Save Survey
                </button>
            </div>

            <div class="bsa-editor-body">
                <!-- Left: Question list -->
                <div class="bsa-qlist">
                    <div class="bsa-qlist-header">Questions</div>
                    <div id="bsa-qlist-items"></div>
                    <div class="bsa-add-q">
                        <select id="bsa-add-type">
                            <?php foreach (self::QUESTION_TYPES as $k => $v): ?>
                            <option value="<?php echo esc_attr($k); ?>"><?php echo esc_html($v); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <button class="bsa-btn" style="width:100%;justify-content:center" id="bsa-add-q-btn">+ Add Question</button>
                    </div>
                </div>

                <!-- Middle: Question editor -->
                <div class="bsa-qeditor" id="bsa-qeditor">
                    <div class="bsa-qeditor-empty">Select a question to edit it</div>
                </div>

                <!-- Right: Survey settings -->
                <div class="bsa-settings">
                    <h3>Survey Settings</h3>
                    <div class="bsa-field"><label>Description</label><textarea id="bsa-survey-desc" rows="2" placeholder="Optional subtitle"></textarea></div>
                    <div class="bsa-field"><label>Welcome Title</label><input type="text" id="bsa-welcome-title" value="Welcome!"></div>
                    <div class="bsa-field"><label>Welcome Subtitle</label><input type="text" id="bsa-welcome-sub" placeholder="Takes 2 minutes..."></div>
                    <div class="bsa-field"><label>Start Button Text</label><input type="text" id="bsa-button-text" value="Start Survey"></div>
                    <div class="bsa-field"><label>Submit Button</label><input type="text" id="bsa-submit-text" value="Submit"></div>
                    <div class="bsa-field"><label>Thank You Title</label><input type="text" id="bsa-ty-title" value="Thank you!"></div>
                    <div class="bsa-field"><label>Thank You Message</label><textarea id="bsa-ty-msg" rows="2" placeholder="Your response has been recorded."></textarea></div>

                    <h3 style="margin-top:20px">Theme</h3>
                    <div class="bsa-color-row">
                        <label>Primary Color</label>
                        <input type="color" id="bsa-color-primary" value="#6366f1">
                        <input type="text" id="bsa-color-primary-hex" value="#6366f1" maxlength="7" style="font-family:monospace">
                    </div>
                    <div class="bsa-color-row">
                        <label>Background</label>
                        <input type="color" id="bsa-color-bg" value="#ffffff">
                        <input type="text" id="bsa-color-bg-hex" value="" placeholder="(auto)" maxlength="7" style="font-family:monospace">
                    </div>
                    <div class="bsa-color-row">
                        <label>Text Color</label>
                        <input type="color" id="bsa-color-text" value="#09090b">
                        <input type="text" id="bsa-color-text-hex" value="" placeholder="(auto)" maxlength="7" style="font-family:monospace">
                    </div>
                </div>
            </div>
        </div>

        <script>
        (function($) {
            var NONCE     = <?php echo wp_json_encode($nonce); ?>;
            var AJAX_URL  = <?php echo wp_json_encode($ajax); ?>;
            var TYPES     = <?php echo wp_json_encode(self::QUESTION_TYPES); ?>;
            var SURVEYS   = <?php echo wp_json_encode(array_values($surveys)); ?>;

            var currentSurveyId  = null;
            var questions        = [];
            var activeQIndex     = -1;

            // ── Utils ────────────────────────────────────────────────
            function genId() { return 'q_' + Math.random().toString(36).slice(2, 8); }
            function escHtml(s) { var d=document.createElement('div'); d.textContent=String(s||''); return d.innerHTML; }
            function toast(msg, type) {
                var el = $('<div class="bsa-toast ' + (type||'') + '">' + escHtml(msg) + '</div>');
                $('#bsa-toast').append(el);
                setTimeout(function(){ el.fadeOut(300, function(){ el.remove(); }); }, 2800);
            }

            // ── Color pickers sync ───────────────────────────────────
            function syncColor(colorId, hexId) {
                $('#' + colorId).on('input', function() { $('#' + hexId).val(this.value); });
                $('#' + hexId).on('input', function() {
                    var v = this.value;
                    if (/^#[0-9a-f]{6}$/i.test(v)) $('#' + colorId).val(v);
                });
            }
            syncColor('bsa-color-primary','bsa-color-primary-hex');
            syncColor('bsa-color-bg','bsa-color-bg-hex');
            syncColor('bsa-color-text','bsa-color-text-hex');

            // ── Show/hide views ──────────────────────────────────────
            function showList() { $('#bsa-list').show(); $('#bsa-editor').hide(); currentSurveyId=null; questions=[]; activeQIndex=-1; }
            function showEditor() { $('#bsa-list').hide(); $('#bsa-editor').show(); }
            $('#bsa-back-btn').on('click', showList);

            // ── New survey ───────────────────────────────────────────
            $('#bsa-new-btn').on('click', function() {
                currentSurveyId = null;
                questions = [{ id: genId(), type: 'short_text', title: 'What is your name?', description: '', required: true, placeholder: 'Type your answer here...' }];
                activeQIndex = 0;
                $('#bsa-survey-title').val('My Survey');
                $('#bsa-survey-desc').val('');
                $('#bsa-welcome-title').val('Welcome!');
                $('#bsa-welcome-sub').val('');
                $('#bsa-button-text').val('Start Survey');
                $('#bsa-submit-text').val('Submit');
                $('#bsa-ty-title').val('Thank you!');
                $('#bsa-ty-msg').val('');
                $('#bsa-color-primary, #bsa-color-primary-hex').val('#6366f1');
                $('#bsa-color-bg-hex').val(''); $('#bsa-color-text-hex').val('');
                renderQList();
                renderQEditor(0);
                showEditor();
            });

            // ── Edit existing survey ─────────────────────────────────
            $(document).on('click', '.bsa-edit-btn', function() {
                var id = $(this).data('id');
                var s  = SURVEYS.find(function(x){ return x.id === id; });
                if (!s) return;
                currentSurveyId = s.id;
                questions = JSON.parse(JSON.stringify(s.questions || []));
                activeQIndex = questions.length > 0 ? 0 : -1;
                $('#bsa-survey-title').val(s.title || '');
                $('#bsa-survey-desc').val(s.description || '');
                $('#bsa-welcome-title').val(s.welcome_title || 'Welcome!');
                $('#bsa-welcome-sub').val(s.welcome_subtitle || '');
                $('#bsa-button-text').val(s.button_text || 'Start Survey');
                $('#bsa-submit-text').val(s.submit_text || 'Submit');
                $('#bsa-ty-title').val(s.thank_you_title || 'Thank you!');
                $('#bsa-ty-msg').val(s.thank_you_message || '');
                var th = s.theme || {};
                $('#bsa-color-primary').val(th.primary_color || '#6366f1');
                $('#bsa-color-primary-hex').val(th.primary_color || '#6366f1');
                $('#bsa-color-bg-hex').val(th.bg_color || '');
                $('#bsa-color-text-hex').val(th.text_color || '');
                renderQList();
                if (activeQIndex >= 0) renderQEditor(activeQIndex);
                showEditor();
            });

            // ── Delete survey ────────────────────────────────────────
            $(document).on('click', '.bsa-delete-btn', function() {
                if (!confirm('Delete this survey? This cannot be undone.')) return;
                var id = $(this).data('id');
                $.post(AJAX_URL, { action:'blink_survey_delete', nonce:NONCE, id:id }, function(res) {
                    if (res.success) {
                        SURVEYS = SURVEYS.filter(function(s){ return s.id !== id; });
                        location.reload();
                    } else { toast(res.data || 'Delete failed', 'error'); }
                });
            });

            // ── Question list render ─────────────────────────────────
            function renderQList() {
                var html = '';
                questions.forEach(function(q, i) {
                    html += '<div class="bsa-qitem' + (i===activeQIndex?' active':'') + '" data-idx="' + i + '">' +
                        '<div class="bsa-qitem-num">' + (i+1) + '</div>' +
                        '<div class="bsa-qitem-info"><div class="bsa-qitem-title">' + escHtml(q.title||'Untitled') + '</div><div class="bsa-qitem-type">' + escHtml(TYPES[q.type]||q.type) + '</div></div>' +
                        '<button class="bsa-qitem-del" data-idx="' + i + '" title="Remove">×</button></div>';
                });
                $('#bsa-qlist-items').html(html);
            }
            $(document).on('click', '.bsa-qitem', function(e) {
                if ($(e.target).hasClass('bsa-qitem-del')) return;
                var idx = +$(this).data('idx');
                activeQIndex = idx;
                renderQList();
                renderQEditor(idx);
            });
            $(document).on('click', '.bsa-qitem-del', function(e) {
                e.stopPropagation();
                var idx = +$(this).data('idx');
                questions.splice(idx, 1);
                if (activeQIndex >= questions.length) activeQIndex = questions.length - 1;
                renderQList();
                if (activeQIndex >= 0) renderQEditor(activeQIndex); else $('#bsa-qeditor').html('<div class="bsa-qeditor-empty">Select a question to edit it</div>');
            });

            // ── Add question ─────────────────────────────────────────
            $('#bsa-add-q-btn').on('click', function() {
                var type = $('#bsa-add-type').val();
                var q = { id: genId(), type: type, title: 'New question', description: '', required: false, placeholder: 'Type your answer here...' };
                if (type === 'single_choice' || type === 'multiple_choice') q.choices = ['Option 1', 'Option 2', 'Option 3'];
                if (type === 'rating') q.max = 5;
                if (type === 'yes_no') { q.yes_label = 'Yes'; q.no_label = 'No'; }
                questions.push(q);
                activeQIndex = questions.length - 1;
                renderQList();
                renderQEditor(activeQIndex);
            });

            // ── Question editor render ────────────────────────────────
            function renderQEditor(idx) {
                var q   = questions[idx];
                if (!q) return;
                var html = '<div class="bsa-field"><label>Question ' + (idx+1) + ' — ' + escHtml(TYPES[q.type]||q.type) + '</label>' +
                    '<input type="text" id="bsa-q-title" value="' + escHtml(q.title) + '" placeholder="Question text"></div>' +
                    '<div class="bsa-field"><label>Description (optional)</label><input type="text" id="bsa-q-desc" value="' + escHtml(q.description||'') + '" placeholder="Sub-text or instructions"></div>';

                if (q.type === 'short_text' || q.type === 'long_text' || q.type === 'email') {
                    html += '<div class="bsa-field"><label>Placeholder</label><input type="text" id="bsa-q-placeholder" value="' + escHtml(q.placeholder||'') + '"></div>';
                }
                if (q.type === 'single_choice' || q.type === 'multiple_choice') {
                    html += '<div class="bsa-field"><label>Choices</label><div id="bsa-choices">';
                    (q.choices || []).forEach(function(c, ci) {
                        html += '<div class="bsa-choice-row"><input type="text" class="bsa-choice-input" data-ci="' + ci + '" value="' + escHtml(c) + '" placeholder="Option ' + (ci+1) + '"><button class="bsa-choice-del" data-ci="' + ci + '">×</button></div>';
                    });
                    html += '</div><button class="bsa-btn bsa-btn-sm" id="bsa-add-choice" style="margin-top:6px">+ Add Choice</button></div>';
                }
                if (q.type === 'rating') {
                    html += '<div class="bsa-field"><label>Max Stars</label><input type="number" id="bsa-q-max" value="' + (q.max||5) + '" min="2" max="10"></div>';
                }
                if (q.type === 'yes_no') {
                    html += '<div class="bsa-field"><label>Yes Label</label><input type="text" id="bsa-q-yes" value="' + escHtml(q.yes_label||'Yes') + '"></div>' +
                        '<div class="bsa-field"><label>No Label</label><input type="text" id="bsa-q-no" value="' + escHtml(q.no_label||'No') + '"></div>';
                }
                html += '<div class="bsa-toggle-row"><label>Required</label><input type="checkbox" id="bsa-q-required"' + (q.required?' checked':'') + '></div>';
                $('#bsa-qeditor').html(html);

                // Wire events to update the question object live
                $('#bsa-q-title').on('input', function() { questions[idx].title = this.value; renderQList(); });
                $('#bsa-q-desc').on('input', function() { questions[idx].description = this.value; });
                $('#bsa-q-placeholder').on('input', function() { questions[idx].placeholder = this.value; });
                $('#bsa-q-required').on('change', function() { questions[idx].required = this.checked; });
                $('#bsa-q-max').on('input', function() { questions[idx].max = +this.value || 5; });
                $('#bsa-q-yes').on('input', function() { questions[idx].yes_label = this.value; });
                $('#bsa-q-no').on('input', function() { questions[idx].no_label = this.value; });

                // Choice events
                $(document).off('input.choice change.choice click.choice');
                $(document).on('input.choice', '.bsa-choice-input', function() {
                    questions[idx].choices[+$(this).data('ci')] = this.value;
                });
                $(document).on('click.choice', '.bsa-choice-del', function() {
                    questions[idx].choices.splice(+$(this).data('ci'), 1);
                    renderQEditor(idx);
                });
                $('#bsa-add-choice').on('click', function() {
                    if (!questions[idx].choices) questions[idx].choices = [];
                    questions[idx].choices.push('Option ' + (questions[idx].choices.length + 1));
                    renderQEditor(idx);
                });
            }

            // ── Save survey ──────────────────────────────────────────
            $('#bsa-save-btn').on('click', function() {
                var btn = $(this).prop('disabled', true).text('Saving...');
                var survey = {
                    id:               currentSurveyId || '',
                    title:            $('#bsa-survey-title').val().trim() || 'My Survey',
                    description:      $('#bsa-survey-desc').val().trim(),
                    welcome_title:    $('#bsa-welcome-title').val().trim(),
                    welcome_subtitle: $('#bsa-welcome-sub').val().trim(),
                    button_text:      $('#bsa-button-text').val().trim() || 'Start Survey',
                    submit_text:      $('#bsa-submit-text').val().trim() || 'Submit',
                    thank_you_title:  $('#bsa-ty-title').val().trim() || 'Thank you!',
                    thank_you_message:$('#bsa-ty-msg').val().trim(),
                    theme: {
                        primary_color: $('#bsa-color-primary-hex').val().trim() || '#6366f1',
                        bg_color:      $('#bsa-color-bg-hex').val().trim() || '',
                        text_color:    $('#bsa-color-text-hex').val().trim() || '',
                    },
                    questions: questions,
                    created_at: currentSurveyId ? (SURVEYS.find(function(s){ return s.id===currentSurveyId; })||{}).created_at || '' : '',
                };

                $.post(AJAX_URL, { action:'blink_survey_save', nonce:NONCE, survey: JSON.stringify(survey) }, function(res) {
                    btn.prop('disabled', false).text('Save Survey');
                    if (res.success) {
                        currentSurveyId = res.data.id;
                        var saved = res.data.survey;
                        var idx = SURVEYS.findIndex(function(s){ return s.id===saved.id; });
                        if (idx >= 0) SURVEYS[idx] = saved; else SURVEYS.push(saved);
                        toast('Survey saved!', 'success');
                    } else { toast(res.data || 'Save failed', 'error'); }
                }).fail(function() {
                    btn.prop('disabled', false).text('Save Survey');
                    toast('Network error', 'error');
                });
            });

        })(jQuery);
        </script>
        </div>
        <?php
    }

    public function __construct() {
        add_action('rest_api_init',                 [$this, 'register_rest_routes']);
        add_action('wp_ajax_blink_survey_save',     [$this, 'ajax_save']);
        add_action('wp_ajax_blink_survey_delete',   [$this, 'ajax_delete']);
        add_action('wp_ajax_blink_survey_submit',        [$this, 'ajax_submit']);
        add_action('wp_ajax_nopriv_blink_survey_submit', [$this, 'ajax_submit']);
    }
}
