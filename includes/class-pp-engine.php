<?php
/**
 * Card-to-card engine: SMS parsing, safety filters and the idempotent order matcher.
 *
 * The SAME file ships in Palette Panel (as Palette_Payment_Engine) and in the standalone
 * Palette Payment plugin (as Palette_Payment_Engine, via tools/sync-engine.sh) so both
 * behave identically against the one Palette SMS Relay app and the one database table.
 *
 * Rules enforced here (each one closes a real hole of the old matcher):
 *  - only DEPOSIT messages are accepted (withdrawals / purchases are rejected);
 *  - messenger apps can never confirm a payment (package block-list + optional sender allow-list);
 *  - the amount must equal the ORDER total (never a client supplied number);
 *  - an SMS may confirm an order only when exactly ONE open card-to-card order fits it;
 *    ambiguous / early SMS are parked and reconciled later instead of guessing or being lost;
 *  - a message (or tracking code) can never be used twice;
 *  - everything runs under a lock so retries and parallel requests cannot double-confirm.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Palette_Payment_Engine {
    const OPTION_KEY    = 'palette_payment_settings';
    const SMS_TABLE     = 'palette_card_sms';
    const GATEWAY_IDS   = ['palette_c2c', 'c2c'];
    const DEDUPE_SECS   = 600;          // identical text inside 10 min = the same message delivered twice
    const TRACK_DAYS    = 30;           // a bank tracking code is never accepted twice inside 30 days

    /** Notification packages that must never confirm a payment (chat apps can be typed by anyone). */
    const BLOCKED_PACKAGES = [
        'org.telegram', 'com.whatsapp', 'ir.eitaa', 'ir.resaneh1', 'ir.nasim', 'ir.gap', 'com.igap',
        'org.thunderdog.challegram', 'com.instagram', 'com.facebook', 'com.google.android.gm',
        'com.google.android.apps.messaging.rcs', 'com.skype', 'com.viber', 'jp.naver.line', 'com.discord',
        'com.slack', 'org.signal', 'im.bale', 'ir.soroush', 'com.linkedin',
    ];

    /* ------------------------------------------------------------------ options */

    public static function opt($key, $default = '') {
        $o = get_option(self::OPTION_KEY, []);
        return (is_array($o) && isset($o[$key]) && $o[$key] !== '') ? $o[$key] : $default;
    }

    /** Automatic confirmation on/off (a host plugin may veto it, e.g. when a license part is switched off). */
    public static function auto_approve_enabled() {
        return (bool) apply_filters('palette_c2c_auto_approve', (bool) self::opt('c2c_auto_approve', 1));
    }

    public static function window_seconds() {
        $h = (int) self::opt('c2c_match_window_hours', 72);
        return max(1, min(720, $h)) * HOUR_IN_SECONDS;
    }

    /* ------------------------------------------------------------------ text helpers */

    public static function normalize_digits($s) {
        $s = (string) $s;
        $s = str_replace(['۰','۱','۲','۳','۴','۵','۶','۷','۸','۹'], ['0','1','2','3','4','5','6','7','8','9'], $s);
        return str_replace(['٠','١','٢','٣','٤','٥','٦','٧','٨','٩'], ['0','1','2','3','4','5','6','7','8','9'], $s);
    }

    public static function clean_text($sms) {
        $s = (string) $sms;
        $s = preg_replace('/[\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s);
        $s = str_replace("\xE2\x80\x8C", ' ', $s);                       // ZWNJ -> space so keywords still match
        $s = str_replace([',', '،', '٬', 'ي', 'ك'], ['', '', '', 'ی', 'ک'], $s);
        return self::normalize_digits($s);
    }

    /** True for withdrawals / purchases / fees: they must never be read as money received. */
    public static function is_withdrawal($clean) {
        $neg = '/(برداشت|خرید|کسر\s|کارمزد|پرداخت\s*(?:قبض|شد|اینترنتی|وجه|موفق)|انتقال\s*از|بدهکار|مسدود|-\s?\d{4,})/u';
        $pos = '/(واریز|نشست|دریافت|افزایش|ورود\s*وجه|بستانکار|\+\s?\d{4,})/u';
        return preg_match($neg, $clean) && !preg_match($pos, $clean);
    }

    public static function has_deposit_marker($clean) {
        return (bool) preg_match('/(واریز|نشست|دریافت|افزایش|ورود\s*وجه|بستانکار|انتقال|شارژ|\+\s?\d{4,})/u', $clean);
    }

    /** Parse a bank deposit message. Returns [bank, amount(toman), tracking_code, raw] or false. */
    public static function parse($sms) {
        $clean = self::clean_text($sms);
        if (trim($clean) === '' || self::is_withdrawal($clean)) {
            return false;
        }

        $data = ['bank' => 'بانک عضو شتاب', 'amount' => 0, 'tracking_code' => '', 'raw' => (string) $sms];

        // Custom patterns taught by the admin come first.
        $custom = get_option('palette_custom_bank_patterns', []);
        if (is_array($custom)) {
            foreach ($custom as $p) {
                if (empty($p['regex'])) continue;
                $ok = @preg_match($p['regex'], $clean, $m);
                if ($ok === 1) {
                    $raw_amount = (float) ($m[1] ?? 0);
                    $data['bank']   = !empty($p['bank_name']) ? $p['bank_name'] : 'الگوی سفارشی';
                    $data['amount'] = (($p['unit'] ?? 'rial') === 'toman') ? $raw_amount : $raw_amount / 10;
                    if (isset($m[2]) && is_numeric($m[2])) $data['tracking_code'] = $m[2];
                    if ($data['amount'] > 0) return $data;
                }
            }
        }

        if (!self::has_deposit_marker($clean)) {
            return false;
        }

        $banks = ['بلو' => 'بلوبانک (BluBank)', 'blu' => 'بلوبانک (BluBank)', 'ملت' => 'بانک ملت', 'ملی' => 'بانک ملی',
            'سامان' => 'بانک سامان', 'پاسارگاد' => 'بانک پاسارگاد', 'رسالت' => 'بانک رسالت', 'صادرات' => 'بانک صادرات',
            'تجارت' => 'بانک تجارت', 'سپه' => 'بانک سپه', 'آینده' => 'بانک آینده', 'شهر' => 'بانک شهر'];
        foreach ($banks as $needle => $name) {
            if (stripos($clean, $needle) !== false) { $data['bank'] = $name; break; }
        }

        $toman_unit = stripos($clean, 'تومان') !== false;
        $to_toman = function ($raw, $unit = null) use ($toman_unit) {
            $isToman = $unit !== null ? ($unit === 'تومان') : $toman_unit;
            return $isToman ? (float) $raw : ((float) $raw) / 10;
        };

        if (preg_match('/\+\s?(\d{4,14})/u', $clean, $m)) {
            $data['amount'] = $to_toman($m[1]);
        } elseif (preg_match('/(\d{4,14})\s*(ریال|تومان)\s*(?:از.*?به حساب شما نشست|به حساب شما نشست|واریز|انتقال|افزایش)/us', $clean, $m)) {
            $data['amount'] = $to_toman($m[1], $m[2]);
        } elseif (preg_match('/(?:مبلغ|واریز|انتقال|افزایش موجودی|افزایش|شارژ|دریافت)\s*(?:وجه|پایا|ساتنا|کارت به کارت|به حساب|به|مبلغ)?\s*[:=]?\s*(\d{4,14})\s*(ریال|تومان)?/us', $clean, $m)) {
            $data['amount'] = $to_toman($m[1], $m[2] ?? null);
        } elseif (preg_match('/(\d{4,14})\s*(?:ریال|تومان)?.*?به حساب شما نشست/us', $clean, $m)) {
            $data['amount'] = $to_toman($m[1]);
        } elseif (preg_match('/(?:واریز|انتقال).*?(\d{4,14})/us', $clean, $m)) {
            $data['amount'] = $to_toman($m[1]);
        }

        if (preg_match('/(?:پیگیری|کد|ارجاع|مرجع|رهگیری|شماره پیگیری|شماره ارجاع|کد پیگیری|کد رهگیری)\s*[:=]?\s*(\d{4,18})/us', $clean, $tm)) {
            $data['tracking_code'] = $tm[1];
        }

        return $data['amount'] > 0 ? $data : false;
    }

    /* ------------------------------------------------------------------ source policy */

    /** @return true|string  true when the message may be processed, otherwise the reason it was refused. */
    public static function source_allowed($sender, $package = '') {
        $package = strtolower(trim((string) $package));
        if ($package !== '') {
            foreach (self::BLOCKED_PACKAGES as $blocked) {
                if (strpos($package, $blocked) === 0) return 'blocked_package';
            }
        }
        $allow = trim((string) self::opt('c2c_allowed_senders', ''));
        if ($allow !== '') {
            $entries = array_filter(array_map('trim', preg_split('/[,\n،;]+/u', $allow)));
            $hay = mb_strtolower((string) $sender . ' ' . $package);
            foreach ($entries as $e) {
                if ($e !== '' && mb_strpos($hay, mb_strtolower($e)) !== false) return true;
            }
            return 'sender_not_allowed';
        }
        return true;
    }

    /* ------------------------------------------------------------------ order helpers */

    public static function is_c2c_order($order) {
        return $order && in_array($order->get_payment_method(), self::GATEWAY_IDS, true);
    }

    /** Order total in toman, whatever currency the shop uses. */
    public static function order_amount($order) {
        $total = (float) $order->get_total();
        switch ($order->get_currency()) {
            case 'IRR':  $total /= 10; break;      // rial
            case 'IRHR': $total *= 100; break;     // thousand rial
            case 'IRHT': $total *= 1000; break;    // thousand toman
        }
        return (int) round($total);
    }

    public static function mask_card($card) {
        $d = preg_replace('/\D/', '', self::normalize_digits((string) $card));
        if (strlen($d) >= 16) return substr($d, 0, 6) . '******' . substr($d, -4);
        return substr($d, 0, 16);
    }

    /** Open card-to-card orders (unpaid, inside the match window) whose total equals $amount toman. */
    public static function candidate_orders($amount) {
        if (!function_exists('wc_get_orders')) return [];
        $orders = wc_get_orders([
            'status'         => ['on-hold', 'pending'],
            'payment_method' => self::GATEWAY_IDS,
            'date_created'   => '>' . (time() - self::window_seconds()),
            'limit'          => 300,
            'orderby'        => 'date',
            'order'          => 'DESC',
        ]);
        $out = [];
        foreach ($orders as $o) {
            if (!$o->is_paid() && self::order_amount($o) === (int) round($amount)) $out[] = $o;
        }
        return $out;
    }

    /** Receipt info the customer submitted for an order (single source: order meta, legacy keys as fallback). */
    public static function receipt_info($order) {
        $card  = $order->get_meta('_c2c_payer_card') ?: $order->get_meta('_palette_c2c_sender_card');
        $track = $order->get_meta('_c2c_tracking_code') ?: $order->get_meta('_palette_c2c_tracking_code');
        $url   = $order->get_meta('_c2c_receipt_url') ?: $order->get_meta('_palette_c2c_receipt_url');
        return ['sender_card' => (string) $card, 'tracking_code' => (string) $track, 'receipt_url' => (string) $url,
                'status' => (string) ($order->get_meta('_c2c_status') ?: 'pending')];
    }

    /* ------------------------------------------------------------------ unique "random cents" amount */

    public static function random_fee_title() {
        return (string) self::opt('c2c_random_fee_title', 'تطبیق هوشمند بانکی (شناسه رندوم واریز)');
    }

    private static function random_fee_range() {
        $digits = (int) self::opt('c2c_random_digits', 2);
        return $digits === 1 ? [1, 9] : ($digits === 3 ? [101, 999] : [11, 99]);
    }

    /**
     * Make the final order total unique among open card-to-card orders by choosing / nudging the small
     * "random" fee line (never the products). Works for classic and block checkout: if the cart did not
     * add the fee (block checkout does not always know the chosen gateway), it is added to the order here.
     */
    public static function ensure_unique_total($order) {
        if (!self::opt('enable_c2c_random_cents', 0) || !self::is_c2c_order($order)) return;
        [$min, $max] = self::random_fee_range();
        $title = self::random_fee_title();
        $fee_item = null;
        foreach ($order->get_items('fee') as $item) {
            if ($item->get_name() === $title) { $fee_item = $item; break; }
        }
        if (!$fee_item) {
            $fee_item = new WC_Order_Item_Fee();
            $fee_item->set_name($title);
            $fee_item->set_total((float) wp_rand($min, $max));
            $fee_item->set_tax_status('none');
            $order->add_item($fee_item);
            $order->calculate_totals(false);
        }
        for ($i = 0; $i < 60; $i++) {
            $clash = false;
            foreach (self::candidate_orders(self::order_amount($order)) as $other) {
                if ($other->get_id() !== $order->get_id()) { $clash = true; break; }
            }
            if (!$clash) break;
            $fee_item->set_total((float) wp_rand($min, $max + $i));   // widen the range if the small one is crowded
            $order->calculate_totals(false);
        }
        $order->save();
    }

    /* ------------------------------------------------------------------ customer receipt */

    /**
     * Register a receipt (payer card, tracking code, optional image) for an order. The CALLER has already
     * checked who is allowed to do this. The amount is always the order total.
     *
     * @param array|null $file one $_FILES entry
     * @return true|WP_Error
     */
    public static function submit_receipt($order, $card_in, $tracking_in, $file, $user_id = 0) {
        global $wpdb;
        $table    = $wpdb->prefix . 'palette_card_transfers';
        $order_id = $order->get_id();
        $tracking = substr(preg_replace('/[^A-Za-z0-9]/', '', self::normalize_digits(sanitize_text_field((string) $tracking_in))), 0, 24);
        $card     = self::mask_card(sanitize_text_field((string) $card_in));

        // A bank tracking code can back only one order.
        if ($tracking !== '') {
            $used = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $table WHERE tracking_code = %s AND order_id <> %d AND status IN ('pending','approved')", $tracking, $order_id));
            if ($used) {
                return new WP_Error('tracking_used', 'این کد پیگیری قبلاً برای سفارش دیگری ثبت شده است.');
            }
        }

        $amount = self::order_amount($order);

        // Receipt upload: images / PDF, max 5 MB, stored under an unguessable name.
        $receipt_url = '';
        if ($file && !empty($file['tmp_name'])) {
            if (!empty($file['size']) && $file['size'] > 5 * MB_IN_BYTES) {
                return new WP_Error('file_big', 'حجم فایل فیش نباید بیشتر از ۵ مگابایت باشد.');
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            $dir_filter = function ($d) {
                $d['subdir'] = '/palette-receipts';
                $d['path']   = $d['basedir'] . $d['subdir'];
                $d['url']    = $d['baseurl'] . $d['subdir'];
                return $d;
            };
            add_filter('upload_dir', $dir_filter);
            $upload = wp_handle_upload($file, [
                'test_form'                => false,
                'mimes'                    => ['jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'pdf' => 'application/pdf'],
                'unique_filename_callback' => function ($dir, $name, $ext) { return bin2hex(random_bytes(12)) . $ext; },
            ]);
            remove_filter('upload_dir', $dir_filter);
            if (!isset($upload['error']) && isset($upload['url'])) {
                $receipt_url = esc_url_raw($upload['url']);
                $rdir = dirname($upload['file']);
                if (!file_exists($rdir . '/index.html')) { @file_put_contents($rdir . '/index.html', ''); }
            }
        }

        // One source of truth: order meta (HPOS-safe) + the transfers table.
        $order->update_meta_data('_c2c_payer_card', $card);
        $order->update_meta_data('_c2c_tracking_code', $tracking);
        if ($receipt_url) {
            $order->update_meta_data('_c2c_receipt_url', $receipt_url);
        }
        $order->update_meta_data('_c2c_status', 'pending');
        // The mobile app lists orders from this single JSON blob.
        $order->update_meta_data('_palette_c2c_receipt', wp_json_encode([
            'sender_card' => $card, 'tracking_code' => $tracking, 'receipt_url' => $receipt_url, 'created_at' => current_time('mysql'),
        ]));
        $order->save();

        $wpdb->insert($table, [
            'order_id' => $order_id, 'user_id' => (int) $user_id, 'card_number' => $card, 'tracking_code' => $tracking,
            'amount' => $amount, 'status' => 'pending', 'receipt_image' => $receipt_url, 'created_at' => current_time('mysql'),
        ]);

        $order->update_status('on-hold', sprintf('رسید کارت‌به‌کارت با کد پیگیری %s ثبت شد.', $tracking ?: 'تصویر فیش'));
        self::log('info', sprintf('فیش کارت‌به‌کارت برای سفارش #%d ثبت شد.', $order_id));

        // The deposit SMS may already be waiting for this order.
        self::reconcile_order(wc_get_order($order_id));
        return true;
    }

    /* ------------------------------------------------------------------ lock + log + notify */

    private static function lock() {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $wpdb->prefix . 'palette_c2c_match')) === '1';
    }

    private static function unlock() {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $wpdb->prefix . 'palette_c2c_match'));
    }

    private static function log($level, $msg) {
        if (class_exists('Palette_Panel_System_Logger') && method_exists('Palette_Panel_System_Logger', $level)) {
            Palette_Panel_System_Logger::$level('C2C', $msg);
        }
        do_action('palette_c2c_log', $level, $msg);
    }

    private static function notify($msg) {
        if (function_exists('palette_notify_admin')) { palette_notify_admin($msg); }
        do_action('palette_c2c_notify', $msg);
    }

    /* ------------------------------------------------------------------ schema */

    public static function create_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = $wpdb->prefix . self::SMS_TABLE;
        dbDelta("CREATE TABLE $t (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            sms_hash char(64) NOT NULL,
            msg_id varchar(64) NOT NULL DEFAULT '',
            sender varchar(100) NOT NULL DEFAULT '',
            bank varchar(60) NOT NULL DEFAULT '',
            amount decimal(15,2) NOT NULL DEFAULT 0,
            tracking_code varchar(100) NOT NULL DEFAULT '',
            raw text,
            status varchar(20) NOT NULL DEFAULT 'unmatched',
            order_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            matched_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY hash_idx (sms_hash),
            KEY msg_idx (msg_id),
            KEY status_amount_idx (status, amount),
            KEY created_idx (created_at),
            KEY track_idx (tracking_code)
        ) " . $wpdb->get_charset_collate() . ';');
    }

    /** Create the table on first use (covers sites that updated the files without re-activating). */
    public static function maybe_install() {
        if (get_option('palette_c2c_sms_schema') === '1') return;
        global $wpdb;
        self::create_table();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . self::SMS_TABLE))) {
            update_option('palette_c2c_sms_schema', '1', false);
        }
    }

    private static function table() {
        global $wpdb;
        return $wpdb->prefix . self::SMS_TABLE;
    }

    /* ------------------------------------------------------------------ main entry: a message arrives */

    /**
     * @param string $raw  message text
     * @param array  $ctx  sender, package, msg_id (all optional)
     * @return array {status, message, http, parsed?, matched?}
     */
    public static function handle_incoming($raw, array $ctx = []) {
        $sender  = sanitize_text_field((string) ($ctx['sender'] ?? ''));
        $package = sanitize_text_field((string) ($ctx['package'] ?? ''));
        $msg_id  = sanitize_text_field((string) ($ctx['msg_id'] ?? ''));

        $src = self::source_allowed($sender, $package);
        if ($src !== true) {
            self::log('info', sprintf('پیام از منبع غیرمجاز نادیده گرفته شد (%s): %s', $src, $sender ?: $package));
            return ['status' => 'ignored', 'http' => 200, 'message' => 'Source not allowed', 'reason' => $src];
        }

        $parsed = self::parse($raw);
        if (!$parsed) {
            self::log('info', 'پیامک دریافتی به عنوان واریز بانکی شناسایی نشد: ' . mb_substr((string) $raw, 0, 80));
            return ['status' => 'ignored', 'http' => 200, 'message' => 'SMS pattern not matched as deposit', 'reason' => 'not_deposit'];
        }

        self::maybe_install();
        if (!self::lock()) {
            return ['status' => 'error', 'http' => 503, 'message' => 'Busy, retry later'];
        }
        try {
            return self::process_locked($parsed, (string) $raw, $sender, $msg_id);
        } finally {
            self::unlock();
        }
    }

    private static function process_locked($parsed, $raw, $sender, $msg_id) {
        global $wpdb;
        $t      = self::table();
        $now    = gmdate('Y-m-d H:i:s');
        $amount = (int) round($parsed['amount']);
        $hash   = hash('sha256', self::clean_text($raw));
        $track  = (string) $parsed['tracking_code'];

        // ---- duplicate guard (same message delivered twice, or one transfer reported by SMS + bank app)
        $dup = null;
        if ($msg_id !== '') {
            $dup = $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE msg_id = %s AND created_at >= %s LIMIT 1", $msg_id, gmdate('Y-m-d H:i:s', time() - self::TRACK_DAYS * DAY_IN_SECONDS)));
        }
        if (!$dup) {
            $dup = $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE sms_hash = %s AND created_at >= %s LIMIT 1", $hash, gmdate('Y-m-d H:i:s', time() - self::DEDUPE_SECS)));
        }
        if (!$dup && $track !== '') {
            $dup = $wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE tracking_code = %s AND amount = %f AND created_at >= %s LIMIT 1", $track, $amount, gmdate('Y-m-d H:i:s', time() - self::TRACK_DAYS * DAY_IN_SECONDS)));
        }
        if ($dup) {
            return ['status' => 'duplicate', 'http' => 200, 'message' => 'Already processed', 'parsed' => $parsed, 'matched' => false];
        }

        $wpdb->insert($t, [
            'sms_hash' => $hash, 'msg_id' => $msg_id, 'sender' => mb_substr($sender, 0, 100), 'bank' => mb_substr($parsed['bank'], 0, 60),
            'amount' => $amount, 'tracking_code' => $track, 'raw' => $raw, 'status' => 'unmatched', 'created_at' => $now,
        ]);
        $sms_id = (int) $wpdb->insert_id;
        if (mt_rand(1, 50) === 1) self::purge_old();

        // ---- choose the order
        $cands  = self::candidate_orders($amount);
        $chosen = null;
        if ($track !== '' && $cands) {
            $strong = array_values(array_filter($cands, function ($o) use ($track) {
                return self::receipt_info($o)['tracking_code'] === $track;
            }));
            if (count($strong) === 1) $chosen = $strong[0];
        }
        if (!$chosen && count($cands) === 1) $chosen = $cands[0];

        if (!$chosen && count($cands) > 1) {
            $wpdb->update($t, ['status' => 'ambiguous'], ['id' => $sms_id]);
            self::notify(sprintf('واریز %s تومانی با چند سفارش هم‌مبلغ مطابقت دارد؛ تأیید دستی لازم است.', number_format($amount)));
            self::log('warning', sprintf('واریز %s تومان با %d سفارش هم‌مبلغ مطابقت دارد؛ تأیید خودکار انجام نشد.', number_format($amount), count($cands)));
            return ['status' => 'ambiguous', 'http' => 200, 'message' => 'Several orders share this amount', 'parsed' => $parsed, 'matched' => false];
        }
        if (!$chosen) {
            self::log('info', sprintf('پیامک بانک %s (%s تومان) سفارش منطبقی ندارد؛ برای تطبیق بعدی نگه‌داری شد.', $parsed['bank'], number_format($amount)));
            return ['status' => 'success', 'http' => 200, 'message' => 'Stored, waiting for a matching order', 'parsed' => $parsed, 'matched' => false];
        }

        if (!self::auto_approve_enabled()) {
            $wpdb->update($t, ['status' => 'review', 'order_id' => $chosen->get_id()], ['id' => $sms_id]);
            $chosen->add_order_note(sprintf('واریز %s تومان از پیامک بانک %s دریافت شد؛ منتظر تأیید دستی مدیر.', number_format($amount), $parsed['bank']));
            self::notify(sprintf('واریز مربوط به سفارش #%d رسید؛ تأیید دستی لازم است.', $chosen->get_id()));
            return ['status' => 'success', 'http' => 200, 'message' => 'Matched, awaiting manual approval', 'parsed' => $parsed, 'matched' => ['order_id' => $chosen->get_id(), 'status' => 'review']];
        }

        $res = self::complete_order($chosen, $parsed, $sms_id);
        return ['status' => 'success', 'http' => 200, 'message' => $res ? 'Order confirmed' : 'Order could not be confirmed', 'parsed' => $parsed, 'matched' => $res];
    }

    /** Mark an order paid from a matched message. Refuses orders that are already paid / cancelled. */
    private static function complete_order($order, $parsed, $sms_id) {
        global $wpdb;
        $order = wc_get_order($order->get_id());
        if (!$order || $order->is_paid() || !in_array($order->get_status(), ['on-hold', 'pending'], true)) {
            return false;
        }
        $order->update_meta_data('_c2c_status', 'approved');
        $order->save();
        $order->payment_complete();
        $order->add_order_note(sprintf(
            'پرداخت کارت‌به‌کارت به صورت خودکار از طریق پیامک بانک %s تأیید شد. (مبلغ: %s تومان | کد پیگیری: %s)',
            $parsed['bank'], number_format($parsed['amount']), $parsed['tracking_code'] ?: 'تطبیق مبلغ'
        ));
        $wpdb->update(self::table(), ['status' => 'matched', 'order_id' => $order->get_id(), 'matched_at' => gmdate('Y-m-d H:i:s')], ['id' => $sms_id]);

        $c2c = $wpdb->prefix . 'palette_card_transfers';
        $rec = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $c2c WHERE order_id = %d AND status = 'pending' ORDER BY id DESC LIMIT 1", $order->get_id()));
        if ($rec) {
            $wpdb->update($c2c, ['status' => 'approved', 'sms_raw' => $parsed['raw'], 'matched_at' => current_time('mysql')], ['id' => $rec]);
        }
        self::log('success', sprintf('سفارش #%d با پیامک بانک %s تأیید خودکار شد.', $order->get_id(), $parsed['bank']));
        return ['order_id' => $order->get_id(), 'status' => 'completed'];
    }

    /**
     * A deposit SMS can arrive BEFORE its order/receipt exists. Call this after an order is placed or a
     * receipt submitted: it confirms the order from a parked message, but only when the fit is unambiguous.
     */
    public static function reconcile_order($order) {
        global $wpdb;
        if (!$order || !self::is_c2c_order($order) || $order->is_paid() || !self::auto_approve_enabled()) return false;
        self::maybe_install();
        if (!self::lock()) return false;
        try {
            $t      = self::table();
            $amount = self::order_amount($order);
            $since  = gmdate('Y-m-d H:i:s', time() - self::window_seconds());
            $rows   = $wpdb->get_results($wpdb->prepare("SELECT * FROM $t WHERE status = 'unmatched' AND amount = %f AND created_at >= %s ORDER BY id DESC LIMIT 5", $amount, $since));
            if (count($rows) !== 1) return false;                      // none, or ambiguous: leave for the admin
            if (count(self::candidate_orders($amount)) !== 1) return false;
            $row = $rows[0];
            $parsed = ['bank' => $row->bank, 'amount' => (float) $row->amount, 'tracking_code' => $row->tracking_code, 'raw' => $row->raw];
            return self::complete_order($order, $parsed, (int) $row->id);
        } finally {
            self::unlock();
        }
    }

    /* ------------------------------------------------------------------ admin actions */

    /** Approve / reject a customer receipt by hand. @return true|WP_Error */
    public static function admin_review($order, $decision) {
        global $wpdb;
        $table  = $wpdb->prefix . 'palette_card_transfers';
        $latest = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM $table WHERE order_id = %d AND status = 'pending' ORDER BY id DESC LIMIT 1", $order->get_id()));
        if ($decision === 'approve') {
            if ($order->is_paid() || !in_array($order->get_status(), ['pending', 'on-hold', 'failed'], true)) {
                return new WP_Error('not_payable', 'این سفارش دیگر در انتظار پرداخت نیست (پرداخت‌شده یا لغو شده).');
            }
            $order->update_meta_data('_c2c_status', 'approved');
            $order->save();
            if ($latest) $wpdb->update($table, ['status' => 'approved', 'matched_at' => current_time('mysql')], ['id' => $latest]);
            $order->payment_complete();
            $order->add_order_note('فیش واریز کارت‌به‌کارت توسط مدیر سایت تأیید شد.');
            self::log('success', sprintf('فیش سفارش #%d توسط مدیر تأیید شد.', $order->get_id()));
            return true;
        }
        if ($decision === 'reject') {
            $order->update_meta_data('_c2c_status', 'rejected');
            $order->save();
            if ($latest) $wpdb->update($table, ['status' => 'rejected'], ['id' => $latest]);
            $order->add_order_note('فیش واریز کارت‌به‌کارت توسط مدیر سایت رد شد.');
            self::log('warning', sprintf('فیش سفارش #%d توسط مدیر رد شد.', $order->get_id()));
            return true;
        }
        return new WP_Error('bad_decision', 'عملیات نامعتبر.');
    }

    /** Parked / ambiguous deposits for the admin screen. */
    public static function recent_deposits($limit = 100) {
        global $wpdb;
        self::maybe_install();
        return $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' ORDER BY id DESC LIMIT %d', (int) $limit));
    }

    /** Admin decides which order a parked / ambiguous deposit belongs to. The amount must still match exactly. @return true|WP_Error */
    public static function assign_deposit($sms_id, $order) {
        global $wpdb;
        self::maybe_install();
        if (!self::lock()) return new WP_Error('busy', 'سیستم مشغول است؛ دوباره تلاش کنید.');
        try {
            $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $sms_id));
            if (!$row || !in_array($row->status, ['unmatched', 'ambiguous', 'review'], true)) {
                return new WP_Error('gone', 'این واریز دیگر قابل تخصیص نیست.');
            }
            if ((int) round($row->amount) !== self::order_amount($order)) {
                return new WP_Error('amount', 'مبلغ واریز با مبلغ سفارش یکی نیست.');
            }
            $parsed = ['bank' => $row->bank, 'amount' => (float) $row->amount, 'tracking_code' => $row->tracking_code, 'raw' => $row->raw];
            return self::complete_order($order, $parsed, (int) $row->id)
                ? true : new WP_Error('not_payable', 'سفارش دیگر در انتظار پرداخت نیست.');
        } finally {
            self::unlock();
        }
    }

    public static function dismiss_deposit($sms_id) {
        global $wpdb;
        return (bool) $wpdb->update(self::table(), ['status' => 'dismissed'], ['id' => (int) $sms_id]);
    }

    public static function purge_old() {
        global $wpdb;
        $wpdb->query($wpdb->prepare('DELETE FROM ' . self::table() . " WHERE created_at < %s", gmdate('Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS)));
    }
}
