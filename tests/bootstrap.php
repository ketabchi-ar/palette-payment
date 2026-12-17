<?php
/**
 * PHPUnit bootstrap: boots a real WordPress + WooCommerce + Palette Panel against a
 * dedicated, disposable database. Slow part (install) happens once; later runs reuse it.
 * Force a clean install with PALETTE_TEST_FRESH=1.
 */
require __DIR__ . '/wp-constants.php';

// ---- 1. (Re)create the isolated database if needed --------------------------------
mysqli_report(MYSQLI_REPORT_OFF);
[$host, $port] = array_pad(explode(':', DB_HOST, 2), 2, 3306);
if (strpos((string) $port, '/') === 0) {            // "localhost:/path/to/mysqld.sock"
    $link = @new mysqli($host, DB_USER, DB_PASSWORD, '', 0, $port);
} else {
    $link = @new mysqli($host, DB_USER, DB_PASSWORD, '', (int) $port);
}
if ($link->connect_errno) {
    fwrite(STDERR, "Cannot reach MySQL at " . DB_HOST . ": {$link->connect_error}\n"
        . "Start the Local site (or set PALETTE_TEST_DB_HOST / _USER / _PASS).\n");
    exit(1);
}
$ready = false;
if (!getenv('PALETTE_TEST_FRESH')) {
    $r = $link->query("SELECT option_value FROM `" . DB_NAME . "`.`{$table_prefix}options` WHERE option_name='palette_tests_ready'");
    $ready = $r && $r->num_rows === 1;
}
if (!$ready) {
    $link->query('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $link->query('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4');
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/install-wp.php') . ' 2>&1';
    passthru($cmd, $code);
    if ($code !== 0) {
        fwrite(STDERR, "WordPress install failed.\n");
        exit(1);
    }
}
$link->close();

// ---- 2. Boot WordPress for real ---------------------------------------------------
$GLOBALS['table_prefix'] = $table_prefix;
require ABSPATH . 'wp-settings.php';

if (!class_exists('WooCommerce') || !class_exists('Palette_Payment_Settings')) {
    fwrite(STDERR, "WooCommerce and Palette Payment must both be loadable from " . WP_PLUGIN_DIR . "\n");
    exit(1);
}

// ---- 3. One-time plugin installation ----------------------------------------------
if (!get_option('palette_tests_ready')) {
    WC_Install::install();
    if (class_exists('Palette_Panel_Activator')) { Palette_Panel_Activator::activate(); update_option('palette_panel_db_version', PALETTE_PANEL_VERSION); }
    Palette_Payment_Settings::install();
    update_option('palette_tests_ready', 1);
}

// ---- 4. Test-friendly runtime tweaks ----------------------------------------------
add_filter('wp_doing_ajax', '__return_true');            // wp_send_json_* -> wp_die()
add_filter('send_auth_cookies', '__return_false');       // no cookies/headers in CLI
add_filter('wp_die_ajax_handler', function () {
    return function () { throw new Palette_Test_Die('wp_die'); };
});
add_filter('upload_dir', function ($d) { return $d; });
add_filter('pre_wp_mail', '__return_true');              // never send mail
// Never hit the network from a unit test.
add_filter('pre_http_request', function ($pre, $args, $url) {
    return $pre ?: new WP_Error('palette_tests_no_network', 'Network disabled in tests: ' . $url);
}, 1, 3);

class Palette_Test_Die extends Exception {}

// Admin-only helpers the tests need (wp_delete_user, file handling, plugin API).
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
require_once ABSPATH . 'wp-admin/includes/screen.php';
require_once ABSPATH . 'wp-admin/includes/template.php';

require __DIR__ . '/class-pp-testcase.php';
