<?php

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Database_Schema {

    public static function apply(string ...$statements): bool {
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

        dbDelta($statements);

        // dbDelta reports planned changes even when SQL execution fails.
        return dbDelta($statements, false) === [];
    }
}
