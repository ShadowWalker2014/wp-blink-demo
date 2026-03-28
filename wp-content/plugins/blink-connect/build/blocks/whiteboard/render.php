<?php
$channel = $attributes['channel'] ?? 'whiteboard';
$title   = $attributes['title']   ?? 'Collaborative Whiteboard';

$wrapper = get_block_wrapper_attributes([
    'class'        => 'blink-whiteboard-widget',
    'data-channel' => esc_attr($channel),
    'data-title'   => esc_attr($title),
]);
?>
<div <?php echo $wrapper; ?>></div>
