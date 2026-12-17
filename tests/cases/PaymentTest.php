<?php
/** Palette Payment (standalone): app contract, strict matching, receipts, import from Panel. */
class PaymentTest extends PP_TestCase
{
    // ---------------------------------------------------------------- gateway

    public function test_gateway_is_registered_once_with_the_panel_compatible_id(): void
    {
        $gws = array_filter(WC()->payment_gateways()->payment_gateways(), fn($g) => $g->id === 'palette_c2c');
        $this->assertCount(1, $gws);
        $this->assertInstanceOf(Palette_Payment_WC_Gateway::class, array_values($gws)[0]);
    }

    public function test_gateway_needs_enabled_and_a_real_card(): void
    {
        $g = new Palette_Payment_WC_Gateway();
        $this->assertFalse($g->is_available(), 'off by default');
        $this->set_setting('enable_c2c', 1);
        foreach (['', '1234', '6037997100000000', '1111111111111111'] as $bad) {
            $this->set_setting('c2c_card_number', $bad);
            $this->assertFalse((new Palette_Payment_WC_Gateway())->is_available(), "card '{$bad}'");
        }
        $this->set_setting('c2c_card_number', '6037-6911-2233-4455');
        update_option(Palette_Payment_Settings::KEY, Palette_Payment_Settings::sanitize(array_merge(Palette_Payment_Settings::all(), ['enable_c2c' => 1])));
        $this->assertTrue((new Palette_Payment_WC_Gateway())->is_available());
    }

    public function test_block_checkout_method_is_registered(): void
    {
        $this->assertTrue(class_exists('Palette_Payment_Blocks_Method'), 'blocks integration class loaded');
        $registry = \Automattic\WooCommerce\Blocks\Package::container()->get(\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry::class);
        $this->assertTrue($registry->is_registered('palette_c2c'));
        $this->assertFileExists(PALETTE_PAYMENT_DIR . 'assets/js/blocks.js');
    }

    public function test_process_payment_puts_the_order_on_hold_and_confirms_a_parked_deposit(): void
    {
        $this->app_post($this->deposit(1000000));                    // SMS first, order later
        $o = $this->c2c_order(1000000, 'pending');
        $res = (new Palette_Payment_WC_Gateway())->process_payment($o->get_id());
        $this->assertSame('success', $res['result']);
        $this->assertTrue(wc_get_order($o->get_id())->is_paid());
    }

    public function test_unique_amount_makes_totals_differ_among_open_orders(): void
    {
        $this->set_setting('enable_c2c_random_cents', 1); $this->set_setting('c2c_random_digits', 1);
        $totals = [];
        for ($i = 0; $i < 6; $i++) {
            $o = $this->c2c_order(1000000, 'pending');
            (new Palette_Payment_WC_Gateway())->process_payment($o->get_id());
            $totals[] = Palette_Payment_Engine::order_amount(wc_get_order($o->get_id()));
        }
        $this->assertSame(6, count(array_unique($totals)), implode(',', $totals));
    }

    // ---------------------------------------------------------------- the published app's contract

    public function test_pairing_payload_has_every_key_the_app_reads(): void
    {
        $p = Palette_Payment_REST::pairing_payload();
        // qr_scanner_screen.dart: app/webhook_url, site_name, site_url, webhook_url, pending_orders_url, secret|secret_token
        foreach (['app', 'site_name', 'site_url', 'webhook_url', 'pending_orders_url', 'secret'] as $k) { $this->assertNotEmpty($p[$k], $k); }
        $this->assertSame('palette-sms-relay', $p['app']);
        // home_screen.dart paste: site_url|url + secret|key
        $this->assertNotEmpty($p['url']);
        $this->assertSame($this->secret(), $p['secret']);
        // The QR itself must fit the bundled generator and still carry what the scanner needs.
        $q = json_decode(Palette_Payment_REST::qr_payload(), true);
        foreach (['site_url', 'webhook_url', 'secret'] as $k) { $this->assertNotEmpty($q[$k], 'QR ' . $k); }
        $this->assertSame('palette-sms-relay', $q['app']);
        $this->assertStringStartsWith('data:image/svg+xml', Palette_Payment_QR::get_data_uri(Palette_Payment_REST::qr_payload(), 5, 2), 'QR renders');
        update_option('blogname', str_repeat('فروشگاه بسیار طولانی ', 5));
        $this->assertStringStartsWith('data:image/svg+xml', Palette_Payment_QR::get_data_uri(Palette_Payment_REST::qr_payload(), 5, 2), 'QR renders for a long Persian shop name');
    }

    public function test_app_request_in_the_exact_published_format_works(): void
    {
        $o = $this->c2c_order();
        $r = $this->app_post($this->deposit(1000000));
        $this->assertSame(200, $r->get_status());
        $this->assertSame('completed', $r->get_data()['matched']['status']);
        $this->assertTrue(wc_get_order($o->get_id())->is_paid());
    }

    public function test_every_way_the_app_can_send_the_secret_is_accepted_and_wrong_ones_are_not(): void
    {
        $s = $this->secret();
        $this->assertSame(200, $this->rest('POST', '/palette/v1/bank-sms-webhook', ['sms' => 'x'], ['X-Palette-Secret' => $s])->get_status(), 'header');
        $this->assertSame(200, $this->rest('POST', '/palette/v1/bank-sms-webhook', ['sms' => 'x', 'secret' => $s])->get_status(), 'body secret');
        $this->assertSame(200, $this->rest('POST', '/palette/v1/bank-sms', ['sms' => 'x', 'key' => $s])->get_status(), 'alias route + key');
        $this->assertSame(200, $this->rest('GET', '/palette/v1/pending-card-orders', ['secret' => $s])->get_status(), 'orders ?secret=');
        $this->assertSame(200, $this->rest('GET', '/palette/v1/pending-card-orders', [], ['X-Palette-Secret' => $s])->get_status(), 'orders header');
        foreach ([[], ['secret' => 'nope'], ['secret' => '']] as $bad) {
            $this->assertSame(403, $this->rest('POST', '/palette/v1/bank-sms-webhook', $bad + ['sms' => 'x'])->get_status());
        }
        $this->assertSame(403, $this->rest('GET', '/palette/v1/pending-card-orders')->get_status());
    }

    public function test_orders_answer_has_every_field_the_app_model_reads(): void
    {
        $u = $this->make_user(); $o = $this->c2c_order(1000000, 'on-hold', $u->ID); $o->set_billing_first_name('Zahra'); $o->set_billing_phone('09120000000'); $o->save();
        $this->assertTrue($this->ajax_receipt(['order_id' => $o->get_id(), 'order_key' => $o->get_order_key(), 'sender_card' => '6037991122334455', 'tracking_code' => '8765'])['success']);
        $r = $this->rest('GET', '/palette/v1/pending-card-orders', [], ['X-Palette-Secret' => $this->secret()])->get_data();
        $this->assertSame('success', $r['status']);
        $row = array_values(array_filter($r['orders'], fn($x) => $x['id'] === $o->get_id()))[0];
        foreach (['id', 'order_number', 'status', 'status_name', 'payment_method', 'total', 'currency', 'customer_name', 'customer_phone', 'date_created', 'sender_card', 'tracking_code', 'receipt_url', 'has_receipt'] as $k) {
            $this->assertArrayHasKey($k, $row, $k);
        }
        $this->assertSame('8765', $row['tracking_code']);
        $this->assertSame(1000000.0, $row['total']);
    }

    public function test_repeated_wrong_secrets_are_throttled(): void
    {
        for ($i = 0; $i < 30; $i++) { $this->rest('POST', '/palette/v1/bank-sms-webhook', ['sms' => 'x', 'secret' => 'bad' . $i]); }
        $this->assertSame(429, $this->rest('POST', '/palette/v1/bank-sms-webhook', ['sms' => 'x', 'secret' => 'bad'])->get_status());
    }

    // ---------------------------------------------------------------- matching safety

    public function test_withdrawals_and_chat_apps_never_confirm_orders(): void
    {
        $o = $this->c2c_order();
        $this->assertSame('ignored', $this->app_post('برداشت ' . number_format(10000000) . ' ریال از حساب شما')->get_data()['status']);
        foreach (['org.telegram.messenger', 'com.whatsapp', 'ir.eitaa.messenger', 'ir.nasim'] as $pkg) {
            $this->assertSame('ignored', $this->app_post($this->deposit(1000000), ['package' => $pkg])->get_data()['status'], $pkg);
        }
        $this->assertFalse(wc_get_order($o->get_id())->is_paid());
    }

    public function test_a_deposit_is_used_once_and_same_totals_are_never_guessed(): void
    {
        $a = $this->c2c_order(); $text = $this->deposit(1000000);
        $this->assertSame('completed', $this->app_post($text)->get_data()['matched']['status']);
        $b = $this->c2c_order();
        $this->assertSame('duplicate', $this->app_post($text)->get_data()['status']);
        $this->assertFalse(wc_get_order($b->get_id())->is_paid());
        $c = $this->c2c_order();                                      // b and c: same total, one deposit
        $this->assertSame('ambiguous', $this->app_post($this->deposit(1000000, 'X'))->get_data()['status']);
        $this->assertFalse(wc_get_order($b->get_id())->is_paid());
        $this->assertFalse(wc_get_order($c->get_id())->is_paid());
    }

    public function test_admin_can_assign_an_ambiguous_deposit_and_only_with_the_right_amount(): void
    {
        $b = $this->c2c_order(); $c = $this->c2c_order(); $small = $this->c2c_order(500000);
        $this->app_post($this->deposit(1000000));
        $row = Palette_Payment_Engine::recent_deposits(1)[0];
        $this->assertSame('ambiguous', $row->status);
        $this->assertWPError(Palette_Payment_Engine::assign_deposit($row->id, $small), 'wrong amount refused');
        $this->assertTrue(Palette_Payment_Engine::assign_deposit($row->id, $c));
        $this->assertTrue(wc_get_order($c->get_id())->is_paid());
        $this->assertFalse(wc_get_order($b->get_id())->is_paid());
        $this->assertWPError(Palette_Payment_Engine::assign_deposit($row->id, $b), 'a deposit can be assigned once');
    }

    public function test_early_sms_is_parked_then_confirms_after_the_receipt(): void
    {
        $this->assertFalse($this->app_post($this->deposit(1000000))->get_data()['matched']);
        $u = $this->make_user(); $o = $this->c2c_order(1000000, 'on-hold', $u->ID);
        wp_set_current_user($u->ID);
        $this->assertTrue($this->ajax_receipt(['order_id' => $o->get_id(), 'tracking_code' => '1234'])['success']);
        $this->assertTrue(wc_get_order($o->get_id())->is_paid());
    }

    public function test_the_amount_always_comes_from_the_order_not_the_browser(): void
    {
        $u = $this->make_user(); $o = $this->c2c_order(1000000, 'on-hold', $u->ID); wp_set_current_user($u->ID);
        $this->ajax_receipt(['order_id' => $o->get_id(), 'amount' => 1000, 'tracking_code' => '555111']);
        $this->app_post($this->deposit(1000, 'کد پیگیری 555111'));
        $this->assertFalse(wc_get_order($o->get_id())->is_paid());
        global $wpdb;
        $this->assertEquals(1000000, $wpdb->get_var("SELECT amount FROM {$wpdb->prefix}palette_card_transfers WHERE order_id = " . (int) $o->get_id()));
    }

    public function test_license_can_switch_automatic_confirmation_off(): void
    {
        $this->c2c_order();
        add_filter('palette_c2c_auto_approve', '__return_false', 99);
        $this->assertSame('review', $this->app_post($this->deposit(1000000))->get_data()['matched']['status']);
        remove_filter('palette_c2c_auto_approve', '__return_false', 99);
    }

    // ---------------------------------------------------------------- receipts

    public function test_receipt_ownership_key_and_reuse_rules(): void
    {
        $owner = $this->make_user(); $other = $this->make_user();
        $guest = $this->c2c_order();
        $this->assertFalse($this->ajax_receipt(['order_id' => $guest->get_id(), 'tracking_code' => '1'])['success'], 'guest without key');
        $this->assertFalse($this->ajax_receipt(['order_id' => $guest->get_id(), 'order_key' => 'wc_order_x', 'tracking_code' => '1'])['success'], 'wrong key');
        $this->assertTrue($this->ajax_receipt(['order_id' => $guest->get_id(), 'order_key' => $guest->get_order_key(), 'tracking_code' => '777'])['success'], 'right key');
        $mine = $this->c2c_order(1000000, 'on-hold', $owner->ID);
        wp_set_current_user($other->ID);
        $this->assertFalse($this->ajax_receipt(['order_id' => $mine->get_id(), 'tracking_code' => '2'])['success'], 'someone else');
        wp_set_current_user($owner->ID);
        $this->assertFalse($this->ajax_receipt(['order_id' => $mine->get_id(), 'tracking_code' => '777'])['success'], 'tracking code already used');
        $this->assertTrue($this->ajax_receipt(['order_id' => $mine->get_id(), 'sender_card' => '6037991122334455', 'tracking_code' => '888'])['success']);
        $this->assertSame('603799******4455', wc_get_order($mine->get_id())->get_meta('_c2c_payer_card'));
    }

    public function test_paid_or_cancelled_orders_take_no_receipt_and_no_deposit(): void
    {
        $paid = $this->c2c_order(1000000, 'processing'); $cancelled = $this->c2c_order(1000000, 'cancelled');
        $this->assertFalse($this->ajax_receipt(['order_id' => $paid->get_id(), 'order_key' => $paid->get_order_key(), 'tracking_code' => '1'])['success']);
        $this->assertFalse($this->ajax_receipt(['order_id' => $cancelled->get_id(), 'order_key' => $cancelled->get_order_key(), 'tracking_code' => '2'])['success']);
        $this->assertFalse($this->app_post($this->deposit(1000000))->get_data()['matched']);
        $this->assertWPError(Palette_Payment_Engine::admin_review($cancelled, 'approve'));
    }

    public function test_admin_review_approves_and_rejects(): void
    {
        $a = $this->c2c_order(); $b = $this->c2c_order();
        $this->assertTrue(Palette_Payment_Engine::admin_review($a, 'approve'));
        $this->assertTrue(wc_get_order($a->get_id())->is_paid());
        $this->assertTrue(Palette_Payment_Engine::admin_review($b, 'reject'));
        $this->assertFalse(wc_get_order($b->get_id())->is_paid());
        $this->assertSame('rejected', wc_get_order($b->get_id())->get_meta('_c2c_status'));
    }

    // ---------------------------------------------------------------- settings / import

    public function test_settings_import_from_panel_keeps_the_pairing_secret(): void
    {
        delete_option(Palette_Payment_Settings::KEY);
        update_option('palette_panel_options', ['enable_c2c' => 1, 'c2c_card_number' => '6037691122334455', 'c2c_card_holder' => 'Ali', 'c2c_webhook_secret' => 'panel-secret-123', 'c2c_bank_name' => 'ملی']);
        $this->assertTrue(Palette_Payment_Settings::import_from_panel());
        $this->assertSame('panel-secret-123', Palette_Payment_Settings::secret(), 'paired phones must keep working');
        $this->assertSame('6037691122334455', Palette_Payment_Settings::card_digits());
        $this->assertSame('Ali', Palette_Payment_Settings::get('c2c_card_holder'));
        $this->assertFalse(Palette_Payment_Settings::import_from_panel(), 'imported only once');
        delete_option('palette_panel_options');
    }

    public function test_settings_form_is_sanitized(): void
    {
        $o = Palette_Payment_Settings::sanitize(['enable_c2c' => '1', 'c2c_card_number' => '۶۰۳۷ ۶۹۱۱ ۲۲۳۳ ۴۴۵۵', 'c2c_match_window_hours' => '99999', 'c2c_random_digits' => '7', 'c2c_sheba_number' => 'ir12 3456', 'c2c_title' => '<b>x</b>']);
        $this->assertSame('6037691122334455', $o['c2c_card_number']);
        $this->assertSame(720, $o['c2c_match_window_hours']);
        $this->assertSame(2, $o['c2c_random_digits']);
        $this->assertSame('123456', $o['c2c_sheba_number']);
        $this->assertSame('x', $o['c2c_title']);
        $this->assertNotEmpty($o['c2c_webhook_secret'], 'secret survives a form save');
    }

    public function test_admin_screens_render_without_errors_for_a_shop_manager(): void
    {
        $admin = $this->make_user('administrator'); $admin->add_cap('manage_woocommerce'); wp_set_current_user($admin->ID);
        $this->c2c_order(); $this->app_post($this->deposit(1000000));
        foreach (['settings', 'app', 'receipts', 'deposits', 'patterns', 'events'] as $tab) {
            $_GET['tab'] = $tab;
            ob_start(); Palette_Payment_Admin::render(); $html = ob_get_clean();
            $this->assertStringContainsString('Palette Payment', $html, $tab);
            $this->assertStringNotContainsString('Fatal error', $html, $tab);
        }
        $_GET['tab'] = 'app';
        ob_start(); Palette_Payment_Admin::render(); $html = ob_get_clean();
        $this->assertStringContainsString('data:image/svg+xml', $html, 'QR rendered');
        $this->assertStringContainsString($this->secret(), $html);
    }

    // ---------------------------------------------------------------- hand-over with Palette Panel

    public function test_with_panel_installed_only_this_plugin_owns_gateway_and_routes(): void
    {
        if (!getenv('PP_WITH_PANEL')) { $this->markTestSkipped('run with PP_WITH_PANEL=1'); }
        $this->assertTrue(defined('PALETTE_PAYMENT_VERSION'));
        $gws = array_filter(WC()->payment_gateways()->payment_gateways(), fn($g) => $g->id === 'palette_c2c');
        $this->assertCount(1, $gws);
        $this->assertInstanceOf(Palette_Payment_WC_Gateway::class, array_values($gws)[0], 'the Panel gateway stepped aside');
        $route = rest_get_server()->get_routes()['/palette/v1/bank-sms-webhook'];
        $this->assertSame('Palette_Payment_REST', $route[0]['callback'][0], 'one owner for the webhook route');
        $this->assertSame(200, $this->app_post($this->deposit(1))->get_status());
    }
}
