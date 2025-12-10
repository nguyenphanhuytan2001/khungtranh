<?php
/**
 * Plugin Name: WC Variations Display
 * Description: Hiển thị các biến thể sản phẩm được chọn như sản phẩm độc lập trong danh mục WooCommerce.
 * Version: 1.0.0
 * Author: Your Name
 * Text Domain: wc-variations-display
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Define constants
define( 'WCVD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WCVD_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Include loader
require_once WCVD_PLUGIN_DIR . 'includes/class-loader.php';

// Init plugin
function wc_variations_display_init() {
    new WC_Variations_Display_Loader();
}
add_action( 'plugins_loaded', 'wc_variations_display_init' );
