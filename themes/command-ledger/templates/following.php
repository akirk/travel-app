<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Render-local theme choice.
$follow_ledger_theme = true;
require TRAVEL_APP_PLUGIN_DIR . 'templates/following.php';
