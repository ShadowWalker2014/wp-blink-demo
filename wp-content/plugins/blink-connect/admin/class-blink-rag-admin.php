<?php
defined('ABSPATH') || exit;

/**
 * Manages RAG (knowledge base) content for Blink Connect.
 * - Stores documents in wp_options as JSON per collection.
 * - Exposes GET /wp-json/blink/v1/rag/{collection} for the chat widget.
 * - Handles AJAX: blink_rag_save, blink_rag_delete, blink_rag_fetch_url.
 */
class Blink_Rag_Admin {

    const OPTION_KEY = 'blink_rag_docs';

    public function __construct() {
        add_action('rest_api_init',    [$this, 'register_rest_route']);
        add_action('wp_ajax_blink_rag_save',           [$this, 'ajax_save']);
        add_action('wp_ajax_blink_rag_delete',         [$this, 'ajax_delete']);
        add_action('wp_ajax_blink_rag_fetch_url',      [$this, 'ajax_fetch_url']);
        add_action('wp_ajax_blink_rag_crawl_discover',  [$this, 'ajax_crawl_discover']);
        add_action('wp_ajax_blink_rag_crawl_page',      [$this, 'ajax_crawl_page']);
        add_action('wp_ajax_blink_chatbot_model_save',  [$this, 'ajax_chatbot_model_save']);
    }

    // ─── Storage helpers ──────────────────────────────────────────────────────

    public static function get_all(): array {
        $raw = get_option(self::OPTION_KEY, '{}');
        return json_decode($raw, true) ?: [];
    }

    public static function get_collection(string $collection): array {
        return self::get_all()[$collection] ?? [];
    }

    private static function save_all(array $data): void {
        update_option(self::OPTION_KEY, wp_json_encode($data), false);
    }

    // ─── WP REST endpoint ─────────────────────────────────────────────────────

    public function register_rest_route(): void {
        // Returns RAG context for a specific collection (used by chat widget JS)
        register_rest_route('blink/v1', '/rag/(?P<collection>[a-zA-Z0-9_-]+)', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_context'],
            'permission_callback' => '__return_true',
            'args'                => [
                'collection' => ['required' => true, 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);

        // Returns all collection names (used by block editor dropdown)
        register_rest_route('blink/v1', '/rag-collections', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_get_collections'],
            'permission_callback' => '__return_true',
        ]);
    }

    public function rest_get_collections(): WP_REST_Response {
        $all  = self::get_all();
        $cols = array_keys($all);
        // Always include 'default' as the first option even if empty
        if (!in_array('default', $cols, true)) {
            array_unshift($cols, 'default');
        }
        return new WP_REST_Response($cols, 200);
    }

    public function rest_get_context(WP_REST_Request $request): WP_REST_Response {
        $collection = $request->get_param('collection');
        $docs = self::get_collection($collection);

        $context = '';
        if (!empty($docs)) {
            $parts   = array_map(fn($doc) => "### {$doc['title']}\n{$doc['content']}", $docs);
            $context = implode("\n\n", $parts);
        }

        // Include the admin-configured model for this collection (if any)
        $models = get_option('blink_chatbot_models', '{}');
        $models = json_decode($models, true) ?: [];
        $model  = $models[$collection] ?? '';

        return new WP_REST_Response([
            'context' => $context,
            'count'   => count($docs),
            'model'   => $model,
        ], 200);
    }

    // Save per-collection model setting
    public function ajax_chatbot_model_save(): void {
        check_ajax_referer('blink_rag_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $collection = sanitize_text_field($_POST['collection'] ?? '');
        $model      = sanitize_text_field($_POST['model']      ?? '');

        if (!$collection) wp_send_json_error('Collection required');

        $models = json_decode(get_option('blink_chatbot_models', '{}'), true) ?: [];
        if ($model) {
            $models[$collection] = $model;
        } else {
            unset($models[$collection]); // empty = use global default
        }
        update_option('blink_chatbot_models', wp_json_encode($models), false);
        wp_send_json_success(['collection' => $collection, 'model' => $model]);
    }

    // ─── AJAX handlers ────────────────────────────────────────────────────────

    public function ajax_save(): void {
        check_ajax_referer('blink_rag_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $collection = sanitize_text_field($_POST['collection'] ?? 'default');
        $title      = sanitize_text_field($_POST['title'] ?? '');
        $content    = sanitize_textarea_field($_POST['content'] ?? '');

        if (!$title || !$content) wp_send_json_error('Title and content are required');

        $all  = self::get_all();
        $docs = $all[$collection] ?? [];

        $docs[] = [
            'id'         => 'doc_' . substr(md5(uniqid()), 0, 8),
            'title'      => $title,
            'content'    => $content,
            'source'     => 'manual',
            'word_count' => str_word_count($content),
            'created_at' => current_time('Y-m-d H:i:s'),
        ];

        $all[$collection] = $docs;
        self::save_all($all);

        wp_send_json_success(['count' => count($docs), 'docs' => $docs]);
    }

    public function ajax_delete(): void {
        check_ajax_referer('blink_rag_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $collection = sanitize_text_field($_POST['collection'] ?? 'default');
        $doc_id     = sanitize_text_field($_POST['doc_id'] ?? '');

        $all  = self::get_all();
        $docs = $all[$collection] ?? [];
        $all[$collection] = array_values(array_filter($docs, fn($d) => $d['id'] !== $doc_id));
        self::save_all($all);

        wp_send_json_success(['count' => count($all[$collection])]);
    }

    public function ajax_fetch_url(): void {
        check_ajax_referer('blink_rag_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $url        = esc_url_raw($_POST['url'] ?? '');
        $collection = sanitize_text_field($_POST['collection'] ?? 'default');

        if (!$url) wp_send_json_error('URL is required');

        $response = wp_remote_get($url, ['timeout' => 15, 'sslverify' => false]);
        if (is_wp_error($response)) wp_send_json_error($response->get_error_message());

        $html    = wp_remote_retrieve_body($response);
        $content = $this->html_to_text($html);

        if (strlen($content) < 50) wp_send_json_error('Could not extract meaningful content from that URL');

        $title = $this->extract_title($html) ?: parse_url($url, PHP_URL_HOST);

        wp_send_json_success(['title' => $title, 'content' => $content]);
    }

    // ─── Website crawler ──────────────────────────────────────────────────────

    /**
     * Phase 1: Discover all pages on a website.
     * Tries sitemap.xml first (most reliable), falls back to crawling the root page for links.
     * Returns an ordered URL list up to max_pages.
     */
    public function ajax_crawl_discover(): void {
        check_ajax_referer('blink_rag_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $root_url  = esc_url_raw($_POST['root_url'] ?? '');
        $max_pages = min(200, max(1, intval($_POST['max_pages'] ?? 20)));

        if (!$root_url || !filter_var($root_url, FILTER_VALIDATE_URL)) {
            wp_send_json_error('Valid URL required');
        }

        $root_url = rtrim($root_url, '/');
        $domain   = parse_url($root_url, PHP_URL_HOST);

        // ── Try sitemap first ────────────────────────────────────────────────
        $sitemap_candidates = [
            $root_url . '/sitemap.xml',
            $root_url . '/sitemap_index.xml',
            $root_url . '/wp-sitemap.xml',
            $root_url . '/sitemap',
        ];

        $urls = [];
        $source = 'crawl';

        foreach ($sitemap_candidates as $sitemap_url) {
            $res = wp_remote_get($sitemap_url, ['timeout' => 10, 'sslverify' => false]);
            if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) continue;

            $xml = wp_remote_retrieve_body($res);
            // Handle sitemap index (nested sitemaps)
            preg_match_all('/<sitemap>\s*<loc>(.*?)<\/loc>/si', $xml, $idx);
            if (!empty($idx[1])) {
                // Fetch each sub-sitemap and collect URLs
                foreach ($idx[1] as $sub) {
                    $sub = trim($sub);
                    $subres = wp_remote_get($sub, ['timeout' => 10, 'sslverify' => false]);
                    if (is_wp_error($subres) || wp_remote_retrieve_response_code($subres) !== 200) continue;
                    preg_match_all('/<url>\s*<loc>(.*?)<\/loc>/si', wp_remote_retrieve_body($subres), $m);
                    foreach ($m[1] as $u) $urls[] = trim($u);
                    if (count($urls) >= $max_pages) break;
                }
            } else {
                preg_match_all('/<url>\s*<loc>(.*?)<\/loc>/si', $xml, $m);
                foreach ($m[1] as $u) $urls[] = trim($u);
            }

            if (!empty($urls)) { $source = 'sitemap'; break; }
        }

        // ── Fallback: crawl root page for links ──────────────────────────────
        if (empty($urls)) {
            $res = wp_remote_get($root_url, ['timeout' => 15, 'sslverify' => false]);
            if (!is_wp_error($res)) {
                $html  = wp_remote_retrieve_body($res);
                $urls  = $this->extract_links($html, $root_url, $domain);
                array_unshift($urls, $root_url); // always include root
            }
        }

        // ── Filter, deduplicate, cap ─────────────────────────────────────────
        $urls = array_values(array_unique(array_filter($urls, function ($u) use ($domain) {
            $d = parse_url($u, PHP_URL_HOST);
            $suffix = '.' . $domain;
            return $d === $domain || ($d && substr($d, -strlen($suffix)) === $suffix);
        })));

        $urls = array_slice($urls, 0, $max_pages);

        wp_send_json_success([
            'urls'   => $urls,
            'count'  => count($urls),
            'source' => $source,
        ]);
    }

    /**
     * Phase 2: Fetch and index a single page into the collection.
     * Called once per URL by the browser — no timeout risk.
     */
    public function ajax_crawl_page(): void {
        check_ajax_referer('blink_rag_nonce', 'nonce');
        if (!current_user_can('manage_options')) wp_send_json_error('Unauthorized', 403);

        $url        = esc_url_raw($_POST['url'] ?? '');
        $collection = sanitize_text_field($_POST['collection'] ?? 'default');

        if (!$url) wp_send_json_error('URL required');

        $res = wp_remote_get($url, ['timeout' => 15, 'sslverify' => false]);
        if (is_wp_error($res)) wp_send_json_error($res->get_error_message());

        $code = wp_remote_retrieve_response_code($res);
        if ($code >= 400) wp_send_json_error("HTTP {$code}");

        $html    = wp_remote_retrieve_body($res);
        $content = $this->html_to_text($html);

        if (strlen($content) < 50) {
            wp_send_json_error('No meaningful content');
        }

        $title = $this->extract_title($html) ?: parse_url($url, PHP_URL_PATH) ?: $url;

        $all  = self::get_all();
        $docs = $all[$collection] ?? [];

        // Skip if this URL was already indexed
        foreach ($docs as $existing) {
            if (($existing['url'] ?? '') === $url) {
                wp_send_json_success(['title' => $title, 'skipped' => true, 'word_count' => 0]);
            }
        }

        $docs[] = [
            'id'         => 'doc_' . substr(md5($url), 0, 8),
            'title'      => $title,
            'content'    => $content,
            'source'     => 'crawl',
            'url'        => $url,
            'word_count' => str_word_count($content),
            'created_at' => current_time('Y-m-d H:i:s'),
        ];

        $all[$collection] = $docs;
        self::save_all($all);

        wp_send_json_success([
            'title'      => $title,
            'word_count' => str_word_count($content),
            'count'      => count($docs),
        ]);
    }

    /** Extract internal links from HTML */
    private function extract_links(string $html, string $base_url, string $domain): array {
        preg_match_all('/<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>/i', $html, $m);
        $links = [];
        foreach ($m[1] as $href) {
            $href = trim($href);
            if (!$href || preg_match('/^(#|mailto:|tel:|javascript:|data:)/', $href)) continue;

            // Resolve relative URLs
            if (!preg_match('/^https?:\/\//', $href)) {
                $href = strpos($href, '/') === 0
                    ? parse_url($base_url, PHP_URL_SCHEME) . '://' . $domain . $href
                    : rtrim($base_url, '/') . '/' . ltrim($href, '/');
            }

            // Same domain only
            $href_domain = parse_url($href, PHP_URL_HOST);
            if ($href_domain !== $domain) continue;

            // Strip fragment and query
            $href = strtok($href, '#');
            $href = strtok($href, '?');

            // Skip files, not content
            if (preg_match('/\.(jpg|jpeg|png|gif|svg|ico|pdf|zip|css|js|xml|json|woff|mp4|webp)$/i', $href)) continue;

            $links[] = rtrim($href, '/');
        }
        return array_unique($links);
    }

    private function html_to_text(string $html): string {
        $html = preg_replace('/<(script|style|nav|header|footer|aside)[^>]*>.*?<\/\1>/si', '', $html);
        $text = wp_strip_all_tags($html);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim(substr($text, 0, 8000));
    }

    private function extract_title(string $html): string {
        preg_match('/<title[^>]*>(.*?)<\/title>/si', $html, $m);
        return $m ? trim(wp_strip_all_tags($m[1])) : '';
    }
}
