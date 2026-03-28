<?php
$handle      = $attributes['handle'] ?? 'default';
$placeholder = $attributes['placeholder'] ?? '';

$wrapper = get_block_wrapper_attributes([
    'class'            => 'blink-image-gen-widget',
    'data-handle'      => esc_attr($handle),
    'data-placeholder' => esc_attr($placeholder),
]);
?>
<div <?php echo $wrapper; ?>></div>
