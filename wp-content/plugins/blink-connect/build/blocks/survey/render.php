<?php
$survey_id   = $attributes['surveyId']    ?? '';
$mode        = $attributes['displayMode'] ?? 'embed';
$button_text = $attributes['buttonText']  ?? 'Take Survey';

if (!$survey_id || !Blink_Config::is_configured()) return;

// Enqueue survey assets
wp_enqueue_style('blink-survey',  BLINK_CONNECT_URL . 'assets/css/blink-survey.css',  ['blink-widgets'], BLINK_CONNECT_VERSION);
wp_enqueue_script('blink-survey', BLINK_CONNECT_URL . 'assets/js/blink-survey.mjs', ['blink-bootstrap'], BLINK_CONNECT_VERSION, ['in_footer' => true]);

$wrapper = get_block_wrapper_attributes(['class' => 'blink-survey-block']);
?>
<div <?php echo $wrapper; ?>>
  <div class="blink-survey-widget <?php echo $mode === 'popup' ? 'sv-embed' : 'sv-embed'; ?>"
       data-survey-id="<?php echo esc_attr($survey_id); ?>"
       data-mode="<?php echo esc_attr($mode); ?>"
       data-button-text="<?php echo esc_attr($button_text); ?>">
  </div>
</div>
