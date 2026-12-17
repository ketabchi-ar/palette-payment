<?php
defined('ABSPATH') || exit;

/** Small ring-buffer log (last 150 events) shown on the admin "events" tab. */
class Palette_Payment_Log {
    const OPTION = 'palette_payment_log';
    const MAX    = 150;

    public static function init() {
        add_action('palette_c2c_log', [__CLASS__, 'add'], 10, 2);
    }

    public static function add($level, $message) {
        $log = get_option(self::OPTION, []);
        if (!is_array($log)) $log = [];
        array_unshift($log, ['t' => time(), 'l' => (string) $level, 'm' => (string) $message]);
        update_option(self::OPTION, array_slice($log, 0, self::MAX), false);
    }

    public static function all() {
        $log = get_option(self::OPTION, []);
        return is_array($log) ? $log : [];
    }

    public static function clear() {
        delete_option(self::OPTION);
    }
}
