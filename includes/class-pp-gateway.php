<?php
defined('ABSPATH') || exit;

/** Registers the WooCommerce gateway (id `palette_c2c`, the same id Palette Panel used, so old orders keep working). */
class Palette_Payment_Gateway {
    public static function init() {
        add_filter('woocommerce_payment_gateways', function ($gateways) {
            $gateways[] = 'Palette_Payment_WC_Gateway';
            return $gateways;
        });
        add_action('woocommerce_cart_calculate_fees', [__CLASS__, 'cart_random_fee']);
    }

    /** Classic checkout: show the unique-amount fee as soon as this gateway is selected. */
    public static function cart_random_fee($cart) {
        if (is_admin() && !defined('DOING_AJAX')) return;
        if (!Palette_Payment_Settings::get('enable_c2c_random_cents')) return;
        if (!function_exists('WC') || !WC()->session || WC()->session->get('chosen_payment_method') !== 'palette_c2c') return;
        $digits = (int) Palette_Payment_Settings::get('c2c_random_digits', 2);
        [$min, $max] = $digits === 1 ? [1, 9] : ($digits === 3 ? [101, 999] : [11, 99]);
        $fee = (int) WC()->session->get('c2c_random_modifier_fee');
        if (!$fee) {
            $fee = wp_rand($min, $max);
            WC()->session->set('c2c_random_modifier_fee', $fee);
        }
        $cart->add_fee(Palette_Payment_Engine::random_fee_title(), $fee, false);
    }
}

if (class_exists('WC_Payment_Gateway') && !class_exists('Palette_Payment_WC_Gateway')) {
    class Palette_Payment_WC_Gateway extends WC_Payment_Gateway {
        public function __construct() {
            $this->id                 = 'palette_c2c';
            $this->icon               = '';
            $this->has_fields         = true;
            $this->method_title       = 'Palette Payment - کارت به کارت';
            $this->method_description = 'تنظیمات این درگاه در منوی ووکامرس ← «Palette Payment» است.';
            $this->supports           = ['products'];
            $this->title              = Palette_Payment_Settings::get('c2c_title') ?: 'کارت به کارت';
            $this->description        = Palette_Payment_Settings::get('c2c_desc');
            $this->enabled            = Palette_Payment_Settings::get('enable_c2c') ? 'yes' : 'no';
        }

        public function init_form_fields() { $this->form_fields = []; }

        public function admin_options() {
            echo '<h2>Palette Payment - کارت به کارت</h2><p>تنظیمات در صفحهٔ اختصاصی است: ';
            echo '<a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=palette-payment')) . '">باز کردن تنظیمات Palette Payment</a></p>';
        }

        public function is_available() {
            if (Palette_Payment_Settings::get('enable_c2c') !== 1 && Palette_Payment_Settings::get('enable_c2c') !== '1') return false;
            if (!Palette_Payment_Settings::card_ok()) return false;      // never offer a payment that points at a placeholder card
            if (!palette_payment_allowed('c2c')) return false;
            return parent::is_available();
        }

        public function payment_fields() {
            if ($this->description) {
                echo wp_kses_post(wpautop(wptexturize($this->description)));
            }
            echo Palette_Payment_Receipt::card_box_html();      // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside
            echo '<p style="font-size:12px;color:#64748b;margin-top:8px;line-height:1.6">پس از ثبت سفارش، در صفحهٔ بعد فیش یا کد پیگیری واریز را ثبت کنید.</p>';
        }

        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            if (!$order) {
                wc_add_notice('سفارش پیدا نشد.', 'error');
                return ['result' => 'failure'];
            }
            Palette_Payment_Engine::ensure_unique_total($order);
            if (function_exists('WC') && WC()->session) {
                WC()->session->set('c2c_random_modifier_fee', null);
            }
            if (!$order->has_status('on-hold') && function_exists('wc_reduce_stock_levels')) {
                wc_reduce_stock_levels($order_id);
            }
            $order->update_status('on-hold', 'در انتظار واریز کارت‌به‌کارت و ثبت فیش توسط مشتری.');
            if (function_exists('WC') && WC()->cart) {
                WC()->cart->empty_cart();
            }
            Palette_Payment_Engine::reconcile_order(wc_get_order($order_id));    // the deposit SMS may already be here
            return ['result' => 'success', 'redirect' => $this->get_return_url(wc_get_order($order_id))];
        }
    }
}
