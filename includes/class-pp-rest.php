<?php
defined('ABSPATH') || exit;

/**
 * REST API used by the Palette SMS Relay mobile app. Routes, parameters and answers are the ones the
 * published app (v1.0 / v1.1) already speaks, so no app update is needed:
 *   POST /palette/v1/bank-sms-webhook  (alias /bank-sms)   {secret, sms, sender, [package, msg_id]}
 *   GET  /palette/v1/pending-card-orders                   ?secret= | X-Palette-Secret
 */
class Palette_Payment_REST {
    public static function init() {
        add_action('rest_api_init', [__CLASS__, 'routes']);
        add_filter('palette_c2c_auto_approve', function ($on) { return $on && palette_payment_allowed('auto_match'); });
    }

    public static function routes() {
        foreach (['/bank-sms-webhook', '/bank-sms'] as $r) {
            register_rest_route('palette/v1', $r, ['methods' => 'POST', 'callback' => [__CLASS__, 'sms'], 'permission_callback' => '__return_true']);
        }
        register_rest_route('palette/v1', '/pending-card-orders', ['methods' => ['GET', 'POST'], 'callback' => [__CLASS__, 'pending'], 'permission_callback' => '__return_true']);
    }

    /** Secret from the header first (kept out of access logs), then body / query for the current app builds. */
    private static function secret($request, $body = []) {
        $h = $request->get_header('X-Palette-Secret');
        if ($h) return (string) $h;
        foreach (['secret', 'key'] as $k) {
            if (isset($body[$k]) && $body[$k] !== '') return (string) $body[$k];
            $q = $request->get_param($k);
            if ($q) return (string) $q;
        }
        return '';
    }

    private static function fail_key() {
        return 'palette_c2c_fail_' . md5($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private static function blocked() {
        return (int) get_transient(self::fail_key()) >= 30;
    }

    private static function failed() {
        set_transient(self::fail_key(), (int) get_transient(self::fail_key()) + 1, 10 * MINUTE_IN_SECONDS);
    }

    private static function gate($request, $body = []) {
        if (self::blocked()) return new WP_REST_Response(['status' => 'error', 'message' => 'Too many attempts'], 429);
        $expected = Palette_Payment_Settings::secret();
        $given    = self::secret($request, $body);
        if ($expected === '' || $given === '' || !hash_equals($expected, $given)) {
            self::failed();
            do_action('palette_c2c_log', 'warning', 'درخواست اپ با کلید امنیتی نامعتبر رد شد.');
            return new WP_REST_Response(['status' => 'error', 'message' => 'Unauthorized secret key'], 403);
        }
        if (!palette_payment_allowed('app')) {
            return new WP_REST_Response(['status' => 'error', 'message' => 'License does not allow the mobile app'], 403);
        }
        return null;
    }

    public static function sms($request) {
        $body = $request->get_json_params() ?: $request->get_params();
        if (!is_array($body)) $body = [];
        if ($deny = self::gate($request, $body)) return $deny;

        $raw = isset($body['sms']) ? sanitize_textarea_field($body['sms']) : (isset($body['text']) ? sanitize_textarea_field($body['text']) : '');
        if ($raw === '') {
            return new WP_REST_Response(['status' => 'error', 'message' => 'No SMS text provided in request body'], 400);
        }
        $res = Palette_Payment_Engine::handle_incoming($raw, [
            'sender'  => $body['sender'] ?? '',
            'package' => $body['package'] ?? ($body['package_name'] ?? ''),
            'msg_id'  => $body['msg_id'] ?? '',
        ]);
        $out = ['status' => $res['status'], 'message' => $res['message']];
        foreach (['parsed', 'reason'] as $k) { if (isset($res[$k])) $out[$k] = $res[$k]; }
        if (array_key_exists('matched', $res)) $out['matched'] = $res['matched'];
        return new WP_REST_Response($out, $res['http']);
    }

    public static function pending($request) {
        if ($deny = self::gate($request)) return $deny;
        $orders = wc_get_orders([
            'status' => ['on-hold', 'pending'], 'payment_method' => Palette_Payment_Engine::GATEWAY_IDS,
            'limit' => 50, 'orderby' => 'date', 'order' => 'DESC',
        ]);
        $list = [];
        foreach ($orders as $o) {
            $i = Palette_Payment_Engine::receipt_info($o);
            $list[] = [
                'id' => $o->get_id(), 'order_number' => $o->get_order_number(), 'status' => $o->get_status(),
                'status_name' => wc_get_order_status_name($o->get_status()), 'payment_method' => $o->get_payment_method(),
                'total' => (float) Palette_Payment_Engine::order_amount($o), 'currency' => 'IRT',
                'customer_name' => trim($o->get_billing_first_name() . ' ' . $o->get_billing_last_name()) ?: 'مشتری مهمان',
                'customer_phone' => $o->get_billing_phone(),
                'date_created' => $o->get_date_created() ? $o->get_date_created()->date('Y-m-d H:i:s') : '',
                'sender_card' => $i['sender_card'], 'tracking_code' => $i['tracking_code'],
                'receipt_url' => $i['receipt_url'], 'has_receipt' => $i['receipt_url'] !== '',
            ];
        }
        return new WP_REST_Response(['status' => 'success', 'store_name' => get_bloginfo('name'), 'total_pending' => count($list), 'orders' => $list], 200);
    }

    /** Everything the app needs to pair, with every key name the published app understands. */
    public static function pairing_payload() {
        $secret = Palette_Payment_Settings::secret();
        return [
            'app' => 'palette-sms-relay', 'site_name' => get_bloginfo('name'), 'site_url' => home_url('/'), 'url' => home_url('/'),
            'webhook_url' => rest_url('palette/v1/bank-sms-webhook'), 'pending_orders_url' => rest_url('palette/v1/pending-card-orders'),
            'secret' => $secret, 'secret_token' => $secret,
        ];
    }

    /**
     * Compact payload for the QR. The published app needs site_url + webhook_url + secret (it derives the
     * orders URL itself); the bundled QR generator holds ~270 bytes, so optional keys go first when long.
     */
    public static function qr_payload() {
        $enc = function ($a) { return wp_json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); };
        $f = self::pairing_payload();
        $p = ['site_name' => mb_substr($f['site_name'], 0, 20), 'site_url' => $f['site_url'], 'webhook_url' => $f['webhook_url'], 'secret' => $f['secret']];
        $json = $enc(['app' => 'palette-sms-relay'] + $p);
        if (strlen($json) > 255) $json = $enc($p);
        if (strlen($json) > 255) { unset($p['site_name']); $json = $enc($p); }
        return $json;
    }
}
