<?php
use PHPUnit\Framework\TestCase;

/** Base class: wipes Palette Payment state before each test and offers order / REST / AJAX helpers. */
abstract class PP_TestCase extends TestCase
{
    protected static int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        global $wpdb;
        foreach (['palette_card_transfers', 'palette_card_sms'] as $t) {
            if ($wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}{$t}'")) { $wpdb->query("DELETE FROM {$wpdb->prefix}{$t}"); }
        }
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_palette\\_%' OR option_name LIKE '\\_transient\\_timeout\\_palette\\_%'");
        delete_option(Palette_Payment_Settings::KEY);
        delete_option('palette_payment_log');
        delete_option('palette_custom_bank_patterns');
        delete_option('palette_payment_imported_from_panel');
        Palette_Payment_Settings::install();
        foreach (get_users(['exclude' => [1], 'fields' => 'ID']) as $uid) { wp_delete_user((int) $uid); }
        foreach (wc_get_orders(['limit' => -1, 'return' => 'ids', 'status' => array_keys(wc_get_order_statuses())]) as $oid) {
            $o = wc_get_order($oid); if ($o) { $o->delete(true); }
        }
        $_SERVER['REMOTE_ADDR'] = '10.' . mt_rand(1, 250) . '.' . mt_rand(1, 250) . '.' . mt_rand(1, 250);
        $_POST = $_GET = $_REQUEST = $_FILES = [];
        wp_set_current_user(0);
        update_option('woocommerce_currency', 'IRT');
        wp_cache_flush();
    }

    protected function assertWPError($v, string $msg = ''): void
    {
        $this->assertInstanceOf(WP_Error::class, $v, $msg);
    }

    protected function set_setting(string $k, $v): void
    {
        $o = Palette_Payment_Settings::all(); $o[$k] = $v; update_option(Palette_Payment_Settings::KEY, $o);
    }

    protected function secret(): string { return Palette_Payment_Settings::secret(); }

    protected function make_user(string $role = 'customer'): WP_User
    {
        $id = wp_insert_user(['user_login' => 'u' . ++self::$seq . wp_rand(100, 999), 'user_pass' => 'x', 'user_email' => 'u' . self::$seq . wp_rand(100, 999) . '@example.test', 'role' => $role]);
        return get_user_by('id', $id);
    }

    protected function c2c_order(float $price = 1000000, string $status = 'on-hold', int $customer = 0): WC_Order
    {
        $p = new WC_Product_Simple(); $p->set_name('P' . ++self::$seq); $p->set_regular_price((string) $price); $p->set_status('publish'); $p->save();
        $o = wc_create_order(['customer_id' => $customer]);
        $o->add_product($p, 1); $o->set_payment_method('palette_c2c'); $o->calculate_totals(); $o->set_status($status); $o->save();
        return $o;
    }

    protected function rest(string $method, string $route, array $params = [], array $headers = []): WP_REST_Response
    {
        $req = new WP_REST_Request($method, $route);
        foreach ($params as $k => $v) { $req->set_param($k, $v); }
        foreach ($headers as $k => $v) { $req->set_header($k, $v); }
        if ($method !== 'GET') { $req->set_header('content-type', 'application/json'); $req->set_body(wp_json_encode($params)); }
        return rest_do_request($req);
    }

    /** Exactly what the published app sends. */
    protected function app_post(string $sms, array $extra = []): WP_REST_Response
    {
        $body = array_merge(['secret' => $this->secret(), 'sms' => $sms, 'sender' => 'BANK', 'relay_app' => 'palette-sms-relay'], $extra);
        return $this->rest('POST', '/palette/v1/bank-sms-webhook', $body, ['X-Palette-Secret' => $this->secret()]);
    }

    protected function deposit(int $toman, string $extra = ''): string
    {
        return 'بانک ملت واریز ' . number_format($toman * 10) . ' ریال به حساب شما نشست ' . $extra;
    }

    protected function ajax_receipt(array $post, array $files = []): array
    {
        $post += ['action' => 'palette_payment_receipt', 'nonce' => wp_create_nonce(Palette_Payment_Receipt::NONCE)];
        $_POST = $post; $_REQUEST = $post; $_FILES = $files;
        ob_start();
        try { Palette_Payment_Receipt::ajax_submit(); } catch (Palette_Test_Die $e) {} finally { $out = ob_get_clean(); }
        $json = json_decode((string) $out, true);
        $this->assertIsArray($json, 'ajax did not return JSON: ' . substr((string) $out, 0, 200));
        return $json;
    }
}
