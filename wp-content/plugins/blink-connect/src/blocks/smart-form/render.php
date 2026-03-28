<?php
$handle      = $attributes['handle'] ?? 'contact';
$table       = $attributes['table'] ?? '';
$fields      = $attributes['fields'] ?? '';
$submit_text = $attributes['submitText'] ?? '';

$wrapper = get_block_wrapper_attributes([
    'class'       => 'blink-form-widget',
    'data-handle' => esc_attr($handle),
    'data-table'  => esc_attr($table),
    'data-fields' => esc_attr($fields),
    'data-submit' => esc_attr($submit_text),
]);
?>
<div <?php echo $wrapper; ?>></div>
