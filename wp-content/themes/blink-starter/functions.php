<?php

// Force dark theme on the html element
add_filter('language_attributes', function ($output) {
    return $output . ' data-theme="dark"';
});

function blink_starter_fonts() {
    wp_enqueue_style('google-fonts',
        'https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400&display=swap',
        [], null
    );
}
add_action('wp_enqueue_scripts', 'blink_starter_fonts');

function blink_starter_styles() {
    wp_enqueue_style('blink-theme', get_stylesheet_uri(), [], '6.0.' . time());
}
add_action('wp_enqueue_scripts', 'blink_starter_styles');

function blink_starter_scripts() {
    wp_enqueue_script('blink-reveal',     get_template_directory_uri() . '/assets/js/reveal.js',     [], '2.0', true);
    wp_enqueue_script('blink-flashlight', get_template_directory_uri() . '/assets/js/flashlight.js', [], '2.0', true);
    wp_enqueue_script('blink-header',     get_template_directory_uri() . '/assets/js/header.js',     [], '2.0', true);
}
add_action('wp_enqueue_scripts', 'blink_starter_scripts');

function blink_starter_favicon() {
    $icon = get_template_directory_uri() . '/assets/images/favicon.svg';
    echo '<link rel="icon" type="image/svg+xml" href="' . esc_url($icon) . '">' . "\n";
}
add_action('wp_head', 'blink_starter_favicon');

// Disable wpautop on single posts — articles use explicit HTML block structure.
// wpautop injects stray </p> tags inside <div> blocks, breaking layouts.
add_action('wp', function () {
    if (is_single()) {
        remove_filter('the_content', 'wpautop');
        remove_filter('the_content', 'wptexturize');
    }
});

// Add page-slug-{slug} to body classes so CSS can target individual pages
function blink_starter_body_slug_class( $classes ) {
    if ( is_page() ) {
        $slug = get_post_field( 'post_name', get_the_ID() );
        if ( $slug ) {
            $classes[] = 'page-slug-' . sanitize_html_class( $slug );
        }
    }
    return $classes;
}
add_filter( 'body_class', 'blink_starter_body_slug_class' );
