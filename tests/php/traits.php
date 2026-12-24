<?php
/**
 * Helpers shared by several test classes (loaded by bootstrap.php).
 */

use Brain\Monkey\Functions;

/** Captures what WC_Multi_Store_Logger writes. */
trait WC_Multi_Store_Captures_Logs
{
    private object $logSink;

    private function captureLogs(): void
    {
        $this->logSink = new class {
            /** @var list<array{0: string, 1: string}> */
            public array $lines = [];

            public function log(string $level, string $message, array $context = []): void
            {
                $this->lines[] = [$level, $message];
            }
        };
        Functions\when('wc_get_logger')->justReturn($this->logSink);
    }

    private function loggedMessages(): array
    {
        return array_column($this->logSink->lines, 1);
    }
}

/** Swaps a mock into WC_MSS()->queue_manager. */
trait WC_Multi_Store_Mocks_Queue_Manager
{
    /** The real queue manager, for tests that restore it in tearDown(). */
    private ?WC_Multi_Store_Queue_Manager $originalQueueManager = null;

    private function mockQueueManager(): \Mockery\MockInterface
    {
        $this->originalQueueManager ??= WC_MSS()->queue_manager;
        $queue = \Mockery::mock(WC_Multi_Store_Queue_Manager::class);
        WC_MSS()->queue_manager = $queue;

        return $queue;
    }
}

/** Records the destructive calls of the category deletion sync. */
trait WC_Multi_Store_Captures_Deletion_Effects
{
    use WC_Multi_Store_Captures_Logs;

    private array $deletedPosts = [];
    private array $recategorized = [];

    private function captureSideEffects(): void
    {
        $this->captureLogs();
        $this->deletedPosts = [];
        $this->recategorized = [];
        Functions\when('wp_delete_post')->alias(function ($id) {
            $this->deletedPosts[] = $id;
            return true;
        });
        Functions\when('wp_set_object_terms')->alias(function ($id) {
            $this->recategorized[] = $id;
            return [];
        });
    }
}

/** Returns what a view callback echoes. */
trait WC_Multi_Store_Captures_Output
{
    private function capture(callable $fn): string
    {
        ob_start();
        try {
            $fn();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }
}

/** Approvals kept in memory, with the same contract as the database store. */
class WC_MSS_Test_Memory_Stock_Approvals extends WC_Multi_Store_Stock_Approvals
{
    /** @var array<int, array<string, mixed>> */
    public array $rows = [];
    public bool $failCreate = false;
    private int $next = 1;

    public function create(string $store_url, int $remote_order_id, string $action, string $status, string $order_status, array $lines, string $note = '', int $refund_id = 0): int|false
    {
        if ($this->failCreate) {
            return false;
        }
        if ($this->find_for_order($store_url, $remote_order_id, $action, $refund_id) !== null) {
            return 0;
        }
        $id = $this->next++;
        $this->rows[$id] = [
            'id' => $id, 'store_url' => $store_url, 'remote_order_id' => $remote_order_id, 'action' => $action, 'refund_id' => $refund_id,
            'status' => $status, 'order_status' => $order_status, 'lines' => $lines, 'note' => $note,
            'message' => '', 'decided_by' => null,
        ];
        return $id;
    }

    public function find(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function find_for_order(string $store_url, int $remote_order_id, string $action, int $refund_id = 0): ?array
    {
        foreach ($this->rows as $row) {
            if ($row['store_url'] === $store_url && $row['remote_order_id'] === $remote_order_id && $row['action'] === $action && $row['refund_id'] === $refund_id) {
                return $row;
            }
        }
        return null;
    }

    public function transition(int $id, string $from, string $to, string $message = '', ?int $user_id = null): bool
    {
        if (($this->rows[$id]['status'] ?? null) !== $from) {
            return false;
        }
        $this->rows[$id]['status'] = $to;
        if (in_array($to, [self::STATUS_APPLIED, self::STATUS_REJECTED, self::STATUS_FAILED], true)) {
            $this->rows[$id]['message'] = $message;
            $this->rows[$id]['decided_by'] = $user_id;
        }
        return true;
    }

    public function set_lines(int $id, array $lines): bool
    {
        $this->rows[$id]['lines'] = $lines;
        return true;
    }

    public function get_list(string $status = '', int $limit = 50, int $offset = 0): array
    {
        return array_values(array_filter($this->rows, fn($r) => $status === '' || $r['status'] === $status));
    }

    public function count(string $status = ''): int
    {
        return count($this->get_list($status));
    }
}
