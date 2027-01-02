<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Debug\Trace;

use Drift\App\Io\AsyncHttp;
use Drift\App\Io\IoPoller;
use Drift\Async\Future;
use Drift\Commands\CommandArg;
use Drift\Commands\CommandGate;
use Drift\Commands\CommandHandler;
use Drift\Commands\CommandRegistry;
use Drift\Core\Pipeline;
use Drift\Debug\TraceSink;
use Drift\Geometry\BoxConstraints;
use Drift\Input\AcceleratorTable;
use Drift\Input\CursorShape;
use Drift\Input\InputEvent;
use Drift\Input\SemanticsTree;
use Drift\Input\TrayActivation;
use Drift\Layout\RenderBox;
use Drift\Platform\Clipboard;
use Drift\Platform\ExitReason;
use Drift\Rendering\RenderSurface;
use Drift\Text\TextMetricsProvider;
use Drift\Theme\ThemeData;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\Modal;
use Drift\Widget\Snackbar;
use Drift\Widget\Widget;

/**
 * 应用声明与公共门面：应用只写 `buildRoot()` / `title()` / `commands()`。
 *
 * 每窗口的根树、帧循环、焦点、输入与浮层住 {@see AppShell}；本类保留公共
 * 入口，应用、组合根与测试的调用方式不变。
 *
 * ## 能力域索引（public 面按域读，不按声明顺序）
 *
 * | 域 | 入口 |
 * |---|---|
 * | 内容与结构 | `buildRoot()` · `title()` · `root()` · `rootBox()` · `treeRoots()` · `treeRootOrigins()` |
 * | 生命周期与帧 | `attach()` · `frame()` · `repaintForResize()` · `willDestroy()` · `closeRequested()` · `exitRequested()` · `wantsFrame()` · `needsFrameImmediately()` · `nextDeadlineMs()` · `frameStats()` · `frameBudgetMs()` · `noteFrameCost()` · `lastTimestampMs()` · `lastInputMs()` |
 * | 命令与输入 | `commands()` · `commandGates()` · `router()` · `register()` · `dispatch()` · `dispatchInput()` · `handleSystemEvent()` · `input()` · `accelerators()` · `drag()` · `focus()` · `requestFocus()` |
 * | 主题与环境 | `theme()` · `environment()` · `environmentValues()` · `setEnvironment()` · `clipboard()` · `metrics()` · `scope()` |
 * | 异步与定时 | `after()` · `cancelAfter()` · `taskHost()` · `submit()` · `submitWith()` · `http()` · `io()` |
 * | 浮层与提示 | `showMenu()` · `closeMenu()` · `showModal()` · `closeModal()` · `dismissOverlay()` · `overlays()` · `closeAllOverlays()` · `overlayFade()` · `showSnackbar()` · `dismissSnackbar()` · `toggleWidgetPanel()` |
 * | 语义与无障碍 | `semanticsTree()` · `invokeSemanticsNode()` · `setSemanticsValue()` · `setSemanticsExpanded()` · `setSemanticsScroll()` · `setSemanticsSink()` · `setAnnounceSink()` · `announce()` · `semanticsMode()` |
 * | 调试与量具 | `setTraceSink()` · `traceSink()` · `setFrameObserver()` · `setDebugOverlay()` · `setDebugHighlight()` · `setDebugPickArmed()` · `debugPickArmed()` · `requestOverlayRepaint()` · `requestPaint()` · `pipeline()` |
 * | 线程与 IME | `uiThreadId()` · `assertUiThread()` · `imeCaretRect()` |
 * | 子类扩展点 | `buildRoot()`（抽象） · `onCloseRequested()` · `onExitRequested()` · `onSystemThemeChanged()` · `onTrayActivated()` |
 *
 * @api
 */
abstract class Application implements ApplicationHost, FrameDriver
{
    /** 一帧预算（毫秒，60fps）。用途是回答“超了先砍谁”，不是 CPU 分配表。 */
    public const float BUDGET_MS = 16.7;

    /** 连续多少帧超预算才算“真超”（单帧超常是 GC 或系统抢占）。 */
    public const int OVER_BUDGET_FRAMES = 10;

    /**
     * 降级用的耗时分组（毫秒），不是帧阶段 —— 阶段顺序看 `FrameStage::ORDERED`。
     * 超了先砍语义推送，`layout` / `paint` / `present` 永不砍。
     */
    public const array STAGE_BUDGET_MS = [
        'A 组（四个泵）' => 1.0,
        'settle' => 1.0,
        'layout' => 2.0,
        'paint' => 4.0,
        'present' => 5.0,
        '余量' => 3.7,
    ];

    private readonly AppShell $shell;

    /** @param iterable<string, CommandHandler> $handlers 构造期注册的本窗 handler */
    public function __construct(iterable $handlers = [], ?AppScope $scope = null)
    {
        $this->shell = new AppShell(
            $this,
            $scope,
            $handlers,
            function (): void {
                $this->onSystemThemeChanged();
            },
            function (TrayActivation $action): void {
                $this->onTrayActivated($action);
            },
        );
    }

    /** 应用子树（只写这一个方法就能跑起来） */
    abstract public function buildRoot(): Widget;

    /** 窗口标题 */
    public function title(): string
    {
        return 'Drift';
    }

    /**
     * 命令处理器：`命令名 => handler`，不是 `list<handler>`。
     *
     * @return iterable<string, CommandHandler>
     *
     * @api
     */
    public function commands(): iterable
    {
        return [];
    }

    /**
     * 命令门控：`命令名 => CommandGate`。键必须与 `commands()` 对齐。
     *
     * @return iterable<string, CommandGate>
     *
     * @api
     */
    public function commandGates(): iterable
    {
        return [];
    }

    /**
     * 系统主题变了。应用自己持 screen 时在这里重读并更新 `theme()` 的来源。
     *
     * 调用时机在 `applyNewContext()` 之前 —— 钩子跑完 `theme()` 才是新值。
     *
     * @api
     */
    protected function onSystemThemeChanged(): void
    {
    }

    /**
     * 托盘图标被激活（左键 / 双击 / 右键）。托盘是应用级，默认无事发生。
     *
     * @api
     */
    protected function onTrayActivated(TrayActivation $action): void
    {
    }

    /**
     * 窗口被要求关闭 —— 回答“同意吗”。默认 `true`。
     *
     * 只在组合根声明了守卫的窗口上会被问；调用点在帧边界，故可安全弹模态框。
     *
     * @api
     */
    protected function onCloseRequested(): bool
    {
        return true;
    }

    /**
     * 供 `EventLoop` 调（`onCloseRequested()` 是 `protected`）。
     *
     * @internal 只有 `EventLoop` 该调；应用覆写 {@see self::onCloseRequested()}
     */
    public function closeRequested(): bool
    {
        return $this->onCloseRequested();
    }

    /**
     * 平台请求应用退出（系统会话结束 / 终止信号 / 系统要求退出）—— 回答"同意吗"。
     * 默认 `true`；返回 `false` 会取消本次退出（Windows 会话结束会拦截系统关机）。
     *
     * ★ 与 `onCloseRequested()` 并列：那个是单窗关闭，这个是进程级退出。
     * ★ 调用点可能在原生回调里（Win32 `WM_QUERYENDSESSION`）：实现必须同步、尽快返回，
     *   不要弹无限等待的确认框；确需延迟退出请先返回 `false` 取消本次请求，保存完成后再
     *   自行调用 `quit()`（本版本不支持 macOS `NSTerminateLater` 式异步应答）。
     *
     * @api
     */
    protected function onExitRequested(ExitReason $reason): bool
    {
        return true;
    }

    /**
     * 供 `EventLoop` / 退出钩子调（`onExitRequested()` 是 `protected`）。
     *
     * @internal 只有 `EventLoop` / `WindowSet` 的退出钩子该调；应用覆写 {@see self::onExitRequested()}
     */
    public function exitRequested(ExitReason $reason): bool
    {
        return $this->onExitRequested($reason);
    }

    /** 第二实例带来的激活（打开文件 / 参数 / cwd）。默认忽略。 */
    protected function onActivation(ActivationPayload $payload): void
    {
    }

    /** @internal 只有 `EventLoop` 该调；应用覆写 {@see self::onActivation()} */
    final public function activateFromPayload(ActivationPayload $payload): void
    {
        $this->onActivation($payload);
    }

    /**
     * 供 `EventLoop` 在**销毁窗口之前**调：把本窗的"异步完成事件归属"收掉。
     *
     * ★ 顺序是契约：销毁后再标就晚了 —— 那一轮可能已经泵到本窗的完成项。
     * ★ `final`：壳直接销毁的窗口进来时 HWND 已经没了，覆写者在这里碰窗口就是
     *   `0×0` 紧约束 Fatal（正是本方法要防的事故）。它只做标记，不需要扩展点。
     * @internal 只有 `EventLoop` 该调
     */
    final public function willDestroy(): void
    {
        $this->shell->willDestroy();
    }

    /** 焦点链（`null` = 还没 attach）。 */
    public function focus(): ?FocusManager
    {
        return $this->shell->focus();
    }

    /** 控件层请求焦点。 */
    public function requestFocus(Element $target): void
    {
        $this->shell->requestFocus($target);
    }

    /** 应用作用域 —— 多窗口时共享字体 / 线程池 / IO / 主题。 */
    public function scope(): AppScope
    {
        return $this->shell->scope();
    }

    /** 异步 HTTP 门面（应用侧唯一入口）。 */
    public function http(): AsyncHttp
    {
        return $this->scope()->asyncHttp();
    }

    /**
     * 主题：默认取 `AppScope`。
     *
     * ★ 这四个能力（`theme` / `metrics` / `accelerators` / `clipboard`）的默认实现
     *   必须直接读 scope —— 壳是反过来调 `$app->theme()` 取覆写值的。改成转发
     *   `$this->shell->theme()` 就是无限递归。
     */
    public function theme(): ThemeData
    {
        return $this->scope()->theme();
    }

    /**
     * 根语境值：默认空（= 没装 i18n，控件用源码里的中文默认文案）。
     *
     * 装 i18n 在**构造期**调 {@see self::setEnvironment()}：
     *
     * ```php
     * parent::__construct();
     * $this->setEnvironment(EnvironmentValues::of(new Locale('zh-CN'))
     *     ->withKey(Messages::class, new ArrayMessages(['hello' => '你好'])));
     * ```
     *
     * ★ 快照住 `AppShell`（门面只持壳，见 `ApplicationShellSplitTest`）。
     * ★ `final`：唯一写入口是 `setEnvironment()`。覆写这个方法返回"每次现造一份
     *   快照"看起来无害，实际会让 `withEnv()` 的身份判等永远不成立 ⇒ 每次主题
     *   事件都全树重建。零覆写者的现在收口，比留一个静默性能坑划算。
     */
    final public function environmentValues(): EnvironmentValues
    {
        return $this->shell->environmentValues();
    }

    /**
     * 换根语境值（换语言）：已挂载的树立刻按新语境重建。
     *
     * ★ 走 `pushContext()` 那条路（与主题、窗口档同一个下发口），不是"把快照变成
     *   订阅"：语境值不是响应式数据，由组合根**推**下来。
     * ★ 未挂载时只记值 —— `AppShell::attach()` 建根上下文时读一次。
     * ★ 传同一份快照 ⇒ 什么都不做（`Element::applyContext()` 按身份短路）。
     */
    final public function setEnvironment(EnvironmentValues $environment): void
    {
        $this->shell->setEnvironment($environment);
    }

    /** 后台执行端口（应用级，一个进程一个池）。 */
    final public function taskHost(): ?TaskHost
    {
        return $this->scope()->taskHost();
    }

    /** 提交一个后台任务，策略从 `AppScope` 读取。 */
    final public function submit(Job $job): Future
    {
        return $this->submitInScope($this->scope()->dispatch(), $job);
    }

    /** 显式策略提交口：调用点自己决定同步 / 拒绝 / 后台。 */
    final public function submitWith(TaskDispatch $dispatch, Job $job): Future
    {
        return $this->submitInScope($dispatch, $job);
    }

    /**
     * 提交时的归属 = 正在执行的窗口作用域；从帧外（初始化 / 测试）调时显式进入
     * 本应用管线，别让归属落到上一个跑帧的窗口或为空（否则完成事件会跑在别人的帧里）。
     */
    private function submitInScope(TaskDispatch $dispatch, Job $job): Future
    {
        /** @var Future $future */
        $future = Pipeline::scoped($this->pipeline(), function () use ($dispatch, $job): Future {
            return $dispatch->submit($job);
        });

        return $future;
    }

    /** 上一帧的时间戳。 */
    public function lastTimestampMs(): float
    {
        return $this->shell->lastTimestampMs();
    }

    /** 最近一次输入派发的时刻。 */
    public function lastInputMs(): float
    {
        return $this->shell->lastInputMs();
    }

    /** 加速键表（应用级）。 */
    public function accelerators(): AcceleratorTable
    {
        return $this->scope()->accelerators();
    }

    /** 剪贴板端口（`null` = 本应用没有）。 */
    public function clipboard(): ?Clipboard
    {
        return $this->scope()->clipboard();
    }

    /** 应用侧唯一的能力入口。 */
    public function environment(): AppEnvironment
    {
        return $this->shell->environment();
    }

    /** 字体度量（应用级，整个进程一份）。 */
    public function metrics(): TextMetricsProvider
    {
        return $this->scope()->metrics();
    }

    /**
     * 本窗命令表（注册 / 门控查询）。
     *
     * ★ 派发请走 {@see self::dispatch()}：它先门控、再树内冒泡；注册表本身
     *   只有 `dispatchRegistered()`，不承担整条链。
     */
    public function router(): CommandRegistry
    {
        return $this->shell->router();
    }

    /**
     * 挂载：建根 Element、整棵树挂上。
     *
     * @param float $timestampMs 首帧时间戳（平台单调毫秒）；首帧前起的动画与定时器以它为时基
     */
    public function attach(
        RenderSurface $surface,
        BoxConstraints $constraints,
        ?BuildContext $context = null,
        float $timestampMs = 0.0,
    ): void {
        $this->shell->attach($surface, $constraints, $context, $timestampMs);
    }

    /**
     * 无窗口后台应用的初始化：线程 / 时基 / 异步端口 / 命令表，不建树、不挂表面。
     * 由 `WindowSet::background()` 调；后台应用必须是独立实例，不能再挂到窗口。
     *
     * @internal
     */
    final public function attachBackground(float $timestampMs = 0.0): void
    {
        $this->shell->attachBackground($timestampMs);
    }

    /**
     * 后台 tick（只泵异步与定时器，不排版不绘制）。只有 `EventLoop` 调。
     *
     * @internal
     */
    final public function tickBackground(float $timestampMs): void
    {
        $this->shell->tickBackground($timestampMs);
    }

    /**
     * 请求退出主循环（进程级：全部窗口与后台成员收工；`WindowSet::run()` 的收尾照常跑）。
     * 可在托盘菜单 / 定时器 / 激活回调里调，也可在 `run()` 之前调（立即生效）。
     *
     * @api
     */
    final public function quit(): void
    {
        EventLoop::requestQuit();
    }

    /** 根 Element（挂载后才有）。 */
    public function root(): ?Element
    {
        return $this->shell->root();
    }

    /**
     * 全部渲染树根：主树在前，浮层在后。
     *
     * ★ 门面转发 `AppShell::treeRoots()`，**不在这里再写一遍遍历** ——
     *   浮层遍历只允许一个出口（`SecondTreeTest` 咬红），漏一处就是下一次
     *   "菜单里的节点查不到"这种不报错的缺口。
     *
     * @internal 查询面按节点找活树元素时用
     * @return list<Element>
     */
    public function treeRoots(): array
    {
        return $this->shell->treeRoots();
    }

    /**
     * 全部渲染树根及其视口原点：主树在前，浮层在后。
     *
     * 与 {@see self::treeRoots()} 共用 `AppShell` 的同一个收集点；点选反查要按
     * `InputRouter` 的口径把视口坐标减掉浮层原点，所以不能只拿 Element 列表。
     *
     * @internal 点选查询用
     * @return list<array{element: Element, x: float, y: float}>
     */
    public function treeRootOrigins(): array
    {
        return $this->shell->treeRootOrigins();
    }

    /** UI 线程 id（`0` = 未挂载）。 */
    public function uiThreadId(): int
    {
        return $this->shell->uiThreadId();
    }

    /** UI 线程断言；未挂载不算失败。 */
    public function assertUiThread(string $where): void
    {
        $this->shell->assertUiThread($where);
    }

    /** IME 定位用的光标矩形。 */
    public function imeCaretRect(): ?array
    {
        return $this->shell->imeCaretRect();
    }

    /**
     * 跑一帧：平台每帧调一次。
     *
     * ★ 帧内"当前录制器"= 本窗口那一份（`null` 也压，见 {@see Trace::enter()}）。
     *   不压的话，这个窗口的帧会从栈里拿不到东西、落到进程默认值上 —— 也就是
     *   **另一个窗口**的录制器：它的节点表会混进这一页的节点、帧号被推走、指纹
     *   跟着变，而两份报告各自看起来都正常。
     *
     * 录制边界必须成对，故收在这里而不是壳里（壳有零视口提前返回，散在壳里会漏掉
     * 那一帧）。
     *
     * ★ `try/finally`：帧内抛异常时也必须 `endFrame`，否则 recorder 停在
     *   `open` 状态，**下一帧**的 `openCauses` 会把这一帧的残余一起吞进去 ——
     *   一条"看起来合理、实际跨越了两帧"的因果边。异常帧本身标 `aborted`：
     *   半截的 `rebuilt` / `costMs` 不能当正常帧读。
     */
    public function frame(float $timestampMs, BoxConstraints $constraints): void
    {
        Trace::enter($this->shell->debug()->frameSink());

        try {
            // ★ 不把上面那个值另存一份交给下面：帧内"用谁的账本"只由栈回答。
            //   另存一份就有两个可以分别写错的地方（"栈说什么"与"这一帧用谁"），
            //   而它们分叉时的表现正是这一层要堵的那种静默串证据。
            $recorder = Trace::current();
            if ($recorder === null) {
                $this->shell->frame($timestampMs, $constraints);

                return;
            }

            $t0 = \hrtime(true);
            $recorder->beginFrame($timestampMs);
            $aborted = true;
            try {
                $this->shell->frame($timestampMs, $constraints);
                $aborted = false;
            } finally {
                $recorder->endFrame(
                    $this->shell->frameStats()->facts,
                    (\hrtime(true) - $t0) / 1e6,
                    $this->root(),
                    $aborted,
                );
            }
        } finally {
            Trace::leave();
        }
    }

    /**
     * 只跑 IO / 任务 / 定时器泵，不重建 / 排版 / 绘制。
     *
     * @internal 框架主循环在本窗未到帧点时调用
     */
    public function pump(float $timestampMs): void
    {
        $this->shell->pump($timestampMs);
    }

    /**
     * 帧时钟周期交给预算记账（随刷新率缩放）。
     *
     * @internal FrameClock 调
     */
    public function setFrameBudgetMs(float $budgetMs): void
    {
        $this->shell->setFrameBudgetMs($budgetMs);
    }

    /** 拖动 resize 专用的轻量重绘。 */
    public function repaintForResize(BoxConstraints $constraints): void
    {
        $this->shell->repaintForResize($constraints);
    }

    /**
     * 把这个窗口的录制器交给壳（`null` = 解绑）。
     *
     * ★ 为什么参数是 `?TraceSink` 而不是 `bool $recording`：录制器是有状态的实例，
     *   同进程可以有第二个（另一个窗口）。壳只要"记账时用哪一份"，不需要知道
     *   有几份、谁是当前 —— 那两件事归 {@see Trace::current()}。
     *
     * @internal 调试会话专用（`DebugSession::open()` / `close()`）
     */
    public function setTraceSink(?TraceSink $sink): void
    {
        $this->shell->debug()->setSink($sink);
    }

    /**
     * 挂/摘帧出口观察者（`null` = 摘）—— 每帧画完之后拿到画布与帧号。
     *
     * ★ 与 {@see self::setTraceSink()} 是两件事：录制器记**事实**（几何、重画、因果），
     *   观察者拿**画面**。事实是证据，画面只能看 —— 所以它不参与任何判据，
     *   也不进包（见 `docs/concepts/evidence-model.md`）。
     *
     * @param null|\Closure(\Drift\Rendering\Canvas, int): void $observer
     * @internal 调试会话专用（live 宿主取帧给 web）
     */
    public function setFrameObserver(?\Closure $observer): void
    {
        $this->shell->debug()->setFrameObserver($observer);
    }

    /**
     * 装/摘检查器叠加层（`null` = 摘）—— 画在快照之后、`endFrame()` 之前。
     *
     * ★ 闭包返回"这一帧画了东西吗"。壳只记这个布尔，不解释"为什么没画"：
     *   那是策略层能答的事（选中已卸载 / 盒在视口外 / 所有层都关）。
     *
     * @param null|\Closure(\Drift\Rendering\Canvas): bool $painter
     * @internal 调试会话专用
     */
    public function setDebugOverlay(?\Closure $painter): void
    {
        $this->shell->debug()->setPainter($painter);
    }

    /**
     * 叠加层输入变了（开关 / 选中），请求重画一帧。
     *
     * @internal 调试会话专用
     */
    public function requestOverlayRepaint(): void
    {
        $this->shell->debug()->requestRepaint();
    }

    /**
     * 请求画一帧（一次性）—— 画面通道用它给静止的应用补上第一张图。
     *
     * @internal 调试会话专用
     */
    public function requestPaint(): void
    {
        $this->shell->debug()->requestOnDemandPaint();
    }

    /**
     * 这个窗口**绑定**的录制器（`null` = 没在录）。
     *
     * 与 {@see self::frame()} 实际用的那一份不同：帧里还可能借用无主的录制器
     * （测试 / bench），而"这个窗口有没有自己的会话"只看绑定的这一份。
     */
    public function traceSink(): ?TraceSink
    {
        return $this->shell->debug()->boundSink();
    }

    /**
     * 让调试叠加层描边这个元素（`null` = 清除）。
     *
     * ★ 为什么参数是 `?Element` 而不是节点号：号是调试层的词汇（`TraceSink` 的发号实现、
     *   每会话重发、只在发它的会话里有效）。应用层不必懂它，调试会话把号解析成
     *   活元素再交过来 —— 解析只此一份（{@see Element::findInRoots()}）。
     * ★ 它**不改结构**：只影响下一帧多画一层描边。见 `AppShell::setDebugHighlight()`。
     *
     * @internal 调试会话专用（`debug highlight` 出口 / 协议 `highlight` 方法）
     */
    public function setDebugHighlight(?Element $element): void
    {
        $this->shell->debug()->setHighlight($element);
    }

    /**
     * 拾取模式：由宿主（`LiveTicker`）写，HUD 读。应用自己永不调用。
     *
     * @internal 调试会话专用
     */
    public function setDebugPickArmed(bool $armed): void
    {
        $this->shell->debug()->setPickArmed($armed);
    }

    /** @internal 调试会话专用 */
    public function debugPickArmed(): bool
    {
        return $this->shell->debug()->pickArmed();
    }

    /** 排一个一次性延时回调。 */
    public function after(int $milliseconds, \Closure $callback): int
    {
        return $this->shell->after($milliseconds, $callback);
    }

    /** 撤销一个延时回调。 */
    public function cancelAfter(int $id): void
    {
        $this->shell->cancelAfter($id);
    }

    /** 本应用还需要下一帧吗。 */
    public function wantsFrame(): bool
    {
        return $this->shell->wantsFrame();
    }

    /** 欠的账是“立刻跑”那一档吗。 */
    public function needsFrameImmediately(): bool
    {
        return $this->shell->needsFrameImmediately();
    }

    /** 下一个到点的定时器；`null` = 没有。 */
    public function nextDeadlineMs(): ?float
    {
        return $this->shell->nextDeadlineMs();
    }

    /**
     * 异步泵还有只能靠轮询的在途工作（定时器之外决定下一轮等多久）。
     *
     * @internal 给 `EventLoop` 的后台等待层用
     */
    public function hasPolledAsync(): bool
    {
        return $this->shell->hasPolledAsync();
    }


    /** 本应用的帧管线。 */
    public function pipeline(): Pipeline
    {
        return $this->shell->pipeline();
    }

    /** 一帧的完整事实（一次取快照，见 `FrameStats`）。 */
    public function frameStats(): FrameStats
    {
        return $this->shell->frameStats();
    }

    /**
     * 当前帧预算（毫秒）：随窗口所在显示器的刷新率变化（未知或还没跑过帧时是 60Hz 的 16.7ms）。
     * 与 `frameStats()` 同属帧事实；HUD、自适配策略读它，不自己假设 60fps。
     */
    public function frameBudgetMs(): float
    {
        return $this->shell->frameBudgetMs();
    }

    /** 记一次帧耗时。 */
    public function noteFrameCost(float $milliseconds): void
    {
        $this->shell->noteFrameCost($milliseconds);
    }





    /** 注入语义树消费者；不注入 ⇒ 不建语义树。 */
    public function setSemanticsSink(callable $sink): void
    {
        $this->shell->semantics()->setSink($sink);
    }

    /**
     * 注入读屏播报消费者；不注入 ⇒ `announce()` 返回 `false`。
     *
     * @internal 组合根经 `Window::onSemantics()` 自动接上，应用一般不用直接调
     */
    public function setAnnounceSink(callable $sink): void
    {
        $this->shell->semantics()->setAnnounceSink($sink);
    }

    /**
     * 读屏实时播报（live region）：让读屏念一句短消息，不依赖选中、不弹系统通知。
     *
     * `$assertive = true` 打断当前朗读（断言型），默认 `false` 排队等待（礼貌型）。
     * 需先开 `Window::onSemantics()`；未开或消息为空白时返回 `false` 且不调桥。
     *
     * @return bool 是否交给了平台无障碍桥（已接播报消费者且消息非空白）
     */
    public function announce(string $message, bool $assertive = false): bool
    {
        return $this->shell->semantics()->announce($message, $assertive);
    }

    /**
     * 未命名交互控件审计：返回 `list<array{id:int, role:string, name:string, type:string, element:int}>`。
     *
     * `role` 为空 ⇒ 可聚焦但未声明语义（Tab 停靠、读屏看不见；`id`=0，用 `element` 区分实例）；
     * 否则为交互角色但缺可访问名（`id` 为语义节点 id，`type` 为控件短类名）。
     *
     * @return list<array{id:int, role:string, name:string, type:string, element:int}>
     */
    public function a11yAudit(): array
    {
        return $this->shell->semantics()->audit();
    }

    /** 现建语义树给 dev 内省（A77）；与 UIA 推送同口径，不进每帧、不进证据。 */
    public function semanticsTree(): SemanticsTree
    {
        return $this->shell->semantics()->tree();
    }

    /** 按语义节点 id 激活一次（id 见 `semanticsTree()` 的节点）。 */
    public function invokeSemanticsNode(int $id): bool
    {
        return $this->shell->semantics()->invoke($id);
    }

    /** 按语义节点 id 写入一个值。 */
    public function setSemanticsValue(int $id, string $value): bool
    {
        return $this->shell->semantics()->setValue($id, $value);
    }

    /** 按语义节点 id 展开 / 折叠一行。 */
    public function setSemanticsExpanded(int $id, bool $expand): bool
    {
        return $this->shell->semantics()->setExpanded($id, $expand);
    }

    /** 按语义节点 id 把滚动容器滚到某百分比（两轴，`-1` = 该轴不动）。 */
    public function setSemanticsScroll(int $id, float $horizontalPercent, float $verticalPercent): bool
    {
        return $this->shell->semantics()->setScroll($id, $horizontalPercent, $verticalPercent);
    }

    /** 上次语义推送的档位。 */
    public function semanticsMode(): string
    {
        return $this->shell->semantics()->mode();
    }



    /** 非阻塞 I/O 轮询器（`null` = 未挂载）。 */
    public function io(): ?IoPoller
    {
        return $this->shell->io();
    }

    /**
     * 输入路由（命中链 / 指针捕获 / 拖动相位）。
     *
     * @internal 控件与测试用；应用业务代码不该碰
     */
    public function input(): InputRouter
    {
        return $this->shell->input();
    }




    /**
     * 窗口级事件（失活 / 主题）—— 平台循环在派发输入之前调，不进命中链。
     *
     * @internal 平台循环入口；应用与测试通常用 `dispatchInput()`
     */
    public function handleSystemEvent(InputEvent $event, ?float $timestampMs = null): bool
    {
        return $this->shell->handleSystemEvent($event, $timestampMs);
    }

    /** 喂一条平台事件。 */
    public function dispatchInput(InputEvent $event, ?float $timestampMs = null): ?CursorShape
    {
        return $this->shell->dispatchInput($event, $timestampMs);
    }

    /** 派发一条命令。 */
    public function dispatch(string $name, ?CommandArg $arg = null): bool
    {
        return $this->shell->dispatch($name, $arg);
    }

    /** 注册一个 handler（不必进构造器）。 */
    public function register(string $name, CommandHandler $handler): void
    {
        $this->shell->register($name, $handler);
    }

    /**
     * 拖动状态机（读面：`isDragging()` / `active()` / `source()` / `hoverTarget()`）。
     *
     * ★ 没有 `beginDrag()` / `updateDrag()` 这类直调入口：拖动是**指针手势**，
     *   相位只由 `dispatchInput()` 里的 `down` / `move` / `up` / `leave` 推进。
     *   程序化起拖会造出第二套"拖动源是谁"的答案（命中链上的声明者 vs `lastHit()`），
     *   两者迟早不一致 —— 需要拖动的地方一律声明 `Draggable`。
     */
    public function drag(): DragController
    {
        return $this->shell->drag();
    }

    /** 测试：把根盒拿出来做几何断言。 */
    public function rootBox(): ?RenderBox
    {
        return $this->shell->rootBox();
    }

    /** 打开浮层面板。 */
    public function showMenu(
        Widget $panel,
        ?Element $anchor = null,
        ?float $atX = null,
        ?float $atY = null,
    ): void {
        $this->shell->overlayManager()->showMenu($panel, $anchor, $atX, $atY);
    }

    /** 关掉菜单 / 下拉（模态、通知与提示不受影响）。 */
    public function closeMenu(): void
    {
        $this->shell->overlayManager()->closeMenu();
    }

    /** 清空所有浮层（含模态 / 通知 / 提示）。 */
    public function closeAllOverlays(): void
    {
        $this->shell->overlayManager()->closeAllOverlays();
    }

    /**
     * 浮层进出场动画时长（毫秒；`0` = 硬切，默认）。
     *
     * ★ 默认关是刻意的：既有像素基线与 feature 断言都按"浮层即时出现/消失"写。
     * ★ 只影响之后入栈的条目 —— 已经在显示的浮层不会突然开始淡入。
     * ★ 出场期间条目仍被绘制，但对命中 / 焦点陷阱 / `isMenuOpen()` 已经不存在了。
     */
    public function overlayFade(float $ms = 140.0): void
    {
        $this->shell->overlayManager()->fade($ms);
    }

    /** 弹一条底部通知。 */
    public function showSnackbar(Snackbar $snackbar): void
    {
        $this->shell->overlayManager()->showSnackbar($snackbar);
    }

    /** 收掉当前通知。 */
    public function dismissSnackbar(): void
    {
        $this->shell->overlayManager()->dismissSnackbar();
    }

    /** 当前是否有通知在显示。 */
    public function hasSnackbar(): bool
    {
        return $this->shell->overlayManager()->hasSnackbar();
    }

    /** 排队等待的通知条数。 */
    public function snackbarQueueLength(): int
    {
        return $this->shell->overlayManager()->snackbarQueueLength();
    }

    /** 当前通知的条目。 */
    public function snackbarEntry(): ?OverlayEntry
    {
        return $this->shell->overlayManager()->snackbarEntry();
    }

    /** 浮层栈的只读视图（开 / 关走 `showMenu()` / `closeMenu()` 等入口）。 */
    public function overlays(): OverlayView
    {
        return $this->shell->overlayManager()->overlays();
    }

    /** 轻量弹出层（菜单 / 下拉 / 右键菜单）是否开着。 */
    public function isMenuOpen(): bool
    {
        return $this->shell->overlayManager()->isMenuOpen();
    }

    /** 打开模态。 */
    public function showModal(Modal $modal): void
    {
        $this->shell->overlayManager()->showModal($modal);
    }

    /** 关掉模态。 */
    public function closeModal(): void
    {
        $this->shell->overlayManager()->closeModal();
    }

    /** 按条目关浮层。 */
    public function dismissOverlay(OverlayEntry $e): void
    {
        $this->shell->overlayManager()->dismissOverlay($e);
    }

    /** 模态是否开着。 */
    public function isModalOpen(): bool
    {
        return $this->shell->overlayManager()->isModalOpen();
    }

    /** 当前模态。 */
    public function modal(): ?Modal
    {
        return $this->shell->overlayManager()->modal();
    }

    /** 开 / 关控件声明的面板。 */
    public function toggleWidgetPanel(Element $anchor, \Closure $factory): void
    {
        $this->shell->overlayManager()->toggleWidgetPanel($anchor, $factory);
    }
}
