<?php
defined('ABSPATH') || exit;

class Blink_Blocks {
    public function __construct() {
        add_action('init', [$this, 'register_blocks']);
        add_filter('block_categories_all', [$this, 'register_category'], 10, 2);
    }

    public function register_category($categories) {
        array_unshift($categories, [
            'slug'  => 'blink-ai',
            'title' => 'Blink AI',
            'icon'  => 'flash',
        ]);
        return $categories;
    }

    public function register_blocks() {
        $blocks_dir = BLINK_CONNECT_PATH . 'build/blocks';
        if (!is_dir($blocks_dir)) return;

        $blocks = ['ai-agent', 'ai-chat', 'ai-image', 'smart-form', 'auth-button', 'realtime-chat', 'whiteboard', 'survey'];
        foreach ($blocks as $block) {
            $block_path = $blocks_dir . '/' . $block;
            if (!file_exists($block_path . '/block.json')) continue;
            register_block_type($block_path);
        }
    }
}
