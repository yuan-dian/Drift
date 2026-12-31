<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Async\Future;
use Drift\Errors;
use Drift\Input\CloseRequestedEvent;
use Drift\Platform\ExitReason;
use Drift\Platform\Platform;
use Drift\Platform\WakeReason;
use Drift\Platform\WindowHost;

/**
 * **框架侧的主循环**：等 → 派发 → 到期/急账跑帧，否则只泵。组合根只剩一句 `EventLoop::run($platform, [$handle => $app])`。
 * 本类只编排：等靠 `Platform::waitEvents()`、派发靠 `Platform::pumpEvents()`、`quit` 由平台给出，一行 OS 调用都没有（不违反"循环归平台"）。
 * 多窗口：`$apps` 是 `array<int, Application>`，**键即窗口句柄**；每窗一个 `FrameClock`，`nextWaitMs` 取最小（最急的窗口决定睡多久），
 * 且只有自己的帧点到点且有欠账、或急账才 `advance()`，其余只 `pump()`（IO/任务/定时器照走，不提前重绘）；关掉一个窗不退出循环、表空才走。
 * 刷新率按窗口从 `Screen::refreshRate()` 探测（每秒重查一次，未知回退 60Hz）。
 * **零窗口后台循环**：`$background` 是无窗口后台应用 —— 不跑帧，只跑异步泵与定时器、接应用级事件（队列 0：托盘 / 菜单 / 主题）；
 * 没有窗口时循环仍活着，直到显式 `Application::quit()` 或平台 `Quit`。两者都没有 ⇒ 立即返回（不进 wait）。
 * `CloseRequestedEvent` 不进 `dispatchInput()`：关闭无命中目标，是窗口级生命周期（与 `WakeReason::Quit` 同族），应用同意 ⇒ 框架 `destroy()` 并立刻收工。
 * @api 组合根一行：`EventLoop::run($platform, [$handle => $app])`
 */
final class EventLoop
{
    /** 刷新率探测间隔（毫秒）：跨屏 / 改显示模式不靠事件也能在 1s 内跟着换周期。 */
    private const float REFRESH_PROBE_MS = 1000.0;

    /** 退出请求：`Application::quit()` 置位，`run()` 的 finally 清零（进程级）。 */
    private static bool $quitRequested = false;

    /** @internal `Application::quit()` 的唯一落点 */
    public static function requestQuit(): void
    {
        self::$quitRequested = true;
    }

    /**
     * @internal 测试夹具：清掉跨用例残留的退出请求与调试桥工厂。
     *
     * `run()` 的 finally 已清退出请求，但 `quit()` 在**循环外**调用（例如用例里
     * `$app->quit()` 后没进 `run()`）会把置位留到下一个用例 —— 下一个 `run()` 一进
     * 循环就 break、一帧都不跑。工厂同理：`setTickerFactory()` 是进程级配置。
     */
    public static function reset(): void
    {
        self::$quitRequested = false;
        self::$tickerFactory = null;
    }

    /**
     * dev-only 的调试桥工厂；`null` = 不装桥（发布态路径，与加桥前一字节不差）。
     *
     * 唯一安装点是 `dev/dev-entry.php`：它比组合根先跑，而 `AppEntry::run()`
     * 是 `final`（不能让每个应用各自改一行）。工厂收到窗口表，返回的桥由本循环
     * 在 `finally` 里关 —— 谁装谁不管收尾，就会有"关窗后发现文件留僵尸"。
     *
     * @var null|\Closure(array<int, Application>): ?DebugTicker
     */
    private static ?\Closure $tickerFactory = null;

    /** @param null|\Closure(array<int, Application>): ?DebugTicker $factory */
    public static function setTickerFactory(?\Closure $factory): void
    {
        self::$tickerFactory = $factory;
    }

    /**
     * 跑到**窗口表空了且没有后台成员**、或 `quit()` / 平台 `Quit` 为止。
     * @param Platform $platform 任意平台实现（架构无关：本类不认识 Win32）
     * @param array<int, Application> $apps **键 = 窗口句柄**，值 = 已 `attach()` 过**该窗口**表面的应用。单窗口也走数组（不留"单窗重载"：两套写法即两条路径，只有一条会被真机跑到）。
     * @param null|Application $background 无窗口后台应用（`WindowSet::background()` 登记）：零窗口保活、接应用级事件、泵定时器 / 任务。
     */
    public static function run(Platform $platform, array $apps, ?Application $background = null): void
    {
        if ($apps === [] && $background === null) {
            return;   // 没有窗口也没有后台成员：没有可等的对象（进 wait 只会挂死）
        }

        /** @var array<int, FrameClock> $clocks 每窗一个：帧记账 / 卡顿判据按窗口算 */
        $clocks = [];
        /** @var array<int, float> $refreshAt 每窗下一次探测刷新率的时刻（单调毫秒） */
        $refreshAt = [];
        $window = $platform->window();

        // 桥只在 dev 壳里装。工厂在循环开始前调用一次：窗口表此刻才齐。
        $factory = self::$tickerFactory;
        $ticker = $factory === null ? null : $factory($apps);
        $ticker?->bind($apps);

        try {
            while (true) {
                if (self::$quitRequested) {
                    break;
                }

                // ① 睡多久：**最急的窗口**说了算（两窗节奏不同，取最小不是取平均）。
                //   ★ `-1` 是"无限等"哨兵，**不能参与取最小**：`min(4000, -1)` 是 -1 ⇒ 有定时器的窗口被空闲窗口拖成永远睡。
                $now = $platform->now();
                $wait = -1.0;
                foreach ($apps as $handle => $app) {
                    $clocks[$handle] ??= new FrameClock();
                    if (!isset($refreshAt[$handle]) || $now >= $refreshAt[$handle]) {
                        $refreshAt[$handle] = $now + self::REFRESH_PROBE_MS;
                        $clocks[$handle]->setRefreshRate($platform->screen($handle)->refreshRate());
                    }
                    $ms = $clocks[$handle]->nextWaitMs($app, $now);
                    if ($ms < 0.0) {
                        continue;   // 这个窗口没事可做 ⇒ 不投票（全部如此才是 -1）
                    }
                    $wait = $wait < 0.0 ? $ms : \min($wait, $ms);
                }
                if ($background !== null) {
                    $ms = self::backgroundWaitMs($background, $now);
                    if ($ms >= 0.0) {
                        $wait = $wait < 0.0 ? $ms : \min($wait, $ms);
                    }
                }

                // ★ 调试桥把"无限等"改成"最多等 hint"：否则空闲窗口没消息 ⇒ 永远不醒 ⇒
                //   挂在 socket 上的观察者一条消息都送不进来。没有桥时 hint 为 null，
                //   `$wait` 原样交给平台（老路径：空闲时零次限时等待）。
                $hint = $ticker?->waitHintMs();
                if ($hint !== null) {
                    $wait = $wait < 0.0 ? $hint : \min($wait, $hint);
                }

                // ② 等
                $why = $platform->waitEvents($wait);

                // ③ 退出：**先走再派发** —— 与拆分前的 `pump()` 同口径（quit 不投事件）
                if ($why === WakeReason::Quit) {
                    break;
                }

                // ③′ 平台发起的退出请求（X11 信号 / macOS applicationShouldTerminate）：
                //   先问全部应用（含后台）同意，拒绝则继续跑；同意则跳出到 finally 收尾。
                $exitReason = $platform->hooks()->consumeExitReason();
                if ($exitReason !== null && self::approveExit($apps, $background, $exitReason)) {
                    break;
                }

                // ③′ 调试消息先于原生派发：暂停时这一轮没有帧，但消息仍必须被收走 ——
                //   否则 `resume` 自己就被卡在门外，永远没人能解除暂停。
                $ticker?->poll();

                // ★ `WakeReason::Woken` 不需要额外分支：它是"被 IO 线程叫醒"、无载荷，`pumpEvents()` 空转一次后照常跑帧，那一帧里 `pumpTasks()` → `drain()` 取走结果。
                //   "唤醒"与"超时到点"在这里是同一条路（都"该跑一帧了"），只有 `Quit` 是另一条。别为它加 `continue`：跳过帧 = 被叫醒却什么都不干、回去接着睡 ⇒ 结果永远取不走。

                // ④ 平台暂存的原始事件 → **各自窗口**的队列（`translate()` 按事件自带的 hwnd 投）。
                //   ★ ④ 必须在 ⑤ 之前：`input()` 是队列，`pumpEvents()` 往里投、`poll()` 往外取。反了 = "取到空队列、帧里再无事件"（不报错，窗口就是不动）。
                $platform->pumpEvents();

                // 单实例激活：一个进程一份载荷，后台应用优先，否则首个窗口应用。
                $activation = SingleInstance::nextActivation();
                if ($activation !== null) {
                    $receiver = $background ?? ($apps[\array_key_first($apps)] ?? null);
                    $receiver?->activateFromPayload($activation);
                }

                // 模态时长读一次、逐窗记账：同一次原生模态把整个循环挂起，对每个窗口都是真实发生的阻塞；读后即清，漏记会让下一次渲染误报卡顿。
                $modal = $platform->consumeModalBlockedMs();
                if ($modal > 0.0) {
                    foreach ($clocks as $clock) {
                        $clock->noteSuspended($modal);
                    }
                }

                $done = [];

                // 应用级队列（无窗口归属：托盘 / 托盘菜单 / 主题）：后台应用优先，否则首个窗口应用。
                self::dispatchAppEvents($platform, $apps, $background, $window, $ticker);

                // ⑤ 逐窗逐条派发
                foreach ($apps as $handle => $app) {
                    // 壳直接销毁的窗口（无关闭守卫 ⇒ 用户点 X 就没了）：框架收不到事件，只能显式查询存活。
                    //   不摘掉会对着死句柄跑一帧 ⇒ 客户区 0×0 紧约束 ⇒ 布局硬校验 Fatal（点 X 后闪错误框、时好时坏）。判据必须是显式存活查询，不能用"客户区 0×0"—— 最小化也是 0×0。
                    if (!$window->isAlive($handle)) {
                        // ★ 与关闭请求同一条收尾：不标归属，本窗的在途完成项就永远等不到帧 ——
                        //   存活窗口的帧时钟从此睡不下来（A185）。这条分支没有事件可借，只能靠查询。
                        $app->willDestroy();
                        $done[] = $handle;

                        continue;
                    }

                    // 调试桥按下暂停：连输入一起不派发，队列留在平台里等恢复。
                    // 只挡帧不挡输入会让"暂停"这句话撒谎 —— 状态照变，只是没画。
                    if ($ticker !== null && !$ticker->canAdvance()) {
                        continue;
                    }

                    $input = $platform->input($handle);

                    while (($event = $input->poll()) !== null) {
                        // 关闭请求**不进命中链**：它不是"点在某控件上"，无命中目标、也不该被浮层拦下，是窗口级生命周期（与 `WakeReason::Quit` 同族）。此分支在 `dispatchInput()` 之前并 `continue`（IME 位置不因"有人按了 X"而变）。
                        if ($event instanceof CloseRequestedEvent) {
                            // 应用说"可以"⇒ **框架**执行销毁（不是应用自己 close —— 那会再发一条 WM_CLOSE，自己问自己）。
                            if ($app->closeRequested()) {
                                // 先收归属再销毁：销毁后再标，本轮可能已经泵到本窗的
                                //   完成项（它会挂在一个再也不会有的帧上）。
                                $app->willDestroy();
                                // 销毁之后**这一窗立刻收工**：再跑一帧 = 对着死句柄求客户区 ⇒ 0×0 紧约束 ⇒ 布局硬校验 Fatal（点 X 后闪错误框）。不退出循环，其余窗口继续跑，表空才走。
                                $window->destroy($handle);
                                $done[] = $handle;

                                continue 2;   // 跳过这个窗口剩下的动作，直接看下一个窗
                            }

                            continue;   // 应用拒绝：窗口原样留着，什么都不做
                        }

                        $eventNow = $platform->now();

                        // 窗口级事件先分流：不进命中链，也不该被调试拾取拦下
                        if ($app->handleSystemEvent($event, $eventNow)) {
                            continue;
                        }

                        // A58：调试桥可选地消费输入（活窗口拾取）。必须排在 `dispatchInput()`
                        // 之前 —— 吞掉 down、放过 up 会让脚本多出一条没有配对的 up，也会让
                        // InputRouter 对着一个已经消失的按下目标结算。不认识这个能力的桥
                        // 走原路，发布态（`$ticker === null`）零开销。
                        if ($ticker instanceof DebugInputInterceptor && $ticker->interceptInput($event)) {
                            continue;
                        }

                        $shape = $app->dispatchInput($event, $eventNow);
                        if ($shape !== null) {
                            // 光标由**这里**喂给 `WindowHost`：应用它需要平台类型，而框架不持平台 ⇒ 组合根是唯一合法位置。
                            $window->setCursor($handle, $shape);
                        }
                        // IME 时序双保险：组字可能发生在同帧的下一个输入事件（`TranslateMessage` 触发 WM_IME_STARTCOMPOSITION）⇒ 事件处理后立即同步 caret，不等帧末（帧末版会晚到，输入法已按旧位置放过一次候选框）。与帧末那次同口径。
                        $platform->imeCaret($handle, $app->imeCaretRect());
                    }

                    // ⑥ 帧（顺序不可换：`wantsFrame()` 读的是跑完这一帧之后的状态）。
                    //   派发期间弹的原生模态（`Dialog::alert()` 同步阻塞）在这里补读，逐窗记账；漏读会让关框后的下一帧误报"两帧间隔 N ms"。
                    $more = $platform->consumeModalBlockedMs();
                    if ($more > 0.0) {
                        foreach ($clocks as $clock) {
                            $clock->noteSuspended($more);
                        }
                    }

                    $frameNow = $platform->now();
                    if ($clocks[$handle]->shouldAdvance($app, $frameNow)) {
                        $clocks[$handle]->advance(
                            $app,
                            $frameNow,
                            $platform->screen($handle)->viewport(),
                        );
                        // ⑦ IME 定位：框架算几何（逻辑像素）、平台做量化。
                        //   组合根不调这一行 = 输入法候选框贴在窗口左上角（能打字、候选框位置错）。
                        $platform->imeCaret($handle, $app->imeCaretRect());
                    } else {
                        // 未到本窗帧点仍要泵：定时器 / 异步 / IO 不能因为高刷或别的窗叫醒就延迟消费。
                        $app->pump($frameNow);
                    }

                    // 单步预算在**帧真的跑完**之后扣：暂停请求本身不能算一帧。
                    $ticker?->afterFrame();
                }

                // 摘掉已关掉的窗口：在 `foreach` 里改 `$apps` 会破坏遍历 ⇒ 循环后统一摘。
                foreach ($done as $handle) {
                    unset($apps[$handle], $clocks[$handle], $refreshAt[$handle]);
                }

                // 后台成员：不画帧，但异步泵（IO / 任务 / 定时器）要走；调试暂停与窗口同口径。
                if ($background !== null && ($ticker === null || $ticker->canAdvance())) {
                    $background->tickBackground($platform->now());
                    $ticker?->afterFrame();
                }

                // 帧末收口：本轮流经的输入 / 泵 / 应用级事件里出现的"失败没人接"在此统一判。
                Future::flushUnhandled();

                // 没有窗口也没有后台成员 ⇒ 收工（有后台成员时表空照样继续）。
                if ($apps === [] && $background === null) {
                    break;
                }
            }
        } finally {
            // 关窗、Quit、异常都走这里：发现文件里的条目不能比窗口活得久。
            $ticker?->close();
            // 仍在表里的窗口 = 没走过关窗路径（quit / 平台 Quit / 异常退出）。
            // 必须补 willDestroy()：管线不 close ⇒ SettleQueue 的在途项钉住死窗、
            // surface 不 release ⇒ A288「关窗随设备释放」在这些出口失效。
            // 关窗路径的已 unset、不会再调；willDestroy() 幂等。
            foreach ($apps as $app) {
                $app->willDestroy();
            }
            // 后台成员同样收尾（幂等）：EventLoop 可被直接调用，不能依赖 WindowSet 的 finally。
            $background?->willDestroy();
            self::$quitRequested = false;
        }
    }

    /**
     * 后台应用等多久：定时器到点时刻与"只能轮询的在途异步"的帧节奏取较早者。
     * 都没活 ⇒ `-1`（无限等，交给 OS 消息 / 唤醒）。
     */
    private static function backgroundWaitMs(Application $app, float $nowMs): float
    {
        $due = $app->nextDeadlineMs();
        $polling = $app->wantsFrame() || $app->hasPolledAsync();
        if (!$polling && $due === null) {
            return -1.0;
        }

        $wait = $polling
            ? ($app->needsFrameImmediately() ? 0.0 : FrameClock::FRAME_MS)
            : \PHP_FLOAT_MAX;
        if ($due !== null) {
            $wait = \min($wait, \max(0.0, $due - $nowMs));
        }

        return $wait;
    }

    /**
     * 询问全部循环成员是否允许本次退出（`onExitRequested()`）；任一拒绝即取消。
     *
     * 窗口应用各自一次（同一实例多窗时不重复问——`spl_object_id` 去重），最后问后台应用。
     * `WindowSet` 的原生同步退出钩子与事件式退出路径共用本方法，保证两路口径一致。
     *
     * @param array<int, Application> $apps
     * @internal 只有 `EventLoop` 与 `WindowSet` 的退出钩子该调
     */
    public static function approveExit(array $apps, ?Application $background, ExitReason $reason): bool
    {
        $seen = [];
        foreach ($apps as $app) {
            $id = \spl_object_id($app);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            if (!$app->exitRequested($reason)) {
                return false;
            }
        }

        return $background === null || $background->exitRequested($reason);
    }

    /**
     * 应用级事件（队列 0）：托盘激活 / 托盘菜单 / 主题等无窗口归属的事件。
     * 收件人：后台应用优先，否则首个窗口应用。
     *
     * @param array<int, Application> $apps
     */
    private static function dispatchAppEvents(
        Platform $platform,
        array $apps,
        ?Application $background,
        WindowHost $window,
        ?DebugTicker $ticker,
    ): void {
        $receiver = $background ?? ($apps[\array_key_first($apps)] ?? null);
        if ($receiver === null || ($ticker !== null && !$ticker->canAdvance())) {
            return;
        }

        $handle = null;
        if ($receiver !== $background) {
            $key = \array_search($receiver, $apps, true);
            $handle = $key === false ? null : (int) $key;
        }

        $input = $platform->input(0);
        while (($event = $input->poll()) !== null) {
            if ($event instanceof CloseRequestedEvent) {
                Errors::report(
                    'close-requested 进了应用级队列（缺窗口归属）—— 已丢弃；关闭请求必须带 hwnd',
                    Errors::DIAGNOSTIC,
                );

                continue;
            }

            $eventNow = $platform->now();
            if ($receiver->handleSystemEvent($event, $eventNow)) {
                continue;
            }
            // A58：调试桥可选地消费输入（活窗口拾取）—— 与窗口队列派发同口径。
            if ($ticker instanceof DebugInputInterceptor && $ticker->interceptInput($event)) {
                continue;
            }
            if ($handle === null) {
                continue;   // 后台应用没有树：非系统事件没有可派发的对象
            }

            $shape = $receiver->dispatchInput($event, $eventNow);
            if ($shape !== null) {
                $window->setCursor($handle, $shape);
            }
            $platform->imeCaret($handle, $receiver->imeCaretRect());
        }
    }
}
