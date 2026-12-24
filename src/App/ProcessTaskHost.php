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
 * `TaskHost` 后端 —— 常驻子进程池：真后台、真隔离、跑的是 AOT 代码。
 *
 * UI 进程通过 JSON Lines 把任务写进 worker 的 stdin，每帧 `drain()` 非阻塞看一眼回复。
 * 多个 worker 进程 = 并发（进程内是串行的）；默认 `maxWorkers = 1` 即串行。
 *
 * @api
 */
final class ProcessTaskHost implements TaskHost
{
    /**
     * 一次最多读多少字节（64K ≈ 数百条小回复，或大半条大回复）。
     *
     * ★ 不再按"每帧只读一块"做吞吐限制：帧预算限制的是**本帧花多少时间**，
     *   不是一次能搬多少字节（旧值 8K 让 1MB 回复摊成 ~128 帧 ≈ 2s）。
     */
    private const int READ_CHUNK = 65536;

    /**
     * 单次 drain() 里每个 worker 最多读几块（硬上限 4MB / 帧 / worker）。
     *
     * 预算是软闸（deadline）；这个上限防「无限预算」（测试直调 `drain(null)`）
     * 时被持续产出的 worker 拖住整帧。
     */
    private const int MAX_READ_CHUNKS = 64;

    /**
     * 单次 pumpOutbox() 里每个 worker 最多写几轮（硬上限）。
     *
     * 与读侧 `MAX_READ_CHUNKS` 同量级：写侧也要在预算内循环写，不能按「每帧只
     * 一次 fwrite」把大参数线性摊成几十帧；上限防无限预算时拖住整帧。
     */
    private const int MAX_WRITE_ROUNDS = 64;

    /**
     * 在跑的 worker 池。
     *
     * 索引自增、不重用：否则老 worker 的迟到回复会被算到新 worker 头上（错误归属错乱）。
     *
     * `outbox` = 还没写进 stdin 的字节（非阻塞写 + 部分写续写；见 `pumpOutbox()`）。
     *
     * @var array<int, array{proc: mixed, in: mixed, out: mixed, err: mixed, buffer: string, stderr: string, outbox: string}>
     */
    private array $workers = [];

    /**
     * 已发出、等回复的任务（`worker` = 记在哪个 worker 名下，用于挑空闲）。
     *
     * `limitMs` = 这条任务生效的墙钟上限（`0` ⇒ 用 Host 默认；见 {@see TimedJob}）。
     *
     * @var array<int, array{future: Future, worker: int, name: string, limitMs: int, owner: ?Pipeline, startedAt: int}>
     */
    private array $inflight = [];

    /**
     * 还没发出去的任务（没有空闲 worker / worker 没起好）。
     *
     * `name` 不是为了发送（`line` 里已有），是为了超时 / 诊断时少解一次 JSON。
     *
     * @var list<array{id: int, name: string, line: string, future: Future, limitMs: int, owner: ?Pipeline}>
     */
    private array $queue = [];

    /**
     * **当场就失败**的任务（不是 `NamedJob` / 名字没注册 / 参数转不了 JSON）。
     *
     * 不进 `$queue`（永远发不出去），也不在 `submit()` 里直接 `reject()`（会让"刚提交就 Fatal"）；
     * 入此队列，由 `drain()` 在帧内结算，与真任务失败时序一致。
     * 交付算法（至少一条 / 剩余回队头 / 回调抛异常也不丢）在 {@see CompletionQueue}。
     */
    private CompletionQueue $failed;

    private int $seq = 0;

    /** @var array<int, array{id: int, startedAt: int}> Future 号 => trace */
    private array $traces = [];

    /** 上次 reap() 的时刻（µs，hrtime 单调）—— 空闲期降频用 */
    private int $lastReapUs = 0;

    /** 空闲期 reap 的最小间隔（500ms ≈ 33 帧） */
    private const int REAP_IDLE_INTERVAL_US = 500_000;

    /** worker 索引发号器（只增不减，见 $workers 的注释） */
    private int $workerSeq = 0;

    /** 池上限（1 = 串行） */
    private readonly int $maxWorkers;

    /**
     * **未声明** `TimedJob` 的任务的墙钟上限（毫秒，`0` = 不设上限）。
     *
     * 从**派发给 worker** 那一刻起算（排队等空闲不是"卡住"）；默认开（30s）——
     * 否则一条卡死的任务会让 `Future` 永不结算、UI 永远转圈且没有任何报错。
     * 声明了 `TimedJob::timeoutMs()` 的任务按自己的数走（批量上传 / 下载远超 30s）。
     *
     * @api
     */
    private readonly int $requestTerminateMs;

    /**
     * @param list<string> $command worker 的启动命令（如 [$exe, '--drift-worker']）
     * @param array<string, callable(array<string, mixed>): Job> $registry
     *        名字 → 重建工厂（须与 worker 侧 `ProcessWorker::serve()` 注册表一致）。
     * @param int $maxWorkers 池上限（默认 1 = 串行）。>1 才可能真并行，满载排队，不会无界起进程。
     * @param int $requestTerminateMs **未声明** `TimedJob` 的任务的墙钟上限（毫秒，`0` = 不设上限）。默认 30_000。
     *
     * @api
     */
    public function __construct(
        private readonly array $command,
        array $registry,
        int $maxWorkers = 1,
        int $requestTerminateMs = 30_000,
    ) {
        if ($maxWorkers < 1) {
            Errors::report('ProcessTaskHost：maxWorkers 必须 ≥ 1（给的是 ' . $maxWorkers . '）');
            $maxWorkers = 1;
        }
        $this->maxWorkers = $maxWorkers;
        $this->failed = new CompletionQueue();

        // 负值按"不设上限"处理：显式 `0` 与负数在此同义。
        $this->requestTerminateMs = $requestTerminateMs > 0 ? $requestTerminateMs : 0;

        foreach (CoreJobs::register($registry) as $name => $factory) {
            $this->registry[(string) $name] = \Closure::fromCallable($factory);
        }
    }

    /** @var array<string, \Closure> */
    private array $registry = [];

    /**
     * 预热：先把 worker 起好，让第一条任务不用等进程启动（那 275ms 落在首条任务头上）。
     *
     * 只发起到 `proc_open` 返回（异步），不等就绪；真正能干活在首次 `flush()` 时衔接，
     * `$n` 会被 `maxWorkers` 夹住，已经够数则直接返回（幂等）。
     *
     * @param int $n 想准备几个 worker（≤ 0 ⇒ 什么都不做）
     *
     * @api
     */
    public function prewarm(int $n = 1): void
    {
        $target = \min($n, $this->maxWorkers);

        while (\count($this->workers) < $target) {
            if ($this->spawnWorker() === null) {
                return; // 起不来：Errors 已报过；剩下的留给 `flush()` 按需重试
            }
        }
    }

    public function submit(Job $job): Future
    {
        // 先占号：取消钩子要拿它去队列定位"还没发出去的那一条"。
        // 提前自增的代价只是"参数写错也消耗一个号"——号不对外，仅用于回包对账。
        $id = ++$this->seq;

        $future = Future::pending(function () use ($id): void {
            $this->cancelTask($id);
        });
        $trace = Trace::asyncSubmit('process', $job instanceof NamedJob ? $job->name() : \get_class($job), 0);
        if ($trace > 0) {
            $this->traces[\spl_object_id($future)] = ['id' => $trace, 'startedAt' => 0];
        }

        if (!$job instanceof NamedJob) {
            $this->fail($future, 'ProcessTaskHost 只能跑 NamedJob —— ' . get_class($job)
                . ' 没法跨进程重建（要传对象就摊平成数组，见 NamedJob 的注释）');

            return $future;
        }

        $name = $job->name();
        if (!isset($this->registry[$name])) {
            $this->fail($future, 'ProcessTaskHost：任务未注册 —— ' . $name . '（UI 与 worker 的注册表必须一致）');

            return $future;
        }

        $line = json_encode(['id' => $id, 'job' => $name, 'arg' => $job->args()]);
        if ($line === false) {
            $this->fail($future, 'ProcessTaskHost：参数转不了 JSON —— ' . $name . '：' . json_last_error_msg());

            return $future;
        }

        // 上限在提交时定：send() 只看得到 queue 项，拿不到 Job 对象。
        $limitMs = $job instanceof TimedJob ? \max(0, $job->timeoutMs()) : 0;

        $this->queue[] = [
            'id' => $id,
            'name' => $name,
            'line' => $line,
            'future' => $future,
            'limitMs' => $limitMs,
            // 归属在**提交时**记：队列是进程一份，帧是一窗一份（A185）。
            'owner' => Pipeline::active(),
        ];

        $this->flush();

        return $future;
    }

    /**
     * 取消能让在途任务真的停下来 —— 四档里最高的一档。
     *
     * ★ 可行性来自一个不变量：`pickIdle()` 只把任务发给在途为 0 的 worker，
     *   所以"杀掉这条任务的 worker"绝不会连坐别的活。下帧 `flush()` 自动补池。
     */
    public function cancelSupport(): CancelSupport
    {
        return CancelSupport::Killable;
    }

    /**
     * `Future::cancel()` 的钩子：按任务当前位置分别处理。
     *
     * - **排队中**（没派发）：直接从队列摘掉，那条永远不会开始。
     * - **在途**（已发给某个 worker）：摘掉簿记 + 杀掉独占它的 worker + 收掉管道；
     *   下一帧 `flush()` 补一个新 worker。真停 CPU —— 这是 `Killable` 档的兑现。
     * - **已结算**：什么都不做（`Future` 自己标记"不交付"，迟到的 resolve 被忽略）。
     *
     * ★ 在途分支**必须**同时摘 `$inflight` 并杀进程：只摘簿记会让 worker 占着坑白跑
     *   （池容量悄悄掉一格），只标记"不交付"又省不到 CPU；`dropWorker()` 一次做全。
     * ★ 取消不是失败：不往 `$failed` 投 `Failure`，`Future` 已 cancelled，UI 侧不会
     *   收到 onError（"停止"是正常操作，不是异常）。
     */
    private function cancelTask(int $id): void
    {
        $item = $this->inflight[$id] ?? null;
        if ($item !== null) {
            $this->noteCancelled($item['future']);
            unset($this->inflight[$id]);
            $this->dropWorker((int) $item['worker'], true);

            return;
        }

        $this->dropQueued($id);
    }

    /** 把**还没发出去**的那一条从队列里摘掉（cancel 的排队分支） */
    private function dropQueued(int $id): void
    {
        foreach ($this->queue as $k => $item) {
            if ($item['id'] === $id) {
                $this->noteCancelled($item['future']);
                unset($this->queue[$k]);
                $this->queue = array_values($this->queue);

                return;
            }
        }
    }

    /**
     * 记一条"发不出去"的失败（帧内结算，见 `$failed` 的注释）。
     *
     * 用 `Failure` 而非裸 `RuntimeException`：这三条全是**装配写错了**，给稳定的
     * `CODE_JOB_REJECTED` 让 UI 能画"配置错误"而不是"重试"（重试还是同一句）。
     * 仍然"可 catch"：没人 catch 时 `Future` 自己走 Fatal 序列。
     */
    private function fail(Future $future, string $message): void
    {
        $this->failed->push(new Completion(
            null,
            new Failure($message, Failure::CODE_JOB_REJECTED),
            $future,
            // 提交当场失败的项：仍在提交者的帧里，归属就是它。
            Pipeline::active(),
        ));
    }

    public function drain(callable $onEach, ?int $budgetMs = null): void
    {
        // 预算基准点只取一次（failed / readReplies / 簿记 共用），否则总耗时是预算的三倍。
        $deadline = CompletionQueue::deadline($budgetMs);
        $traced = function (Completion $completion) use ($onEach): void {
            $this->noteCompletion($completion);
            $onEach($completion);
        };

        // 发不出去的先结算（submit() 时就定，顺序影响同帧内谁先看到失败）；
        // 超预算后仍继续：readReplies / 簿记无条件必须跑，预算限"交多少"不限"干多少"。
        $this->failed->drain($traced, $deadline);

        $this->readReplies($traced, $deadline);

        // 契约③：下面两段不受预算约束，无条件跑。
        // flush() 跳过 ⇒ 任务永远发不出去 ⇒ 页面永远转圈；
        // reap() 跳过 ⇒ 死者名下在途永不结算 ⇒ 同样永挂。预算限"交多少"不限"干多少"。
        $this->sweepTimeouts($traced);
        $this->reap($traced);
        $this->flush();
    }

    /**
     * 超时清扫：把跑过**各自上限**的在途任务判失败，并**杀掉**它那个 worker。
     *
     * 每条的上限 = `TimedJob::timeoutMs()`（声明优先），没声明才用 `requestTerminateMs` 兜底。
     *
     * 必须杀进程，不能只把 Future 判失败：否则 worker 永远占着坑，池容量悄悄掉一格
     * 且没有任何报错；杀掉后 `flush()` 下一帧自动补一个。
     * 一个 worker 只会连坐一条（`pickIdle()` 只挑在途为 0 的）；失败形态是 `RuntimeException`，
     * 让调用方可以兜住（页面画"超时，可重试"）。
     */
    private function sweepTimeouts(callable $onEach): void
    {
        if ($this->inflight === []) {
            return;
        }

        $now = \hrtime(true);

        foreach ($this->inflight as $id => $item) {
            // 声明优先于兜底：`requestTerminateMs = 0` 关的是"Host 兜底"，不是"任务自己的声明"。
            $limitMs = $item['limitMs'] > 0 ? $item['limitMs'] : $this->requestTerminateMs;
            if ($limitMs <= 0 || $now - $item['startedAt'] < $limitMs * 1_000_000) {
                continue;
            }

            unset($this->inflight[$id]);

            $onEach(new Completion(
                null,
                new Failure(
                    '后台任务超时：' . $item['name'] . ' 超过 ' . $limitMs . 'ms 没回来（'
                    . ($item['limitMs'] > 0 ? '任务声明上限' : 'Host 默认上限')
                    . '；worker 已终止，池会自动补一个）',
                    Failure::CODE_TIMEOUT,
                ),
                $item['future'],
                $item['owner'],
            ));

            $this->dropWorker((int) $item['worker'], true);
        }
    }

    /**
     * 还有多少条没回贴（在途 + 排队）—— 帧时钟据此决定要不要定时唤醒。
     *
     * 必须把排队算进来：`submit()` 只是入队，真正发在 `flush()`（drain 里）。
     * 只算在途的话，"提交后、首帧前"是 0 ⇒ 定时器不起 ⇒ 任务要等用户动鼠标才发出。
     */
    public function pending(): int
    {
        return \count($this->inflight) + \count($this->queue) + $this->failed->count();
    }

    /**
     * 本后端必须靠每帧 drain() 拉 —— 子进程管道是"读才知道有没有"，
     * 没有东西能在数据到达时叫醒 UI 线程。
     *
     * 这里的 true 是常态代价（一条 600ms 任务 ≈ 40 次空唤醒）；要消掉得靠 C++ 侧 `ThreadTaskHost` 的 `PostMessageW`，不在这里加定时器。
     */
    public function needsPolling(): bool
    {
        return true;
    }

    /**
     * **未声明** `TimedJob` 的任务的墙钟上限（毫秒，`0` = 不设上限）—— devtools / 测试读它。
     *
     * 与 `workerCount()` / `inFlightCount()` / `queuedCount()` 同类：池的可观测状态之一。
     * 它也是"默认开"这条决定的唯一判据（`JobTimeoutTest` 钉着它 > 0）。
     */
    public function requestTerminateMs(): int
    {
        return $this->requestTerminateMs;
    }

    /** 在途任务数（测试与 devtools 用） */
    public function inFlightCount(): int
    {
        return count($this->inflight);
    }

    /** 还有多少没发出去（测试用） */
    public function queuedCount(): int
    {
        return count($this->queue);
    }

    /** 池里有几个 worker（测试与 devtools 用；只数活着的） */
    public function workerCount(): int
    {
        return count($this->workers);
    }

    /** worker 是否在跑（测试用；崩溃后会变 false） */
    public function isRunning(): bool
    {
        foreach ($this->workers as $worker) {
            if ((bool) proc_get_status($worker['proc'])['running']) {
                return true;
            }
        }

        return false;
    }

    /**
     * 收工：**立即停** —— 先 terminate 再关管道（N8）。
     *
     * ★ 不能只 fclose：worker 跑长任务时不读 stdin，管道关闭不会中断它；`proc_close`
     *   会一直等它跑完 ⇒ 关窗后进程卡住。terminate 是"立即停"的唯一手段。
     * ★ terminate 之后仍走 fclose + proc_close：给已退出的 worker 一个干净 EOF，
     *   也让 `proc_close` 能回收句柄。
     *
     * @api
     */
    public function shutdown(): void
    {
        foreach ($this->workers as $worker) {
            @proc_terminate($worker['proc']);
        }

        foreach ($this->workers as $worker) {
            @fclose($worker['in']);
            @fclose($worker['out']);
            @fclose($worker['err']);
            @proc_close($worker['proc']);
        }

        $this->workers = [];
        $this->inflight = [];
        $this->queue = [];
        $this->traces = [];
    }

    private function noteCompletion(Completion $completion): void
    {
        $key = \spl_object_id($completion->future);
        $record = $this->traces[$key] ?? null;
        if ($record === null) {
            return;
        }
        unset($this->traces[$key]);
        $error = $completion->error;
        $code = $error === null ? '' : Failure::codeOf($error);
        $state = $error === null
            ? AsyncState::OK
            : ($code === Failure::CODE_TIMEOUT ? AsyncState::TIMEOUT : AsyncState::FAILED);
        $elapsed = $record['startedAt'] > 0
            ? (\hrtime(true) - $record['startedAt']) / 1_000_000.0
            : 0.0;
        Trace::asyncSettle($record['id'], $state, $code, $elapsed);
    }

    private function noteCancelled(Future $future): void
    {
        $key = \spl_object_id($future);
        $record = $this->traces[$key] ?? null;
        if ($record === null) {
            return;
        }
        unset($this->traces[$key]);
        $elapsed = $record['startedAt'] > 0
            ? (\hrtime(true) - $record['startedAt']) / 1_000_000.0
            : 0.0;
        Trace::asyncSettle($record['id'], AsyncState::CANCELLED, '', $elapsed);
    }

    // ── 内部实现 ────────────────────────────────────────────────────────────

    /** 起一个 worker，返回它的索引（失败 ⇒ null，Errors 已报过） */
    private function spawnWorker(): ?int
    {
        $descriptors = [
            0 => ['socket'], // worker 的 stdin
            1 => ['socket'], // worker 的 stdout
            2 => ['socket'], // worker 的 stderr（PHP 的 warning / fatal 走这里）
        ];

        $proc = @proc_open($this->command, $descriptors, $pipes);
        if (!is_resource($proc)) {
            $error = error_get_last();

            Errors::report(
                'ProcessTaskHost：worker 起不来 —— ' . implode(' ', $this->command)
                . '（' . ($error['message'] ?? '未知原因') . '）'
            );

            return null;
        }

        // 三条管道都必须非阻塞：drain() 每帧只看一眼，绝不等待。
        // ★ stdin 不能阻塞写：单条 JSON 行超过管道缓冲（Windows socketpair ~64KB）时
        //   `fwrite` 会卡住 UI 线程（帧停顿），worker 卡死时更会永久挂住 —— 余量进 outbox。
        stream_set_blocking($pipes[0], false);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $index = $this->workerSeq++;
        $this->workers[$index] = [
            'proc' => $proc,
            'in' => $pipes[0],
            'out' => $pipes[1],
            'err' => $pipes[2],
            'buffer' => '',
            'stderr' => '',
            'outbox' => '',
        ];

        return $index;
    }

    /** 这个 worker 名下有几条在途 */
    private function busyOf(int $index): int
    {
        $busy = 0;
        foreach ($this->inflight as $item) {
            if ($item['worker'] === $index) {
                ++$busy;
            }
        }

        return $busy;
    }

    /** 挑一个空闲且活着的 worker；没有 ⇒ null */
    private function pickIdle(): ?int
    {
        foreach ($this->workers as $index => $worker) {
            if ($this->busyOf($index) === 0 && (bool) proc_get_status($worker['proc'])['running']) {
                return $index;
            }
        }

        return null;
    }

    /**
     * 把队列里的任务发出去：每个空闲 worker 接一条，满载就排队。
     *
     * 满载时返回而不是继续起进程：一个 worker 是一整套 AOT 运行时（几十 MB），
     * 无界起进程 = 内存炸弹。上限由构造参数给。
     */
    private function flush(): void
    {
        // 先把上帧没写完的 outbox 续上（非阻塞：写不动就留着，下帧再试）。
        foreach (array_keys($this->workers) as $index) {
            $this->pumpOutbox($index);
        }

        while ($this->queue !== []) {
            $index = $this->pickIdle();
            if ($index === null) {
                if (count($this->workers) >= $this->maxWorkers) {
                    return;
                }
                $index = $this->spawnWorker();
                if ($index === null) {
                    return; // 起不来：留在队列里，下帧再试（Errors 已经报过）
                }
            }

            $item = array_shift($this->queue);
            if (!$this->send($index, $item)) {
                // 管道断了：放回队首，让 reap() 在下一帧把它转成错误并重启
                array_unshift($this->queue, $item);

                return;
            }
        }
    }

    /**
     * 把 worker 的 outbox 尽量写进 stdin（非阻塞）；返回 false = 管道写失败（由 reap 收尸）。
     *
     * ★ 循环写直到写完 / EAGAIN（返回 0）/ 断管（false）/ 轮数上限 —— 与读侧
     *   `readReplies()` 的循环读对称。每轮 fwrite 会写满管道缓冲为止，一帧只写一次
     *   会让大参数按「每帧一个缓冲」摊成几十帧（1MiB / 64KB ≈ 16 帧）。
     * ★ 部分写必须按字节续写（`substr($pending, $written)`）：重新编码或丢弃都会
     *   破坏 JSONL 行协议（粘包 / 截断，worker 侧整行解析失败）。
     * ★ `fwrite` 返回 0 = 管道暂时满（EAGAIN），保留 outbox 下帧再试，不算失败。
     */
    private function pumpOutbox(int $index): bool
    {
        if (($this->workers[$index] ?? null) === null) {
            return false;
        }

        for ($round = 0; $round < self::MAX_WRITE_ROUNDS; $round++) {
            $pending = $this->workers[$index]['outbox'];
            if ($pending === '') {
                return true;
            }

            $written = @fwrite($this->workers[$index]['in'], $pending);
            if ($written === false) {
                $this->workers[$index]['outbox'] = '';

                return false;
            }
            if ($written === 0) {
                return true;   // 管道暂时满：保留剩余，下帧再试
            }

            $this->workers[$index]['outbox'] = (string) \substr($pending, $written);
        }

        return true;
    }

    /**
     * 往指定 worker 写一行；成功则记进在途表。
     *
     * @param array{id: int, name: string, line: string, future: Future, limitMs: int} $item
     */
    private function send(int $index, array $item): bool
    {
        $worker = $this->workers[$index] ?? null;
        if ($worker === null) {
            return false;
        }

        // 非阻塞写：整行先入 outbox，再尽力冲刷；写不完的留给下一帧 flush()。
        // ★ 不能阻塞等管道腾空：UI 线程阻塞 = 整窗卡帧；大参数 / 卡死的 worker 都会触发。
        // ★ 入队即记 inflight：worker 从这一刻起算忙（pickIdle 不再派第二条）⇒
        //   outbox 里至多是一条未写完的行；超时计时也从这一刻起。
        $this->workers[$index]['outbox'] .= $item['line'] . "\n";
        if (!$this->pumpOutbox($index)) {
            return false;   // 管道断了：条目回队首，worker 由 reap() 收尸
        }

        $startedAt = \hrtime(true);
        $this->inflight[$item['id']] = [
            'future' => $item['future'],
            'worker' => $index,
            'name' => $item['name'],
            'limitMs' => $item['limitMs'],
            'owner' => $item['owner'] ?? null,
            // 超时计时从这一刻（派发给 worker）开始：排队等空闲不是"卡住"。
            // 刚 spawn 的 worker 此刻早于它能干活，首条任务预算含启动时间；默认 30s 无感，故不加启动宽限。
            'startedAt' => $startedAt,
        ];
        $key = \spl_object_id($item['future']);
        if (isset($this->traces[$key])) {
            $this->traces[$key]['startedAt'] = $startedAt;
            Trace::asyncStart($this->traces[$key]['id'], $index);
        }

        return true;
    }

    /**
     * 非阻塞读所有 worker 的回复（按 \n 切行，余下的留到下一帧）。
     *
     * @param int $deadline hrtime 纳秒截止点；0 = 不限
     */
    private function readReplies(callable $onEach, int $deadline): void
    {
        foreach (array_keys($this->workers) as $index) {
            $worker = $this->workers[$index] ?? null;
            if ($worker === null) {
                continue;
            }

            // ★ stderr 永远读，不受预算影响（此段在预算检查之前，顺序不能换）：
            //   不读 ⇒ 管道满了 worker 阻塞在 warning 上 —— 真正的死锁，
            //   代价远大于少交付几条。宁多花几十微秒也不能跳过。
            $errRead = [$worker['err']];
            $noWrite = [];
            $noExcept = [];
            if ((int) @stream_select($errRead, $noWrite, $noExcept, 0) > 0) {
                $chunk = fread($worker['err'], self::READ_CHUNK);
                if (is_string($chunk)) {
                    $this->workers[$index]['stderr'] .= $chunk;
                }
            }

            // ★ 预算内**循环读**到管道空 / EOF / 预算耗尽 / 硬上限：
            //   每帧只读一块会让大回复按「字节数 / 块大小」摊成几十上百帧
            //   （8KB/帧时 1MB ≈ 128 帧 ≈ 2s）—— 帧预算限制的是**本帧花多少时间**，
            //   不是一次能搬多少字节。超预算时 break 出本 worker，外层继续读后面 worker 的 stderr。
            for ($chunks = 0; $chunks < self::MAX_READ_CHUNKS; $chunks++) {
                if ($deadline > 0 && \hrtime(true) >= $deadline) {
                    break;
                }

                $read = [$this->workers[$index]['out']];
                $write = [];
                $except = [];
                if ((int) @stream_select($read, $write, $except, 0) === 0) {
                    break;
                }

                $chunk = fread($this->workers[$index]['out'], self::READ_CHUNK);
                if ($chunk === false || $chunk === '') {
                    // EOF 不在这里结算：进程退出由同一帧的 reap() 用 proc_get_status 看到
                    // （实测两者同一轮询内到达，见 docs/guides/async.md §8）。
                    break;
                }

                $this->workers[$index]['buffer'] .= $chunk;

                while (($pos = strpos($this->workers[$index]['buffer'], "\n")) !== false) {
                    // 行与行之间也要检查：一个 64KB 块可能含几十行，块内就把预算烧完，
                    // 停在行边界（未切完的留在 buffer）⇒ 下一帧继续。
                    if ($deadline > 0 && \hrtime(true) >= $deadline) {
                        break 2;
                    }

                    $line = substr($this->workers[$index]['buffer'], 0, $pos);
                    $this->workers[$index]['buffer'] = substr($this->workers[$index]['buffer'], $pos + 1);
                    $this->deliver($line, $onEach);
                }
            }
        }
    }

    /** 把一行回复变成 Completion（与 SyncTaskHost 的出口完全同构） */
    private function deliver(string $line, callable $onEach): void
    {
        $line = trim($line);
        if ($line === '') {
            return;
        }

        $msg = json_decode($line, true);
        if (!is_array($msg) || !isset($msg['id'])) {
            Errors::report('ProcessTaskHost：worker 回了非协议数据 —— ' . $line);

            return;
        }

        $id = (int) $msg['id'];

        // ★ 进度行必须先判：进度行只有 {"id":N,"progress":f}，没有 ok 键。
        //   落到下面 !empty($msg['ok']) 那支会被当成"失败且无错误信息" ——
        //   一次上传在途中就变成"任务失败"，错误消息还是框架编的，归因跑偏。
        if (isset($msg['progress']) && !isset($msg['ok'])) {
            $item = $this->inflight[$id] ?? null;
            // 迟到 / 已超时 / 已取消的进度静默丢弃：进度本就允许晚于结果到（中间隔着一次 fflush），报出来会把真诊断淹掉。
            if ($item !== null) {
                $item['future']->reportProgress((float) $msg['progress']);
            }

            return;
        }

        $item = $this->inflight[$id] ?? null;
        if ($item === null) {
            Errors::report('ProcessTaskHost：收到未知 id=' . (string) $id . ' 的回复（在途表与管道不同步）');

            return;
        }
        unset($this->inflight[$id]);

        if (!empty($msg['ok'])) {
            $onEach(new Completion($msg['value'] ?? null, null, $item['future'], $item['owner']));

            return;
        }

        $onEach(new Completion(
            null,
            new Failure(
                (string) ($msg['error'] ?? 'worker 未给出错误信息'),
                (string) ($msg['code'] ?? ''),
            ),
            $item['future'],
            $item['owner'],
        ));
    }

    /**
     * 检查每个 worker 是否还活着；死了就把它名下的在途任务转成错误并移出池。
     *
     * 崩溃隔离就体现在这里：worker 崩了，UI 只收到一个 onError，
     * 下一帧 flush() 自动补一个新的（任务本身不重试 —— 重试策略归业务）。
     * 只结算死者名下的在途：别的 worker 还在正常跑，不能被连坐。
     */
    private function reap(callable $onEach): void
    {
        // 空闲才降频：有在途时立即查（崩溃尽快变 onError），空闲时每 500ms 查一次够（只回收僵尸，没人等结果）。
        // 实时性没丢：有任务在跑时进程退出由同一帧的 reap() 用 proc_get_status 看到
        // （实测管道 EOF 与 running=false 同一轮询内到达 —— 所以没有单独的 EOF 分支，
        // 见 docs/guides/async.md §8）；这里只补"空闲期间崩"的回收。
        $now = intdiv(\hrtime(true), 1000);

        if ($this->inflight === [] && $now - $this->lastReapUs < self::REAP_IDLE_INTERVAL_US) {
            return;
        }

        $this->lastReapUs = $now;

        foreach ($this->workers as $index => $worker) {
            $status = proc_get_status($worker['proc']);
            if ($status['running']) {
                continue;
            }

            $parts = ['后台进程退出（exit=' . (string) $status['exitcode'] . '）'];
            if (trim($worker['stderr']) !== '') {
                $parts[] = trim($worker['stderr']);
            }
            $message = implode('：', $parts);

            foreach ($this->inflight as $id => $item) {
                if ($item['worker'] !== $index) {
                    continue;
                }
                $onEach(new Completion(null, new Failure($message, Failure::CODE_WORKER_DIED), $item['future'], $item['owner']));
                unset($this->inflight[$id]);
            }

            // 已经不 running 了 ⇒ 不需要再 terminate
            $this->dropWorker($index, false);
        }
    }

    /**
     * 把一个 worker 从池里摘掉并收掉它的三条管道。
     *
     * reap() 与 sweepTimeouts() 唯一差别是 $terminate：死者不必再杀，卡住者必须杀。
     * proc_close() 放在后：先 fclose 三条管道给对端干净 EOF，免得它卡在写 stderr 上。
     */
    private function dropWorker(int $index, bool $terminate): void
    {
        $worker = $this->workers[$index] ?? null;
        if ($worker === null) {
            return;
        }

        if ($terminate) {
            @proc_terminate($worker['proc']);
        }

        @fclose($worker['in']);
        @fclose($worker['out']);
        @fclose($worker['err']);
        @proc_close($worker['proc']);

        unset($this->workers[$index]);
    }
}
