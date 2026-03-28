<?php
defined('ABSPATH') || exit;

/**
 * AI Models browser — fetches live from Blink Gateway API and caches for 1 hour.
 * Provides a styled, searchable, filterable table of all available models with
 * one-click copy of the model ID for use in chat configuration.
 */
class Blink_Models_Admin {

    const API_URL    = 'https://core.blink.new/api/ai/models';
    const CACHE_KEY  = 'blink_ai_models_cache';
    const CACHE_TTL  = HOUR_IN_SECONDS;

    public function __construct() {
        add_action('wp_ajax_blink_refresh_models', [$this, 'ajax_refresh_models']);
    }

    // ─── Fetch with caching ───────────────────────────────────────────────────

    public static function get_models(): array {
        $cached = get_transient(self::CACHE_KEY);
        if ($cached !== false) return $cached;

        $res = wp_remote_get(self::API_URL, [
            'timeout' => 15,
            'headers' => ['Accept' => 'application/json'],
        ]);

        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) {
            return [];
        }

        $data   = json_decode(wp_remote_retrieve_body($res), true);
        $models = $data['models'] ?? [];

        // Sort: flagship providers first, newest/most-capable models within each provider first
        usort($models, [self::class, 'sort_models']);

        set_transient(self::CACHE_KEY, $models, self::CACHE_TTL);
        return $models;
    }

    // ─── Sort: flagship providers first, newest model within each first ───────

    private static function sort_models(array $a, array $b): int {
        // Provider display priority — lower number = higher in list
        static $priority = [
            'anthropic'  => 1,
            'google'     => 2,
            'openai'     => 3,
            'meta'       => 4,
            'mistral'    => 5,
            'deepseek'   => 6,
            'xai'        => 7,
            'cohere'     => 8,
            'perplexity' => 9,
            'amazon'     => 10,
            'nvidia'     => 11,
            'alibaba'    => 12,
            'bfl'        => 13,
            'recraft'    => 14,
            'vercel'     => 15,
        ];

        $prov_a = explode('/', $a['id'])[0] ?? '';
        $prov_b = explode('/', $b['id'])[0] ?? '';

        $pri_a = $priority[$prov_a] ?? 99;
        $pri_b = $priority[$prov_b] ?? 99;

        // Different providers → use priority order
        if ($pri_a !== $pri_b) return $pri_a - $pri_b;

        // Same provider → newest/best first.
        // Type: language > image > embedding (within same provider)
        $type_rank = ['language' => 0, 'image' => 1, 'embedding' => 2];
        $type_a = $type_rank[$a['type'] ?? 'language'] ?? 3;
        $type_b = $type_rank[$b['type'] ?? 'language'] ?? 3;
        if ($type_a !== $type_b) return $type_a - $type_b;

        // Extract all version numbers from the model name/id and compare as floats.
        // E.g. "claude-opus-4.6" → 4.6, "gemini-3-flash" → 3, "gpt-5.2" → 5.2
        $ver = function(string $s): float {
            preg_match_all('/(\d+(?:\.\d+)?)/', $s, $m);
            if (empty($m[1])) return 0;
            // Weight: earlier numbers (major version) more than later (sub-version)
            $score = 0;
            foreach ($m[1] as $i => $n) {
                $score += (float)$n / pow(1000, $i);
            }
            return $score;
        };

        $ver_a = $ver($a['name'] ?? $a['id']);
        $ver_b = $ver($b['name'] ?? $b['id']);

        // Higher version = newer = first
        if (abs($ver_b - $ver_a) > 0.0001) return $ver_b > $ver_a ? 1 : -1;

        // Fallback: alphabetical by name
        return strnatcasecmp($a['name'] ?? '', $b['name'] ?? '');
    }

    // ─── AJAX: force refresh ──────────────────────────────────────────────────

    public function ajax_refresh_models(): void {
        check_ajax_referer('blink_models_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        delete_transient(self::CACHE_KEY);
        $models = self::get_models();
        wp_send_json_success(['count' => count($models)]);
    }

    // ─── Render ───────────────────────────────────────────────────────────────

    public function render(): void {
        $models = self::get_models();
        $nonce  = wp_create_nonce('blink_models_nonce');

        // Provider color map
        $colors = [
            'anthropic' => ['bg' => '#cc785c', 'text' => '#fff'],
            'google'    => ['bg' => '#4285f4', 'text' => '#fff'],
            'openai'    => ['bg' => '#10a37f', 'text' => '#fff'],
            'meta'      => ['bg' => '#0866ff', 'text' => '#fff'],
            'mistral'   => ['bg' => '#f54e42', 'text' => '#fff'],
            'deepseek'  => ['bg' => '#5e81f4', 'text' => '#fff'],
            'xai'       => ['bg' => '#2d2d2d', 'text' => '#fff'],
            'cohere'    => ['bg' => '#e87040', 'text' => '#fff'],
            'perplexity'=> ['bg' => '#20b2aa', 'text' => '#fff'],
            'amazon'    => ['bg' => '#ff9900', 'text' => '#fff'],
            'alibaba'   => ['bg' => '#ff6a00', 'text' => '#fff'],
            'nvidia'    => ['bg' => '#76b900', 'text' => '#fff'],
            'vercel'    => ['bg' => '#000',    'text' => '#fff'],
            'bfl'       => ['bg' => '#7c3aed', 'text' => '#fff'],
            'recraft'   => ['bg' => '#db2777', 'text' => '#fff'],
        ];

        $type_labels = [
            'language'  => ['label' => 'Text',      'color' => '#818cf8', 'bg' => 'rgba(129,140,248,.12)'],
            'embedding' => ['label' => 'Embedding',  'color' => '#34d399', 'bg' => 'rgba(52,211,153,.12)'],
            'image'     => ['label' => 'Image Gen',  'color' => '#f59e0b', 'bg' => 'rgba(245,158,11,.12)'],
        ];

        ?>
        <div class="wrap" style="max-width:1400px">
            <style>
            #blink-models-page { font-family: -apple-system, BlinkMacSystemFont, 'Inter', 'Segoe UI', sans-serif; }
            #blink-models-page * { box-sizing: border-box; }
            .bm-header { display:flex; align-items:center; justify-content:space-between; margin:0 0 20px; }
            .bm-header h1 { margin:0; font-size:20px; font-weight:700; color:#1d2327; display:flex; align-items:center; gap:8px; }
            .bm-meta { font-size:12px; color:#888; margin-top:2px; }
            .bm-toolbar { display:flex; gap:10px; align-items:center; margin-bottom:14px; flex-wrap:wrap; }
            .bm-search { flex:1; min-width:200px; max-width:360px; display:flex; align-items:center; gap:8px;
                         background:#fff; border:1px solid #ddd; border-radius:8px; padding:8px 12px; }
            .bm-search input { border:none; outline:none; font-size:13.5px; flex:1; color:#1d2327; background:transparent; }
            .bm-search svg { opacity:.4; flex-shrink:0; }
            .bm-filter-group { display:flex; gap:4px; }
            .bm-filter-btn { padding:7px 14px; border-radius:7px; border:1px solid #ddd; background:#fff;
                             font-size:12.5px; font-weight:500; cursor:pointer; color:#555;
                             transition:all .12s; white-space:nowrap; }
            .bm-filter-btn:hover { border-color:#aaa; color:#1d2327; }
            .bm-filter-btn.active { background:#1d2327; border-color:#1d2327; color:#fff; }
            .bm-count { font-size:12px; color:#888; white-space:nowrap; margin-left:auto; }
            .bm-table-wrap { border:1px solid #e2e4e7; border-radius:10px; overflow:hidden; background:#fff; box-shadow:0 1px 3px rgba(0,0,0,.06); }
            table.bm-table { width:100%; border-collapse:collapse; font-size:13px; }
            table.bm-table thead th { background:#f8f9fa; padding:10px 14px; text-align:left;
                                       font-size:11px; font-weight:600; color:#888; letter-spacing:.05em;
                                       text-transform:uppercase; border-bottom:1px solid #e2e4e7;
                                       white-space:nowrap; }
            table.bm-table tbody tr { border-bottom:1px solid #f0f0f1; transition:background .1s; }
            table.bm-table tbody tr:last-child { border-bottom:none; }
            table.bm-table tbody tr:hover { background:#f8f9ff; }
            table.bm-table td { padding:11px 14px; vertical-align:middle; }
            .bm-provider-badge { display:inline-flex; align-items:center; justify-content:center;
                                  width:26px; height:26px; border-radius:6px; font-size:11px;
                                  font-weight:700; text-transform:uppercase; flex-shrink:0; letter-spacing:.02em; }
            .bm-model-cell { display:flex; align-items:center; gap:10px; }
            .bm-model-info { min-width:0; }
            .bm-model-name { font-weight:600; font-size:13px; color:#1d2327; white-space:nowrap;
                              overflow:hidden; text-overflow:ellipsis; max-width:220px; }
            .bm-model-id { display:flex; align-items:center; gap:5px; margin-top:2px; }
            .bm-model-id code { font-size:11px; color:#6b7280; font-family:'SF Mono','Fira Code',Consolas,monospace;
                                 background:#f3f4f6; padding:1px 6px; border-radius:4px; }
            .bm-copy-btn { background:none; border:1px solid #e2e4e7; border-radius:5px; cursor:pointer;
                           padding:2px 6px; font-size:10px; color:#888; transition:all .1s;
                           display:inline-flex; align-items:center; gap:3px; white-space:nowrap; }
            .bm-copy-btn:hover { border-color:#aaa; color:#1d2327; background:#f0f0f1; }
            .bm-copy-btn.copied { border-color:#10b981; color:#10b981; background:rgba(16,185,129,.07); }
            .bm-type-badge { display:inline-flex; align-items:center; padding:3px 9px; border-radius:99px;
                              font-size:11.5px; font-weight:500; white-space:nowrap; }
            .bm-price { font-size:13px; color:#1d2327; font-variant-numeric:tabular-nums; white-space:nowrap; }
            .bm-price-sub { font-size:11px; color:#aaa; }
            .bm-dash { color:#ccc; }
            .bm-desc { font-size:12px; color:#6b7280; max-width:300px; overflow:hidden;
                        text-overflow:ellipsis; white-space:nowrap; }
            .bm-refresh-btn { display:inline-flex; align-items:center; gap:6px; font-size:12.5px; color:#2271b1;
                               cursor:pointer; background:none; border:1px solid #c3d8ed; border-radius:7px;
                               padding:7px 13px; transition:all .12s; }
            .bm-refresh-btn:hover { background:#f0f6ff; }
            .bm-no-results { text-align:center; padding:48px 20px; color:#888; font-size:14px; }
            .bm-row-hidden { display:none !important; }
            </style>

            <div id="blink-models-page">
                <div class="bm-header">
                    <div>
                        <h1>
                            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2"><path d="M13 2L3 14h9l-1 8 10-12h-9l1-8z"/></svg>
                            Blink AI Gateway — Models
                        </h1>
                        <div class="bm-meta">Live model catalog · <?php echo count($models); ?> models · Pricing per 1M tokens</div>
                    </div>
                    <button class="bm-refresh-btn" id="bm-refresh-btn" data-nonce="<?php echo esc_attr($nonce); ?>">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
                        Refresh
                    </button>
                </div>

                <div class="bm-toolbar">
                    <div class="bm-search">
                        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                        <input type="text" id="bm-search" placeholder="Search models…" autocomplete="off" />
                    </div>

                    <div class="bm-filter-group" id="bm-type-filters">
                        <button class="bm-filter-btn active" data-type="all">All</button>
                        <button class="bm-filter-btn" data-type="language">Text</button>
                        <button class="bm-filter-btn" data-type="image">Image Gen</button>
                        <button class="bm-filter-btn" data-type="embedding">Embedding</button>
                    </div>

                    <div class="bm-count" id="bm-count"><?php echo count($models); ?> models</div>
                </div>

                <div class="bm-table-wrap">
                    <table class="bm-table" id="bm-table">
                        <thead>
                            <tr>
                                <th style="width:300px">Model</th>
                                <th>Type</th>
                                <th>Input</th>
                                <th>Output</th>
                                <th>Cached Input</th>
                                <th>Description</th>
                            </tr>
                        </thead>
                        <tbody id="bm-tbody">
                        <?php foreach ($models as $model):
                            $id       = $model['id'] ?? '';
                            $name     = $model['name'] ?? $id;
                            $desc     = $model['description'] ?? '';
                            $type     = $model['type'] ?? 'language';
                            $pricing  = $model['pricing'] ?? [];

                            // Format price: per-token → per-million, display as $X.XX/M
                            $fmt = function($v) {
                                if (!$v || $v === '0') return null;
                                $per_m = (float)$v * 1_000_000;
                                if ($per_m < 0.01)  return '$' . number_format($per_m, 4);
                                if ($per_m < 1)     return '$' . number_format($per_m, 3);
                                return '$' . number_format($per_m, 2);
                            };

                            $in_price  = $fmt($pricing['input'] ?? null);
                            $out_price = $fmt($pricing['output'] ?? null);
                            $cache     = $fmt($pricing['cachedInput'] ?? null);

                            // Provider from model ID
                            $provider  = explode('/', $id)[0] ?? '';
                            $pcolor    = $colors[$provider] ?? ['bg' => '#6b7280', 'text' => '#fff'];
                            $pletter   = strtoupper(substr($provider, 0, 1));

                            $tinfo = $type_labels[$type] ?? ['label' => ucfirst($type), 'color' => '#888', 'bg' => 'rgba(0,0,0,.06)'];
                        ?>
                        <tr data-type="<?php echo esc_attr($type); ?>" data-search="<?php echo esc_attr(strtolower($id . ' ' . $name . ' ' . $provider)); ?>">
                            <td>
                                <div class="bm-model-cell">
                                    <div class="bm-provider-badge" style="background:<?php echo esc_attr($pcolor['bg']); ?>;color:<?php echo esc_attr($pcolor['text']); ?>"><?php echo esc_html($pletter); ?></div>
                                    <div class="bm-model-info">
                                        <div class="bm-model-name" title="<?php echo esc_attr($name); ?>"><?php echo esc_html($name); ?></div>
                                        <div class="bm-model-id">
                                            <code><?php echo esc_html($id); ?></code>
                                            <button class="bm-copy-btn" data-id="<?php echo esc_attr($id); ?>" title="Copy model ID">
                                                <svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>
                                                Copy
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <span class="bm-type-badge" style="background:<?php echo esc_attr($tinfo['bg']); ?>;color:<?php echo esc_attr($tinfo['color']); ?>">
                                    <?php echo esc_html($tinfo['label']); ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($in_price): ?>
                                    <span class="bm-price"><?php echo esc_html($in_price); ?></span>
                                    <span class="bm-price-sub">/M</span>
                                <?php else: ?>
                                    <span class="bm-dash">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($out_price): ?>
                                    <span class="bm-price"><?php echo esc_html($out_price); ?></span>
                                    <span class="bm-price-sub">/M</span>
                                <?php else: ?>
                                    <span class="bm-dash">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($cache): ?>
                                    <span class="bm-price" style="color:#10b981"><?php echo esc_html($cache); ?></span>
                                    <span class="bm-price-sub">/M</span>
                                <?php else: ?>
                                    <span class="bm-dash">—</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="bm-desc" title="<?php echo esc_attr($desc); ?>">
                                    <?php echo esc_html(mb_strimwidth($desc, 0, 120, '…')); ?>
                                </span>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <div class="bm-no-results" id="bm-no-results" style="display:none">No models match your search.</div>
                </div>
            </div>

            <script>
            (function() {
                var searchEl  = document.getElementById('bm-search');
                var tbody     = document.getElementById('bm-tbody');
                var countEl   = document.getElementById('bm-count');
                var noResults = document.getElementById('bm-no-results');
                var tableWrap = document.querySelector('.bm-table-wrap table');
                var activeType = 'all';
                var searchVal  = '';

                function filter() {
                    var rows = tbody.querySelectorAll('tr');
                    var shown = 0;
                    rows.forEach(function(row) {
                        var typeMatch   = activeType === 'all' || row.dataset.type === activeType;
                        var searchMatch = !searchVal || row.dataset.search.includes(searchVal.toLowerCase());
                        var visible = typeMatch && searchMatch;
                        row.classList.toggle('bm-row-hidden', !visible);
                        if (visible) shown++;
                    });
                    countEl.textContent = shown + ' model' + (shown !== 1 ? 's' : '');
                    noResults.style.display = shown === 0 ? '' : 'none';
                    tableWrap.style.display = shown === 0 ? 'none' : '';
                }

                // Search
                searchEl.addEventListener('input', function() {
                    searchVal = this.value.trim();
                    filter();
                });

                // Type filter
                document.getElementById('bm-type-filters').addEventListener('click', function(e) {
                    var btn = e.target.closest('.bm-filter-btn');
                    if (!btn) return;
                    document.querySelectorAll('.bm-filter-btn').forEach(function(b) { b.classList.remove('active'); });
                    btn.classList.add('active');
                    activeType = btn.dataset.type;
                    filter();
                });

                // Copy to clipboard
                tbody.addEventListener('click', function(e) {
                    var btn = e.target.closest('.bm-copy-btn');
                    if (!btn) return;
                    var id = btn.dataset.id;
                    navigator.clipboard.writeText(id).then(function() {
                        btn.classList.add('copied');
                        btn.innerHTML = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><polyline points="20 6 9 17 4 12"/></svg> Copied';
                        setTimeout(function() {
                            btn.classList.remove('copied');
                            btn.innerHTML = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg> Copy';
                        }, 2000);
                    }).catch(function() {
                        // Fallback: select text
                        var ta = document.createElement('textarea');
                        ta.value = id;
                        document.body.appendChild(ta);
                        ta.select();
                        document.execCommand('copy');
                        document.body.removeChild(ta);
                        btn.classList.add('copied');
                        btn.textContent = '✓ Copied';
                        setTimeout(function() {
                            btn.classList.remove('copied');
                            btn.innerHTML = '<svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg> Copy';
                        }, 2000);
                    });
                });

                // Refresh
                document.getElementById('bm-refresh-btn').addEventListener('click', function() {
                    var btn = this;
                    btn.disabled = true;
                    btn.style.opacity = '.6';
                    btn.querySelector('svg').style.animation = 'spin 1s linear infinite';
                    var style = document.createElement('style');
                    style.textContent = '@keyframes spin { to { transform: rotate(360deg); } }';
                    document.head.appendChild(style);

                    fetch(ajaxurl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                        body: 'action=blink_refresh_models&nonce=' + btn.dataset.nonce
                    }).then(function() {
                        location.reload();
                    });
                });
            })();
            </script>
        </div>
        <?php
    }
}
