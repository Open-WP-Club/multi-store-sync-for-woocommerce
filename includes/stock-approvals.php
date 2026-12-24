<?php
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table name is fixed; every value uses a placeholder. Approvals are decisions about stock and must always be read live.
/**
 * Stock changes requested by orders on remote stores
 *
 * Every stock change an order on a remote store asks for is recorded here:
 * a deduction when the order is placed, a return when it is cancelled or
 * refunded, and one per partial refund. A change applied automatically is
 * recorded as applied; one that needs a person waits here as pending until it
 * is approved or rejected. One row per store, order, kind of change and
 * refund also stops a change from being applied twice.
 *
 * @package WC_Multi_Store_Sync
 */

if (!defined('ABSPATH')) {
    exit;
}

class WC_Multi_Store_Stock_Approvals {

    private const string TABLE_NAME = 'wc_mss_stock_approvals';

    public const string ACTION_DEDUCT = 'deduct';
    public const string ACTION_RESTOCK = 'restock';
    /** An order edited after its stock was taken: more of a product, or a product added. */
    public const string ACTION_EDIT_DEDUCT = 'edit_deduct';
    /** An order edited after its stock was taken: less of a product, or a product removed. */
    public const string ACTION_EDIT_RESTOCK = 'edit_restock';

    public const array RETURN_ACTIONS = [self::ACTION_RESTOCK, self::ACTION_EDIT_RESTOCK];

    public const string STATUS_PENDING = 'pending';
    public const string STATUS_PROCESSING = 'processing';
    public const string STATUS_APPLIED = 'applied';
    public const string STATUS_REJECTED = 'rejected';
    public const string STATUS_FAILED = 'failed';

    public const array STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_PROCESSING,
        self::STATUS_APPLIED,
        self::STATUS_REJECTED,
        self::STATUS_FAILED,
    ];

    public static function create_table(): bool {
        global $wpdb;

        $table = $wpdb->prefix . self::TABLE_NAME;
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            store_url varchar(500) NOT NULL,
            store_url_hash char(32) NOT NULL,
            remote_order_id bigint(20) unsigned NOT NULL,
            action varchar(20) NOT NULL,
            refund_id bigint(20) unsigned NOT NULL DEFAULT 0,
            status varchar(20) NOT NULL DEFAULT 'pending',
            order_status varchar(50) NOT NULL DEFAULT '',
            items longtext NOT NULL,
            note text DEFAULT NULL,
            message text DEFAULT NULL,
            created_at datetime NOT NULL,
            decided_at datetime DEFAULT NULL,
            decided_by bigint(20) unsigned DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idx_order_action (store_url_hash, remote_order_id, action, refund_id),
            KEY idx_status_created (status, created_at)
        ) {$charset_collate};";

        return WC_Multi_Store_Database_Schema::apply($sql);
    }

    /**
     * Stock changes waiting for approval, or 0 while the webhook receiver is off
     */
    public static function waiting_count(): int {
        if (empty(WC_Multi_Store_Settings::get_webhook_settings()['enabled'])) {
            return 0;
        }
        return (new self())->count(self::STATUS_PENDING);
    }

    private function table(): string {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_NAME;
    }

    /**
     * Record a stock change for an order
     *
     * @param list<array{product_id: int, sku: string, quantity: int, name?: string}> $lines
     * @param int $refund_id The remote refund a partial return comes from, or the number of the
     *                       edit an order edit comes from; 0 for a whole order
     * @return int The new row ID, 0 when the order already has this kind of change, false on a database error
     */
    public function create(string $store_url, int $remote_order_id, string $action, string $status, string $order_status, array $lines, string $note = '', int $refund_id = 0): int|false {
        global $wpdb;

        $encoded = wp_json_encode($lines);
        if ($encoded === false) {
            return false;
        }

        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$this->table()}
                (store_url, store_url_hash, remote_order_id, action, refund_id, status, order_status, items, note, created_at)
             VALUES (%s, %s, %d, %s, %d, %s, %s, %s, %s, %s)",
            $store_url,
            md5($store_url),
            $remote_order_id,
            $action,
            $refund_id,
            $status,
            $order_status,
            $encoded,
            $note,
            current_time('mysql', true)
        ));

        if ($inserted === false) {
            return false;
        }
        return $inserted === 1 ? (int) $wpdb->insert_id : 0;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table()} WHERE id = %d", $id), ARRAY_A);
        return is_array($row) ? self::decode($row) : null;
    }

    /** @return array<string, mixed>|null */
    public function find_for_order(string $store_url, int $remote_order_id, string $action, int $refund_id = 0): ?array {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE store_url_hash = %s AND remote_order_id = %d AND action = %s AND refund_id = %d",
            md5($store_url),
            $remote_order_id,
            $action,
            $refund_id
        ), ARRAY_A);
        return is_array($row) ? self::decode($row) : null;
    }

    /**
     * Move a row from one status to another, only if nobody else has moved it first
     */
    public function transition(int $id, string $from, string $to, string $message = '', ?int $user_id = null): bool {
        global $wpdb;

        if (in_array($to, [self::STATUS_APPLIED, self::STATUS_REJECTED, self::STATUS_FAILED], true)) {
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->table()}
                 SET status = %s, message = %s, decided_at = %s, decided_by = %d
                 WHERE id = %d AND status = %s",
                $to,
                $message,
                current_time('mysql', true),
                (int) $user_id,
                $id,
                $from
            ));
        } else {
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$this->table()} SET status = %s WHERE id = %d AND status = %s",
                $to,
                $id,
                $from
            ));
        }

        return $updated === 1;
    }

    /**
     * Replace the lines of a change, for a refund whose products could only be read later
     *
     * @param list<array{product_id: int, sku: string, quantity: int, name?: string}> $lines
     */
    public function set_lines(int $id, array $lines): bool {
        global $wpdb;
        $encoded = wp_json_encode($lines);
        if ($encoded === false) {
            return false;
        }
        return $wpdb->query($wpdb->prepare("UPDATE {$this->table()} SET items = %s WHERE id = %d", $encoded, $id)) !== false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get_list(string $status = '', int $limit = 50, int $offset = 0): array {
        global $wpdb;

        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$this->table()} WHERE status = %s ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
                $status,
                $limit,
                $offset
            ), ARRAY_A);
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$this->table()} ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d",
                $limit,
                $offset
            ), ARRAY_A);
        }

        return is_array($rows) ? array_map(self::decode(...), $rows) : [];
    }

    public function count(string $status = ''): int {
        global $wpdb;

        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$this->table()} WHERE status = %s", $status));
        }
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$this->table()}");
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function decode(array $row): array {
        $lines = json_decode((string) ($row['items'] ?? ''), true);
        $row['lines'] = is_array($lines) ? $lines : [];
        unset($row['items']);
        $row['id'] = (int) $row['id'];
        $row['remote_order_id'] = (int) $row['remote_order_id'];
        $row['refund_id'] = (int) ($row['refund_id'] ?? 0);
        return $row;
    }
}
