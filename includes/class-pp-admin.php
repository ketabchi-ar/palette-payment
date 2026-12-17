<?php
defined('ABSPATH') || exit;

/** Admin screens (WooCommerce → Palette Payment) and the order meta box. Server-rendered forms, no JS needed. */
class Palette_Payment_Admin {
    const CAP  = 'manage_woocommerce';
    const PAGE = 'palette-payment';

    public static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_filter('plugin_action_links_' . plugin_basename(PALETTE_PAYMENT_FILE), [__CLASS__, 'action_links']);
        foreach (['save', 'review', 'assign', 'dismiss', 'regen', 'pattern_add', 'pattern_del', 'clear_log'] as $a) {
            add_action('admin_post_palette_payment_' . $a, [__CLASS__, 'handle_' . $a]);
        }
        add_action('add_meta_boxes', [__CLASS__, 'meta_boxes']);
        add_action('admin_notices', [__CLASS__, 'notices']);
    }

    public static function menu() {
        add_submenu_page('woocommerce', 'Palette Payment', 'Palette Payment', self::CAP, self::PAGE, [__CLASS__, 'render']);
    }

    public static function action_links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=' . self::PAGE)) . '">تنظیمات</a>');
        return $links;
    }

    private static function url($tab = 'settings', array $extra = []) {
        return add_query_arg(array_merge(['page' => self::PAGE, 'tab' => $tab], $extra), admin_url('admin.php'));
    }

    private static function guard($action) {
        if (!current_user_can(self::CAP)) wp_die('دسترسی کافی ندارید.', '', ['response' => 403]);
        check_admin_referer('palette_payment_' . $action);
    }

    private static function back($tab, $msg = '', $type = 'ok') {
        wp_safe_redirect(self::url($tab, $msg !== '' ? ['pp_msg' => rawurlencode($msg), 'pp_t' => $type] : []));
        exit;
    }

    public static function notices() {
        if (empty($_GET['pp_msg']) || (($_GET['page'] ?? '') !== self::PAGE && ($_GET['action'] ?? '') !== 'edit')) return;
        $ok = ($_GET['pp_t'] ?? 'ok') === 'ok';
        printf('<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $ok ? 'success' : 'error', esc_html(rawurldecode(sanitize_text_field(wp_unslash($_GET['pp_msg'])))));
    }

    /* ---------------------------------------------------------------- actions */

    public static function handle_save() {
        self::guard('save');
        $in = wp_unslash($_POST['pp'] ?? []);
        update_option(Palette_Payment_Settings::KEY, Palette_Payment_Settings::sanitize(is_array($in) ? $in : []));
        self::back('settings', 'تنظیمات ذخیره شد.');
    }

    public static function handle_regen() {
        self::guard('regen');
        Palette_Payment_Settings::regenerate_secret();
        self::back('app', 'کلید جدید ساخته شد؛ اپ را دوباره متصل کنید (QR را اسکن کنید).');
    }

    public static function handle_review() {
        self::guard('review');
        $order = wc_get_order(absint($_REQUEST['order_id'] ?? 0));        // POST from the receipts tab, GET link from the order screen
        $decision = sanitize_key($_REQUEST['decision'] ?? '');
        $back = sanitize_key($_REQUEST['back'] ?? 'receipts');
        if (!$order) self::back($back, 'سفارش پیدا نشد.', 'err');
        $res = Palette_Payment_Engine::admin_review($order, $decision);
        if (is_wp_error($res)) self::back($back, $res->get_error_message(), 'err');
        if ($back === 'order') {
            wp_safe_redirect($order->get_edit_order_url());
            exit;
        }
        self::back($back, $decision === 'approve' ? 'فیش تأیید و سفارش پرداخت‌شده ثبت شد.' : 'فیش رد شد.');
    }

    public static function handle_assign() {
        self::guard('assign');
        $order = wc_get_order(absint($_POST['order_id'] ?? 0));
        if (!$order) self::back('deposits', 'سفارش پیدا نشد.', 'err');
        $res = Palette_Payment_Engine::assign_deposit(absint($_POST['sms_id'] ?? 0), $order);
        if (is_wp_error($res)) self::back('deposits', $res->get_error_message(), 'err');
        self::back('deposits', 'واریز به سفارش تخصیص و سفارش پرداخت‌شده ثبت شد.');
    }

    public static function handle_dismiss() {
        self::guard('dismiss');
        Palette_Payment_Engine::dismiss_deposit(absint($_POST['sms_id'] ?? 0));
        self::back('deposits', 'واریز نادیده گرفته شد.');
    }

    public static function handle_pattern_add() {
        self::guard('pattern_add');
        $bank  = sanitize_text_field(wp_unslash($_POST['bank_name'] ?? ''));
        $regex = trim((string) wp_unslash($_POST['regex'] ?? ''));
        $unit  = ($_POST['unit'] ?? 'rial') === 'toman' ? 'toman' : 'rial';
        $sample = sanitize_textarea_field(wp_unslash($_POST['sample'] ?? ''));
        if ($bank === '' || $regex === '' || $sample === '') self::back('patterns', 'نام بانک، الگو و نمونهٔ پیامک را وارد کنید.', 'err');
        $ok = @preg_match($regex, Palette_Payment_Engine::clean_text($sample), $m);
        if ($ok !== 1 || empty($m[1])) self::back('patterns', 'الگو روی نمونهٔ پیامک مبلغ را پیدا نکرد (گروه اول باید مبلغ باشد).', 'err');
        $list = get_option('palette_custom_bank_patterns', []);
        $list = is_array($list) ? $list : [];
        $list[] = ['id' => 'pattern_' . time() . '_' . wp_rand(100, 999), 'bank_name' => $bank, 'unit' => $unit, 'regex' => $regex, 'sample_sms' => $sample, 'created_at' => current_time('mysql')];
        update_option('palette_custom_bank_patterns', $list, 'no');
        self::back('patterns', 'الگو ذخیره شد.');
    }

    public static function handle_pattern_del() {
        self::guard('pattern_del');
        $id = sanitize_text_field(wp_unslash($_POST['id'] ?? ''));
        $list = get_option('palette_custom_bank_patterns', []);
        $list = is_array($list) ? array_values(array_filter($list, function ($p) use ($id) { return ($p['id'] ?? '') !== $id; })) : [];
        update_option('palette_custom_bank_patterns', $list, 'no');
        self::back('patterns', 'الگو حذف شد.');
    }

    public static function handle_clear_log() {
        self::guard('clear_log');
        Palette_Payment_Log::clear();
        self::back('events', 'رویدادها پاک شد.');
    }

    /* ---------------------------------------------------------------- helpers */

    private static function form_open($action, array $hidden = []) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline">';
        echo '<input type="hidden" name="action" value="palette_payment_' . esc_attr($action) . '">';
        wp_nonce_field('palette_payment_' . $action);
        foreach ($hidden as $k => $v) echo '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">';
    }

    private static function status_label($s) {
        $map = ['unmatched' => 'منتظر سفارش', 'ambiguous' => 'چند سفارش هم‌مبلغ', 'review' => 'منتظر تأیید دستی', 'matched' => 'تأیید شد', 'dismissed' => 'نادیده گرفته شد',
                'pending' => 'در انتظار بررسی', 'approved' => 'تأیید شده', 'rejected' => 'رد شده'];
        return $map[$s] ?? $s;
    }

    /* ---------------------------------------------------------------- page */

    public static function render() {
        if (!current_user_can(self::CAP)) return;
        $tab  = sanitize_key($_GET['tab'] ?? 'settings');
        $tabs = ['settings' => 'تنظیمات', 'app' => 'اتصال اپ', 'receipts' => 'فیش‌ها', 'deposits' => 'واریزهای پیامکی', 'patterns' => 'الگوهای بانک', 'events' => 'رویدادها'];
        if (!isset($tabs[$tab])) $tab = 'settings';
        echo '<div class="wrap" dir="rtl"><h1>Palette Payment <small style="font-size:12px;color:#64748b">نسخه ' . esc_html(PALETTE_PAYMENT_PLUGIN_VERSION) . '</small></h1>';
        if (defined('PALETTE_PANEL_VERSION')) {
            echo '<div class="notice notice-info inline"><p>پالت پنل هم نصب است؛ کارت‌به‌کارت فقط از همین افزونه مدیریت می‌شود و بخش مشابه پالت پنل غیرفعال است.</p></div>';
        }
        echo '<nav class="nav-tab-wrapper">';
        foreach ($tabs as $k => $label) {
            printf('<a class="nav-tab %s" href="%s">%s</a>', $k === $tab ? 'nav-tab-active' : '', esc_url(self::url($k)), esc_html($label));
        }
        echo '</nav><div style="margin-top:16px">';
        call_user_func([__CLASS__, 'tab_' . $tab]);
        echo '</div></div>';
    }

    private static function tab_settings() {
        $s = Palette_Payment_Settings::all();
        if (!Palette_Payment_Settings::card_ok()) {
            echo '<div class="notice notice-warning inline"><p>تا وقتی شمارهٔ کارت ۱۶ رقمی معتبر وارد نشود، درگاه در صفحهٔ پرداخت نمایش داده نمی‌شود.</p></div>';
        }
        self::form_open('save');
        echo '<table class="form-table" role="presentation">';
        $row = function ($label, $html, $help = '') { echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . $html . ($help ? '<p class="description">' . esc_html($help) . '</p>' : '') . '</td></tr>'; };
        $in = function ($name, $val, $attrs = '') { return '<input class="regular-text" name="pp[' . esc_attr($name) . ']" value="' . esc_attr($val) . '" ' . $attrs . '>'; };
        $row('فعال‌سازی', '<label><input type="checkbox" name="pp[enable_c2c]" value="1" ' . checked((int) $s['enable_c2c'], 1, false) . '> درگاه کارت‌به‌کارت در صفحهٔ پرداخت نمایش داده شود</label>');
        $row('عنوان درگاه', $in('c2c_title', $s['c2c_title']));
        $row('توضیح برای مشتری', '<textarea class="large-text" rows="3" name="pp[c2c_desc]">' . esc_textarea($s['c2c_desc']) . '</textarea>');
        $row('شمارهٔ کارت', $in('c2c_card_number', $s['c2c_card_number'], 'dir="ltr" maxlength="19" inputmode="numeric"'), 'همان کارتی که پیامک واریز به گوشی متصل به اپ می‌رسد.');
        $row('نام صاحب کارت', $in('c2c_card_holder', $s['c2c_card_holder']));
        $row('نام بانک', $in('c2c_bank_name', $s['c2c_bank_name']));
        $row('شماره شبا (بدون IR)', $in('c2c_sheba_number', $s['c2c_sheba_number'], 'dir="ltr"'));
        $row('مبلغ یکتا برای هر سفارش', '<label><input type="checkbox" name="pp[enable_c2c_random_cents]" value="1" ' . checked((int) $s['enable_c2c_random_cents'], 1, false) . '> چند تومان تصادفی (یکتا بین سفارش‌های باز) به مبلغ اضافه شود</label>'
            . '<br><select name="pp[c2c_random_digits]">' . implode('', array_map(function ($d, $t) use ($s) { return '<option value="' . $d . '" ' . selected((int) $s['c2c_random_digits'], $d, false) . '>' . esc_html($t) . '</option>'; }, [1, 2, 3], ['۱ تا ۹ تومان', '۱۱ تا ۹۹ تومان (پیشنهادی)', '۱۰۱ تا ۹۹۹ تومان'])) . '</select> '
            . $in('c2c_random_fee_title', $s['c2c_random_fee_title']),
            'وقتی چند سفارش هم‌مبلغ باشند، واریز با قطعیت به یکی از آن‌ها نسبت داده نمی‌شود؛ مبلغ یکتا این مشکل را از ریشه حل می‌کند.');
        $row('تأیید خودکار', '<select name="pp[c2c_auto_approve]"><option value="1" ' . selected((int) $s['c2c_auto_approve'], 1, false) . '>روشن: فقط وقتی دقیقاً یک سفارش هم‌مبلغ باشد</option><option value="0" ' . selected((int) $s['c2c_auto_approve'], 0, false) . '>خاموش: همه با تأیید دستی مدیر</option></select>');
        $row('بازهٔ تطبیق (ساعت)', '<input type="number" min="1" max="720" name="pp[c2c_match_window_hours]" value="' . esc_attr($s['c2c_match_window_hours']) . '">', 'واریز فقط به سفارش‌هایی که در این بازه ثبت شده‌اند نسبت داده می‌شود.');
        $row('فرستنده‌های مجاز پیامک', $in('c2c_allowed_senders', $s['c2c_allowed_senders']), 'اختیاری، با کاما جدا کنید (مثلاً: بلو, ملت, 3000). خالی یعنی همه؛ اعلان پیام‌رسان‌ها (تلگرام، واتساپ، ایتا، بله ...) در هر حال رد می‌شود.');
        echo '</table><p><button class="button button-primary">ذخیره</button></p></form>';
    }

    private static function tab_app() {
        $p = Palette_Payment_REST::pairing_payload();
        $json = wp_json_encode($p, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $deep = 'palette://connect?' . http_build_query(['site_name' => $p['site_name'], 'site_url' => $p['site_url'], 'webhook_url' => $p['webhook_url'], 'pending_orders_url' => $p['pending_orders_url'], 'secret' => $p['secret']]);
        $qr = Palette_Payment_QR::get_data_uri(Palette_Payment_REST::qr_payload(), 5, 2);
        echo '<p>اپلیکیشن <strong>Palette SMS Relay</strong> را روی گوشی‌ای نصب کنید که پیامک بانک را دریافت می‌کند، سپس QR زیر را با دوربین اپ اسکن کنید.</p>';
        echo '<p><a class="button" target="_blank" rel="noopener" href="https://github.com/ketabchi-ar/palette-sms-relay/releases/latest">دریافت آخرین نسخهٔ اپ (APK)</a></p>';
        if ($qr) echo '<p><img alt="QR" src="' . esc_attr($qr) . '" style="width:220px;height:220px;background:#fff;padding:8px;border:1px solid #ddd"></p>';
        echo '<p><a class="button button-primary" href="' . esc_url($deep, ['palette']) . '">اتصال مستقیم (روی خود گوشی)</a></p>';
        echo '<table class="form-table"><tr><th>Webhook</th><td><code dir="ltr">' . esc_html($p['webhook_url']) . '</code></td></tr>';
        echo '<tr><th>Orders</th><td><code dir="ltr">' . esc_html($p['pending_orders_url']) . '</code></td></tr>';
        echo '<tr><th>کلید اتصال</th><td><code dir="ltr">' . esc_html($p['secret']) . '</code></td></tr></table>';
        echo '<p><button type="button" class="button" onclick="navigator.clipboard.writeText(this.dataset.v);this.textContent=\'کپی شد\'" data-v="' . esc_attr($json) . '">کپی تنظیمات (برای دکمهٔ «جایگذاری» در اپ)</button></p>';
        echo '<p class="description">کلید را با کسی به اشتراک نگذارید؛ هر که آن را داشته باشد می‌تواند پیامک جعلی بفرستد. با «کلید جدید» همهٔ گوشی‌های متصل قطع می‌شوند و باید دوباره اسکن کنند.</p>';
        self::form_open('regen');
        echo '<button class="button" onclick="return confirm(\'همهٔ گوشی‌های متصل قطع می‌شوند. ادامه؟\')">ساخت کلید جدید</button></form>';
    }

    private static function tab_receipts() {
        $orders = wc_get_orders(['status' => ['on-hold', 'pending', 'failed'], 'payment_method' => Palette_Payment_Engine::GATEWAY_IDS, 'limit' => 100, 'orderby' => 'date', 'order' => 'DESC']);
        if (!$orders) { echo '<p>سفارش در انتظار پرداخت کارت‌به‌کارت وجود ندارد.</p>'; return; }
        echo '<table class="widefat striped"><thead><tr><th>سفارش</th><th>مبلغ (تومان)</th><th>کارت پرداخت‌کننده</th><th>کد پیگیری</th><th>فیش</th><th>وضعیت</th><th></th></tr></thead><tbody>';
        foreach ($orders as $o) {
            $i = Palette_Payment_Engine::receipt_info($o);
            echo '<tr><td><a href="' . esc_url($o->get_edit_order_url()) . '">#' . esc_html($o->get_order_number()) . '</a><br><small>' . esc_html(wc_format_datetime($o->get_date_created())) . '</small></td>';
            echo '<td>' . esc_html(number_format_i18n(Palette_Payment_Engine::order_amount($o))) . '</td>';
            echo '<td dir="ltr">' . esc_html($i['sender_card'] ?: '-') . '</td><td dir="ltr">' . esc_html($i['tracking_code'] ?: '-') . '</td>';
            echo '<td>' . ($i['receipt_url'] ? '<a target="_blank" rel="noopener" href="' . esc_url($i['receipt_url']) . '">مشاهده</a>' : '-') . '</td>';
            echo '<td>' . esc_html(self::status_label($i['status'])) . '</td><td>';
            foreach (['approve' => 'تأیید', 'reject' => 'رد'] as $d => $label) {
                self::form_open('review', ['order_id' => $o->get_id(), 'decision' => $d, 'back' => 'receipts']);
                echo '<button class="button ' . ($d === 'approve' ? 'button-primary' : '') . '">' . esc_html($label) . '</button></form> ';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function tab_deposits() {
        $rows = Palette_Payment_Engine::recent_deposits(100);
        echo '<p class="description">پیامک‌های واریزی که اپ فرستاده است. واریزی که سفارشی برایش پیدا نشده نگه داشته می‌شود و با ثبت سفارش / فیش خودکار تطبیق می‌خورد؛ موارد مبهم را اینجا خودتان تخصیص دهید.</p>';
        if (!$rows) { echo '<p>هنوز واریزی دریافت نشده است.</p>'; return; }
        echo '<table class="widefat striped"><thead><tr><th>زمان (UTC)</th><th>بانک / فرستنده</th><th>مبلغ (تومان)</th><th>کد پیگیری</th><th>وضعیت</th><th>سفارش</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td>' . esc_html($r->created_at) . '</td><td>' . esc_html($r->bank) . '<br><small>' . esc_html($r->sender) . '</small></td>';
            echo '<td>' . esc_html(number_format_i18n((int) $r->amount)) . '</td><td dir="ltr">' . esc_html($r->tracking_code ?: '-') . '</td>';
            echo '<td>' . esc_html(self::status_label($r->status)) . '</td><td>' . ($r->order_id ? '#' . esc_html($r->order_id) : '-') . '</td><td>';
            if (in_array($r->status, ['unmatched', 'ambiguous', 'review'], true)) {
                self::form_open('assign', ['sms_id' => $r->id]);
                echo '<input type="number" name="order_id" placeholder="شمارهٔ سفارش" style="width:110px" required> <button class="button button-primary">تخصیص</button></form> ';
                self::form_open('dismiss', ['sms_id' => $r->id]);
                echo '<button class="button">نادیده</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }

    private static function tab_patterns() {
        $list = get_option('palette_custom_bank_patterns', []);
        $list = is_array($list) ? $list : [];
        echo '<p class="description">اگر پیامک بانک شما شناسایی نمی‌شود، یک نمونه و الگوی regex بدهید (گروه اول = مبلغ، گروه دوم اختیاری = کد پیگیری). الگو پیش از ذخیره روی نمونه آزموده می‌شود.</p>';
        self::form_open('pattern_add');
        echo '<p><input class="regular-text" name="bank_name" placeholder="نام بانک" required> <select name="unit"><option value="rial">مبلغ به ریال</option><option value="toman">مبلغ به تومان</option></select></p>';
        echo '<p><textarea class="large-text" rows="3" name="sample" placeholder="نمونهٔ پیامک واریز" required></textarea></p>';
        echo '<p><input class="large-text" dir="ltr" name="regex" placeholder="/(\d+)\s*ریال\s*به حساب شما نشست/u" required></p><p><button class="button button-primary">آزمایش و ذخیره</button></p></form>';
        if ($list) {
            echo '<table class="widefat striped"><thead><tr><th>بانک</th><th>الگو</th><th></th></tr></thead><tbody>';
            foreach ($list as $p) {
                echo '<tr><td>' . esc_html($p['bank_name'] ?? '') . '</td><td dir="ltr"><code>' . esc_html($p['regex'] ?? '') . '</code></td><td>';
                self::form_open('pattern_del', ['id' => $p['id'] ?? '']);
                echo '<button class="button">حذف</button></form></td></tr>';
            }
            echo '</tbody></table>';
        }
    }

    private static function tab_events() {
        $log = Palette_Payment_Log::all();
        self::form_open('clear_log');
        echo '<p><button class="button">پاک کردن</button></p></form>';
        if (!$log) { echo '<p>رویدادی ثبت نشده است.</p>'; return; }
        echo '<table class="widefat striped"><tbody>';
        foreach ($log as $e) {
            echo '<tr><td style="width:150px">' . esc_html(wp_date('Y/m/d H:i:s', $e['t'])) . '</td><td style="width:80px">' . esc_html($e['l']) . '</td><td>' . esc_html($e['m']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }

    /* ---------------------------------------------------------------- order screen */

    public static function meta_boxes() {
        foreach (['shop_order', 'woocommerce_page_wc-orders'] as $screen) {
            add_meta_box('palette_payment_box', 'Palette Payment · کارت به کارت', [__CLASS__, 'meta_box'], $screen, 'side', 'high');
        }
    }

    public static function meta_box($post_or_order) {
        $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID ?? 0);
        if (!$order || $order->get_payment_method() !== 'palette_c2c') {
            echo '<p style="color:#64748b">این سفارش با کارت‌به‌کارت پرداخت نشده است.</p>';
            return;
        }
        $i = Palette_Payment_Engine::receipt_info($order);
        echo '<p><strong>مبلغ:</strong> ' . esc_html(number_format_i18n(Palette_Payment_Engine::order_amount($order))) . ' تومان</p>';
        echo '<p><strong>کارت:</strong> <span dir="ltr">' . esc_html($i['sender_card'] ?: '-') . '</span><br><strong>کد پیگیری:</strong> <span dir="ltr">' . esc_html($i['tracking_code'] ?: '-') . '</span><br><strong>وضعیت:</strong> ' . esc_html(self::status_label($i['status'])) . '</p>';
        if ($i['receipt_url']) echo '<p><a target="_blank" rel="noopener" href="' . esc_url($i['receipt_url']) . '">مشاهدهٔ تصویر فیش</a></p>';
        if (!$order->is_paid() && $order->has_status(['on-hold', 'pending', 'failed'])) {
            // Links, not forms: this box lives inside WordPress's own order form (forms cannot be nested).
            foreach (['approve' => 'تأیید پرداخت', 'reject' => 'رد فیش'] as $d => $label) {
                $url = wp_nonce_url(add_query_arg(['action' => 'palette_payment_review', 'order_id' => $order->get_id(), 'decision' => $d, 'back' => 'order'], admin_url('admin-post.php')), 'palette_payment_review');
                echo '<a class="button ' . ($d === 'approve' ? 'button-primary' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a> ';
            }
        }
    }
}
