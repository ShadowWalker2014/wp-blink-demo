<?php
$channel     = $attributes['channel']     ?? 'public';
$title       = $attributes['title']       ?? 'Live Chat';
$placeholder = $attributes['placeholder'] ?? 'Say something...';
$presence    = isset($attributes['presence']) ? ($attributes['presence'] ? 'true' : 'false') : 'true';

$wrapper = get_block_wrapper_attributes([
    'class'            => 'blink-realtime-widget',
    'data-channel'     => esc_attr($channel),
    'data-title'       => esc_attr($title),
    'data-placeholder' => esc_attr($placeholder),
    'data-presence'    => esc_attr($presence),
]);
?>
<div <?php echo $wrapper; ?>></div>
