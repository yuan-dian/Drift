<?php
declare(strict_types=1);

namespace Drift\Dev\Tests\Unit\App;

use Drift\App\Io\AsyncHttp;
use Drift\App\Io\SettleQueue;
use Drift\App\Io\HttpTransport;
use Drift\App\Completion;
use Drift\App\PumpHost;
use Drift\App\TaskDispatch;
use Drift\App\PumpHostHost;
use Drift\Async\Future;
use Drift\Core\Pipeline;
use Drift\Dev\Tests\Support\SmokeTestCase;
use Drift\Diagnostics;
use Drift\Errors;

/**
 * `PumpHost` 对异步 HTTP 的**接线面**：pumpIo 推进、hasPolledAsync 续帧。
 *
 * 钉两件会静默挂死的事：
 * - `io === null` 不能挡住 http pump（自定义 attach 可能出现这个组合）；
 * - 帧内后端有在途 ⇒ hasPolledAsync 为真 ⇒ 帧末继续上膛。
 */
final class AsyncHttpPumpTest extends SmokeTestCase
{
    public function testForeignCompletionIsSettledInItsOwnersFrame(): void
    {
        // 后台结果队列是进程一份：窗口 A 的帧抽到窗口 B 的任务完成项时，
        //   必须转给 B 的帧结算（否则 B 的 `then` / `setState` 跑在 A 的 settle 段里）。
        $queue = new SettleQueue();
        $windowA = new Pipeline();
        $windowB = new Pipeline();
        $future = Future::pending();
        $got = null;
        $future->then(static function (mixed $value) use (&$got): void { $got = $value; });

        $host = new OneShotTaskHost(new Completion('done', null, $future, $windowB));
        $pumpsA = new PumpHost(new StubPumpHost(), $windowA, $queue);
        $pumpsA->attach($host, null, null);
        $pumpsB = new PumpHost(new StubPumpHost(), $windowB, $queue);
        $pumpsB->attach(null, null, null);

        $requestsB = $windowB->frameRequestCount();
        $pumpsA->pumpTasks();
        check('归属别的窗 ⇒ 本轮不结算', !$future->isDone() && $got === null, 'done=' . var_export($future->isDone(), true));
        check('转入队列并唤醒归属窗', $queue->count() === 1 && $windowB->frameRequestCount() === $requestsB + 1,
            'queued=' . $queue->count() . ' req B=' . ($windowB->frameRequestCount() - $requestsB));

        $pumpsB->pumpIo(); // B 的帧：本窗没挂 io / http 也要把队列出空
        check('归属窗的帧才结算', $future->isDone() && $got === 'done', var_export($got, true));

        $this->flushChecks();
    }

    public function testClosedOwnerCompletionIsDropped(): void
    {
        // 归属窗已销毁 ⇒ 那条 Future 没人再等：丢，不 reject（reject 会撞"未接的失败即 Fatal"）。
        Diagnostics::reset();
        $queue = new SettleQueue();
        $windowA = new Pipeline();
        $closed = new Pipeline();
        $future = Future::pending();
        $settled = false;
        $future->then(static function () use (&$settled): void { $settled = true; });
        $future->catch(static function () use (&$settled): void { $settled = true; });

        $host = new OneShotTaskHost(new Completion('x', null, $future, $closed));
        $closed->close();
        $pumpsA = new PumpHost(new StubPumpHost(), $windowA, $queue);
        $pumpsA->attach($host, null, null);

        $before = \count(Errors::recentDiagnostics());
        $pumpsA->pumpTasks();
        check('死窗的完成项直接丢（不入队、不结算）', $queue->count() === 0 && !$future->isDone() && !$settled,
            'queued=' . $queue->count() . ' done=' . var_export($future->isDone(), true));

        $ring = \array_slice(Errors::recentDiagnostics(), $before);
        check(
            '第二条路也留痕（[DX] settle/abandoned-owner，与队列同一句）',
            \count($ring) === 1 && \str_contains($ring[0], 'settle/abandoned-owner'),
            \json_encode($ring, \JSON_UNESCAPED_UNICODE),
        );

        // 反证：入队之后归属窗才关 —— 关窗那一刻就清，活窗连一帧都不用跑。
        //   靠"活窗 drain"在这条路上等于靠得住，但最后一窗关掉后没有那个活窗。
        $late = new Pipeline();
        $queue->push($late, static function (): void {
        });
        $late->close();
        check(
            '关窗即清（活窗不必替死窗跑帧）',
            $queue->count() === 0 && !$pumpsA->hasPolledAsync(),
            'queued=' . $queue->count() . ' polled=' . var_export($pumpsA->hasPolledAsync(), true),
        );

        $this->flushChecks();
    }

    public function testPumpRunsEvenWithoutIoPoller(): void
    {
        $transport = new CountingTransport();
        $http = new AsyncHttp(TaskDispatch::sync(), $transport);
        $pumps = new PumpHost(new StubPumpHost(), new Pipeline());
        $pumps->attach(null, null, $http); // io = null，http ≠ null

        $pumps->pumpIo();

        check('pumpIo · io 未挂载也推进 http（否则在途永不结算）', $transport->pumps === 1, 'pump 次数=' . $transport->pumps);
        check('hasPolledAsync · 无在途时为假', !$pumps->hasPolledAsync(), '有在途=' . ($pumps->hasPolledAsync() ? 'yes' : 'no'));

        $transport->inflight = 1;
        check('hasPolledAsync · 帧内有在途时为真（保持帧时钟上膛）', $pumps->hasPolledAsync(), '有在途=' . ($pumps->hasPolledAsync() ? 'yes' : 'no'));

        $this->flushChecks();
    }
}

/** 只计数的传输后端 */
final class CountingTransport implements HttpTransport{
    public int $pumps = 0;

    public int $inflight = 0;

    public function submit(string $method, string $url, array $opts): Future
    {
        return Future::pending();
    }

    public function pump(): void
    {
        $this->pumps = $this->pumps + 1;
    }

    public function inFlight(): int
    {
        return $this->inflight;
    }
}

/** 最小宿主：pumpIo 只用它做 UI 线程断言 */
final class StubPumpHost implements PumpHostHost
{
    public function assertUiThread(string $where): void
    {
    }

    public function lastTimestampMs(): float
    {
        return 0.0;
    }

    public function lastInputMs(): float
    {
        return 0.0;
    }

    public function frameBudgetMs(): float
    {
        return 16.7;
    }
}

/**
 * 只交付**一条**预设完成事件的 TaskHost。
 *
 * 用它造"别的窗 / 已死窗"的完成项：真后端的归属由 submit 时的 `Pipeline::active()`
 * 决定，这里直接给信封，判的是 `PumpHost::complete()` 那条路由。
 */
final class OneShotTaskHost implements \Drift\App\TaskHost
{
    public function __construct(private ?Completion $one)
    {
    }

    public function submit(\Drift\App\Job $job): Future
    {
        return Future::pending();
    }

    public function cancelSupport(): \Drift\App\CancelSupport
    {
        return \Drift\App\CancelSupport::AlreadyDone;
    }

    public function pending(): int
    {
        return $this->one === null ? 0 : 1;
    }

    public function needsPolling(): bool
    {
        return true;
    }

    public function drain(callable $onEach, ?int $budgetMs = null): void
    {
        $one = $this->one;
        $this->one = null;
        if ($one !== null) {
            $onEach($one);
        }
    }

    public function shutdown(): void
    {
    }
}
