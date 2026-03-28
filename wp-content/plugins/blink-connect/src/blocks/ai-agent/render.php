<?php
if (!Blink_Config::is_configured()) return;

$wrapper = get_block_wrapper_attributes(['class' => 'blink-agent-block']);
?>
<div <?php echo $wrapper; ?>>
  <div class="blink-agent-app"></div>
</div>
<?php
// Enqueue agent assets
wp_enqueue_style('blink-agent', BLINK_CONNECT_URL . 'assets/css/blink-agent.css', ['blink-widgets'], BLINK_CONNECT_VERSION);
$tag = wp_enqueue_script('blink-agent', BLINK_CONNECT_URL . 'assets/js/blink-agent.mjs', ['blink-bootstrap'], BLINK_CONNECT_VERSION, ['in_footer' => true]);
