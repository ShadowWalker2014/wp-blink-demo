<?php
defined('ABSPATH') || exit;

class Blink_Shortcodes {
    public function __construct() {
        add_shortcode('blink_chat',      [$this, 'chat_shortcode']);
        add_shortcode('blink_image_gen', [$this, 'image_gen_shortcode']);
        add_shortcode('blink_form',      [$this, 'form_shortcode']);
        add_shortcode('blink_auth',      [$this, 'auth_shortcode']);
        add_shortcode('blink_agent',     [$this, 'agent_shortcode']);
        add_shortcode('blink_survey',    [$this, 'survey_shortcode']);
        add_shortcode('blink_realtime',   [$this, 'realtime_shortcode']);
        add_shortcode('blink_whiteboard', [$this, 'whiteboard_shortcode']);
    }

    public function chat_shortcode($atts) {
        if (!Blink_Config::is_configured()) return '';
        $atts = shortcode_atts([
            'collection' => 'default',
            'title' => 'Ask AI',
            'placeholder' => 'Ask me anything...',
            'position' => 'bottom-right',
        ], $atts);

        return sprintf(
            '<div class="blink-chat-widget" data-collection="%s" data-title="%s" data-placeholder="%s" data-position="%s"></div>',
            esc_attr($atts['collection']),
            esc_attr($atts['title']),
            esc_attr($atts['placeholder']),
            esc_attr($atts['position'])
        );
    }

    public function image_gen_shortcode($atts) {
        if (!Blink_Config::is_configured()) return '';
        $atts = shortcode_atts([
            'handle'      => 'default',
            'placeholder' => '',
        ], $atts);

        return sprintf(
            '<div class="blink-image-gen-widget" data-handle="%s" data-placeholder="%s"></div>',
            esc_attr($atts['handle']),
            esc_attr($atts['placeholder'])
        );
    }

    public function form_shortcode($atts) {
        if (!Blink_Config::is_configured()) return '';
        $atts = shortcode_atts([
            'handle' => 'contact',
            // Legacy attrs still accepted as fallbacks
            'table'       => '',
            'fields'      => '',
            'submit_text' => '',
        ], $atts);

        return sprintf(
            '<div class="blink-form-widget" data-handle="%s" data-table="%s" data-fields="%s" data-submit="%s"></div>',
            esc_attr($atts['handle']),
            esc_attr($atts['table']),
            esc_attr($atts['fields']),
            esc_attr($atts['submit_text'])
        );
    }

    public function auth_shortcode($atts) {
        if (!Blink_Config::is_configured()) return '';
        return '<div class="blink-auth-widget"></div>';
    }

    public function realtime_shortcode($atts) {
        if (!Blink_Config::is_configured()) return '';
        $atts = shortcode_atts([
            'channel'     => 'public',
            'title'       => 'Live Chat',
            'placeholder' => 'Say something...',
            'presence'    => 'true',
        ], $atts);

        return sprintf(
            '<div class="blink-realtime-widget" data-channel="%s" data-title="%s" data-placeholder="%s" data-presence="%s"></div>',
            esc_attr($atts['channel']),
            esc_attr($atts['title']),
            esc_attr($atts['placeholder']),
            esc_attr($atts['presence'])
        );
    }

    public function whiteboard_shortcode($atts) {
        if (!Blink_Config::is_configured()) return '';
        $atts = shortcode_atts([
            'channel' => 'whiteboard',
            'title'   => 'Collaborative Whiteboard',
        ], $atts);

        return sprintf(
            '<div class="blink-whiteboard-widget" data-channel="%s" data-title="%s"></div>',
            esc_attr($atts['channel']),
            esc_attr($atts['title'])
        );
    }

    public function agent_shortcode($atts) {
        if (!Blink_Config::is_configured()) return '';
        wp_enqueue_style('blink-agent',  BLINK_CONNECT_URL . 'assets/css/blink-agent.css',  ['blink-widgets'], BLINK_CONNECT_VERSION);
        wp_enqueue_script('blink-agent', BLINK_CONNECT_URL . 'assets/js/blink-agent.mjs', ['blink-bootstrap'], BLINK_CONNECT_VERSION, ['in_footer' => true]);
        return '<div class="blink-agent-app"></div>';
    }

    public function survey_shortcode($atts) {
        if (!Blink_Config::is_configured()) return '';
        $a = shortcode_atts([
            'id'     => '',
            'mode'   => 'embed',
            'button' => 'Take Survey',
        ], $atts);
        if (!$a['id']) return '';
        wp_enqueue_style('blink-survey',  BLINK_CONNECT_URL . 'assets/css/blink-survey.css',  ['blink-widgets'], BLINK_CONNECT_VERSION);
        wp_enqueue_script('blink-survey', BLINK_CONNECT_URL . 'assets/js/blink-survey.mjs', ['blink-bootstrap'], BLINK_CONNECT_VERSION, ['in_footer' => true]);
        return sprintf(
            '<div class="blink-survey-widget" data-survey-id="%s" data-mode="%s" data-button-text="%s"></div>',
            esc_attr($a['id']), esc_attr($a['mode']), esc_attr($a['button'])
        );
    }
}
