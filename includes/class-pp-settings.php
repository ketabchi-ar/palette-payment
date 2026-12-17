<?php
defined('ABSPATH') || exit;

class Palette_Payment_Settings {
    const KEY = 'palette_payment_settings';
    const DB  = 'palette_payment_db';

    public static function defaults() {
        return [
            'enable_c2c'              => 0,
            'c2c_title'               => 'کارت به کارت',
            'c2c_desc'                => 'مبلغ سفارش را به شماره کارت فروشگاه واریز کنید و پس از ثبت سفارش، فیش یا کد پیگیری را ثبت نمایید.',
            'c2c_card_number'         => '',
            'c2c_card_holder'         => '',
            'c2c_bank_name'           => '',
            'c2c_sheba_number'        => '',
            'c2c_webhook_secret'      => '',
            'enable_c2c_random_cents' => 0,
            'c2c_random_digits'       => 2,
            'c2c_random_fee_title'    => 'تطبیق هوشمند بانکی (شناسه رندوم واریز)',
            'c2c_allowed_senders'     => '',
            'c2c_match_window_hours'  => 72,
            'c2c_auto_approve'        => 1,
        ];
    }

    public static function all() {
        $o = get_option(self::KEY, []);
        return array_merge(self::defaults(), is_array($o) ? $o : []);
    }

    public static function get($key, $default = '') {
        $a = self::all();
        return $a[$key] ?? $default;
    }

    /** The pairing secret used by the mobile app (created once, never blank). */
    public static function secret() {
        $o = get_option(self::KEY, []);
        $o = is_array($o) ? $o : [];
        if (empty($o['c2c_webhook_secret'])) {
            $o = array_merge(self::defaults(), $o, ['c2c_webhook_secret' => wp_generate_password(24, false)]);
            update_option(self::KEY, $o);
        }
        return $o['c2c_webhook_secret'];
    }

    public static function regenerate_secret() {
        $o = self::all();
        $o['c2c_webhook_secret'] = wp_generate_password(24, false);
        update_option(self::KEY, $o);
        return $o['c2c_webhook_secret'];
    }

    public static function card_digits() {
        return preg_replace('/\D/', '', Palette_Payment_Engine::normalize_digits((string) self::get('c2c_card_number')));
    }

    /** A real 16 digit card is required before the gateway is offered (never a placeholder). */
    public static function card_ok() {
        $d = self::card_digits();
        return strlen($d) === 16 && !preg_match('/^(\d)\1{15}$/', $d) && !in_array($d, ['6037997100000000', '6037991122334455'], true);
    }

    /** Sanitize a submitted settings form; keeps the secret and unknown keys untouched. */
    public static function sanitize(array $in) {
        $cur = self::all();
        $out = $cur;
        $out['enable_c2c']              = empty($in['enable_c2c']) ? 0 : 1;
        $out['enable_c2c_random_cents'] = empty($in['enable_c2c_random_cents']) ? 0 : 1;
        $out['c2c_auto_approve']        = (isset($in['c2c_auto_approve']) && (string) $in['c2c_auto_approve'] === '0') ? 0 : 1;
        $out['c2c_title']        = sanitize_text_field($in['c2c_title'] ?? $cur['c2c_title']);
        $out['c2c_desc']         = sanitize_textarea_field($in['c2c_desc'] ?? $cur['c2c_desc']);
        $out['c2c_card_holder']  = sanitize_text_field($in['c2c_card_holder'] ?? '');
        $out['c2c_bank_name']    = sanitize_text_field($in['c2c_bank_name'] ?? '');
        $out['c2c_random_fee_title'] = sanitize_text_field($in['c2c_random_fee_title'] ?? $cur['c2c_random_fee_title']) ?: $cur['c2c_random_fee_title'];
        $out['c2c_allowed_senders']  = sanitize_text_field($in['c2c_allowed_senders'] ?? '');
        $digits = (int) ($in['c2c_random_digits'] ?? 2);
        $out['c2c_random_digits']      = in_array($digits, [1, 2, 3], true) ? $digits : 2;
        $out['c2c_match_window_hours'] = max(1, min(720, (int) ($in['c2c_match_window_hours'] ?? 72)));
        if (array_key_exists('c2c_card_number', $in)) {
            $out['c2c_card_number'] = preg_replace('/\D/', '', Palette_Payment_Engine::normalize_digits((string) $in['c2c_card_number']));
        }
        if (array_key_exists('c2c_sheba_number', $in)) {
            $out['c2c_sheba_number'] = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', Palette_Payment_Engine::normalize_digits((string) $in['c2c_sheba_number'])));
            $out['c2c_sheba_number'] = preg_replace('/^IR/', '', $out['c2c_sheba_number']);
        }
        return $out;
    }

    /* ---------------------------------------------------------------- install / upgrade */

    public static function create_transfers_table() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $t = $wpdb->prefix . 'palette_card_transfers';        // same table Palette Panel used: old data keeps working
        dbDelta("CREATE TABLE $t (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            order_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            card_number varchar(30) DEFAULT '',
            bank_name varchar(50) DEFAULT '',
            tracking_code varchar(100) NOT NULL,
            amount decimal(15,2) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            receipt_image text DEFAULT NULL,
            sms_raw text DEFAULT NULL,
            matched_at datetime DEFAULT NULL,
            created_at datetime DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY order_idx (order_id),
            KEY track_idx (tracking_code),
            KEY status_idx (status),
            KEY amount_idx (amount),
            KEY status_created_idx (status, created_at)
        ) " . $wpdb->get_charset_collate() . ';');
    }

    /**
     * Bring settings over from Palette Panel ONCE. The webhook secret is copied unchanged so apps that are
     * already paired keep working without being re-connected.
     */
    public static function import_from_panel() {
        if (get_option(self::KEY, null) !== null) return false;
        $panel = get_option('palette_panel_options', []);
        if (!is_array($panel)) return false;
        $has = false;
        $new = self::defaults();
        foreach ($new as $k => $_) {
            if (array_key_exists($k, $panel) && $panel[$k] !== '') { $new[$k] = $panel[$k]; $has = true; }
        }
        if (!$has) return false;
        $new['c2c_card_number']  = preg_replace('/\D/', '', Palette_Payment_Engine::normalize_digits((string) $new['c2c_card_number']));
        update_option(self::KEY, $new);
        update_option('palette_payment_imported_from_panel', time(), false);
        return true;
    }

    public static function install() {
        self::create_transfers_table();
        Palette_Payment_Engine::create_table();
        update_option('palette_c2c_sms_schema', '1', false);
        self::import_from_panel();
        self::secret();
        update_option(self::DB, PALETTE_PAYMENT_PLUGIN_VERSION, false);
    }

    public static function maybe_upgrade() {
        if (get_option(self::DB) !== PALETTE_PAYMENT_PLUGIN_VERSION) {
            self::install();
        }
    }
}
