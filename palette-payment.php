<?php
/**
 * Plugin Name:       Palette Payment - پالت پیمنت | درگاه کارت‌به‌کارت هوشمند
 * Plugin URI:        https://palette.agency/
 * Description:       درگاه کارت‌به‌کارت ووکامرس با تأیید خودکار از پیامک بانک (اپ Palette SMS Relay)، ثبت فیش، مبلغ یکتا و چک‌اوت بلاکی.
 * Version:           1.0.0
 * Author:            آژانس دیجیتال پالت
 * Author URI:        https://palette.agency/
 * License:           GPLv2 or later
 * Text Domain:       palette-payment
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 7.0
 */

defined('ABSPATH') || exit;

define('PALETTE_PAYMENT_FILE', __FILE__);
define('PALETTE_PAYMENT_DIR', plugin_dir_path(__FILE__));
define('PALETTE_PAYMENT_URL', plugin_dir_url(__FILE__));
const PALETTE_PAYMENT_PLUGIN_VERSION = '1.0.0';
const PALETTE_PAYMENT_MIN_PANEL      = '2.10.1';   // older Palette Panel has the unsafe built-in module and no hand-over guard


add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', PALETTE_PAYMENT_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', PALETTE_PAYMENT_FILE, true);
    }
});

register_activation_hook(__FILE__, function () {
    require_once __DIR__ . '/includes/class-pp-engine.php';
    require_once __DIR__ . '/includes/class-pp-settings.php';
    Palette_Payment_Settings::install();
});

/** Load once every plugin is known, so we can see which Palette Panel is installed. */
add_action('plugins_loaded', 'palette_payment_boot', 5);

function palette_payment_boot() {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', function () {
            echo '<div class="notice notice-error"><p>Palette Payment برای کار کردن به ووکامرس نیاز دارد.</p></div>';
        });
        return;
    }
    if (defined('PALETTE_PANEL_VERSION') && version_compare(PALETTE_PANEL_VERSION, PALETTE_PAYMENT_MIN_PANEL, '<')) {
        add_action('admin_notices', function () {
            printf('<div class="notice notice-error"><p><strong>Palette Payment غیرفعال ماند:</strong> نسخهٔ پالت پنل (%s) قدیمی است و خودش درگاه کارت‌به‌کارت را ثبت می‌کند. ابتدا پالت پنل را به %s یا بالاتر به‌روزرسانی کنید.</p></div>', esc_html(PALETTE_PANEL_VERSION), esc_html(PALETTE_PAYMENT_MIN_PANEL));
        });
        return;
    }

    define('PALETTE_PAYMENT_VERSION', PALETTE_PAYMENT_PLUGIN_VERSION);   // Palette Panel steps aside when it sees this

    foreach (['engine', 'log', 'settings', 'qrcode', 'gateway', 'blocks', 'rest', 'receipt', 'admin'] as $part) {
        require_once PALETTE_PAYMENT_DIR . 'includes/class-pp-' . $part . '.php';
    }
    Palette_Payment_Settings::maybe_upgrade();
    Palette_Payment_Log::init();
    Palette_Payment_Gateway::init();
    Palette_Payment_Blocks::init();
    Palette_Payment_REST::init();
    Palette_Payment_Receipt::init();
    Palette_Payment_Admin::init();
}

/** Is the license allowing this part? (always yes when the license client is not bundled, e.g. in tests) */
function palette_payment_allowed($feature) {
    if (!function_exists('palette_client')) return true;
    $license = palette_client('palette-payment');
    return $license ? (bool) $license->feature($feature) : true;
}
