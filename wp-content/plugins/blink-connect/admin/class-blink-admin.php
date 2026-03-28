<?php
defined('ABSPATH') || exit;

class Blink_Admin {
    public function __construct() {
        add_action('admin_menu',      [$this, 'add_menu']);
        add_action('admin_init',      [$this, 'register_settings']);
        add_action('admin_head',      [$this, 'admin_styles']);
        // DB Studio AJAX handlers
        add_action('wp_ajax_blink_db_update_row', [$this, 'ajax_db_update_row']);
        add_action('wp_ajax_blink_db_delete_row', [$this, 'ajax_db_delete_row']);
        add_action('wp_ajax_blink_db_insert_row', [$this, 'ajax_db_insert_row']);
    }

    // ─── DB Studio AJAX helpers ───────────────────────────────────────────────

    private function db_nonce_check(): void {
        check_ajax_referer('blink_db_studio', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);
    }

    private function db_project(): array {
        $project_id = Blink_Config::get('blink_project_id');
        $secret     = Blink_Config::get('blink_secret_key');
        if (!$project_id || !$secret) wp_send_json_error('Not configured', 400);
        return [$project_id, $secret];
    }

    public function ajax_db_update_row(): void {
        $this->db_nonce_check();
        [$project_id] = $this->db_project();
        $table  = sanitize_key($_POST['table'] ?? '');
        $row_id = sanitize_text_field($_POST['row_id'] ?? '');
        $data   = json_decode(stripslashes($_POST['data'] ?? '{}'), true) ?: [];
        if (!$table || !$row_id) wp_send_json_error('Missing table or row_id', 400);

        // Build SET clause and values array — sanitize column names to prevent SQL injection
        $cols   = array_map('sanitize_key', array_keys($data));
        $vals   = array_values($data);
        $set    = implode(', ', array_map(fn($c) => "{$c} = ?", $cols));
        $query  = "UPDATE {$table} SET {$set} WHERE id = ?";
        $vals[] = $row_id;

        $res = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", [
            'query' => $query,
            'args'  => $vals,
        ]);
        $res['error'] ? wp_send_json_error($res['error']) : wp_send_json_success(['updated' => true]);
    }

    public function ajax_db_delete_row(): void {
        $this->db_nonce_check();
        [$project_id] = $this->db_project();
        $table  = sanitize_key($_POST['table'] ?? '');
        $row_id = sanitize_text_field($_POST['row_id'] ?? '');
        if (!$table || !$row_id) wp_send_json_error('Missing table or row_id', 400);

        $res = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", [
            'query' => "DELETE FROM {$table} WHERE id = ?",
            'args'  => [$row_id],
        ]);
        $res['error'] ? wp_send_json_error($res['error']) : wp_send_json_success(['deleted' => true]);
    }

    public function ajax_db_insert_row(): void {
        $this->db_nonce_check();
        [$project_id] = $this->db_project();
        $table = sanitize_key($_POST['table'] ?? '');
        $data  = json_decode(stripslashes($_POST['data'] ?? '{}'), true) ?: [];
        if (!$table) wp_send_json_error('Missing table', 400);

        // Generate ID server-side
        $data['id']         = 'row_' . substr(md5(uniqid('', true)), 0, 12);
        $data['created_at'] = current_time('Y-m-d H:i:s');

        $cols  = array_map('sanitize_key', array_keys($data));
        $vals  = array_values($data);
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $query = "INSERT INTO {$table} (" . implode(', ', $cols) . ") VALUES ({$placeholders})";

        $res = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", [
            'query' => $query,
            'args'  => $vals,
        ]);
        $res['error'] ? wp_send_json_error($res['error']) : wp_send_json_success(['id' => $data['id']]);
    }

    public function add_menu(): void {
        add_menu_page(
            'Blink Connect',
            'Blink Connect',
            'manage_options',
            'blink-connect',
            [$this, 'render_page'],
            'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>'),
            80
        );

        add_submenu_page('blink-connect', 'Settings',         'Settings',         'manage_options', 'blink-connect',            [$this, 'render_page']);
        add_submenu_page('blink-connect', 'Database',        'Database',        'manage_options', 'blink-database',           [$this, 'render_database']);
        add_submenu_page('blink-connect', 'AI Models',       'AI Models',       'manage_options', 'blink-ai-models',          function() { global $blink_models_admin_instance; if ($blink_models_admin_instance) $blink_models_admin_instance->render(); else (new Blink_Models_Admin())->render(); });
        add_submenu_page('blink-connect', 'AI Agent',        'AI Agent ✦',      'manage_options', 'blink-ai-agent',           function() { global $blink_agent_admin_instance;  if ($blink_agent_admin_instance)  $blink_agent_admin_instance->render();  else (new Blink_Agent_Admin())->render();  });
        add_submenu_page('blink-connect', 'Surveys',         'Surveys 📋',      'manage_options', 'blink-surveys',            function() { global $blink_survey_admin_instance; if ($blink_survey_admin_instance) $blink_survey_admin_instance->render(); else (new Blink_Survey_Admin())->render(); });
        add_submenu_page('blink-connect', 'Knowledge Base',  'Knowledge Base',  'manage_options', 'blink-knowledge-base',     [$this, 'render_knowledge_base']);
        add_submenu_page('blink-connect', 'Chatbots',        'Chatbots',        'manage_options', 'blink-chatbots',           [$this, 'render_chatbots']);
        add_submenu_page('blink-connect', 'Image Generator', 'Image Generator', 'manage_options', 'blink-image-generator',    [$this, 'render_image_generator']);
        add_submenu_page('blink-connect', 'Forms',           'Forms',           'manage_options', 'blink-forms',              [$this, 'render_forms']);
    }

    public function register_settings(): void {
        foreach (Blink_Config::get_all_keys() as $key) {
            register_setting('blink_connect_settings', $key);
        }
    }

    public function admin_styles(): void {
        $screen = get_current_screen();
        if (!$screen || strpos($screen->id, 'blink') === false) return;
        echo '<style>
        .blink-wrap { max-width: 740px; }
        .blink-wrap h1 { font-weight: 700; font-size: 20px; }
        .blink-wrap .blink-desc { color: #646970; margin-bottom: 24px; }
        .blink-connected { padding: 12px 16px; background: #ecfdf5; border: 1px solid #6ee7b7; border-radius: 6px; color: #065f46; display: flex; align-items: center; gap: 8px; margin-bottom: 24px; }
        .blink-doc-list { margin-top: 16px; }
        .blink-doc-item { display: flex; align-items: center; gap: 12px; padding: 10px 14px; background: #fff; border: 1px solid #ddd; border-radius: 6px; margin-bottom: 8px; }
        .blink-doc-item .doc-title { font-weight: 600; flex: 1; }
        .blink-doc-item .doc-meta { font-size: 12px; color: #888; }
        .blink-doc-item .doc-delete { color: #dc2626; cursor: pointer; background: none; border: none; font-size: 18px; line-height: 1; padding: 0 4px; }
        .blink-add-form { background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 8px; padding: 20px; margin-top: 20px; }
        .blink-add-form h3 { margin: 0 0 16px; font-size: 15px; }
        .blink-add-form input[type=text], .blink-add-form textarea { width: 100%; box-sizing: border-box; margin-bottom: 12px; }
        .blink-url-row { display: flex; gap: 8px; }
        .blink-url-row input { flex: 1; }
        .blink-tabs { display: flex; gap: 4px; margin-bottom: 20px; border-bottom: 1px solid #ddd; padding-bottom: 0; }
        .blink-tab-btn { padding: 8px 16px; border: none; background: none; cursor: pointer; font-size: 14px; border-bottom: 2px solid transparent; margin-bottom: -1px; text-decoration: none; color: inherit; display: inline-block; }
        .blink-tab-btn.active { border-bottom-color: #2271b1; color: #2271b1; font-weight: 600; }
        #blink-loading { display: none; color: #888; font-size: 13px; margin-top: 8px; }
        .blink-collection-badge { background: #ede9fe; color: #5b21b6; font-size: 11px; padding: 2px 8px; border-radius: 12px; font-weight: 600; }
        .blink-empty { color: #888; font-style: italic; padding: 20px 0; text-align: center; }
        .blink-shortcode-hint { background: #f0f6ff; border: 1px solid #c3d8ed; border-radius: 6px; padding: 12px 16px; margin-top: 20px; font-size: 13px; }
        .blink-shortcode-hint code { background: #e0eeff; padding: 2px 6px; border-radius: 3px; }
        </style>' . "\n";
    }

    // ─── Settings page ────────────────────────────────────────────────────────

    public function render_page(): void {
        $configured = Blink_Config::is_configured();
        ?>
        <div class="wrap blink-wrap">
            <h1>Blink Connect — Settings</h1>
            <p class="blink-desc">Connect your WordPress site to Blink for AI chatbots, image generation, databases, and more.</p>

            <?php if ($configured): ?>
            <div class="blink-connected">&#9679; Connected to Blink project <strong><?php echo esc_html(Blink_Config::get('blink_project_id')); ?></strong></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php settings_fields('blink_connect_settings'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th><label for="blink_project_id">Project ID</label></th>
                        <td>
                            <input type="text" id="blink_project_id" name="blink_project_id"
                                value="<?php echo esc_attr(Blink_Config::get('blink_project_id')); ?>"
                                class="regular-text" placeholder="proj_xxxxxxxxxxxx" />
                            <p class="description">Find this in your <a href="https://blink.new" target="_blank">Blink dashboard</a>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="blink_publishable_key">Publishable Key</label></th>
                        <td>
                            <input type="text" id="blink_publishable_key" name="blink_publishable_key"
                                value="<?php echo esc_attr(Blink_Config::get('blink_publishable_key')); ?>"
                                class="regular-text" placeholder="blnk_pk_xxxxxxxxxxxx" />
                            <p class="description">Client-safe key for frontend widgets.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="blink_secret_key">Secret Key</label></th>
                        <td>
                            <input type="password" id="blink_secret_key" name="blink_secret_key"
                                value="<?php echo esc_attr(Blink_Config::get('blink_secret_key')); ?>"
                                class="regular-text" placeholder="blnk_sk_xxxxxxxxxxxx" autocomplete="off" />
                            <p class="description">Server-side only — never exposed to the browser. Required for the <a href="<?php echo esc_url(admin_url('admin.php?page=blink-database')); ?>">Database</a> admin panel.</p>
                        </td>
                    </tr>
                    <tr>
                        <th><label for="blink_default_chat_model">Default Chat Model</label></th>
                        <td>
                            <input type="text" id="blink_default_chat_model" name="blink_default_chat_model"
                                value="<?php echo esc_attr(Blink_Config::get('blink_default_chat_model')); ?>"
                                class="regular-text" placeholder="google/gemini-2.0-flash-lite" />
                            <p class="description">
                                Gateway model ID used by all AI Chat widgets unless overridden per block or per collection.
                                <a href="<?php echo esc_url(admin_url('admin.php?page=blink-ai-models')); ?>">Browse available models →</a>
                            </p>
                        </td>
                    </tr>
                </table>

                <h2 style="font-size:16px;font-weight:600;margin-top:28px;">Features</h2>
                <table class="form-table" role="presentation">
                    <tr>
                        <th>AI Chat Widget</th>
                        <td><label><input type="checkbox" name="blink_chat_enabled" value="1" <?php checked(Blink_Config::get('blink_chat_enabled'), '1'); ?> /> Enable <code>[blink_chat]</code></label></td>
                    </tr>
                    <tr>
                        <th>AI Image Generation</th>
                        <td><label><input type="checkbox" name="blink_image_gen_enabled" value="1" <?php checked(Blink_Config::get('blink_image_gen_enabled'), '1'); ?> /> Enable <code>[blink_image_gen]</code></label></td>
                    </tr>
                    <tr>
                        <th>Database Forms</th>
                        <td><label><input type="checkbox" name="blink_form_enabled" value="1" <?php checked(Blink_Config::get('blink_form_enabled'), '1'); ?> /> Enable <code>[blink_form]</code></label></td>
                    </tr>
                </table>
                <?php submit_button('Save Settings'); ?>
            </form>

            <!-- Database Setup section -->
            <hr style="margin:28px 0" />
            <h2 style="font-size:16px;font-weight:600;margin:0 0 8px">Database Setup</h2>
            <p style="color:#646970;margin:0 0 14px;font-size:13px">
                Provisions all required database tables (user_images, contacts, survey_responses).
                This runs automatically when you save your Secret Key above — use this button if tables need to be re-created.
            </p>
            <?php if (!Blink_Config::is_configured()): ?>
            <p style="color:#b45309;font-size:13px">⚠ Configure Project ID and Secret Key first.</p>
            <?php else: ?>
            <button class="button button-secondary" id="blink-provision-btn">
                Provision Database Tables
            </button>
            <span id="blink-provision-status" style="margin-left:12px;font-size:13px;display:none"></span>
            <script>
            (function($) {
                $('#blink-provision-btn').on('click', function() {
                    var btn = $(this);
                    var status = $('#blink-provision-status');
                    btn.prop('disabled', true).text('Provisioning…');
                    status.show().css('color','#888').text('Running…');
                    $.post(ajaxurl, {
                        action: 'blink_provision_all',
                        nonce: <?php echo wp_json_encode(wp_create_nonce('blink_provision_all')); ?>
                    }, function(res) {
                        btn.prop('disabled', false).text('Provision Database Tables');
                        if (res.success) {
                            var rows = Object.entries(res.data.results).map(function(e) {
                                return e[0] + ': ' + e[1];
                            }).join(' · ');
                            status.css('color','#065f46').text('✓ ' + rows);
                        } else {
                            status.css('color','#dc2626').text('✗ ' + (res.data.message || 'Error'));
                        }
                    }).fail(function() {
                        btn.prop('disabled', false).text('Provision Database Tables');
                        status.css('color','#dc2626').text('✗ Request failed');
                    });
                });
            })(jQuery);
            </script>
            <?php endif; ?>

        </div>
        <?php
    }

    // ─── Knowledge Base page ──────────────────────────────────────────────────

    public function render_knowledge_base(): void {
        $all         = Blink_Rag_Admin::get_all();
        $collections = array_keys($all);
        $active_col  = sanitize_text_field($_GET['collection'] ?? ($collections[0] ?? 'default'));
        $docs        = $all[$active_col] ?? [];
        $nonce       = wp_create_nonce('blink_rag_nonce');
        $ajax_url    = admin_url('admin-ajax.php');
        $rest_base   = rest_url('blink/v1/rag/');
        ?>
        <div class="wrap blink-wrap">
            <h1>Blink Connect — Knowledge Base</h1>
            <p class="blink-desc">Add content that your AI chatbot will use to answer questions. Organised by collection name.</p>

            <?php if (!Blink_Config::is_configured()): ?>
            <div class="notice notice-warning inline"><p>Configure your Project ID in <a href="<?php echo esc_url(admin_url('admin.php?page=blink-connect')); ?>">Settings</a> first.</p></div>
            <?php endif; ?>

            <!-- Collection tabs — plain anchor links, no JS required -->
            <?php if (!empty($all)): ?>
            <div class="blink-tabs" id="blink-collection-tabs">
                <?php foreach ($collections as $col): ?>
                <a class="blink-tab-btn <?php echo $col === $active_col ? 'active' : ''; ?>"
                    href="<?php echo esc_url(admin_url('admin.php?page=blink-knowledge-base&collection=' . urlencode($col))); ?>"
                    data-collection="<?php echo esc_attr($col); ?>">
                    <?php echo esc_html($col); ?>
                    <span style="color:#888;font-weight:400;">(<?php echo count($all[$col]); ?>)</span>
                </a>
                <?php endforeach; ?>
                <button class="blink-tab-btn" id="blink-new-collection-btn">+ New collection</button>
            </div>
            <?php else: ?>
            <p class="blink-empty" style="margin-bottom:20px;">No collections yet. Add your first document below and choose a collection name.</p>
            <?php endif; ?>

            <!-- Document list -->
            <div class="blink-doc-list" id="blink-doc-list">
                <?php if (empty($docs)): ?>
                <p class="blink-empty" id="blink-no-docs">No documents in this collection yet.</p>
                <?php else: ?>
                <?php foreach ($docs as $doc): ?>
                <div class="blink-doc-item" data-id="<?php echo esc_attr($doc['id']); ?>">
                    <div>
                        <div class="doc-title"><?php echo esc_html($doc['title']); ?></div>
                        <div class="doc-meta"><?php echo esc_html($doc['word_count']); ?> words &middot; <?php echo esc_html($doc['source']); ?> &middot; <?php echo esc_html($doc['created_at']); ?></div>
                    </div>
                    <button class="doc-delete" data-id="<?php echo esc_attr($doc['id']); ?>" title="Delete">&times;</button>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <!-- Add document form -->
            <div class="blink-add-form">
                <h3>Add Document</h3>

                <label style="font-weight:600;display:block;margin-bottom:4px;">Collection name</label>
                <input type="text" id="blink-collection-input" value="<?php echo esc_attr($active_col); ?>" placeholder="e.g. my-docs, faq, products" />

                <div class="blink-tabs" style="margin: 16px 0 12px; border-bottom: 1px solid #ddd;">
                    <button class="blink-tab-btn active" data-tab="paste">Paste text</button>
                    <button class="blink-tab-btn" data-tab="url">Single URL</button>
                    <button class="blink-tab-btn" data-tab="crawl">🌐 Import Website</button>
                </div>

                <div id="tab-paste">
                    <label style="font-weight:600;display:block;margin-bottom:4px;">Title</label>
                    <input type="text" id="blink-doc-title" placeholder="e.g. About Us, FAQ, Product Features" />
                    <label style="font-weight:600;display:block;margin-bottom:4px;">Content</label>
                    <textarea id="blink-doc-content" rows="8" placeholder="Paste your content here — company info, FAQs, product descriptions, policies..."></textarea>
                    <button class="button button-primary" id="blink-save-btn">Add to Knowledge Base</button>
                </div>

                <div id="tab-url" style="display:none;">
                    <label style="font-weight:600;display:block;margin-bottom:4px;">Page URL</label>
                    <div class="blink-url-row">
                        <input type="url" id="blink-url-input" placeholder="https://yoursite.com/about" />
                        <button class="button" id="blink-fetch-btn">Fetch &amp; Preview</button>
                    </div>
                    <div id="blink-url-preview" style="margin-top:12px;display:none;">
                        <label style="font-weight:600;display:block;margin-bottom:4px;">Title</label>
                        <input type="text" id="blink-url-title" />
                        <label style="font-weight:600;display:block;margin-bottom:4px;">Content (edit if needed)</label>
                        <textarea id="blink-url-content" rows="6"></textarea>
                        <button class="button button-primary" id="blink-url-save-btn">Add to Knowledge Base</button>
                    </div>
                </div>

                <!-- Website crawler -->
                <div id="tab-crawl" style="display:none;">
                    <p style="margin:0 0 14px;color:#555;font-size:13px;">
                        Enter your website's root URL. Blink will discover all pages via <code>sitemap.xml</code>
                        (or by crawling links) and index them one by one into the selected collection.
                    </p>
                    <div style="display:grid;grid-template-columns:1fr auto auto;gap:8px;margin-bottom:12px;align-items:end;">
                        <div>
                            <label style="font-weight:600;display:block;margin-bottom:4px;">Website URL</label>
                            <input type="url" id="blink-crawl-url" placeholder="https://example.com" style="width:100%" />
                        </div>
                        <div>
                            <label style="font-weight:600;display:block;margin-bottom:4px;">Max pages</label>
                            <input type="number" id="blink-crawl-max" value="20" min="1" max="200" style="width:80px" />
                        </div>
                        <div style="padding-bottom:2px">
                            <button class="button" id="blink-crawl-discover-btn">Discover Pages</button>
                        </div>
                    </div>

                    <!-- Discovery results -->
                    <div id="blink-crawl-discovery" style="display:none;margin-bottom:12px">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px">
                            <strong id="blink-crawl-found-label" style="font-size:13px"></strong>
                            <div style="display:flex;gap:8px;align-items:center">
                                <span id="blink-crawl-source-label" style="font-size:11px;padding:2px 8px;border-radius:99px;background:#ede9fe;color:#5b21b6;font-weight:600"></span>
                                <button class="button button-primary" id="blink-crawl-import-btn">Import All</button>
                                <button class="button" id="blink-crawl-cancel-btn" style="display:none">Stop</button>
                            </div>
                        </div>

                        <!-- Progress bar -->
                        <div id="blink-crawl-progress-wrap" style="display:none;margin-bottom:10px">
                            <div style="background:#f0f0f1;border-radius:4px;height:8px;overflow:hidden;margin-bottom:4px">
                                <div id="blink-crawl-progress-bar" style="height:100%;background:#2271b1;width:0%;transition:width .3s"></div>
                            </div>
                            <div id="blink-crawl-progress-label" style="font-size:12px;color:#666"></div>
                        </div>

                        <!-- URL list -->
                        <div id="blink-crawl-url-list" style="max-height:220px;overflow-y:auto;border:1px solid #ddd;border-radius:6px;font-size:12px;font-family:monospace"></div>
                    </div>
                </div>

                <div id="blink-loading">Saving…</div>
                <div id="blink-msg" style="margin-top:8px;font-size:13px;"></div>
            </div>

            <!-- Usage hint -->
            <div class="blink-shortcode-hint">
                <strong>Usage:</strong> Place a chat widget on any page using the shortcode:<br>
                <code>[blink_chat collection="<?php echo esc_attr($active_col ?: 'my-docs'); ?>" title="Ask AI" position="bottom-right"]</code><br>
                <span style="color:#666;font-size:12px;">The AI will answer questions using only the documents in that collection.</span><br><br>
                <strong>REST endpoint:</strong> <code><?php echo esc_url($rest_base . $active_col); ?></code>
            </div>
        </div>

        <script>
        (function($) {
            var nonce      = <?php echo wp_json_encode($nonce); ?>;
            var ajaxUrl    = <?php echo wp_json_encode($ajax_url); ?>;
            var collection = <?php echo wp_json_encode($active_col); ?>;

            // Tab switching (add form tabs — hide all 3 panels, show selected)
            $('.blink-add-form .blink-tab-btn[data-tab]').on('click', function() {
                var tab = $(this).data('tab');
                $('.blink-add-form .blink-tab-btn[data-tab]').removeClass('active');
                $(this).addClass('active');
                $('#tab-paste, #tab-url, #tab-crawl').hide();
                $('#tab-' + tab).show();
            });

            // Update collection input when clicking a tab (tabs are now <a> links — no navigation needed)
            $('#blink-collection-tabs .blink-tab-btn[data-collection]').on('click', function() {
                $('#blink-collection-input').val($(this).data('collection'));
            });

            // New collection
            $('#blink-new-collection-btn').on('click', function() {
                var name = prompt('Collection name (letters, numbers, hyphens):');
                if (name) {
                    collection = name.replace(/[^a-z0-9-]/gi, '-').toLowerCase();
                    $('#blink-collection-input').val(collection);
                }
            });

            // Save document (paste)
            $('#blink-save-btn').on('click', function() {
                var title   = $('#blink-doc-title').val().trim();
                var content = $('#blink-doc-content').val().trim();
                collection  = $('#blink-collection-input').val().trim() || 'default';
                if (!title || !content) { showMsg('Please enter a title and content.', 'error'); return; }
                save(title, content);
            });

            // Fetch URL
            $('#blink-fetch-btn').on('click', function() {
                var url = $('#blink-url-input').val().trim();
                if (!url) { showMsg('Please enter a URL.', 'error'); return; }
                $('#blink-loading').show().text('Fetching URL…');
                $.post(ajaxUrl, { action: 'blink_rag_fetch_url', nonce: nonce, url: url,
                    collection: $('#blink-collection-input').val() || 'default' }, function(res) {
                    $('#blink-loading').hide();
                    if (!res.success) { showMsg(res.data, 'error'); return; }
                    $('#blink-url-title').val(res.data.title);
                    $('#blink-url-content').val(res.data.content);
                    $('#blink-url-preview').show();
                });
            });

            // Save from URL preview
            $('#blink-url-save-btn').on('click', function() {
                var title   = $('#blink-url-title').val().trim();
                var content = $('#blink-url-content').val().trim();
                collection  = $('#blink-collection-input').val().trim() || 'default';
                if (!title || !content) { showMsg('Title and content required.', 'error'); return; }
                save(title, content);
            });

            function save(title, content) {
                $('#blink-loading').show().text('Saving…');
                $.post(ajaxUrl, { action: 'blink_rag_save', nonce: nonce,
                    collection: collection, title: title, content: content }, function(res) {
                    $('#blink-loading').hide();
                    if (!res.success) { showMsg(res.data, 'error'); return; }
                    showMsg('Document added! ' + res.data.count + ' docs in collection.', 'success');
                    $('#blink-doc-title, #blink-doc-content').val('');
                    $('#blink-url-title, #blink-url-content').val('');
                    $('#blink-url-preview, #blink-url-input').val('').closest('#blink-url-preview').hide();
                    refreshList(res.data.docs);
                });
            }

            function refreshList(docs) {
                if (!docs || !docs.length) {
                    $('#blink-doc-list').html('<p class="blink-empty">No documents yet.</p>');
                    return;
                }
                var html = docs.map(function(d) {
                    return '<div class="blink-doc-item" data-id="' + d.id + '">' +
                        '<div><div class="doc-title">' + escHtml(d.title) + '</div>' +
                        '<div class="doc-meta">' + d.word_count + ' words &middot; ' + d.source + ' &middot; ' + d.created_at + '</div></div>' +
                        '<button class="doc-delete" data-id="' + d.id + '" title="Delete">&times;</button></div>';
                }).join('');
                $('#blink-doc-list').html(html);
                bindDelete();
            }

            function bindDelete() {
                $('.doc-delete').on('click', function() {
                    var id = $(this).data('id');
                    if (!confirm('Delete this document?')) return;
                    $.post(ajaxUrl, { action: 'blink_rag_delete', nonce: nonce,
                        collection: collection, doc_id: id }, function(res) {
                        if (res.success) $('[data-id="' + id + '"]').remove();
                    });
                });
            }

            function showMsg(msg, type) {
                var color = type === 'error' ? '#dc2626' : '#059669';
                $('#blink-msg').html('<span style="color:' + color + '">' + escHtml(msg) + '</span>');
                setTimeout(function() { $('#blink-msg').html(''); }, 4000);
            }

            function escHtml(s) {
                return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
            }

            bindDelete();

            // ── Website Crawler ──────────────────────────────────────────────
            var crawlUrls = [];
            var crawlRunning = false;
            var crawlStopped = false;

            $('#blink-crawl-discover-btn').on('click', function() {
                var rootUrl = $('#blink-crawl-url').val().trim();
                var maxPages = parseInt($('#blink-crawl-max').val()) || 20;
                collection = $('#blink-collection-input').val().trim() || 'default';
                if (!rootUrl) { showMsg('Please enter a website URL.', 'error'); return; }

                $(this).prop('disabled', true).text('Discovering…');
                $('#blink-crawl-discovery').hide();
                $('#blink-loading').show().text('Discovering pages…');

                $.post(ajaxUrl, {
                    action: 'blink_rag_crawl_discover',
                    nonce: nonce,
                    root_url: rootUrl,
                    max_pages: maxPages
                }, function(res) {
                    $('#blink-loading').hide();
                    $('#blink-crawl-discover-btn').prop('disabled', false).text('Discover Pages');

                    if (!res.success) { showMsg(res.data || 'Discovery failed', 'error'); return; }

                    crawlUrls = res.data.urls;
                    var source = res.data.source === 'sitemap' ? 'sitemap.xml' : 'link crawl';

                    $('#blink-crawl-found-label').text(crawlUrls.length + ' pages found');
                    $('#blink-crawl-source-label').text('via ' + source);
                    $('#blink-crawl-progress-wrap').hide();
                    $('#blink-crawl-progress-bar').css('width', '0%');
                    $('#blink-crawl-progress-label').text('');

                    // Render URL list
                    var listHtml = crawlUrls.map(function(u, i) {
                        return '<div id="crawl-url-' + i + '" style="padding:5px 10px;border-bottom:1px solid #f0f0f1;display:flex;align-items:center;gap:8px">' +
                            '<span id="crawl-status-' + i + '" style="width:16px;flex-shrink:0;color:#aaa">·</span>' +
                            '<span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1" title="' + escHtml(u) + '">' + escHtml(u) + '</span>' +
                            '</div>';
                    }).join('');
                    $('#blink-crawl-url-list').html(listHtml);
                    $('#blink-crawl-discovery').show();
                    $('#blink-crawl-import-btn').prop('disabled', false).show();
                    $('#blink-crawl-cancel-btn').hide();
                });
            });

            $('#blink-crawl-import-btn').on('click', function() {
                if (!crawlUrls.length) return;
                collection = $('#blink-collection-input').val().trim() || 'default';
                crawlRunning = true;
                crawlStopped = false;
                $('#blink-crawl-import-btn').hide();
                $('#blink-crawl-cancel-btn').show();
                $('#blink-crawl-progress-wrap').show();
                processCrawlQueue(0, 0, 0);
            });

            $('#blink-crawl-cancel-btn').on('click', function() {
                crawlStopped = true;
                $(this).prop('disabled', true).text('Stopping…');
            });

            function processCrawlQueue(index, done, errors) {
                if (crawlStopped || index >= crawlUrls.length) {
                    crawlRunning = false;
                    crawlStopped = false;
                    $('#blink-crawl-cancel-btn').hide().prop('disabled', false).text('Stop');
                    $('#blink-crawl-import-btn').show().text('Import Again');
                    var total = index;
                    $('#blink-crawl-progress-label').text(
                        crawlStopped
                            ? 'Stopped at ' + done + '/' + total + ' pages.'
                            : '✓ Done — ' + done + ' pages indexed' + (errors > 0 ? ', ' + errors + ' skipped' : '') + '.'
                    );
                    refreshList([]);
                    return;
                }

                var url = crawlUrls[index];
                var pct = Math.round((index / crawlUrls.length) * 100);
                $('#blink-crawl-progress-bar').css('width', pct + '%');
                $('#blink-crawl-progress-label').text('Indexing ' + (index + 1) + ' / ' + crawlUrls.length + ' — ' + url.split('/').pop());
                $('#crawl-status-' + index).text('⏳').css('color', '#f59e0b');

                $.post(ajaxUrl, {
                    action: 'blink_rag_crawl_page',
                    nonce: nonce,
                    url: url,
                    collection: collection
                }, function(res) {
                    if (res.success) {
                        var icon = res.data.skipped ? '⊘' : '✓';
                        var color = res.data.skipped ? '#aaa' : '#059669';
                        $('#crawl-status-' + index).text(icon).css('color', color);
                        processCrawlQueue(index + 1, res.data.skipped ? done : done + 1, errors);
                    } else {
                        $('#crawl-status-' + index).text('✗').css('color', '#dc2626').attr('title', res.data);
                        processCrawlQueue(index + 1, done, errors + 1);
                    }
                }).fail(function() {
                    $('#crawl-status-' + index).text('✗').css('color', '#dc2626');
                    processCrawlQueue(index + 1, done, errors + 1);
                });
            }
        })(jQuery);
        </script>
        <?php
    }

    // ─── Database page ────────────────────────────────────────────────────────

    public function render_database(): void {
        $project_id = Blink_Config::get('blink_project_id');
        $secret     = Blink_Config::get('blink_secret_key');
        $configured = $project_id && $secret;

        $table     = sanitize_key($_REQUEST['db_table'] ?? '');
        $page      = max(1, intval($_GET['db_page'] ?? 1));
        $per       = 50;
        $offset    = ($page - 1) * $per;
        $ajax_url  = admin_url('admin-ajax.php');
        $nonce     = wp_create_nonce('blink_db_studio');
        $base_url  = admin_url('admin.php?page=blink-database');

        // List tables
        $tables = []; $table_error = '';
        if ($configured) {
            $res = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", [
                'query' => "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
            ]);
            if ($res['error']) $table_error = $res['error'];
            else $tables = array_column($res['data']['rows'] ?? [], 'name');
        }

        // Load schema (column types via PRAGMA)
        $schema = []; // ['col' => 'type']
        if ($configured && $table) {
            $res = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", [
                'query' => "PRAGMA table_info({$table})",
            ]);
            if (!$res['error']) {
                foreach ($res['data']['rows'] ?? [] as $r) {
                    $schema[$r['name']] = strtoupper($r['type'] ?: 'TEXT');
                }
            }
        }

        // Load rows
        $rows = []; $columns = []; $row_error = '';
        if ($configured && $table && !$table_error) {
            $res = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", [
                'query' => "SELECT * FROM {$table} LIMIT {$per} OFFSET {$offset}",
            ]);
            if ($res['error']) $row_error = $res['error'];
            else { $rows = $res['data']['rows'] ?? []; $columns = $res['data']['columns'] ?? []; }
        }

        // Row count for pagination
        $total_rows = null;
        if ($configured && $table && !$table_error) {
            $res = Blink_Config::api_call('POST', "/api/db/{$project_id}/sql", ['query' => "SELECT COUNT(*) as n FROM {$table}"]);
            $total_rows = $res['data']['rows'][0]['n'] ?? null;
        }
        ?>
        <div class="wrap" id="blink-db-studio" style="max-width:1400px;margin:0;padding:0">

        <style>
        #blink-db-studio * { box-sizing: border-box; }
        #blink-db-studio { font-family: -apple-system, BlinkMacSystemFont, 'Inter', 'Segoe UI', sans-serif; font-size:13px; }

        /* Layout */
        #blink-db-layout { display:grid; grid-template-columns:220px 1fr; height:calc(100vh - 56px); border-top:1px solid #e2e4e7; }

        /* Sidebar */
        #blink-db-sidebar { background:#0f0f12; border-right:1px solid #27272a; display:flex; flex-direction:column; overflow:hidden; }
        #blink-db-sidebar-header { padding:14px 16px; display:flex; align-items:center; gap:8px; border-bottom:1px solid #27272a; }
        #blink-db-sidebar-header span { font-size:13px; font-weight:600; color:#fafafa; }
        #blink-db-sidebar-header a { margin-left:auto; font-size:11px; color:#6366f1; text-decoration:none; }
        #blink-db-table-list { flex:1; overflow-y:auto; padding:6px 0; }
        .blink-db-table-item { display:flex; align-items:center; gap:8px; padding:8px 16px; cursor:pointer; font-size:12.5px; color:#a1a1aa; text-decoration:none; transition:background .1s, color .1s; border-radius:0; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .blink-db-table-item:hover { background:rgba(255,255,255,.06); color:#fafafa; }
        .blink-db-table-item.active { background:rgba(99,102,241,.18); color:#818cf8; font-weight:600; }
        .blink-db-table-icon { width:16px; height:16px; flex-shrink:0; opacity:.6; }

        /* Main content */
        #blink-db-main { background:#fff; display:flex; flex-direction:column; overflow:hidden; }
        #blink-db-toolbar { display:flex; align-items:center; gap:8px; padding:10px 16px; border-bottom:1px solid #e2e4e7; background:#fafafa; flex-shrink:0; }
        #blink-db-toolbar .blink-db-title { font-weight:700; font-size:14px; color:#09090b; display:flex; align-items:center; gap:8px; }
        #blink-db-toolbar .blink-db-row-count { font-size:12px; color:#888; background:#f0f0f1; padding:2px 8px; border-radius:99px; }
        #blink-db-toolbar .spacer { flex:1; }

        /* Buttons */
        .blink-db-btn { display:inline-flex; align-items:center; gap:5px; padding:6px 12px; border-radius:7px; font-size:12.5px; font-weight:500; cursor:pointer; border:1px solid #e2e4e7; background:#fff; color:#374151; transition:all .12s; text-decoration:none; font-family:inherit; white-space:nowrap; }
        .blink-db-btn:hover { border-color:#9ca3af; background:#f9fafb; }
        .blink-db-btn-primary { background:#6366f1; color:#fff; border-color:#6366f1; }
        .blink-db-btn-primary:hover { background:#4f46e5; border-color:#4f46e5; }
        .blink-db-btn-danger { color:#dc2626; border-color:#fca5a5; background:#fff5f5; }
        .blink-db-btn-danger:hover { background:#fee2e2; border-color:#ef4444; }
        .blink-db-btn-ghost { border-color:transparent; background:transparent; }
        .blink-db-btn-ghost:hover { background:#f3f4f6; border-color:#e5e7eb; }

        /* Table */
        #blink-db-table-wrap { flex:1; overflow:auto; position:relative; }
        #blink-db-table { width:100%; border-collapse:collapse; font-size:12.5px; }
        #blink-db-table thead { position:sticky; top:0; z-index:10; background:#f8f9fa; }
        #blink-db-table thead th { padding:0; border-bottom:2px solid #e2e4e7; border-right:1px solid #e2e4e7; white-space:nowrap; }
        #blink-db-table thead th:last-child { border-right:none; }
        .blink-db-th-inner { display:flex; align-items:center; gap:6px; padding:8px 12px; }
        .blink-db-col-name { font-weight:600; font-size:12px; color:#374151; }
        .blink-db-col-type { font-size:10px; font-weight:500; color:#888; background:#eff0f1; padding:1px 5px; border-radius:4px; }
        #blink-db-table thead th.col-actions { width:110px; text-align:center; }

        /* Rows */
        #blink-db-table tbody tr { border-bottom:1px solid #f0f0f1; transition:background .08s; }
        #blink-db-table tbody tr:hover { background:#f8f9ff; }
        #blink-db-table tbody tr.blink-db-row-dirty { background:#fffbeb; }
        #blink-db-table tbody tr.blink-db-row-saving { opacity:.6; pointer-events:none; }
        #blink-db-table tbody td { padding:0; border-right:1px solid #f0f0f1; vertical-align:middle; }
        #blink-db-table tbody td:last-child { border-right:none; }

        /* Cells */
        .blink-db-cell { display:flex; align-items:center; min-height:36px; cursor:text; }
        .blink-db-cell-display { padding:6px 12px; flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; max-width:280px; color:#111; }
        .blink-db-cell-null { color:#ccc; font-style:italic; }
        .blink-db-cell-input { display:none; width:100%; border:none; outline:none; padding:5px 11px; font-size:12.5px; font-family:inherit; background:transparent; color:#111; min-width:0; }
        .blink-db-cell:focus-within { background:#eff6ff; outline:2px solid #6366f1; outline-offset:-2px; border-radius:2px; }
        .blink-db-cell:focus-within .blink-db-cell-display { display:none; }
        .blink-db-cell:focus-within .blink-db-cell-input { display:block; }

        /* Actions column */
        .blink-db-row-actions { display:flex; align-items:center; justify-content:center; gap:4px; padding:4px 8px; }

        /* Empty / placeholder */
        #blink-db-empty { display:flex; flex-direction:column; align-items:center; justify-content:center; height:100%; gap:12px; color:#888; padding:60px 24px; text-align:center; }
        #blink-db-empty svg { opacity:.25; }
        #blink-db-empty strong { font-size:15px; color:#374151; }
        #blink-db-empty p { font-size:13px; margin:0; }

        /* Pagination */
        #blink-db-pagination { display:flex; align-items:center; gap:8px; padding:10px 16px; border-top:1px solid #e2e4e7; background:#fafafa; flex-shrink:0; }
        #blink-db-pagination .page-info { font-size:12px; color:#888; margin-left:auto; }

        /* Modal overlay */
        #blink-db-modal-overlay { display:none; position:fixed; inset:0; background:rgba(0,0,0,.5); z-index:100000; align-items:center; justify-content:center; }
        #blink-db-modal-overlay.open { display:flex; }
        #blink-db-modal { background:#fff; border-radius:12px; width:480px; max-width:calc(100vw - 32px); max-height:80vh; overflow:auto; box-shadow:0 24px 64px rgba(0,0,0,.2); }
        #blink-db-modal-header { display:flex; align-items:center; justify-content:space-between; padding:18px 20px 14px; border-bottom:1px solid #e2e4e7; }
        #blink-db-modal-header h2 { margin:0; font-size:15px; font-weight:700; }
        #blink-db-modal-body { padding:20px; display:flex; flex-direction:column; gap:14px; }
        #blink-db-modal-footer { padding:14px 20px; border-top:1px solid #e2e4e7; display:flex; gap:8px; justify-content:flex-end; }
        .blink-db-field { display:flex; flex-direction:column; gap:5px; }
        .blink-db-field label { font-size:12px; font-weight:600; color:#374151; }
        .blink-db-field input, .blink-db-field textarea { padding:8px 11px; border:1.5px solid #e2e4e7; border-radius:7px; font-size:13px; font-family:inherit; outline:none; transition:border-color .12s; }
        .blink-db-field input:focus, .blink-db-field textarea:focus { border-color:#6366f1; box-shadow:0 0 0 3px rgba(99,102,241,.12); }

        /* Toast */
        #blink-db-toast { position:fixed; bottom:24px; right:24px; z-index:200000; display:flex; flex-direction:column; gap:8px; pointer-events:none; }
        .blink-db-toast-item { background:#09090b; color:#fafafa; padding:10px 16px; border-radius:8px; font-size:13px; font-weight:500; box-shadow:0 4px 16px rgba(0,0,0,.2); animation:blink-toast-in .2s ease both; }
        .blink-db-toast-item.success { background:#14532d; }
        .blink-db-toast-item.error { background:#7f1d1d; }
        @keyframes blink-toast-in { from { opacity:0; transform:translateY(8px); } }

        /* No project warning */
        #blink-db-studio .blink-db-warning { padding:24px; }
        </style>

        <?php if (!$project_id || !$secret): ?>
        <div class="blink-db-warning">
            <?php if (!$project_id): ?>
            <div class="notice notice-warning inline"><p>Configure your Project ID in <a href="<?php echo esc_url(admin_url('admin.php?page=blink-connect')); ?>">Settings</a> first.</p></div>
            <?php else: ?>
            <div class="notice notice-warning inline"><p>A <strong>Secret Key</strong> is required. Add it in <a href="<?php echo esc_url(admin_url('admin.php?page=blink-connect')); ?>">Settings</a> → Secret Key.</p></div>
            <?php endif; ?>
        </div>
        <?php else: ?>

        <div id="blink-db-layout">
            <!-- ── Sidebar ── -->
            <div id="blink-db-sidebar">
                <div id="blink-db-sidebar-header">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
                    <span>Tables</span>
                    <a href="https://blink.new/project/<?php echo esc_attr($project_id); ?>" target="_blank">↗ Dashboard</a>
                </div>
                <div id="blink-db-table-list">
                    <?php if ($table_error): ?>
                    <p style="padding:12px 16px;color:#f87171;font-size:12px"><?php echo esc_html($table_error); ?></p>
                    <?php elseif (empty($tables)): ?>
                    <p style="padding:12px 16px;color:#6b7280;font-size:12px;font-style:italic">No tables yet.</p>
                    <?php else: ?>
                    <?php foreach ($tables as $t): ?>
                    <a href="<?php echo esc_url($base_url . '&db_table=' . urlencode($t)); ?>"
                       class="blink-db-table-item <?php echo $table === $t ? 'active' : ''; ?>">
                        <svg class="blink-db-table-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="3" y1="15" x2="21" y2="15"/><line x1="9" y1="9" x2="9" y2="21"/></svg>
                        <?php echo esc_html($t); ?>
                    </a>
                    <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div><!-- /sidebar -->

            <!-- ── Main ── -->
            <div id="blink-db-main">
                <?php if (!$table): ?>
                <div id="blink-db-empty">
                    <svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="#888" stroke-width="1.5"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
                    <strong>Select a table</strong>
                    <p>Choose a table from the sidebar to browse and edit rows.</p>
                </div>

                <?php elseif ($row_error): ?>
                <div id="blink-db-empty" style="color:#dc2626">
                    <strong>Error loading table</strong>
                    <p><?php echo esc_html($row_error); ?></p>
                </div>

                <?php else: ?>
                <!-- Toolbar -->
                <div id="blink-db-toolbar">
                    <div class="blink-db-title">
                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="3" y1="9" x2="21" y2="9"/><line x1="3" y1="15" x2="21" y2="15"/><line x1="9" y1="9" x2="9" y2="21"/></svg>
                        <?php echo esc_html($table); ?>
                        <?php if ($total_rows !== null): ?>
                        <span class="blink-db-row-count"><?php echo esc_html($total_rows); ?> rows</span>
                        <?php endif; ?>
                    </div>
                    <div class="spacer"></div>
                    <button class="blink-db-btn blink-db-btn-primary" id="blink-db-add-row-btn">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        Add Row
                    </button>
                    <button class="blink-db-btn" id="blink-db-refresh-btn" title="Refresh">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
                        Refresh
                    </button>
                </div>

                <!-- Table -->
                <div id="blink-db-table-wrap">
                    <?php if (empty($columns)): ?>
                    <div id="blink-db-empty" style="height:400px">
                        <strong>No rows yet</strong>
                        <p>This table is empty. Click "Add Row" to insert the first record.</p>
                    </div>
                    <?php else: ?>
                    <table id="blink-db-table" data-table="<?php echo esc_attr($table); ?>"
                           data-nonce="<?php echo esc_attr($nonce); ?>"
                           data-ajax="<?php echo esc_attr($ajax_url); ?>"
                           data-columns="<?php echo esc_attr(wp_json_encode($columns)); ?>">
                        <thead>
                            <tr>
                                <?php foreach ($columns as $col): ?>
                                <th>
                                    <div class="blink-db-th-inner">
                                        <span class="blink-db-col-name"><?php echo esc_html($col); ?></span>
                                        <?php if (isset($schema[$col])): ?>
                                        <span class="blink-db-col-type"><?php echo esc_html($schema[$col]); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </th>
                                <?php endforeach; ?>
                                <th class="col-actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $row): $row_id = $row['id'] ?? ''; ?>
                            <tr data-row-id="<?php echo esc_attr($row_id); ?>"
                                data-original="<?php echo esc_attr(wp_json_encode($row)); ?>">
                                <?php foreach ($columns as $col):
                                    $val = $row[$col] ?? null;
                                    $is_null = $val === null;
                                    $is_id   = $col === 'id';
                                ?>
                                <td data-col="<?php echo esc_attr($col); ?>">
                                    <div class="blink-db-cell" tabindex="0" data-col="<?php echo esc_attr($col); ?>">
                                        <span class="blink-db-cell-display <?php echo $is_null ? 'blink-db-cell-null' : ''; ?>">
                                            <?php if ($is_null): ?>NULL<?php else: echo esc_html(mb_strimwidth((string)$val, 0, 120, '…')); ?><?php endif; ?>
                                        </span>
                                        <input class="blink-db-cell-input"
                                               type="text"
                                               value="<?php echo esc_attr($val ?? ''); ?>"
                                               <?php echo $is_id ? 'readonly title="ID column is read-only"' : ''; ?>
                                               data-col="<?php echo esc_attr($col); ?>"
                                               data-original="<?php echo esc_attr($val ?? ''); ?>" />
                                    </div>
                                </td>
                                <?php endforeach; ?>
                                <td>
                                    <div class="blink-db-row-actions">
                                        <button class="blink-db-btn blink-db-btn-primary blink-db-save-btn" style="display:none;padding:4px 10px;font-size:11.5px">Save</button>
                                        <button class="blink-db-btn blink-db-btn-ghost blink-db-discard-btn" style="display:none;padding:4px 8px;font-size:11.5px">✕</button>
                                        <?php if ($row_id): ?>
                                        <button class="blink-db-btn blink-db-btn-danger blink-db-delete-btn" style="padding:4px 8px;font-size:11.5px"
                                                data-row-id="<?php echo esc_attr($row_id); ?>">Delete</button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <?php endif; ?>
                </div>

                <!-- Pagination -->
                <div id="blink-db-pagination">
                    <?php if ($page > 1): ?>
                    <a href="<?php echo esc_url($base_url . '&db_table=' . urlencode($table) . '&db_page=' . ($page - 1)); ?>" class="blink-db-btn">← Previous</a>
                    <?php endif; ?>
                    <?php if (count($rows) === $per): ?>
                    <a href="<?php echo esc_url($base_url . '&db_table=' . urlencode($table) . '&db_page=' . ($page + 1)); ?>" class="blink-db-btn">Next →</a>
                    <?php endif; ?>
                    <span class="page-info">Page <?php echo $page; ?> · <?php echo count($rows); ?> of <?php echo $total_rows ?? '?'; ?> rows</span>
                </div>
                <?php endif; // table selected ?>
            </div><!-- /main -->
        </div><!-- /layout -->

        <!-- ── Add Row Modal ── -->
        <div id="blink-db-modal-overlay">
            <div id="blink-db-modal">
                <div id="blink-db-modal-header">
                    <h2>Add New Row — <span id="blink-db-modal-table"></span></h2>
                    <button class="blink-db-btn blink-db-btn-ghost" id="blink-db-modal-close" style="padding:4px 8px">✕</button>
                </div>
                <div id="blink-db-modal-body">
                    <!-- Fields injected by JS -->
                </div>
                <div id="blink-db-modal-footer">
                    <button class="blink-db-btn" id="blink-db-modal-cancel">Cancel</button>
                    <button class="blink-db-btn blink-db-btn-primary" id="blink-db-modal-save">Insert Row</button>
                </div>
            </div>
        </div>

        <!-- ── Toast container ── -->
        <div id="blink-db-toast"></div>

        <script>
        (function($) {
            var TABLE    = <?php echo wp_json_encode($table); ?>;
            var NONCE    = <?php echo wp_json_encode($nonce); ?>;
            var AJAX_URL = <?php echo wp_json_encode($ajax_url); ?>;
            var BASE_URL = <?php echo wp_json_encode($base_url); ?>;
            var COLUMNS  = <?php echo wp_json_encode($columns); ?>;

            // ── Toast ─────────────────────────────────────────────
            function toast(msg, type) {
                var el = $('<div class="blink-db-toast-item ' + (type||'') + '">' + escHtml(msg) + '</div>');
                $('#blink-db-toast').append(el);
                setTimeout(function() { el.fadeOut(300, function() { el.remove(); }); }, 2800);
            }
            function escHtml(s) { return $('<div>').text(s).html(); }

            // ── Cell editing ──────────────────────────────────────
            // Click cell → focus the hidden input
            $(document).on('click', '.blink-db-cell', function(e) {
                var input = $(this).find('.blink-db-cell-input');
                if (input.prop('readonly')) { toast('ID column is read-only', ''); return; }
                input.focus().select();
            });
            // Keyboard navigation
            $(document).on('keydown', '.blink-db-cell-input', function(e) {
                if (e.key === 'Escape') { $(this).blur(); revertCell($(this)); }
                if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); $(this).blur(); }
                if (e.key === 'Tab') {
                    e.preventDefault();
                    var allInputs = $('#blink-db-table .blink-db-cell-input:not([readonly])');
                    var idx = allInputs.index(this);
                    allInputs.eq(e.shiftKey ? idx - 1 : idx + 1).closest('.blink-db-cell').click();
                }
            });
            // Detect dirty state
            $(document).on('input', '.blink-db-cell-input', function() {
                markDirty($(this).closest('tr'));
            });
            // On blur: if value unchanged, revert visual state
            $(document).on('blur', '.blink-db-cell-input', function() {
                var input = $(this);
                if (input.val() === input.data('original')) {
                    input.closest('tr').find('td[data-col="' + input.data('col') + '"] .blink-db-cell-display')
                        .show();
                }
                checkRowDirty(input.closest('tr'));
            });

            function markDirty(row) {
                row.addClass('blink-db-row-dirty');
                row.find('.blink-db-save-btn, .blink-db-discard-btn').show();
                row.find('.blink-db-delete-btn').hide();
            }
            function checkRowDirty(row) {
                var dirty = false;
                row.find('.blink-db-cell-input').each(function() {
                    if ($(this).val() !== $(this).data('original')) dirty = true;
                });
                if (!dirty) {
                    row.removeClass('blink-db-row-dirty');
                    row.find('.blink-db-save-btn, .blink-db-discard-btn').hide();
                    row.find('.blink-db-delete-btn').show();
                }
            }
            function revertCell(input) {
                input.val(input.data('original'));
                checkRowDirty(input.closest('tr'));
            }

            // ── Save row ──────────────────────────────────────────
            $(document).on('click', '.blink-db-save-btn', function() {
                var row   = $(this).closest('tr');
                var rowId = row.data('row-id');
                var data  = {};
                row.find('.blink-db-cell-input').each(function() {
                    if (!$(this).prop('readonly')) data[$(this).data('col')] = $(this).val();
                });

                row.addClass('blink-db-row-saving');
                $.post(AJAX_URL, {
                    action: 'blink_db_update_row',
                    nonce:  NONCE,
                    table:  TABLE,
                    row_id: rowId,
                    data:   JSON.stringify(data),
                }, function(res) {
                    row.removeClass('blink-db-row-saving');
                    if (res.success) {
                        // Update originals so row no longer appears dirty
                        row.find('.blink-db-cell-input').each(function() {
                            var newVal = data[$(this).data('col')];
                            if (newVal !== undefined) {
                                $(this).data('original', newVal);
                                var cell = $(this).closest('td');
                                cell.find('.blink-db-cell-display')
                                    .text(newVal || '')
                                    .toggleClass('blink-db-cell-null', newVal === '' || newVal === null);
                            }
                        });
                        row.removeClass('blink-db-row-dirty');
                        row.find('.blink-db-save-btn, .blink-db-discard-btn').hide();
                        row.find('.blink-db-delete-btn').show();
                        toast('Row updated', 'success');
                    } else {
                        toast(res.data || 'Update failed', 'error');
                    }
                }).fail(function() {
                    row.removeClass('blink-db-row-saving');
                    toast('Network error', 'error');
                });
            });

            // ── Discard changes ──────────────────────────────────
            $(document).on('click', '.blink-db-discard-btn', function() {
                var row = $(this).closest('tr');
                row.find('.blink-db-cell-input').each(function() {
                    $(this).val($(this).data('original'));
                });
                row.removeClass('blink-db-row-dirty');
                row.find('.blink-db-save-btn, .blink-db-discard-btn').hide();
                row.find('.blink-db-delete-btn').show();
            });

            // ── Delete row ────────────────────────────────────────
            $(document).on('click', '.blink-db-delete-btn', function() {
                if (!confirm('Delete this row? This cannot be undone.')) return;
                var row   = $(this).closest('tr');
                var rowId = $(this).data('row-id');
                row.addClass('blink-db-row-saving');
                $.post(AJAX_URL, {
                    action: 'blink_db_delete_row',
                    nonce:  NONCE,
                    table:  TABLE,
                    row_id: rowId,
                }, function(res) {
                    if (res.success) {
                        row.fadeOut(200, function() { row.remove(); });
                        toast('Row deleted', 'success');
                    } else {
                        row.removeClass('blink-db-row-saving');
                        toast(res.data || 'Delete failed', 'error');
                    }
                });
            });

            // ── Add Row modal ─────────────────────────────────────
            $('#blink-db-add-row-btn').on('click', function() {
                var body = $('#blink-db-modal-body').empty();
                $('#blink-db-modal-table').text(TABLE);
                COLUMNS.forEach(function(col) {
                    if (col === 'id') return; // auto-generated
                    var field = $('<div class="blink-db-field"></div>');
                    field.append('<label>' + escHtml(col) + '</label>');
                    if (col === 'message' || col === 'content' || col === 'body') {
                        field.append('<textarea rows="3" name="' + escHtml(col) + '" placeholder="' + escHtml(col) + '…"></textarea>');
                    } else {
                        field.append('<input type="text" name="' + escHtml(col) + '" placeholder="' + escHtml(col) + '…" />');
                    }
                    body.append(field);
                });
                $('#blink-db-modal-overlay').addClass('open');
                body.find('input, textarea').first().focus();
            });
            $('#blink-db-modal-close, #blink-db-modal-cancel').on('click', function() {
                $('#blink-db-modal-overlay').removeClass('open');
            });
            $('#blink-db-modal-overlay').on('click', function(e) {
                if ($(e.target).is('#blink-db-modal-overlay')) $(this).removeClass('open');
            });

            $('#blink-db-modal-save').on('click', function() {
                var data = {};
                $('#blink-db-modal-body').find('[name]').each(function() {
                    var val = $(this).val().trim();
                    if (val) data[$(this).attr('name')] = val;
                });
                $(this).prop('disabled', true).text('Inserting…');
                $.post(AJAX_URL, {
                    action: 'blink_db_insert_row',
                    nonce:  NONCE,
                    table:  TABLE,
                    data:   JSON.stringify(data),
                }, function(res) {
                    $('#blink-db-modal-save').prop('disabled', false).text('Insert Row');
                    if (res.success) {
                        $('#blink-db-modal-overlay').removeClass('open');
                        toast('Row inserted — refreshing…', 'success');
                        setTimeout(function() { location.reload(); }, 800);
                    } else {
                        toast(res.data || 'Insert failed', 'error');
                    }
                });
            });

            // ── Refresh ───────────────────────────────────────────
            $('#blink-db-refresh-btn').on('click', function() { location.reload(); });

        })(jQuery);
        </script>

        <?php endif; // configured ?>
        </div><!-- #blink-db-studio -->
        <?php
    }

    // ─── Chatbots page ────────────────────────────────────────────────────────

    public function render_chatbots(): void {
        $all_docs    = Blink_Rag_Admin::get_all();
        $collections = array_keys($all_docs);
        if (!in_array('default', $collections, true)) array_unshift($collections, 'default');
        $doc_counts  = [];
        foreach ($collections as $col) $doc_counts[$col] = count($all_docs[$col] ?? []);

        // Per-collection model overrides
        $chatbot_models = json_decode(get_option('blink_chatbot_models', '{}'), true) ?: [];
        $global_default = Blink_Config::get('blink_default_chat_model') ?: 'google/gemini-2.0-flash-lite';
        $nonce          = wp_create_nonce('blink_rag_nonce');
        $ajax_url       = admin_url('admin-ajax.php');
        $models_url     = admin_url('admin.php?page=blink-ai-models');
        ?>
        <div class="wrap blink-wrap">
            <h1>Blink Connect — Chatbots</h1>
            <p class="blink-desc">Configure AI chatbots for each knowledge base collection. Set the model, then place the chatbot block on any page.</p>

            <h2 style="font-size:15px;font-weight:600;margin:28px 0 12px;">Per-Collection Configuration</h2>
            <p style="color:#666;font-size:13px;margin-bottom:14px;">
                Set a specific AI model per collection. Leave blank to use the global default
                (<code><?php echo esc_html($global_default); ?></code>).
                <a href="<?php echo esc_url($models_url); ?>">Browse all models →</a>
            </p>

            <?php if (count($collections) === 1 && empty($all_docs)): ?>
            <div class="notice notice-info inline" style="margin:0 0 20px;"><p>No collections yet. <a href="<?php echo esc_url(admin_url('admin.php?page=blink-knowledge-base')); ?>">Add documents to your Knowledge Base</a> first.</p></div>
            <?php endif; ?>

            <table class="wp-list-table widefat fixed striped" style="max-width:900px;">
                <thead>
                    <tr>
                        <th style="width:140px;">Collection</th>
                        <th style="width:60px;">Docs</th>
                        <th style="width:320px;">AI Model <span style="font-weight:400;color:#888;">(gateway model ID)</span></th>
                        <th>Shortcode</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($collections as $col): $saved_model = $chatbot_models[$col] ?? ''; ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html($col); ?></strong>
                            <?php if ($col === 'default'): ?>
                            <span style="font-size:11px;color:#888;margin-left:4px;">(site default)</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html($doc_counts[$col]); ?></td>
                        <td>
                            <div style="display:flex;gap:6px;align-items:center;">
                                <input type="text"
                                    class="blink-chatbot-model-input"
                                    data-collection="<?php echo esc_attr($col); ?>"
                                    value="<?php echo esc_attr($saved_model); ?>"
                                    placeholder="<?php echo esc_attr($global_default); ?>"
                                    style="flex:1;font-family:monospace;font-size:12px;" />
                                <button class="button blink-chatbot-model-save" data-collection="<?php echo esc_attr($col); ?>">Save</button>
                                <span class="blink-chatbot-model-status" style="font-size:12px;"></span>
                            </div>
                        </td>
                        <td>
                            <code style="font-size:11px;">[blink_chat collection="<?php echo esc_attr($col); ?>"]</code>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>

            <div class="blink-shortcode-hint" style="margin-top:24px;">
                <strong>Model resolution order:</strong><br>
                Block attribute <code>model</code> → Collection model (this page) → Global default (Settings) → <code><?php echo esc_html($global_default); ?></code><br><br>
                <strong>Shortcode attributes:</strong> <code>collection</code>, <code>title</code>, <code>placeholder</code>,
                <code>position</code> (<code>inline</code> | <code>bottom-right</code> | <code>bottom-left</code>),
                <code>model</code> (override the gateway model inline).
            </div>
        </div>

        <script>
        (function($) {
            var nonce   = <?php echo wp_json_encode($nonce); ?>;
            var ajaxUrl = <?php echo wp_json_encode($ajax_url); ?>;

            $(document).on('click', '.blink-chatbot-model-save', function() {
                var btn        = $(this);
                var row        = btn.closest('tr');
                var collection = btn.data('collection');
                var model      = row.find('.blink-chatbot-model-input').val().trim();
                var status     = row.find('.blink-chatbot-model-status');

                btn.prop('disabled', true).text('Saving…');
                $.post(ajaxUrl, {
                    action: 'blink_chatbot_model_save',
                    nonce: nonce,
                    collection: collection,
                    model: model,
                }, function(res) {
                    btn.prop('disabled', false).text('Save');
                    if (res.success) {
                        status.html('<span style="color:#059669">✓ Saved</span>');
                        setTimeout(function() { status.html(''); }, 2500);
                    } else {
                        status.html('<span style="color:#dc2626">Error</span>');
                    }
                });
            });
        })(jQuery);
        </script>
        <?php
    }

    // ─── Image Generator page ─────────────────────────────────────────────────

    public function render_image_generator(): void {
        $all     = Blink_Image_Admin::get_all();
        $handles = array_keys($all);
        $active  = sanitize_text_field($_GET['handle'] ?? ($handles[0] ?? 'headshots'));
        $config  = Blink_Image_Admin::get_config($active);
        $nonce   = wp_create_nonce('blink_image_nonce');
        $models  = [
            'fal-ai/gemini-25-flash-image'      => 'Gemini 2.5 Flash — fast, great quality',
            'fal-ai/gemini-3-pro-image-preview'  => 'Gemini 3 Pro — highest quality',
        ];
        ?>
        <div class="wrap blink-wrap">
            <h1>Blink Connect — Image Generator</h1>
            <p class="blink-desc">Configure named image generator widgets. Each widget can have its own style presets and model.</p>

            <!-- Handle tabs -->
            <div class="blink-tabs" id="blink-image-tabs">
                <?php foreach ($handles as $h): ?>
                <button class="blink-tab-btn <?php echo $h === $active ? 'active' : ''; ?>"
                    onclick="window.location='<?php echo esc_js(admin_url('admin.php?page=blink-image-generator&handle=')); ?><?php echo esc_js($h); ?>'">
                    <?php echo esc_html($h); ?>
                </button>
                <?php endforeach; ?>
                <button class="blink-tab-btn" id="blink-new-image-handle-btn">+ New widget</button>
            </div>

            <div class="blink-add-form" style="margin-top:0;border-top:none;border-radius:0 0 8px 8px;">
                <h3 style="margin:0 0 20px;font-size:15px;">Configure: <span style="color:#2271b1"><?php echo esc_html($active); ?></span></h3>

                <table class="form-table" style="margin:0;">
                    <tr>
                        <th style="width:160px;">Handle name</th>
                        <td><input type="text" id="img-handle" value="<?php echo esc_attr($active); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Widget title</th>
                        <td><input type="text" id="img-title" value="<?php echo esc_attr($config['title']); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Input placeholder</th>
                        <td><input type="text" id="img-placeholder" value="<?php echo esc_attr($config['placeholder']); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Model</th>
                        <td>
                            <select id="img-model">
                                <?php foreach ($models as $val => $label): ?>
                                <option value="<?php echo esc_attr($val); ?>" <?php selected($config['model'], $val); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                </table>

                <h4 style="margin:20px 0 8px;">Style Presets <span style="font-weight:400;font-size:13px;color:#888">(quick buttons shown to users)</span></h4>
                <div id="img-presets-list">
                    <?php foreach ($config['style_presets'] as $i => $preset): ?>
                    <div class="blink-preset-row" style="display:flex;gap:8px;margin-bottom:8px;">
                        <input type="text" class="preset-label" value="<?php echo esc_attr($preset['label']); ?>" placeholder="Button label" style="width:140px;" />
                        <input type="text" class="preset-suffix" value="<?php echo esc_attr($preset['suffix']); ?>" placeholder="Prompt suffix appended to user input" style="flex:1;" />
                        <button type="button" class="button preset-remove" style="color:#dc2626;">&times;</button>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="button" id="img-add-preset" style="margin-bottom:16px;">+ Add preset</button>

                <div style="display:flex;gap:8px;align-items:center;">
                    <button class="button button-primary" id="img-save-btn">Save Configuration</button>
                    <?php if (count($handles) > 0): ?>
                    <button class="button" id="img-delete-btn" style="color:#dc2626;">Delete this widget</button>
                    <?php endif; ?>
                    <span id="img-msg" style="font-size:13px;"></span>
                </div>
            </div>

            <div class="blink-shortcode-hint" style="margin-top:20px;">
                <strong>Usage:</strong> Place on any page:<br>
                <code>[blink_image_gen handle="<?php echo esc_attr($active); ?>"]</code><br>
                <span style="color:#666;font-size:12px;">Users see the style preset buttons + custom prompt field. The selected style suffix is appended automatically.</span>
            </div>
        </div>

        <script>
        (function($) {
            var nonce    = <?php echo wp_json_encode($nonce); ?>;
            var ajaxUrl  = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;

            $('#blink-new-image-handle-btn').on('click', function() {
                var name = prompt('Widget handle (letters, numbers, hyphens):');
                if (name) window.location = '<?php echo esc_js(admin_url('admin.php?page=blink-image-generator&handle=')); ?>' + encodeURIComponent(name.replace(/[^a-z0-9-]/gi,'-').toLowerCase());
            });

            $('#img-add-preset').on('click', function() {
                $('#img-presets-list').append('<div class="blink-preset-row" style="display:flex;gap:8px;margin-bottom:8px;"><input type="text" class="preset-label" placeholder="Button label" style="width:140px;" /><input type="text" class="preset-suffix" placeholder="Prompt suffix" style="flex:1;" /><button type="button" class="button preset-remove" style="color:#dc2626;">&times;</button></div>');
            });

            $(document).on('click', '.preset-remove', function() { $(this).closest('.blink-preset-row').remove(); });

            $('#img-save-btn').on('click', function() {
                var presets = [];
                $('.blink-preset-row').each(function() {
                    var l = $(this).find('.preset-label').val().trim();
                    var s = $(this).find('.preset-suffix').val().trim();
                    if (l) presets.push({label: l, suffix: s});
                });
                $.post(ajaxUrl, {
                    action: 'blink_image_save', nonce: nonce,
                    handle: $('#img-handle').val(),
                    title: $('#img-title').val(),
                    placeholder: $('#img-placeholder').val(),
                    model: $('#img-model').val(),
                    presets: JSON.stringify(presets)
                }, function(res) {
                    if (res.success) {
                        $('#img-msg').html('<span style="color:#059669">Saved!</span>');
                        setTimeout(function() { window.location = '<?php echo esc_js(admin_url('admin.php?page=blink-image-generator&handle=')); ?>' + encodeURIComponent($('#img-handle').val()); }, 800);
                    } else {
                        $('#img-msg').html('<span style="color:#dc2626">' + res.data + '</span>');
                    }
                });
            });

            $('#img-delete-btn').on('click', function() {
                if (!confirm('Delete this image generator widget?')) return;
                $.post(ajaxUrl, { action: 'blink_image_delete_handle', nonce: nonce, handle: <?php echo wp_json_encode($active); ?> }, function() {
                    window.location = '<?php echo esc_js(admin_url('admin.php?page=blink-image-generator')); ?>';
                });
            });
        })(jQuery);
        </script>
        <?php
    }

    // ─── Forms page ───────────────────────────────────────────────────────────

    public function render_forms(): void {
        $all     = Blink_Form_Admin::get_all();
        $handles = array_keys($all);
        $active  = sanitize_text_field($_GET['handle'] ?? ($handles[0] ?? 'contact'));
        $config  = Blink_Form_Admin::get_config($active);
        $nonce   = wp_create_nonce('blink_form_nonce');
        $types   = ['text' => 'Text', 'email' => 'Email', 'tel' => 'Phone', 'number' => 'Number', 'textarea' => 'Textarea'];
        ?>
        <div class="wrap blink-wrap">
            <h1>Blink Connect — Forms</h1>
            <p class="blink-desc">Build contact forms visually. Submissions are saved to your Blink database automatically.</p>

            <!-- Handle tabs -->
            <div class="blink-tabs" id="blink-form-tabs">
                <?php foreach ($handles as $h): ?>
                <button class="blink-tab-btn <?php echo $h === $active ? 'active' : ''; ?>"
                    onclick="window.location='<?php echo esc_js(admin_url('admin.php?page=blink-forms&handle=')); ?><?php echo esc_js($h); ?>'">
                    <?php echo esc_html($h); ?>
                </button>
                <?php endforeach; ?>
                <button class="blink-tab-btn" id="blink-new-form-handle-btn">+ New form</button>
            </div>

            <div class="blink-add-form" style="margin-top:0;border-top:none;border-radius:0 0 8px 8px;">
                <h3 style="margin:0 0 20px;font-size:15px;">Configure: <span style="color:#2271b1"><?php echo esc_html($active); ?></span></h3>

                <table class="form-table" style="margin:0 0 20px;">
                    <tr>
                        <th style="width:160px;">Handle name</th>
                        <td><input type="text" id="form-handle" value="<?php echo esc_attr($active); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Form title</th>
                        <td><input type="text" id="form-title" value="<?php echo esc_attr($config['title']); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Submit button text</th>
                        <td><input type="text" id="form-submit-text" value="<?php echo esc_attr($config['submit_text']); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Success message</th>
                        <td><input type="text" id="form-success-msg" value="<?php echo esc_attr($config['success_message']); ?>" class="regular-text" /></td>
                    </tr>
                    <tr>
                        <th>Database table</th>
                        <td>
                            <input type="text" id="form-table" value="<?php echo esc_attr($config['table']); ?>" class="regular-text" />
                            <p class="description">Submissions are saved to this table in your Blink DB.</p>
                        </td>
                    </tr>
                </table>

                <h4 style="margin:0 0 8px;">Fields</h4>
                <div id="form-fields-list">
                    <?php foreach ($config['fields'] as $field): ?>
                    <div class="blink-field-row" style="display:flex;gap:8px;margin-bottom:8px;align-items:center;background:#fff;padding:8px;border:1px solid #ddd;border-radius:6px;">
                        <span style="cursor:grab;color:#888;font-size:16px;">⠿</span>
                        <input type="text" class="field-name" value="<?php echo esc_attr($field['name']); ?>" placeholder="field_name" style="width:100px;" />
                        <input type="text" class="field-label" value="<?php echo esc_attr($field['label']); ?>" placeholder="Label" style="width:100px;" />
                        <select class="field-type">
                            <?php foreach ($types as $val => $label): ?>
                            <option value="<?php echo esc_attr($val); ?>" <?php selected($field['type'], $val); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="text" class="field-placeholder" value="<?php echo esc_attr($field['placeholder']); ?>" placeholder="Placeholder" style="flex:1;" />
                        <label style="white-space:nowrap;font-size:12px;"><input type="checkbox" class="field-required" <?php checked($field['required']); ?> /> Required</label>
                        <button type="button" class="button field-remove" style="color:#dc2626;">&times;</button>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="button" id="form-add-field" style="margin-bottom:16px;">+ Add field</button>

                <div style="display:flex;gap:8px;align-items:center;">
                    <button class="button button-primary" id="form-save-btn">Save Form</button>
                    <?php if (count($handles) > 0): ?>
                    <button class="button" id="form-delete-btn" style="color:#dc2626;">Delete this form</button>
                    <?php endif; ?>
                    <span id="form-msg" style="font-size:13px;"></span>
                </div>
            </div>

            <div class="blink-shortcode-hint" style="margin-top:20px;">
                <strong>Usage:</strong> Place on any page:<br>
                <code>[blink_form handle="<?php echo esc_attr($active); ?>"]</code><br>
                <span style="color:#666;font-size:12px;">Form fields and settings are managed here — no need to update the shortcode when you change the form.</span><br><br>
                <strong>View submissions:</strong> All responses are stored in your <a href="https://blink.new" target="_blank">Blink DB</a> under table <code><?php echo esc_html($config['table']); ?></code>.
            </div>
        </div>

        <script>
        (function($) {
            var nonce   = <?php echo wp_json_encode($nonce); ?>;
            var ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
            var types   = <?php echo wp_json_encode(array_keys($types)); ?>;

            $('#blink-new-form-handle-btn').on('click', function() {
                var name = prompt('Form handle (letters, numbers, hyphens):');
                if (name) window.location = '<?php echo esc_js(admin_url('admin.php?page=blink-forms&handle=')); ?>' + encodeURIComponent(name.replace(/[^a-z0-9-]/gi,'-').toLowerCase());
            });

            $('#form-add-field').on('click', function() {
                var opts = types.map(function(t) { return '<option value="' + t + '">' + t + '</option>'; }).join('');
                $('#form-fields-list').append(
                    '<div class="blink-field-row" style="display:flex;gap:8px;margin-bottom:8px;align-items:center;background:#fff;padding:8px;border:1px solid #ddd;border-radius:6px;">' +
                    '<span style="cursor:grab;color:#888;font-size:16px;">⠿</span>' +
                    '<input type="text" class="field-name" placeholder="field_name" style="width:100px;" />' +
                    '<input type="text" class="field-label" placeholder="Label" style="width:100px;" />' +
                    '<select class="field-type">' + opts + '</select>' +
                    '<input type="text" class="field-placeholder" placeholder="Placeholder" style="flex:1;" />' +
                    '<label style="white-space:nowrap;font-size:12px;"><input type="checkbox" class="field-required" /> Required</label>' +
                    '<button type="button" class="button field-remove" style="color:#dc2626;">&times;</button>' +
                    '</div>'
                );
            });

            $(document).on('click', '.field-remove', function() { $(this).closest('.blink-field-row').remove(); });

            $('#form-save-btn').on('click', function() {
                var fields = [];
                $('.blink-field-row').each(function() {
                    var name = $(this).find('.field-name').val().trim();
                    if (!name) return;
                    fields.push({
                        name:        name,
                        label:       $(this).find('.field-label').val().trim() || name,
                        type:        $(this).find('.field-type').val(),
                        placeholder: $(this).find('.field-placeholder').val().trim(),
                        required:    $(this).find('.field-required').is(':checked') ? 1 : 0,
                    });
                });
                $.post(ajaxUrl, {
                    action: 'blink_form_save', nonce: nonce,
                    handle:          $('#form-handle').val(),
                    title:           $('#form-title').val(),
                    submit_text:     $('#form-submit-text').val(),
                    success_message: $('#form-success-msg').val(),
                    table:           $('#form-table').val(),
                    fields:          JSON.stringify(fields),
                }, function(res) {
                    if (res.success) {
                        $('#form-msg').html('<span style="color:#059669">Saved!</span>');
                        setTimeout(function() { window.location = '<?php echo esc_js(admin_url('admin.php?page=blink-forms&handle=')); ?>' + encodeURIComponent($('#form-handle').val()); }, 800);
                    } else {
                        $('#form-msg').html('<span style="color:#dc2626">' + res.data + '</span>');
                    }
                });
            });

            $('#form-delete-btn').on('click', function() {
                if (!confirm('Delete this form configuration?')) return;
                $.post(ajaxUrl, { action: 'blink_form_delete_handle', nonce: nonce, handle: <?php echo wp_json_encode($active); ?> }, function() {
                    window.location = '<?php echo esc_js(admin_url('admin.php?page=blink-forms')); ?>';
                });
            });
        })(jQuery);
        </script>
        <?php
    }
}
