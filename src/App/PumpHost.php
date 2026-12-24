<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\App\Io\AsyncHttp;
use Drift\App\Io\IoPoller;
use Drift\App\Io\SettleQueue;
use Drift\Async\Future;
use Drift\Core\Pipeline;
use Drift\Errors;
use Drift\Widget\TimerHost;

/**
 * **异步泵片**：`frame()` 里 settle **之前**的三个泵 + 定时器。
 * 把「异步结果何时被消费」这个时序契约收进一个类。
 * 不变量：回调里的 `setState()` 由紧随的 settle 同帧消费。
 * @internal
 */
final class PumpHost implements TimerHost
{
    /**
     * 后台结果交付每帧吃掉当前帧预算的固定比例（60Hz ⇒ 4ms）。
     * 必须给（不能传 `null` 沿用无限）：`Future::all()` 聚合几百请求一次回来
     *   几百条回调，每条都改 Store ⇒ 一帧几十毫秒的偶发卡顿。
     */
    private const float TASK_BUDGET_FRACTION = 0.25;

    /**
     * 后台执行端口 —— `attach()` 时由**作用域**给一次并缓存。
     * ★ **必须缓存实例**：后端持有结果队列，每次现建一个会让"这一帧入队、
     *   下一帧 drain"落空（队列被换掉 ⇒ 结果永远等不到）。本端口是**有状态**的。
     * `null` = 本应用不用后台任务（作用域显式给了 `null`）⇒ 那段 drain 整个跳过。
     */
    private ?TaskHost $tasks = null;

    /**
     * 待触发的延时回调 —— `after()` 排进来，`pumpTimers()` 消费。
     * 有定时器待触发期间帧时钟保持上膛（每帧空转一次，直到到期），可接受。
     * ★ `due` 的基准是 `max(上一帧, 上一次输入)`（见 `after()` 与 host 的
     *   `lastInputMs()`）：只用"上一帧"时，`after()` 在帧外回调里被调会取几百毫秒前的
     *   时间戳 ⇒ `due` 落在过去 ⇒ **定时器当场触发**（如远程搜索"正在加载"一帧都没出现）。
     * @var array<int, array{due: float, cb: \Closure, owner: ?string}>
     */
    private array $timers = [];

    /**
     * 首帧之前排的定时器：此刻没有时基（平台单调钟原点未知），先存相对延时，
     * 首帧 `pumpTimers()` 再按该帧时间戳落 `due` —— 按 0 起算会在真机首帧全部判过期。
     *
     * @var array<int, array{delay: float, cb: \Closure, owner: ?string}>
     */
    private array $deferred = [];

    /** 首帧的 `pumpTimers()` 是否已经跑过（`false` ⇒ `after()` 还不能算绝对 `due`） */
    private bool $clockStarted = false;

    /** 下一个定时器 id（进程内自增，`cancelAfter()` 用它） */
    private int $nextTimerId = 1;

    /**
     * 定时器告警阈值：`nextDeadlineMs()` / `pumpTimers()` 每帧遍历全表（O(n)）。
     * 超过说明有人把 `after()` 当动画计时器用（文档明写不行）—— 报一次 Diagnostic。
     */
    private const int TIMER_WARN_THRESHOLD = 256;

    private bool $timerWarned = false;

    /** 非阻塞 I/O 轮询器 —— `null` = 未挂载 */
    private ?IoPoller $io = null;

    /** 异步 HTTP 门面 —— `null` = 未挂载（PUMP_IO 段顺带推进它的 curl_multi） */
    private ?AsyncHttp $http = null;

    /**
     * 进程一份的归属队列（与帧内 curl 共用）。
     *
     * ★ 后台结果队列也是进程一份（`AppScope`），所以"窗口 A 的任务在窗口 B 的帧里
     *   结算"和 curl 那条路是同一个问题 —— 修一处不修另一处等于没修（A185）。
     */
    private SettleQueue $settles;

    /**
     * @param Pipeline $pipeline 本窗的帧管线 —— 判"这条完成事件是不是我的"
     * @param null|SettleQueue $settles 默认自建一份：只有"不走 AppScope"的单测会走到那条默认
     */
    public function __construct(
        private PumpHostHost $host,
        private Pipeline $pipeline,
        ?SettleQueue $settles = null,
    ) {
        $this->settles = $settles ?? new SettleQueue();
    }

    /**
     * 挂载时**取走**端口与轮询器的引用（本片只持引用，不拥有）。
     * `attach()` 不建也不换：`tasks` 持结果队列、`io` 持监听表，中途换掉
     *   就是"入队 / drain 分属两个队列"那类静默 bug 的入口。
     */
    public function attach(?TaskHost $tasks, ?IoPoller $io, ?AsyncHttp $http = null): void
    {
        $this->tasks = $tasks;
        $this->io = $io;
        $this->http = $http;
    }

    /** 已挂载的异步 HTTP 门面（应用侧从 `Application::http()` 拿，这里供内部泵用） */
    public function http(): ?AsyncHttp
    {
        return $this->http;
    }

    /**
     * 排一个**一次性延时回调**。
     *
     * **交付时刻**（三个边界都说清，别只写"早一帧"）：
     * - 基准 = `max(上一帧时间戳, 上一次输入时刻)`，**不是**环境时钟 ⇒ 在帧外调用时
     *   基准最多早一帧，于是"现在 + N"可能比请求的 N 早（≤一帧）。
     *   首帧之前（`attach()` 前）还没有时间基准 ⇒ 以**首帧时间戳**为起点。
     * - 到期**就唤醒消息泵**，不必等到帧边界对齐 —— `after(3)` 等 3ms，不是等 16.667ms
     *   （实测误差 = 常数唤醒开销 ~1–2ms，不随 N 放大；判据见 `AfterSchedulerTest`）。
     * - 回调在 `frame()` 内、`settle()` 之前跑 ⇒ 回调里 `setState()` 同帧生效。
     *
     * 有定时器在等 ⇒ `nextDeadlineMs()` 给等待层一个到期时刻（消息泵阻塞，没人叫醒就
     *   永远不响）；它不并进帧欠账，与 `wantsFrame()` 取较早者。
     * `after(0, $cb)` 即"帧边界执行"；它替代不了"必须在两帧之间跑"的需求
     *   （如 `WindowSet::open()` 那种会重入的）。
     * ★ **不要拿它做动画计时**：动画走帧时钟，那里有按绝对时刻排程的 `nextFrameAt`。
     * @param int $milliseconds 延时（毫秒；负数按 0 处理 ⇒ 下一帧就触发）
     * @return int 定时器 id（`cancelAfter()` 用）
     * @api
     */
    public function after(int $milliseconds, \Closure $callback): int
    {
        return $this->afterOwned($milliseconds, $callback);
    }

    /**
     * `TimerHost` 的归属版本（`State::after()` 用）：`$owner` 只进异常诊断文案，不参与生命周期。
     *
     * @param \Closure(): void $callback
     * @internal
     */
    public function afterOwned(int $milliseconds, \Closure $callback, ?string $owner = null): int
    {
        $id = $this->nextTimerId++;
        $delay = (float) ($milliseconds < 0 ? 0 : $milliseconds);

        if (!$this->clockStarted) {
            $this->deferred[$id] = ['delay' => $delay, 'cb' => $callback, 'owner' => $owner];
            $this->warnIfTooManyTimers();

            return $id;
        }

        $this->timers[$id] = [
            // 基准取"上一帧"与"上一次输入"的**较大者**（见 `PumpHostHost::lastInputMs()`）：
            //   输入回调里排的定时器必须以**输入那一刻**起算，否则空闲应用上的延时变"立刻"。
            'due' => \max($this->host->lastTimestampMs(), $this->host->lastInputMs()) + $delay,
            'cb' => $callback,
            'owner' => $owner,
        ];
        $this->warnIfTooManyTimers();

        return $id;
    }

    private function warnIfTooManyTimers(): void
    {
        $count = \count($this->timers) + \count($this->deferred);
        if ($count > self::TIMER_WARN_THRESHOLD && !$this->timerWarned) {
            $this->timerWarned = true;
            Errors::report(
                \sprintf(
                    '定时器数量过多：%d 个（after() 每帧 O(n) 遍历，不要拿它做动画计时）',
                    $count,
                ),
                Errors::DIAGNOSTIC,
            );
        } elseif ($count <= self::TIMER_WARN_THRESHOLD) {
            $this->timerWarned = false;
        }
    }

    /** 撤销一个延时回调（已触发 / id 不存在 ⇒ 无事发生，幂等） */
    public function cancelAfter(int $id): void
    {
        unset($this->timers[$id], $this->deferred[$id]);
    }

    /**
     * 最早的那个**到点时刻**（绝对毫秒，与帧时间戳同一时基）；`null` = 没有定时器。
     * 存在的理由：让等待层能回答"**等多久**"—— 否则 `after(400)` 也要按帧节奏
     *   反复空唤醒（一个 400ms 停留 = 26 次空唤醒）。
     * 只算 `after()`：后台任务与 socket 可读没有到点时刻（它们是轮询，见 `hasPolledAsync()`）。
     * 首帧之前排的定时器还没有绝对 `due`（见 `$deferred`）⇒ 这一段回答 `null`。
     */
    public function nextDeadlineMs(): ?float
    {
        $earliest = null;
        foreach ($this->timers as $timer) {
            if ($earliest === null || $timer['due'] < $earliest) {
                $earliest = $timer['due'];
            }
        }

        return $earliest;
    }

    /**
     * 在途的活里，**只能靠轮询**的那部分（⇒ 帧节奏必须跳，不能无限等）。
     * 分界是"后端能不能叫醒我"：`IoPoller` 拿不到 fd 去等 ⇒ 只能每帧问；
     *   后台任务看 {@see TaskHost::needsPolling()}（`ProcessTaskHost` 拉、
     *   `ThreadTaskHost` `PostMessageW` 推 ⇒ 后者在途时帧时钟给 `-1`）。
     * 它回答"**要不要空转着等**"，与"有没有活"是两件事：混成一件会让能推的后端
     *   也被按帧节奏空转。
     */
    public function hasPolledAsync(): bool
    {
        if ($this->io !== null && $this->io->watchCount() > 0) {
            return true;
        }
        // 归属队列里还有待结算的 ⇒ 必须有帧来 drain：那是**归属别的活窗**的项
        //   （死窗的项在关窗那一刻就清了，不用帧）。
        if ($this->settles->count() > 0) {
            return true;
        }
        if ($this->http !== null && $this->http->inFlight() > 0) {
            // curl_multi 结果只能每帧 exec 拿 ⇒ 在途期间必须按帧节奏跳。
            return true;
        }

        return $this->tasks !== null
            && $this->tasks->pending() > 0
            && $this->tasks->needsPolling();
    }

    /**
     * 启动时钟：把首帧前排下的定时器按 `$timestampMs` 落定 `due`。
     * 后台应用没有首帧，`attachBackground()` 时调它一次；`pumpTimers()` 首跑也会调。
     */
    public function startClock(float $timestampMs): void
    {
        if ($this->clockStarted) {
            return;
        }
        $this->clockStarted = true;
        foreach ($this->deferred as $id => $timer) {
            $this->timers[$id] = [
                'due' => $timestampMs + $timer['delay'],
                'cb' => $timer['cb'],
                'owner' => $timer['owner'],
            ];
        }
        $this->deferred = [];
    }

    /**
     * 推进到期的延时回调（每帧一次，在 `settle()` 之前）。
     * **先摘再调**：回调里可以安全地 `after()` 新定时器 / `cancelAfter()` 别的
     *   —— 否则遍历中改 `$this->timers` 会漏掉或重复触发。
     * 回调抛异常**不吞**，走与另两个泵同一个出口（{@see self::guarded()}）——
     * `RECOVERABLE`：debug 中止、release 留痕继续。
     */
    public function pumpTimers(float $timestampMs): void
    {
        $this->startClock($timestampMs);

        if ($this->timers === []) {
            return;
        }

        // 先把到期的挑出来（不在遍历里改数组）
        $due = [];
        foreach ($this->timers as $id => $timer) {
            if ($timer['due'] <= $timestampMs) {
                $due[$id] = $timer;
            }
        }

        foreach ($due as $id => $timer) {
            // 先摘再调：回调里可以安全地 `after()` / `cancelAfter()` 别的
            unset($this->timers[$id]);
            // ★ 逐条隔离：一条回调炸了不该吞掉同批其余到期定时器（它们已从表里摘走，
            //   不跑就是丢）。debug 下 `guarded` 仍走中止序列，行为不变。
            $callback = $timer['cb'];
            $owner = $timer['owner'];
            $this->guarded(
                $owner === null ? '定时器回调未捕获异常' : '定时器回调未捕获异常（' . $owner . '）',
                static function () use ($callback): void {
                    $callback();
                },
            );
        }
    }

    /**
     * 三个泵的**唯一异常出口**：跑"会调用户回调"的活，异常不吞、不让裸栈冒到组合根。
     *
     * ★ 级别是 `RECOVERABLE`（用户回调异常）：**debug 中止**（响亮失败、带完整诊断），
     *   **release 留痕继续**（写日志 + 进诊断环，一次回调炸掉不杀整个应用 —— 与 Qt /
     *   JavaFX 的事件循环口径一致）。不是静默：有日志、有诊断。
     * ★ 框架不变式被破坏（`Frame::run()` 的 settle / layout / paint 段无边界冒泡）仍是
     *   `FATAL`：那是"继续跑必然错"，不是"用户代码写错"。
     */
    private function guarded(string $what, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            Errors::report(sprintf(
                '帧循环：%s —— %s',
                $what,
                Errors::describe($e),
            ), Errors::RECOVERABLE);
        }
    }

    /**
     * 非阻塞 I/O 轮询器（`null` = 未挂载）。
     * ```php
     * $sock = stream_socket_client("tcp://127.0.0.1:9000", $errno, $errstr, 0, STREAM_ASYNC_CONNECT);
     * // 必须：poll 只保证"问一下就走"
     * stream_set_blocking($sock, false);
     * $app->io()->watch($sock, true, function ($s) use ($app): void { ... });
     * @api
     */
    public function io(): ?IoPoller
    {
        return $this->io;
    }

    /**
     * 取后台结果并分派。
     * 队列只能由 UI 线程消费 ⇒ 断言在这里。
     * 用户回调异常**不许**穿过帧循环的剩余阶段：逐条隔离（`RECOVERABLE`：
     *   debug 中止、release 留痕继续），一条完成项炸了不丢同批其余完成项。
     */
    public function pumpTasks(): void
    {
        $tasks = $this->tasks;
        if ($tasks === null) {
            return;
        }

        $this->host->assertUiThread('drain');

        $this->guarded('后台结果回调未捕获异常', function () use ($tasks): void {
            // 传预算（传 `null` = 一次取空）。超出的留在后端，下一帧继续 ——
            //   `pending()` 仍 > 0 是这件事成立的前提，否则帧时钟判"没活了"就睡死。
            $tasks->drain(
                function (Completion $completion): void {
                    // 逐条隔离：`drain` 的循环不因一条回调炸了而中断。
                    $this->guarded('后台结果回调未捕获异常', function () use ($completion): void {
                        $this->complete($completion);
                    });
                },
                (int) \max(1.0, \floor($this->host->frameBudgetMs() * self::TASK_BUDGET_FRACTION)),
            );
        });
    }

    /**
     * 问一轮非阻塞 I/O —— 每帧一次，在 `settle()` 之前。
     * 与 `pumpTasks()` 同策略：回调异常不吞（`RECOVERABLE`），
     *   但用 try/catch 把它变成"指明来源的错误"，而非裸栈冒到组合根。
     */
    public function pumpIo(): void
    {
        $io = $this->io;
        $http = $this->http;
        if ($io === null && $http === null) {
            // 没有 IO 也不能跳过：后台任务的归属队列由这里出队（见 `complete()`）。
            $this->guarded('归属结算回调未捕获异常', function (): void {
                $this->settles->drain($this->pipeline);
            });

            return;
        }

        $this->host->assertUiThread('poll');

        // 归属本窗的完成事件先落地：`pumpTasks()` 路由过来的、以及别的窗 pump 到
        //   别人窗口的那条都属于这里。本轮之后的回调再由本帧的 settle 消费。
        $this->guarded('归属结算回调未捕获异常', function (): void {
            $this->settles->drain($this->pipeline);
        });

        if ($io !== null) {
            $this->guarded('IO 就绪回调未捕获异常', static function () use ($io): void {
                $io->poll();
            });
        }
        if ($http !== null) {
            // 与 IoPoller 同一段、同一 UI 线程契约；curl_multi 回调里改 Store 同帧生效。
            // ★ 独立于 io：io 未挂载（自定义 attach）不能挡住 http 的推进。
            $this->guarded('异步 HTTP 结算回调未捕获异常', static function () use ($http): void {
                $http->pump();
            });
        }
    }

    /**
     * 结算一条 `Completion`（成功 → `resolve()`，失败 → `reject()`）。
     * **没挂 `catch()` ⇒ Fatal 序列**（`Future::reject()` 自己判）：任务失败被
     *   静默吞掉就是"界面永远转圈"，那是禁止的半静默。
     */
    private function complete(Completion $completion): void
    {
        $owner = $completion->owner;

        // 归属别的窗 ⇒ 先入队、唤醒它，由**它自己的 settle 段**结算（A185）。
        //   ★ 已销毁的窗不唤醒也不入队：那条 Future 没人再等（与 `SettleQueue` 同规则）。
        if ($owner !== null && $owner !== $this->pipeline && !$owner->isClosed()) {
            // `static` 闭包：它在**归属窗**的帧里跑，不该顺手把本窗的宿主拽住（A185）。
            $this->settles->push($owner, static function () use ($completion): void {
                self::apply($completion);
            });
            $owner->scheduleNextFrame();

            return;
        }
        if ($owner !== null && $owner !== $this->pipeline) {
            // 归属窗已销毁：丢弃（给死窗口 PostMessage 的消息该被丢）。仍要留痕 ——
            //   否则"任务跑完了、界面永远转圈"没有任何线索（与队列那条同一句）。
            SettleQueue::reportAbandoned();

            return;
        }

        self::apply($completion);
    }

    /** 真正落地一条完成事件（成功 / 失败）—— 不碰本片状态，故 `static`（见 `complete()`） */
    private static function apply(Completion $completion): void
    {
        $error = $completion->error;
        if ($error !== null) {
            $completion->future->reject($error);

            return;
        }

        $completion->future->resolve($completion->value);
    }
}
