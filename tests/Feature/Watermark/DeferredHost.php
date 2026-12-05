<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Feature\Watermark;

use Drift\App\Job;
use Drift\App\TaskHost;
use Drift\Async\Future;
use PHPUnit\Framework\TestCase;

/**
 * 可控 `TaskHost`：每个任务回一条 `Future::pending()`，由测试逐趟交付。
 *
 * 与 `RecordingTaskHost` 的差别只在"何时结算" —— 那个测提交顺序，这个测中间态。
 *
 * ★ 住在独立文件是因为 `StoreSettledEffectsTest` 与 `BusyGateTest` 都用它。定义留在
 *   前者尾部时，后者单跑整文件 4 个用例全报 `Class not found`。
 */
final class DeferredHost implements TaskHost
{
    /** @var list<array{job: Job, future: Future}> */
    public array $queue = [];

    public function submit(Job $job): Future
    {
        $future = Future::pending();
        $this->queue[] = ['job' => $job, 'future' => $future];

        return $future;
    }

    public function futureAt(int $index): Future
    {
        TestCase::assertArrayHasKey($index, $this->queue, '没有第 ' . $index . ' 个任务');

        return $this->queue[$index]['future'];
    }

    public function nameAt(int $index): string
    {
        TestCase::assertArrayHasKey($index, $this->queue, '没有第 ' . $index . ' 个任务');

        return \get_class($this->queue[$index]['job']);
    }

    public function countOf(string $class): int
    {
        $n = 0;
        foreach ($this->queue as $entry) {
            if (\get_class($entry['job']) === $class) {
                ++$n;
            }
        }

        return $n;
    }

    public function cancelSupport(): \Drift\App\CancelSupport
    {
        // 假后端同步交付（Future 要么已结算、要么由测试手动结算）⇒ 没有在跑的活
        return \Drift\App\CancelSupport::AlreadyDone;
    }

    public function pending(): int
    {
        return \count($this->queue);
    }

    public function needsPolling(): bool
    {
        return false;
    }

    public function drain(callable $onEach, ?int $budgetMs = null): void
    {
    }

    public function shutdown(): void
    {
    }
}
