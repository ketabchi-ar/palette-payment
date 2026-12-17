<?php
defined('ABSPATH') || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

final class Palette_Payment_Blocks_Method extends AbstractPaymentMethodType {
    protected $name = 'palette_c2c';

    public function initialize() {
        $this->settings = Palette_Payment_Settings::all();
    }

    public function is_active() {
        return Palette_Payment_Settings::get('enable_c2c') && Palette_Payment_Settings::card_ok() && palette_payment_allowed('c2c');
    }

    public function get_payment_method_script_handles() {
        wp_register_script('palette-payment-blocks', PALETTE_PAYMENT_URL . 'assets/js/blocks.js', ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'], PALETTE_PAYMENT_PLUGIN_VERSION, true);
        return ['palette-payment-blocks'];
    }

    public function get_payment_method_data() {
        $s = Palette_Payment_Settings::all();
        return [
            'title'       => $s['c2c_title'] ?: 'کارت به کارت',
            'description' => $s['c2c_desc'],
            'card'        => trim(chunk_split(Palette_Payment_Settings::card_digits(), 4, ' ')),
            'holder'      => $s['c2c_card_holder'],
            'bank'        => $s['c2c_bank_name'],
            'sheba'       => $s['c2c_sheba_number'],
            'supports'    => ['products'],
        ];
    }
}
