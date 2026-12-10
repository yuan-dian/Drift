<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Debug\Trace;

use Drift\Async\Failure;
use Drift\Async\Future;
use Drift\Core\AsyncState;
use Drift\Core\Pipeline;

use Drift\Errors;

/**
 * `TaskHost` 后端 B：同步执行 + 队列回贴（默认，永远可用）。
 *
 * ★ 没有后台线程：`run()` 在调用者线程跑完、结果入队，`drain()` 下一帧在 UI 线程取 ⇒
 *   "回调在 UI 线程"平凡成立。诚实边界是 `run()` 仍同步：大响应会短暂停顿，`loading`
 *   态不可见 —— 不要广播假 Loading 来装异步，那会让状态机撒谎。
 * ★ 仍要队列：直调 `$onDone` 会让"回调在 submit() 栈上"成为后端私有事实，换真异步后端时
 *   依赖它的业务会静默出错。队列统一成"提交 → 某一帧拿到结果"，差别只剩快慢 —— 不许改回直调。
 * ★ 换后端是组合根一行的事；本类存在的意义是把端口定下来（页面 / Store / Job 零改动）。
 *
 * @api
 */
final class SyncTaskHost implements TaskHost
{
    /**
     * 同步执行超过这个时长报一条诊断（毫秒）。
     *
     * ★ 用时才报、不启动时警告：后者会对每个没装后端的应用白报，噪音多了就被无视。
     *   判据是事实（真跑了 50ms），不是猜测。50ms ≈ 连掉三帧，更短的用户看不出来。
     */
    private const int SLOW_MS = 50;

    /**
     * 已完成、等 UI 线程取走的结果。
     *
     * ★ 纯 PHP 对象即可（无锁）：`submit()` 与 `drain()` 都在 UI 线程上，没有第二个线程竞争。
     *   线程后端才需要 `mutex + deque`。
     * ★ **交付算法（至少一条 / 剩余回队头 / 不丢）在 `CompletionQueue` 里** ——
     *   三个后端共用那一份，不在本类里再写一遍。
     */
    private CompletionQueue $queue;

    /** 慢任务诊断只报一次（否则每个慢请求一条，日志被刷满就没人看） */
    private bool $slowReported = false;

    /** @var array<int, array{id: int, elapsed: float}> 任务 Future 号 => trace */
    private array $traces = [];

    public function __construct()
    {
        $this->queue = new CompletionQueue();
    }

    public function submit(Job $job): Future
    {
        $future = Future::pending();
        // 归属在**提交时**记：`run()` 之后 `Pipeline::active()` 已经不是"谁提交的"了
        //   （同步后端里恰好不变，但两条路共用一个信封，口径必须同源）。
        $owner = Pipeline::active();

        // ★ `run()` 的异常**在这里就被接住**，变成 `Completion` 的 error 通道 ——
        //   不是"吞掉"：它有去处（`Future::catch()`，或结算时的 Fatal 兜底）。
        //   若让它冒出去，`submit()` 的调用点（往往是 Store 的一个方法）就得处理
        //   后台错误，端口的意义就没了。
        $startedAt = \hrtime(true);
        $value = null;
        $error = null;
        try {
            $value = $job->run();
        } catch (\Throwable $e) {
            $error = $e;
        }
        $this->queue->push(new Completion($value, $error, $future, $owner));

        $costMs = (\hrtime(true) - $startedAt) / 1_000_000;
        $name = $job instanceof NamedJob ? $job->name() : \get_class($job);
        $trace = Trace::asyncSubmit('sync', $name, 0);
        if ($trace > 0) {
            $this->traces[\spl_object_id($future)] = ['id' => $trace, 'elapsed' => $costMs];
            Trace::asyncStart($trace, 0);
        }
        $this->reportIfSlow($job, $costMs);

        return $future;
    }

    /**
     * 同步后端跑了慢任务 ⇒ 报一条诊断（**只报一次**）。
     *
     * ★ 这条诊断存在的理由：`SyncTaskHost` 的诚实边界是"大响应时会短暂停顿"
     *   （见类注释），而停顿在真机上就是**窗口拖不动**。但它是默认后端 ⇒
     *   谁都不会主动换掉它。日志里没有痕迹，问题就永远归因到"这软件慢"。
     *   ★ DIAGNOSTIC 不是错误：`Errors` 只记一笔，不改变执行流（框架不能让
     *   "没装配后端"直接崩 —— 端口承诺永远可用）。
     */
    private function reportIfSlow(Job $job, float $costMs): void
    {
        if ($this->slowReported || $costMs < self::SLOW_MS) {
            return;
        }

        $this->slowReported = true;

        Errors::report(sprintf(
            'SyncTaskHost：任务在 **UI 线程**跑了 %dms（%s）—— 这一帧被它卡住了。'
            . '组合根用 AppScope::setTaskHost(new ProcessTaskHost(...)) 换掉同步后端；'
            . '本诊断只报一次。',
            (int) round($costMs),
            \get_class($job),
        ), Errors::DIAGNOSTIC);
    }

    /**
     * 没有后台活在跑：`submit()` 返回时 `Job::run()` 已经跑完（结果只是"已就绪，等交付"）。
     *
     * ★ 这不是"不支持取消"，是**没有对象可取消**。界面据此不必说"仍在后台运行"。
     */
    public function cancelSupport(): CancelSupport
    {
        return CancelSupport::AlreadyDone;
    }

    /**
     * 已完成、但还没被 `drain()` 取走的结果数。
     *
     * ★ 本后端 `submit()` **同步跑完** ⇒ 这里永远只有"已就绪未回贴"，没有在途。
     *   于是帧时钟只在"有结果等着回贴"时短暂跳一帧，其余时间 UI 线程照样阻塞休眠
     *   —— 同步后端不会让应用变成空转。
     */
    public function pending(): int
    {
        return $this->queue->count();
    }

    /**
     * 本后端**必须**靠每帧 `drain()` 拉 —— 它没有第二个线程可以叫醒 UI。
     *
     * ★ 但它并不因此空转：`submit()` 是同步跑完的 ⇒ `pending()` 只在"结果已就绪、
     *   还没回贴"的那一两帧里大于 0（见上），其余时间帧时钟照样无限期睡。
     *   ⇒ `true` 在这里的代价是**有界的一次**，不是每帧空转的常态。
     */
    public function needsPolling(): bool
    {
        return true;
    }

    public function drain(callable $onEach, ?int $budgetMs = null): void
    {
        if ($this->queue->isEmpty()) {
            return;
        }

        // ★ 预算基准点只取一次（三段共用，否则是预算的三倍）；换算式见
        //   `CompletionQueue::deadline()`（三个后端同一处）。
        $deadline = CompletionQueue::deadline($budgetMs);
        $traced = function (Completion $completion) use ($onEach): void {
            $key = \spl_object_id($completion->future);
            $record = $this->traces[$key] ?? null;
            if ($record !== null) {
                unset($this->traces[$key]);
                $error = $completion->error;
                Trace::asyncSettle(
                    $record['id'],
                    $error === null ? AsyncState::OK : AsyncState::FAILED,
                    $error === null ? '' : Failure::codeOf($error),
                    $record['elapsed'],
                );
            }
            $onEach($completion);
        };

        // ★ 三条规则（至少交一条 / 剩余回队头 / 回调抛异常也不丢）全在
        //   `CompletionQueue::drain()` —— 三个后端共用**同一份**算法。
        $this->queue->drain($traced, $deadline);
    }

    /**
     * 同步后端没有后台资源：`submit()` 返回时 `Job::run()` 已跑完，只剩"已就绪、
     * 等交付"的结果 —— 它随进程退出消失，不需要显式清理。
     */
    public function shutdown(): void
    {
    }
}
