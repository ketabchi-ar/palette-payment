<?php
defined('ABSPATH') || exit;

/** Customer side: card details box, receipt form on the thank-you page, and the receipt AJAX endpoint. */
class Palette_Payment_Receipt {
    const NONCE = 'palette_payment_receipt';

    public static function init() {
        add_action('woocommerce_thankyou_palette_c2c', [__CLASS__, 'render_thankyou'], 10, 1);
        add_action('woocommerce_view_order', [__CLASS__, 'render_view_order'], 5, 1);
        add_action('wp_ajax_palette_payment_receipt', [__CLASS__, 'ajax_submit']);
        add_action('wp_ajax_nopriv_palette_payment_receipt', [__CLASS__, 'ajax_submit']);
    }

    /** The shop's card details. Everything is escaped here. */
    public static function card_box_html($amount = null) {
        $s      = Palette_Payment_Settings::all();
        $card   = trim(chunk_split(Palette_Payment_Settings::card_digits(), 4, ' '));
        $holder = $s['c2c_card_holder'];
        $bank   = $s['c2c_bank_name'];
        $sheba  = $s['c2c_sheba_number'];
        ob_start(); ?>
        <div class="palette-c2c-box" style="background:linear-gradient(135deg,#1e293b,#334155);color:#fff;padding:20px;border-radius:18px;margin:12px 0;direction:rtl;font-family:inherit">
            <div style="display:flex;justify-content:space-between;font-size:12px;color:#cbd5e1;margin-bottom:12px">
                <span><?php echo $bank !== '' ? 'بانک ' . esc_html($bank) : ''; ?></span>
                <span><?php echo $holder !== '' ? 'به نام ' . esc_html($holder) : ''; ?></span>
            </div>
            <div dir="ltr" style="font-family:monospace;font-size:20px;font-weight:700;letter-spacing:3px;text-align:center;color:#f8fafc"><?php echo esc_html($card); ?></div>
            <?php if ($sheba !== '') : ?><div dir="ltr" style="font-family:monospace;font-size:12px;color:#94a3b8;text-align:center;margin-top:8px">IR<?php echo esc_html($sheba); ?></div><?php endif; ?>
            <?php if ($amount !== null) : ?>
                <div style="display:flex;justify-content:space-between;font-size:12px;color:#94a3b8;border-top:1px solid rgba(255,255,255,.12);margin-top:12px;padding-top:10px">
                    <span>مبلغ دقیق قابل پرداخت:</span><strong style="color:#38bdf8"><?php echo esc_html(number_format_i18n((int) $amount)); ?> تومان</strong>
                </div>
            <?php endif; ?>
        </div>
        <?php
        return ob_get_clean();
    }

    public static function render_view_order($order_id) {
        $order = wc_get_order($order_id);
        if ($order && $order->get_payment_method() === 'palette_c2c' && $order->has_status(['on-hold', 'pending', 'failed'])) {
            self::render_thankyou($order_id);
        }
    }

    public static function render_thankyou($order_id) {
        static $done = [];
        if (!empty($done[$order_id])) return;
        $done[$order_id] = true;
        $order = wc_get_order($order_id);
        if (!$order || $order->get_payment_method() !== 'palette_c2c') return;

        if ($order->is_paid()) {
            echo '<div style="background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;padding:16px;border-radius:14px;margin:16px 0">پرداخت شما تأیید شد. سپاس از خرید شما.</div>';
            return;
        }

        $amount = Palette_Payment_Engine::order_amount($order);
        $info   = Palette_Payment_Engine::receipt_info($order);
        echo '<section id="palette-c2c-receipt" style="margin:20px 0;direction:rtl">';
        echo '<h3 style="margin:0 0 8px">پرداخت کارت به کارت</h3>';
        echo self::card_box_html($amount);       // phpcs:ignore WordPress.Security.EscapeOutput
        if ($info['status'] === 'pending' && ($info['tracking_code'] !== '' || $info['receipt_url'] !== '')) {
            echo '<div style="background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;padding:14px;border-radius:14px">فیش شما ثبت شد و پس از بررسی تأیید می‌شود.'
                . ($info['tracking_code'] !== '' ? ' کد پیگیری: <strong dir="ltr">' . esc_html($info['tracking_code']) . '</strong>' : '') . '</div>';
        } elseif ($info['status'] === 'rejected') {
            echo '<div style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:14px;border-radius:14px;margin-bottom:12px">فیش قبلی تأیید نشد؛ لطفاً دوباره ثبت کنید یا با فروشگاه تماس بگیرید.</div>';
        }
        if ($info['status'] !== 'pending' || ($info['tracking_code'] === '' && $info['receipt_url'] === '')) {
            self::form($order);
        }
        echo '</section>';
    }

    private static function form($order) {
        $nonce = wp_create_nonce(self::NONCE);
        ?>
        <form id="palette-c2c-form" enctype="multipart/form-data" style="display:grid;gap:14px;max-width:520px">
            <label>۴ رقم آخر کارت واریزکننده
                <input type="text" name="sender_card" inputmode="numeric" maxlength="16" dir="ltr" style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:16px;box-sizing:border-box">
            </label>
            <label>کد پیگیری / شماره ارجاع بانکی
                <input type="text" name="tracking_code" inputmode="numeric" dir="ltr" style="width:100%;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;font-size:16px;box-sizing:border-box">
            </label>
            <label>تصویر فیش (اختیاری، تا ۵ مگابایت)
                <input type="file" name="receipt_file" accept="image/jpeg,image/png,image/webp,application/pdf">
            </label>
            <input type="hidden" name="action" value="palette_payment_receipt">
            <input type="hidden" name="order_id" value="<?php echo esc_attr($order->get_id()); ?>">
            <input type="hidden" name="order_key" value="<?php echo esc_attr($order->get_order_key()); ?>">
            <input type="hidden" name="nonce" value="<?php echo esc_attr($nonce); ?>">
            <button type="submit" class="button alt wp-element-button" id="palette-c2c-btn" style="padding:12px 18px;border-radius:8px;cursor:pointer">ثبت فیش واریز</button>
            <div id="palette-c2c-msg" role="status" style="display:none;padding:10px;border-radius:10px"></div>
        </form>
        <script>
        (function(){
            var f=document.getElementById('palette-c2c-form'); if(!f) return;
            f.addEventListener('submit',function(e){
                e.preventDefault();
                var b=document.getElementById('palette-c2c-btn'), m=document.getElementById('palette-c2c-msg');
                b.disabled=true;
                fetch(<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>,{method:'POST',body:new FormData(f),credentials:'same-origin'})
                  .then(function(r){return r.json();})
                  .then(function(d){
                      m.style.display='block'; b.disabled=false;
                      m.style.background=d.success?'#ecfdf5':'#fef2f2'; m.style.color=d.success?'#065f46':'#991b1b';
                      m.textContent=(d.data&&d.data.message)||(d.success?'ثبت شد.':'خطا در ثبت فیش');
                      if(d.success) setTimeout(function(){location.reload();},1500);
                  })
                  .catch(function(){ b.disabled=false; m.style.display='block'; m.style.background='#fef2f2'; m.style.color='#991b1b'; m.textContent='خطای ارتباط با سرور'; });
            });
        })();
        </script>
        <?php
    }

    public static function ajax_submit() {
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['nonce'] ?? '')), self::NONCE)) {
            wp_send_json_error(['message' => 'نشست منقضی شده است؛ صفحه را دوباره باز کنید.'], 403);
        }
        $order = wc_get_order(absint($_POST['order_id'] ?? 0));
        if (!$order || $order->get_payment_method() !== 'palette_c2c') {
            wp_send_json_error(['message' => 'سفارش معتبر یافت نشد.']);
        }
        // Owner, shop staff, or whoever holds the order key (guest checkout).
        $key_ok = !empty($_POST['order_key']) && hash_equals((string) $order->get_order_key(), sanitize_text_field(wp_unslash($_POST['order_key'])));
        $staff  = current_user_can('manage_woocommerce');
        $owner  = (int) $order->get_customer_id();
        if (!$staff && !$key_ok && !($owner && $owner === get_current_user_id())) {
            wp_send_json_error(['message' => 'این سفارش متعلق به شما نیست.'], 403);
        }
        if ($order->is_paid() || !$order->has_status(['pending', 'on-hold', 'failed'])) {
            wp_send_json_error(['message' => 'این سفارش دیگر در انتظار پرداخت نیست.']);
        }
        $file = !empty($_FILES['receipt_file']) ? $_FILES['receipt_file'] : null;
        $res  = Palette_Payment_Engine::submit_receipt($order, wp_unslash($_POST['sender_card'] ?? ''), wp_unslash($_POST['tracking_code'] ?? ''), $file, get_current_user_id() ?: $owner);
        if (is_wp_error($res)) {
            wp_send_json_error(['message' => $res->get_error_message()]);
        }
        wp_send_json_success(['message' => 'فیش شما ثبت شد و پس از بررسی تأیید می‌شود.']);
    }
}
