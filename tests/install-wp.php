<?php
/** One-off: installs a clean WordPress into the (empty) test database. Run by the bootstrap. */
define('WP_INSTALLING', true);
require __DIR__ . '/wp-constants.php';
require ABSPATH . 'wp-settings.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';

if (!is_blog_installed()) {
    wp_install('Palette Tests', 'admin', 'admin@example.test', true, '', 'password');
}
update_option('active_plugins', array_values(array_filter(['woocommerce/woocommerce.php', getenv('PP_WITH_PANEL') ? 'palette-panel/palette-panel.php' : null, 'palette-payment/palette-payment.php'])));
update_option('permalink_structure', '/%postname%/');
$themes = array_keys(wp_get_themes());
if ($themes) { switch_theme($themes[0]); }
echo "WordPress installed in " . DB_NAME . "\n";
