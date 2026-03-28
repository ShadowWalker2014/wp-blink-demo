<?php
defined('ABSPATH') || exit;

class Blink_Enqueue {
    public function __construct() {
        add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend']);
        add_action('wp_head', [$this, 'inject_config']);
        add_filter('script_loader_tag', [$this, 'add_module_type'], 10, 2);
    }

    public function enqueue_frontend() {
        if (!Blink_Config::is_configured()) return;

        wp_enqueue_style(
            'blink-widgets',
            BLINK_CONNECT_URL . 'assets/css/blink-widgets.css',
            [],
            BLINK_CONNECT_VERSION
        );

        wp_enqueue_script(
            'blink-bootstrap',
            BLINK_CONNECT_URL . 'assets/js/blink-bootstrap.mjs',
            [],
            BLINK_CONNECT_VERSION,
            ['in_footer' => true]
        );
    }

    public function inject_config() {
        $config = Blink_Config::get_frontend_config();
        if (!$config) return;
        echo '<script id="blink-config" type="application/json">' . wp_json_encode($config) . '</script>' . "\n";
        // Inline critical survey dark/light mode variables — bypasses CDN CSS caching
        // Inline critical survey styles — bypasses WPE CDN CSS caching
        echo '<style id="blink-survey-vars">';
        // Dark mode (default) tokens
        echo '.blink-survey-wrap{--sv-primary:#818cf8;--sv-bg:#111113;--sv-text:#fafafa;--sv-text2:#a1a1aa;--sv-border:#27272a}';
        // Pre-load container (before JS mounts)
        echo '.blink-survey-widget{min-height:400px;border-radius:16px;background:#111113;border:1px solid #27272a}';
        // Fix overlapping: welcome/thankyou hidden by default, visible only when .sv-active
        echo '.sv-welcome,.sv-thankyou{display:none;position:absolute;inset:0}';
        echo '.sv-welcome.sv-active,.sv-thankyou.sv-active{display:flex}';
        // Light mode overrides
        echo 'html[data-theme="light"] .blink-survey-wrap{--sv-primary:#6366f1;--sv-bg:#ffffff;--sv-text:#09090b;--sv-text2:#3f3f46;--sv-border:#e4e4e7}';
        echo 'html[data-theme="light"] .blink-survey-widget{background:#ffffff;border-color:#e4e4e7}';
        echo '</style>' . "\n";
    }

    public function add_module_type($tag, $handle) {
        if (!in_array($handle, ['blink-bootstrap', 'blink-agent', 'blink-survey'], true)) return $tag;
        $tag = str_replace(' type="text/javascript"', '', $tag);
        return str_replace('<script ', '<script type="module" ', $tag);
    }
}
