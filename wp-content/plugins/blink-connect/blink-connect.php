<?php
/**
 * Plugin Name: Blink Connect
 * Description: Add AI superpowers to your WordPress site — chatbots, image generation, databases, and more via Blink SDK.
 * Version: 6.3.0
 * Author: Blink
 * Author URI: https://blink.new
 * License: GPL v2 or later
 * Text Domain: blink-connect
 */

defined('ABSPATH') || exit;

define('BLINK_CONNECT_VERSION', '7.5.0');
define('BLINK_CONNECT_PATH', plugin_dir_path(__FILE__));
define('BLINK_CONNECT_URL', plugin_dir_url(__FILE__));
define('BLINK_SDK_CDN', 'https://cdn.jsdelivr.net/npm/@blinkdotnew/sdk/+esm');

require_once BLINK_CONNECT_PATH . 'includes/class-blink-config.php';
require_once BLINK_CONNECT_PATH . 'includes/class-blink-enqueue.php';
require_once BLINK_CONNECT_PATH . 'includes/class-blink-shortcodes.php';
require_once BLINK_CONNECT_PATH . 'includes/class-blink-blocks.php';
require_once BLINK_CONNECT_PATH . 'includes/class-blink-seo.php';
require_once BLINK_CONNECT_PATH . 'includes/class-blink-db-provision.php';
require_once BLINK_CONNECT_PATH . 'admin/class-blink-models-admin.php';
require_once BLINK_CONNECT_PATH . 'admin/class-blink-agent-admin.php';
require_once BLINK_CONNECT_PATH . 'admin/class-blink-survey-admin.php';
require_once BLINK_CONNECT_PATH . 'admin/class-blink-rag-admin.php';
require_once BLINK_CONNECT_PATH . 'admin/class-blink-image-admin.php';
require_once BLINK_CONNECT_PATH . 'admin/class-blink-form-admin.php';

new Blink_Rag_Admin();
new Blink_Image_Admin();
new Blink_Form_Admin();

if (is_admin()) {
    require_once BLINK_CONNECT_PATH . 'admin/class-blink-admin.php';
    new Blink_Admin();
}

new Blink_Enqueue();
new Blink_Shortcodes();
new Blink_Blocks();
new Blink_Seo();
new Blink_Db_Provision();
// Instantiate once globally so submenu callbacks can reuse without double-registering hooks
global $blink_models_admin_instance, $blink_agent_admin_instance, $blink_survey_admin_instance;
$blink_models_admin_instance = new Blink_Models_Admin();
$blink_agent_admin_instance  = new Blink_Agent_Admin();
$blink_survey_admin_instance = new Blink_Survey_Admin();
