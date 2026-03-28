<?php
/**
 * Blink SEO — JSON-LD structured data management.
 *
 * Stores JSON-LD in `_blink_json_ld` post meta (editable via REST API and a
 * clean meta box in the WP admin) and injects it into <head> via wp_head.
 * Keeps article content clean — no <script> tags in the body.
 */

defined('ABSPATH') || exit;

class Blink_Seo {

    public function __construct() {
        add_action('init',           [$this, 'register_meta']);
        add_action('wp_head',        [$this, 'inject_json_ld'], 5);
        add_action('wp_head',        [$this, 'inject_meta_tags'], 4);
        add_filter('document_title_parts', [$this, 'fix_title'], 10);
        add_action('add_meta_boxes', [$this, 'add_meta_box']);
        add_action('save_post',      [$this, 'save_meta_box']);
        add_action('rest_api_init',  [$this, 'register_meta']);
        add_filter('the_content',    [$this, 'prepend_back_link']);
        add_filter('robots_txt',     [$this, 'allow_robots'], 99, 2);
        add_action('do_robotstxt',   [$this, 'output_robots_txt'], 1);
    }

    // ── Robots.txt — allow all crawlers ───────────────────────────────────

    public function allow_robots(string $output, int $public): string {
        // Always return open robots.txt regardless of blog_public or WPE staging rules
        return "User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n\nSitemap: " . home_url('/wp-sitemap.xml') . "\n";
    }

    public function output_robots_txt(): void {
        // Intercept do_robotstxt action — output our own and exit before WP/WPE appends Disallow: /
        header('Content-Type: text/plain; charset=utf-8');
        echo "User-agent: *\n";
        echo "Disallow: /wp-admin/\n";
        echo "Allow: /wp-admin/admin-ajax.php\n";
        echo "\nSitemap: " . home_url('/wp-sitemap.xml') . "\n";
        exit;
    }

    // ── Back link ──────────────────────────────────────────────────────────

    public function prepend_back_link(string $content): string {
        if (!is_single()) return $content;
        $back = '<a href="/articles/" class="bl-back">'
              . '<svg width="14" height="14" viewBox="0 0 14 14" fill="none">'
              . '<path d="M9 2L4 7l5 5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>'
              . '</svg> All articles</a>';
        return $back . $content;
    }

    // ── Meta registration ──────────────────────────────────────────────────

    public function register_meta(): void {
        $config = [
            'show_in_rest'  => true,
            'single'        => true,
            'type'          => 'string',
            'default'       => '',
            'auth_callback' => fn() => current_user_can('edit_posts'),
        ];
        register_post_meta('post', '_blink_json_ld', $config);
        register_post_meta('page', '_blink_json_ld', $config);
    }

    // ── Title: strip site name suffix on single posts (keeps it under 60 chars) ──

    public function fix_title(array $parts): array {
        if (is_single()) unset($parts['site']);
        return $parts;
    }

    // ── Dynamic meta + OG tags ─────────────────────────────────────────────

    public function inject_meta_tags(): void {
        if (!is_singular('post')) return;

        $post    = get_post();
        $title   = get_the_title($post);
        $excerpt = has_excerpt($post)
            ? wp_strip_all_tags(get_the_excerpt($post))
            : wp_trim_words(wp_strip_all_tags($post->post_content), 30, '');
        $url     = get_permalink($post);
        $date    = get_the_date('c', $post);
        $modified = get_the_modified_date('c', $post);

        // Featured image or fallback
        $image = get_the_post_thumbnail_url($post, 'large');
        if (!$image) $image = 'https://blink.new/og-image.png';

        echo '<meta name="description" content="' . esc_attr($excerpt) . '">' . "\n";
        echo '<meta name="author" content="Blink">' . "\n";
        echo '<meta name="robots" content="index, follow, max-snippet:-1, max-image-preview:large, max-video-preview:-1">' . "\n";

        // Open Graph
        echo '<meta property="og:type"        content="article">' . "\n";
        echo '<meta property="og:title"       content="' . esc_attr($title) . '">' . "\n";
        echo '<meta property="og:description" content="' . esc_attr($excerpt) . '">' . "\n";
        echo '<meta property="og:url"         content="' . esc_url($url) . '">' . "\n";
        echo '<meta property="og:image"       content="' . esc_url($image) . '">' . "\n";
        echo '<meta property="og:site_name"   content="Blink">' . "\n";
        echo '<meta property="article:published_time" content="' . esc_attr($date) . '">' . "\n";
        echo '<meta property="article:modified_time"  content="' . esc_attr($modified) . '">' . "\n";
        echo '<meta property="article:author" content="https://blink.new">' . "\n";

        // Twitter / X card
        echo '<meta name="twitter:card"        content="summary_large_image">' . "\n";
        echo '<meta name="twitter:title"       content="' . esc_attr($title) . '">' . "\n";
        echo '<meta name="twitter:description" content="' . esc_attr($excerpt) . '">' . "\n";
        echo '<meta name="twitter:image"       content="' . esc_url($image) . '">' . "\n";
        echo '<meta name="twitter:site"        content="@blinkdotnew">' . "\n";

        // Sitemap discovery
        echo '<link rel="sitemap" type="application/xml" href="' . esc_url(home_url('/wp-sitemap.xml')) . '">' . "\n";
    }

    // ── JSON-LD: inject stored schema + patch real dates ───────────────────

    public function inject_json_ld(): void {
        if (!is_singular()) return;

        $post   = get_post();
        $raw    = get_post_meta($post->ID, '_blink_json_ld', true);
        if (empty($raw)) return;

        // Patch Article schema dates to use actual WP post dates
        if (is_single()) {
            $pub  = get_the_date('c', $post);
            $mod  = get_the_modified_date('c', $post);
            $raw  = preg_replace('/"datePublished"\s*:\s*"[^"]*"/', '"datePublished": "' . $pub . '"', $raw);
            $raw  = preg_replace('/"dateModified"\s*:\s*"[^"]*"/',  '"dateModified": "'  . $mod . '"', $raw);

            // Patch mainEntityOfPage @id to actual URL
            $url = get_permalink($post);
            $raw = preg_replace('/"@id"\s*:\s*"https?:[^"]*"/', '"@id": "' . $url . '"', $raw);
        }

        echo "\n" . $raw . "\n";
    }

    // ── Admin meta box ─────────────────────────────────────────────────────

    public function add_meta_box(): void {
        add_meta_box(
            'blink_json_ld',
            '📋 JSON-LD Structured Data (SEO/GEO)',
            [$this, 'render_meta_box'],
            ['post', 'page'],
            'normal',
            'high'
        );
    }

    public function render_meta_box(\WP_Post $post): void {
        $value = get_post_meta($post->ID, '_blink_json_ld', true);
        wp_nonce_field('blink_json_ld_save', 'blink_json_ld_nonce');
        ?>
        <style>
            #blink_json_ld .inside { padding: 12px; }
            #blink_json_ld_field {
                font-family: 'Fira Code', 'Courier New', monospace;
                font-size: 12px;
                width: 100%;
                min-height: 280px;
                background: #1e1e2e;
                color: #cdd6f4;
                border: 1px solid #3c3c5a;
                border-radius: 6px;
                padding: 12px;
                resize: vertical;
                box-sizing: border-box;
                line-height: 1.5;
            }
            .blink-seo-hint {
                margin-top: 8px;
                font-size: 12px;
                color: #6b7280;
            }
            .blink-seo-hint a { color: #3b82f6; text-decoration: none; }
            .blink-seo-hint a:hover { text-decoration: underline; }
            .blink-seo-badges { display: flex; gap: 6px; margin-bottom: 8px; flex-wrap: wrap; }
            .blink-seo-badge {
                font-size: 11px;
                font-weight: 600;
                padding: 2px 8px;
                border-radius: 999px;
                letter-spacing: .03em;
            }
            .badge-article { background: #dbeafe; color: #1d4ed8; }
            .badge-faq     { background: #dcfce7; color: #15803d; }
            .badge-howto   { background: #fef3c7; color: #b45309; }
        </style>
        <div class="blink-seo-badges">
            <span class="blink-seo-badge badge-article">Article</span>
            <span class="blink-seo-badge badge-faq">FAQPage</span>
            <span class="blink-seo-badge badge-howto">HowTo</span>
        </div>
        <textarea
            id="blink_json_ld_field"
            name="_blink_json_ld"
            spellcheck="false"
        ><?php echo esc_textarea($value); ?></textarea>
        <p class="blink-seo-hint">
            Paste one or more <code>&lt;script type="application/ld+json"&gt;...&lt;/script&gt;</code> blocks.
            Injected into <code>&lt;head&gt;</code> — never displayed in the article body.
            <a href="https://schema.org" target="_blank">schema.org ↗</a> ·
            <a href="https://search.google.com/test/rich-results" target="_blank">Test with Google ↗</a>
        </p>
        <?php
    }

    public function save_meta_box(int $post_id): void {
        if (
            !isset($_POST['blink_json_ld_nonce']) ||
            !wp_verify_nonce($_POST['blink_json_ld_nonce'], 'blink_json_ld_save') ||
            (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) ||
            !current_user_can('edit_post', $post_id)
        ) return;

        if (isset($_POST['_blink_json_ld'])) {
            // Allow <script> tags — this is intentional for JSON-LD
            $value = wp_unslash($_POST['_blink_json_ld']);
            update_post_meta($post_id, '_blink_json_ld', $value);
        }
    }
}
