<?php
defined('ABSPATH') || exit;

/** WooCommerce Cart & Checkout Blocks support (no build step: plain JS against the blocks registry). */
class Palette_Payment_Blocks {
    public static function init() {
        add_action('woocommerce_blocks_loaded', [__CLASS__, 'register']);
    }

    public static function register() {
        if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) return;
        require_once __DIR__ . '/class-pp-blocks-method.php';
        add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
            $registry->register(new Palette_Payment_Blocks_Method());
        });
    }
}
