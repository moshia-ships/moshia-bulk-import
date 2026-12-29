<?php
/**
 * Plugin Name: Moshia Bulk Import for WooCommerce
 * Description: Turn a raw pasted product list into reviewable draft products with continuous SKUs and AI descriptions.
 * Version: 1.1.2
 * Requires at least: 6.0
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * Author: Emmanuel Akinyemi
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: moshia-bulk-import
 * WC requires at least: 8.0
 * WC tested up to: 11.4
 *
 * @package Moshia
 */

declare( strict_types = 1 );

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'MOSHIA_VERSION',     '1.1.2' );
define( 'MOSHIA_PLUGIN_FILE', __FILE__ );
define( 'MOSHIA_PLUGIN_DIR',  plugin_dir_path( __FILE__ ) );
define( 'MOSHIA_PLUGIN_URL',  plugin_dir_url( __FILE__ ) );

// HPOS compatibility declaration.
add_action( 'before_woocommerce_init', static function (): void {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
} );

// Bootstrap — wait until WooCommerce is loaded before doing anything.
add_action( 'plugins_loaded', static function (): void {
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', static function (): void {
            echo '<div class="notice notice-error"><p>';
            echo esc_html__( 'Moshia requires WooCommerce to be installed and activated.', 'moshia-bulk-import' );
            echo '</p></div>';
        } );
        return;
    }

    require_once MOSHIA_PLUGIN_DIR . 'includes/class-plugin.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-parser.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-sku-generator.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-ai-provider.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-prompt-builder.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-abstract-provider.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-gemini.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-openai.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-claude.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-description-queue.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-status-column.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-admin-page.php';
    require_once MOSHIA_PLUGIN_DIR . 'includes/class-settings.php';

    $plugin = new \Moshia\Plugin();
    $plugin->init();
} );