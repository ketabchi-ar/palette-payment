<?php
/**
 * Shared WordPress constants for the isolated test environment.
 *
 * The suite NEVER touches your real site database: it uses its own database
 * (default `palette_tests`) and its own wp-content directory. Override with env vars:
 *   PALETTE_TEST_DB_HOST (default 127.0.0.1:10044 = Local's MySQL port for test-wp)
 *   PALETTE_TEST_DB_USER / PALETTE_TEST_DB_PASS / PALETTE_TEST_DB_NAME
 *   PALETTE_TEST_WP_PATH (WordPress core directory containing wp-settings.php)
 */
$palette_plugin_dir = dirname(__DIR__);
$wp_path = getenv('PALETTE_TEST_WP_PATH') ?: dirname($palette_plugin_dir, 3);
$wp_path = rtrim($wp_path, '/') . '/';

if (!is_readable($wp_path . 'wp-settings.php')) {
    fwrite(STDERR, "WordPress core not found at {$wp_path} (set PALETTE_TEST_WP_PATH).\n");
    exit(1);
}

$db_name = getenv('PALETTE_TEST_DB_NAME') ?: (getenv('PP_WITH_PANEL') ? 'palette_payment_panel_tests' : 'palette_payment_tests');
if (!preg_match('/_tests?$/', $db_name)) {
    // Safety net: the bootstrap DROPs this database on a fresh install.
    fwrite(STDERR, "Refusing to use database '{$db_name}': its name must end in _test or _tests.\n");
    exit(1);
}

define('ABSPATH', $wp_path);
define('DB_NAME', $db_name);
define('DB_USER', getenv('PALETTE_TEST_DB_USER') ?: 'root');
define('DB_PASSWORD', getenv('PALETTE_TEST_DB_PASS') !== false ? getenv('PALETTE_TEST_DB_PASS') : 'root');
/**
 * Local by Flywheel only lets MySQL root in over the site's unix socket. Find the socket of the
 * site that contains this plugin (via Local's sites.json) unless PALETTE_TEST_DB_HOST is set.
 * Format for sockets (WordPress style): "localhost:/path/to/mysqld.sock".
 */
$palette_db_host = getenv('PALETTE_TEST_DB_HOST');
if (!$palette_db_host) {
    $palette_db_host = '127.0.0.1:3306';
    $local_dir = (getenv('HOME') ?: '') . '/Library/Application Support/Local';
    $sites = is_readable($local_dir . '/sites.json') ? json_decode(file_get_contents($local_dir . '/sites.json'), true) : null;
    if (is_array($sites)) {
        foreach ($sites as $id => $site) {
            $path = str_replace('~', getenv('HOME') ?: '', $site['path'] ?? '');
            if ($path !== '' && strpos($wp_path, rtrim($path, '/') . '/') === 0) {
                $sock = $local_dir . '/run/' . $id . '/mysql/mysqld.sock';
                if (file_exists($sock)) { $palette_db_host = 'localhost:' . $sock; }
            }
        }
    }
}
define('DB_HOST', $palette_db_host);
define('DB_CHARSET', 'utf8mb4');
define('DB_COLLATE', '');
foreach (['AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $k) {
    define($k, 'palette-test-' . strtolower($k));
}
$table_prefix = 'wppp_';

define('WP_HOME', 'http://palette-tests.test');
define('WP_SITEURL', 'http://palette-tests.test');
define('WP_DEBUG', true);
define('WP_DEBUG_DISPLAY', false);
define('WP_DEBUG_LOG', false);
define('DISABLE_WP_CRON', true);
define('WP_AUTO_UPDATE_CORE', false);
define('AUTOMATIC_UPDATER_DISABLED', true);

// Own content dir (uploads etc.), but load plugins from the real plugins folder.
$palette_content = $palette_plugin_dir . '/tests/.wp-content';
if (!is_dir($palette_content . '/uploads')) {
    mkdir($palette_content . '/uploads', 0777, true);
}
// WordPress expects a themes dir; reuse the site's (read-only symlink) so block-theme checks don't warn.
if (!file_exists($palette_content . '/themes') && is_dir(dirname($palette_plugin_dir, 2) . '/themes')) {
    @symlink(dirname($palette_plugin_dir, 2) . '/themes', $palette_content . '/themes');
}
define('WP_CONTENT_DIR', $palette_content);
define('WP_CONTENT_URL', 'http://palette-tests.test/wp-content');
// PALETTE_TEST_PLUGINS_DIR lets you run the suite against an UNZIPPED RELEASE package instead of this working copy.
define('WP_PLUGIN_DIR', rtrim(getenv('PALETTE_TEST_PLUGINS_DIR') ?: dirname($palette_plugin_dir), '/'));
define('WP_PLUGIN_URL', 'http://palette-tests.test/wp-content/plugins');

$_SERVER['HTTP_HOST']   = 'palette-tests.test';
$_SERVER['SERVER_NAME'] = 'palette-tests.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
