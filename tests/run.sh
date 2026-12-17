#!/usr/bin/env bash
# Palette Payment tests (real WordPress + WooCommerce, throw-away database).
#   tests/run.sh                  # Palette Payment alone
#   PP_WITH_PANEL=1 tests/run.sh  # together with Palette Panel (hand-over test)
# Needs the same environment variables as Palette Panel's suite (PALETTE_TEST_WP_PATH, _DB_HOST, _PLUGINS_DIR ...).
cd "$(dirname "$0")/.." || exit 1
PHPUNIT="${PHPUNIT:-../palette-panel/tests/bin/phpunit.phar}"
exec php "$PHPUNIT" -c phpunit.xml.dist "$@" 2> >(grep -v 'wp_is_block_theme\|^PHP Notice' >&2)
