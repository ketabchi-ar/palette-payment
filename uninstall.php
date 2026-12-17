<?php
/** Removing the plugin keeps payment data (orders, receipts, deposits). Only the small options are removed. */
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('palette_payment_log');
delete_option('palette_payment_db');
delete_option('palette_payment_imported_from_panel');
// Settings (incl. the pairing secret) and the tables are kept on purpose: reinstalling must not break paired phones.
// Delete them yourself only if you are leaving card-to-card for good:
//   delete_option('palette_payment_settings');  DROP TABLE {prefix}palette_card_sms;
