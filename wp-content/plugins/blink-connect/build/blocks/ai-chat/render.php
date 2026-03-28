<?php
// Fall back to 'default' collection if none set (matches the KB default collection name)
$collection    = !empty($attributes['collection']) ? $attributes['collection'] : 'default';
$title         = $attributes['title'] ?? 'Ask AI';
$placeholder   = $attributes['placeholder'] ?? 'Ask me anything...';
$position      = $attributes['position'] ?? 'inline';
$system_prompt = $attributes['systemPrompt'] ?? '';
// Block-level model override — empty string means use collection/global default
$model         = $attributes['model'] ?? '';

$wrapper = get_block_wrapper_attributes([
    'class'             => 'blink-chat-widget',
    'data-collection'   => esc_attr($collection),
    'data-title'        => esc_attr($title),
    'data-placeholder'  => esc_attr($placeholder),
    'data-position'     => esc_attr($position),
    'data-system-prompt'=> esc_attr($system_prompt),
    'data-model'        => esc_attr($model),
]);
?>
<div <?php echo $wrapper; ?>></div>
