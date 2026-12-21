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
