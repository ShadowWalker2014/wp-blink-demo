<?php
$label   = $attributes['label'] ?? 'Sign in with Blink';
$variant = $attributes['variant'] ?? 'button';

$wrapper = get_block_wrapper_attributes([
    'class'        => 'blink-auth-widget',
    'data-label'   => esc_attr($label),
    'data-variant' => esc_attr($variant),
]);
?>
<div <?php echo $wrapper; ?>></div>
