<?php
declare(strict_types=1);

namespace Drift\App;

use Drift\Debug\Trace;

use Drift\App\Io\IoPoller;
use Drift\Commands\CommandArg;
use Drift\Commands\CommandHandler;
use Drift\Commands\CommandRouter;
use Drift\Core\Pipeline;
use Drift\Debug\TraceSink;
use Drift\Errors;
use Drift\Geometry\BoxConstraints;
use Drift\Input\AcceleratorTable;
use Drift\Input\CursorShape;
use Drift\Input\InputEvent;
use Drift\Input\ThemeChangedEvent;
use Drift\Input\TrayActivatedEvent;
use Drift\Input\TrayActivation;
use Drift\Input\TrayMenuItemActivatedEvent;
use Drift\Input\WindowDeactivatedEvent;
use Drift\Platform\Clipboard;
use Drift\Layout\RenderBox;
use Drift\Layout\LayoutTolerance;
use Drift\Layout\RenderScrollView;
use Drift\Rendering\Canvas;
use Drift\Rendering\ColorToken;
use Drift\Rendering\FrameStage;
use Drift\Rendering\Paint;
use Drift\Rendering\RenderSurface;
use Drift\Rendering\SurfaceProfile;
use Drift\Text\TextMetricsProvider;
use Drift\Widget\Scrollable;
use Drift\Theme\ThemeData;
use Drift\Widget\BuildContext;
use Drift\Widget\Element;
use Drift\Widget\EnvironmentValues;
use Drift\Widget\Interaction\FocusHost;
use Drift\Widget\Modal;
use Drift\Widget\Snackbar;
use Drift\Widget\State;
use Drift\Widget\States;
use Drift\Widget\Widget;
use Drift\Widget\WindowSize;

/**
 * 每窗口运行时：根树、帧循环、焦点、输入、浮层、语义与动画记账。
 *
 * 应用声明（`buildRoot()` / `commands()` / 生命周期钩子）留在 `Application`；
 * 本类只经其公开入口取声明，不把帧循环反向暴露给页面。
 *
 * @internal 由 `Application` 持有；应用代码不应直接引用。
 */
final class AppShell
{
    private ?Element $root = null;

    private ?Frame $frame = null;

    /** 本窗渲染表面：关窗时由 `willDestroy()` 调 `release()` 释放画布与光栅缓存。 */
    private ?RenderSurface $surface = null;

    /** 焦点链宿主。焦点是渲染态、只能有一份，故由本类持有而不外部注入。 */
    private ?FocusManager $focus = null;

    /** UI 线程 id（`GetCurrentThreadId`，`attach()` 时记；`getmypid()` 区分不了线程）。 */
    private int $uiThreadId = 0;

    private CommandRouter $router;

    /** 应用作用域：进程一份的东西（主题 / 度量 / 命令父表 / 加速键 / 端口 / IO）。 */
    private readonly AppScope $scope;

    /** 已向 `$scope` 登记过本窗口（`attach()` 可重入 ⇒ 只登记一次） */
    private bool $scopeEntered = false;

    /**
     * 根语境值快照（locale / 消息表 / 应用自定义）；`null` = 没装。
     *
     * ★ 住壳不住门面：`Application` 只许持壳一个字段（`ApplicationShellSplitTest`）。
     * ★ 存**应用给的那一份实例**而不是每帧现造：`withEnv()` 按身份判等，
     *   现造一份会让"没变"永远判不出来。
     * ★ 名字带 `Values` 后缀：`$environment` 已经是窗口环境门面（`AppEnvironment`）。
     */
    private ?EnvironmentValues $envValues = null;

    /** 滚动输入路由：滚轮 / thumb 拖动 / 焦点滚进视口。只经 `focus()` 摸焦点链。 */
    private ScrollInputRouter $scrollInput;

    /** 浮层栈 Owner：栈所有权 + 开合策略 + Tooltip / Snackbar 时序件。 */
    private OverlayManager $overlayHost;

    /** 文本编辑桥：IME 光标 / 指针框选 / 编辑命令。 */
    private TextEditingBridge $textEditing;

    /** 输入路由主体：键 / 指针 / 滚轮三侧 + 手势状态（竞技场 / 拖放 / 捕获）。 */
    private InputRouter $input;

    /** 浮层几何：每帧一次的 settle→清扫→定位。只读栈、读盒、写盒。 */
    private OverlayLayout $overlayLayout;

    /** 异步泵：IO / 任务 / 定时器 / 分片。不读 root / focus / overlays。 */
    private PumpHost $pumps;

    /** 窗口级环境门面（notify/delay/modal），构造期随两个宿主片段一起建好。 */
    private readonly AppEnvironment $environment;

    /** 语义树推送与 UIA 动作（一个窗口一份）。 */
    private readonly SemanticsRuntime $semantics;

    /** 输入模态、点击链、输入时刻与输入编排（一个窗口一份）。 */
    private readonly InteractionRuntime $interaction;

    /** 调试装饰：高亮 / 检查器叠加 / 帧出口快照 / 录制器绑定（一个窗口一份）。 */
    private readonly DebugRuntime $debug;

    /** 连续超预算的帧数（0 = 本帧在预算内） */
    private int $overBudgetStreak = 0;

    /** 是否处于"超预算"状态（连续 {@see Application::OVER_BUDGET_FRAMES} 帧超了 ⇒ true） */
    private bool $overBudget = false;

    /** 当前帧周期（毫秒；预算 / 诊断随刷新率缩放，默认 60Hz） */
    private float $frameBudgetMs = Application::BUDGET_MS;

    /** 最近一帧的耗时（毫秒；0 = 还没量过） */
    private float $frameCostMs = 0.0;

    /** 观测到的最差一帧（毫秒） */
    private float $worstFrameMs = 0.0;

    /** 上一帧有没有动画在跑。只读消费者：`continueFrame()` 的续跑节奏、语义推送的档位。 */
    private bool $animating = false;

    /**
     * 动效活跃表：本帧需要被 tick 的节点，顺序无关。
     * 存 `Element` 而非 `RenderBox`：盒每次重建被换新，`renderObject()` 才指向当前盒。
     *
     * @var list<Element>
     */
    private array $activeTicks = [];

    /** 累计访问过的节点数（只增；测试按次数断言，时间是噪声）。 */
    private int $animationVisits = 0;

    /** 每帧自增的序列号 —— `State::tickFrameStamped` 用它做同帧幂等（迟到挂载补 tick 用） */
    private int $frameSerial = 0;

    /**
     * 本帧执行过的段名（`FramePhase` 关时为 `null`）。段名由 `stage()` 推进。
     *
     * @var list<string>|null
     */
    private ?array $frameTrace = null;

    /** 本帧事实（段名 / 是否跳过 settle、paint），仅录制开启时建；`null` = 没开录制 */
    private ?array $devFacts = null;

    /**
     * 被跳过的零视口帧数。只用于观测，不参与决策。
     *
     * @internal
     */
    private int $zeroViewportFrames = 0;

    /** 上一帧的时间戳（`repaintForResize()` 复用：拖动重排不该自己读环境时钟） */
    private float $lastTimestampMs = 0.0;

    /**
     * 本应用唯一的帧管线（结构/内容版本、脏记账、换代序号、量具）。
     *
     * @internal 应用代码不该碰它；测试/探针用 {@see self::pipeline()}
     */
    private readonly Pipeline $pipeline;

    /**
     * @param iterable<string, CommandHandler> $handlers 构造期注册的本窗 handler
     * @param \Closure(): void $onSystemThemeChanged 应用钩子；主题事件在帧内到达时调用
     * @param \Closure(TrayActivation): void $onTrayActivated 应用钩子；托盘激活事件到达时调用
     */
    public function __construct(
        private readonly ApplicationHost $app,
        ?AppScope $scope,
        iterable $handlers,
        private readonly \Closure $onSystemThemeChanged,
        private readonly \Closure $onTrayActivated,
    ) {
        // 先建：下面每个片在构造期就可能经版本号问这条管线。
        $this->pipeline = new Pipeline();
        // 本类对应用级状态的每一处读都经它。
        $this->scope = $scope ?? AppScope::make();

        // 以应用级命令表为父（就近优先）：全局命令各窗都能派发；本窗 handler 持本窗 Store，
        // 绝不能串到别的窗口去。
        $this->router = CommandRouter::make($this->scope->commands());

        // 各片只经对应的窄适配器摸壳（接口契约在片那侧），不把整个 AppShell 递出去。
        $textHost = new ShellTextEditingHost($this);
        $this->textEditing = new TextEditingBridge($textHost);

        $this->scrollInput = new ScrollInputRouter(new ShellFocusHost($this));

        // 建在 input 之前（它收本片做片间组合），也建在 overlayLayout 之前（布局片经它读栈）。
        $this->overlayHost = new OverlayManager(new ShellOverlayHost($this));

        $inputHost = new ShellInputHost($this);
        // 后建：收 scrollInput / textEditing / overlayHost 做片间组合。
        $this->input = new InputRouter(
            $inputHost,
            $this->scrollInput,
            $this->textEditing,
            $this->overlayHost,
        );

        $this->overlayLayout = new OverlayLayout($this->overlayHost);

        // 片只经 PumpHostHost 摸时间基准；管线与归属队列显式传
        //   （判"这条完成事件是不是我的"要用本窗那条，不能读进程级 current）。
        $this->pumps = new PumpHost(new ShellPumpHostHost($this), $this->pipeline, $this->scope->settles());

        // 剪贴板传覆写点的闭包，不直连 scope：编辑命令环也走 app->clipboard()，
        // 门面走同一处才不会在应用覆写后读到一个不同的端口。
        $this->environment = new AppEnvironment(
            $this->overlayHost,
            $this->pumps,
            $this->scope,
            fn(): ?Clipboard => $this->app->clipboard(),
        );
        // 只存宿主引用，构造期不回调（`$this` 此时字段还没齐）。
        $this->semantics = new SemanticsRuntime(new ShellSemanticsHost($this));

        // 后建：收 input / semantics 做片间组合（语义事件在输入链内分派）。
        $this->interaction = new InteractionRuntime($inputHost, $this->input, $this->semantics, $this->pipeline);

        // 调试装饰片只要两样：渲染环境（取高亮色）与排帧口。不为一片新开 `*Host`。
        $this->debug = new DebugRuntime($this->app, $this->pipeline);

        // `commands()` 不在这里调：PHP 构造链父先子后，此刻子类字段还是 null。
        // 注册推迟到 `attach()`。
        foreach ($handlers as $name => $handler) {
            $this->router->on((string) $name, $handler);
        }
    }

    /**
     * 焦点链。不是应用扩展点，唯一消费者是 `TextEditingBridge`。
     *
     * @internal
     */
    public function focus(): ?FocusManager
    {
        return $this->focus;
    }

    /**
     * `FocusHost` 的实现：控件层 `Element::requestFocus()` 唯一落到的地方。
     *
     * 守卫是必需的：`attach()` 里 `FocusManager` 在 `mount()` **之后**才建，
     * 而 `setFocusHost(new ShellFocusHost($this))` 在之前 ⇒ 首帧挂载期间真要是有请求，这里是 null。
     */
    public function requestFocus(Element $target): void
    {
        $this->focus?->requestFocus($target);
    }

    /** 应用作用域 —— 多窗口时把同一个实例递给每个 `Application`（共享字体 / 线程池 / IO / 主题）。 */
    public function scope(): AppScope
    {
        return $this->scope;
    }

    /** 主题：走应用覆写点；默认实现取 `AppScope`。 */
    public function theme(): ThemeData
    {
        return $this->app->theme();
    }

    /**
     * 上一帧的时间戳（`PumpHost` 经它算 `after()` 的基准）。
     *
     * @internal 片间契约口子，不是应用扩展点
     */
    public function lastTimestampMs(): float
    {
        return $this->lastTimestampMs;
    }

    /**
     * 最近一次输入派发的时刻。
     *
     * @internal 片间契约口子，同上
     */
    public function lastInputMs(): float
    {
        return $this->interaction->lastInputMs();
    }

    /** 加速键表：走应用覆写点；默认实现取 `AppScope`。 */
    public function accelerators(): AcceleratorTable
    {
        return $this->app->accelerators();
    }

    /** 剪贴板：走应用覆写点；默认实现取 `AppScope` 的端口槽。 */
    public function clipboard(): ?Clipboard
    {
        return $this->app->clipboard();
    }

    /** 本窗能力门面（浮层 / 定时器 / 对话框 / 剪贴板 / 窗口拖动）。 */
    public function environment(): AppEnvironment
    {
        return $this->environment;
    }

    /** 字体度量：走应用覆写点；默认实现取 `AppScope`。 */
    public function metrics(): TextMetricsProvider
    {
        return $this->app->metrics();
    }

    public function router(): CommandRouter
    {
        return $this->router;
    }

    /**
     * 挂载：建根 Element、整棵树挂上。
     *
     * @param BoxConstraints $constraints 根收到的约束（通常 = 窗口逻辑尺寸）
     * @param float $timestampMs 首帧时间戳（与平台单调钟同一时基；不经平台的直接调用默认 0.0）
     */
    public function attach(
        RenderSurface $surface,
        BoxConstraints $constraints,
        ?BuildContext $context = null,
        float $timestampMs = 0.0,
    ): void {
        // 挂载期就写这条管线：`createElement()` / `mount()` 会推结构版本号，不切会记到别的应用账上。
        Pipeline::scoped($this->pipeline, function () use ($surface, $constraints, $context, $timestampMs): void {
            $this->attachInScope($surface, $constraints, $context, $timestampMs);
        });
    }

    /** `attach()` 的本体：调用方已把上下文切到本窗管线（`scoped()` 退出恢复）。 */
    private function attachInScope(
        RenderSurface $surface,
        BoxConstraints $constraints,
        ?BuildContext $context,
        float $timestampMs,
    ): void {
        // 之后的任何线程断言都以此为准。
        $this->uiThreadId = \drift_thread_id();

        // 挂载期就可能排定时器 / 起动画 ⇒ 先记首帧时基，别让它们按 0 起算。
        $this->lastTimestampMs = $timestampMs;

        // 焦点宿主记在**管线**上（不是 `Element` 的字段）⇒ 顺序无关，且浮层那棵
        //   独立的根自动共用同一份 ⇒ 不需要在 `OverlayManager` 里再设一次。
        $this->pipeline->setFocusHost(new ShellFocusHost($this));

        // 图片源同样绑在管线上：`AppScope` 持有实例，本窗只取引用（不再有进程静态覆盖）
        $this->pipeline->bindImageSource($this->scope->imageAssets());

        // 第一个窗口把主题灌进 scope，后续窗口必须一致（不一致 ⇒ DIAGNOSTIC）。
        // `attach()` 可重入 ⇒ 同一实例只登记一次，否则第二次 attach 会误报"第 2 个窗口"。
        if (!$this->scopeEntered) {
            $this->scopeEntered = true;
            $this->scope->enter($this->theme());
        }

        // 端口 / 轮询器 / 异步 HTTP 从作用域取；`attach()` 只缓存引用，不负责建。
        $this->pumps->attach($this->scope->taskHost(), $this->scope->io(), $this->scope->asyncHttp());

        $context ??= new BuildContext(
            width: $constraints->maxWidth,
            height: $constraints->maxHeight,
            theme: $this->theme(),
            metrics: $this->metrics(),
            env: $this->environmentValues(),
        );

        $this->registerCommands();

        $root = $this->app->buildRoot()->createElement();
        $root->bindPipeline($this->pipeline);
        $root->mount(null, $context);
        $this->root = $root;

        $this->frame = new Frame($surface, $this->pipeline);
        $this->surface = $surface;

        // 首帧必须走 `frame()` 而非 `Frame::run()`：后者绕过 `tickAnimations()`，纯动画应用
        // 挂载后 `wantsFrame()` 仍为 false ⇒ 帧时钟不再上膛 ⇒ 转圈图一辈子不动。
        // 入口取应用的 `frame()` 而非壳自己的：覆写帧循环是既有扩展点，壳不能绕过它。
        // 时间戳用挂载时给的那把尺子（0.0 会让真机首帧把动画钉到 0、下一帧直接跳终点）。
        $this->app->frame($timestampMs, $constraints);

        // 焦点链要在挂载之后建（此刻才有树可走）。显式注入本窗管线：
        // 焦点变化排帧 / 收链判版本都记在本窗账上，不读进程级上下文。
        $this->focus = new FocusManager($this->pipeline);
        $this->focus->onHoverChanged(function (?Element $hit): void {
            $this->overlayHost->onHoverHit($hit);
        });
        $this->focus->collect([$root]);
    }

    /**
     * 门控与 handler 同一写者；孤立门控（无命令）留痕，避免"声明了却永不生效"。
     */
    private function registerCommands(): void
    {
        $gates = [];
        foreach ($this->app->commandGates() as $name => $gate) {
            $gates[(string) $name] = $gate;
        }

        // 此刻子类字段已就位，`commands()` 才可信。重复注册会 Fatal ⇒ 必须可重入。
        foreach ($this->app->commands() as $name => $handler) {
            $name = (string) $name;
            if (!$this->router->has($name)) {
                $this->router->on($name, $handler, $gates[$name] ?? null);
            }
        }

        foreach ($gates as $name => $_) {
            if (!$this->router->hasInChain($name)) {
                Errors::report(sprintf('命令门控 %s 没有对应的 handler（门控不会生效）', $name), Errors::DIAGNOSTIC);
            }
        }
    }

    /**
     * 无窗口后台应用的初始化：线程 id、时基、异步端口与命令表 —— 不建树、不挂表面。
     * 与 `attach()` 共用 `registerCommands()`，差别只在有没有根树。
     */
    public function attachBackground(float $timestampMs): void
    {
        if ($this->uiThreadId !== 0) {
            Errors::report('后台应用：已有窗口的应用不能再作后台应用（请给后台用途单独的 Application 实例）');
        }

        Pipeline::scoped($this->pipeline, function () use ($timestampMs): void {
            $this->uiThreadId = \drift_thread_id();
            $this->lastTimestampMs = $timestampMs;
            $this->pumps->attach($this->scope->taskHost(), $this->scope->io(), $this->scope->asyncHttp());
            $this->pumps->startClock($timestampMs);
            $this->registerCommands();
        });
    }

    /** 后台 tick 需要的异步轮询判据（给 EventLoop 的等待层与自身续帧用）。 */
    public function hasPolledAsync(): bool
    {
        return $this->pumps->hasPolledAsync();
    }

    /**
     * 后台 tick：只跑异步泵（IO / 任务 / 定时器），不排版、不绘制、不推语义。
     * 与 `frame()` 的泵段同一个顺序与同一个 `Pipeline` 上下文，回调里的 `setState`
     * 取舍由任务归属决定（后台应用没有树，归属它自己的完成项直接结算）。
     */
    public function tickBackground(float $timestampMs): void
    {
        if ($this->uiThreadId === 0) {
            Errors::report('后台 tick：应用还没 attachBackground()');
        }

        $this->assertUiThread('tick');
        Pipeline::scoped($this->pipeline, function () use ($timestampMs): void {
            $this->pipeline->beginFrame();
            $this->lastTimestampMs = $timestampMs;

            $this->pumps->pumpIo();
            $this->pumps->pumpTasks();
            $this->pumps->pumpTimers($timestampMs);

            // 只能轮询的后端（IO / HTTP / 拉取型任务）在途 ⇒ 按帧节奏续跑。
            if ($this->pumps->hasPolledAsync()) {
                $this->pipeline->scheduleNextFrame();
            }

            $this->pipeline->endFrame();
        });
    }

    /** 根 Element（挂载后才有）—— 测试与 devtools 读它 */
    public function root(): ?Element
    {
        return $this->root;
    }

    /**
     * UI 线程 id（`0` = 未挂载）。
     *
     * @internal 应用不该读线程身份 —— 它只用于断言。
     */
    public function uiThreadId(): int
    {
        return $this->uiThreadId;
    }

    /**
     * UI 线程断言：`uiThreadId == 0`（未挂载）不算失败，只在真的跨线程时失败。
     *
     * 必须响亮失败：静默就等于给数据竞争留缝，那类 bug 只在压力下偶发。
     *
     * @internal 框架内部用；应用不应调用。
     */
    public function assertUiThread(string $where): void
    {
        if ($this->uiThreadId === 0 || \drift_thread_id() === $this->uiThreadId) {
            return;
        }

        Errors::report(sprintf(
            'UI 线程断言：%s 跑在非 UI 线程（UI=%d，当前=%d）—— 数据竞争的前兆',
            $where,
            $this->uiThreadId,
            \drift_thread_id(),
        ));
    }

    /** IME 定位用的光标矩形。组合根按 `Application::imeCaretRect()` 调，实现住 `TextEditingBridge`。 */
    public function imeCaretRect(): ?array
    {
        return $this->textEditing->imeCaretRect();
    }

    /**
     * 全部**逻辑上还活着**的渲染树根 + 各自的视口原点：主树在前，浮层按栈序在后。
     *
     * 与 {@see self::treeRoots()} 同一份数据，只是把浮层偏移一起带出来 —— 点选反查
     * 要按 `InputRouter` 的口径把视口坐标减掉根原点。两个出口共用这个唯一收集点，
     * 不在 Debug 层再写第二处浮层遍历（A43 ⑥ / A44）。
     *
     * ★ **出场中的浮层不算**（A235）：它还在画，但已经逻辑关闭 —— 主题下发不需要它
     *   （它不再重建）、焦点链不该走它、读屏不该念它、点选反查也不该选中它。
     *   唯一还需要它的是**绘制**，而绘制拿的是条目列表（`Frame::run()`），不走这里。
     *
     * @internal 经 {@see \Drift\App\Application::treeRootOrigins()} 给查询面用
     *
     * @return list<array{element: Element, x: float, y: float}>
     */
    public function treeRootOrigins(): array
    {
        $roots = [];
        $root = $this->root;
        if ($root !== null) {
            $roots[] = ['element' => $root, 'x' => 0.0, 'y' => 0.0];
        }

        foreach ($this->overlayHost->overlays()->all() as $entry) {
            if ($entry->element !== null && !$entry->isClosing()) {
                $roots[] = [
                    'element' => $entry->element,
                    'x' => $entry->x,
                    'y' => $entry->y,
                ];
            }
        }

        return $roots;
    }

    /**
     * 本应用的全部渲染树根：主树在前，浮层按栈序在后（`null` = 不在树里）。
     *
     * ★ 浮层是第二棵树：主题下发 / 窗口档 / 焦点链 / 动画发现都必须走它，漏了
     *   不报错，只会出现菜单里的 Spinner 不转、菜单项 Tab 不到等现象。
     *
     * @internal 经 {@see \Drift\App\Application::treeRoots()} 给查询面用。
     *
     * @return list<Element>
     */
    public function treeRoots(): array
    {
        $roots = [];
        foreach ($this->treeRootOrigins() as $entry) {
            $roots[] = $entry['element'];
        }

        return $roots;
    }

    /**
     * 把新环境下发到**每一棵**树。
     *
     * ★ `$derive` 从主树的旧环境算出新环境，两棵树共用同一个结果：浮层与主树必须
     *   同主题 / 同窗口档，否则菜单与页面各画一套。
     */
    private function pushContext(\Closure $derive): void
    {
        $root = $this->root;
        if ($root === null) {
            return;
        }

        $context = $derive($root->context());
        foreach ($this->treeRoots() as $element) {
            $element->applyContext($context);
        }
    }

    /**
     * 把新的渲染环境下发到**每一棵树**（主题 + 语境值）。
     *
     * ★ 两个旋钮走同一条路：`BuildContext::with*()` 在值没变时返回同一实例 ⇒
     *   `applyContext()` 按身份短路，换语言不重建"只读主题"的控件，反之亦然。
     */
    private function applyNewContext(): void
    {
        $theme = $this->theme();
        $env = $this->environmentValues();

        $this->pushContext(static fn(BuildContext $context): BuildContext => $context
            ->withTheme($theme)
            ->withEnv($env));
    }

    /** 根语境值快照；没装 ⇒ 空（缓存一份，别每次现造 —— 身份判等要用它）。 */
    public function environmentValues(): EnvironmentValues
    {
        return $this->envValues ??= EnvironmentValues::empty();
    }

    /**
     * 换根语境值（换语言）：已挂载的树立刻按新语境重建。
     *
     * @internal 应用侧入口是 `Application::setEnvironment()` —— 别直接调这个。
     */
    public function setEnvironment(EnvironmentValues $values): void
    {
        if ($values === $this->envValues) {
            return;
        }

        $this->envValues = $values;

        // 重建会推结构版本号 ⇒ 在本应用管线作用域内下发，否则记到别的窗口账上。
        Pipeline::scoped($this->pipeline, function (): void {
            $this->applyNewContext();
        });
    }

    /**
     * 窗口**跨档**了就把新尺寸下发（档内不动）。
     *
     * ★ 档内不重建是有意的：拖动 resize 是高频路径（平台在模态尺寸循环里同步调回），
     *   逐像素重建全树会卡；而"档位不变 ⇒ 布局结论不变"，重排就够了。
     */
    private function adoptWindowSize(BoxConstraints $constraints): void
    {
        $root = $this->root;
        if ($root === null || $constraints->maxWidth <= 0.0) {
            return;
        }

        $next = WindowSize::fromWidth($constraints->maxWidth);
        if ($next === $root->context()->windowSize()) {
            return;
        }

        // `rebuild()` 会推结构版本号 ⇒ 在本应用管线作用域内下发，否则记到别的窗口账上。
        Pipeline::scoped($this->pipeline, function () use ($constraints, $next): void {
            $this->pushContext(fn(BuildContext $context): BuildContext => $context->withWindow(
                $constraints->maxWidth,
                $constraints->maxHeight,
                $next,
            ));
        });
    }

    /**
     * 跑一帧：平台每帧调一次。
     *
     * @param float $timestampMs 注入的时间戳（不读环境时钟）
     *
     */
    public function frame(float $timestampMs, BoxConstraints $constraints): void
    {
        $root = $this->root;
        $frame = $this->frame;
        if ($root === null || $frame === null) {
            return; // 未挂载：没有树就没有帧
        }

        // 成本 = 读一次 TEB + 一次整数比较。
        $this->assertUiThread('frame');

        // 帧入口一次性进入本应用管线作用域（退出恢复）：泵 / 输入 / 回调里的
        // 帧外写与异步归属都记在本窗账上；嵌套驱动别的窗口不会劫持本帧上下文。
        Pipeline::scoped($this->pipeline, function () use ($root, $frame, $constraints, $timestampMs): void {
            $this->frameInScope($root, $frame, $constraints, $timestampMs);
        });
    }

    /** `frame()` 的本体：调用方已把上下文切到本窗管线（`scoped()` 退出恢复）。 */
    private function frameInScope(
        Element $root,
        Frame $frame,
        BoxConstraints $constraints,
        float $timestampMs,
    ): void {
        // 绘制域是可选预算：只有当前录制器显式开了它，才把观察者接到管线上。
        // 每帧设一次而不是安装时设一次：会话可能在两个帧之间开 / 关。
        // Core 只认 PaintObserver；总线按帧压栈，这里把当前 sink 投影过去。
        $sink = Trace::current();
        $this->pipeline->setPaintObserver($sink instanceof \Drift\Core\PaintObserver ? $sink : null);

        // 帧开始的请求记为已服务，帧内新增的留给下一帧；必须在四个泵之前。
        $this->pipeline->beginFrame();

        // 跨档 ⇒ 本帧的 settle 就会重建（档内只重排，不在此处动手）。
        $this->adoptWindowSize($constraints);

        $settleSkipBefore = $this->pipeline->settleSkipCount();
        $paintSkipBefore = $this->pipeline->paintSkipCount();

        $this->lastTimestampMs = $timestampMs;

        // `State::tickFrameStamped` 用它识别"本帧已推进过的状态"。
        $this->frameSerial++;

        // 段名与分段计时同源：两者都只经 `stage()` 推一次，手写两份必漂。
        $this->frameTrace = FramePhase::begin();
        $this->devFacts = Trace::installed() ? ['stages' => [], 'settleSkipped' => false, 'paintSkipped' => false, 'overlays' => []] : null;

        // ①~③ 外部数据先到，回调里 setState 的脏标记由紧随的 settle 消费。
        $this->runPumps($timestampMs);

        // ④ 同理。busy 在帧末 `continueFrame()` 里转成 `scheduleNextFrame()`；`stage()` 返回
        // `mixed`，这里把类型收敛回 `bool`。
        $this->animating = (bool) $this->stage(FrameStage::TICK_ANIMATIONS, function () use ($timestampMs): bool {
            return $this->tickAnimations($timestampMs);
        });

        // 零视口 = 没有像素可画，不是内容放不下：拿 `tight(0,0)` 布局会让 Text 每字一行，
        // 高度约束 0 ⇒ C6 Fatal。泵已全部跑完，这里只跳过布局与绘制。
        if ($constraints->maxWidth <= 0.0 || $constraints->maxHeight <= 0.0) {
            $this->zeroViewportFrames++;

            // 动画与 `after()` 照常推进，故续跑判据照样要跑，否则最小化期间动画停在半路。
            $this->continueFrame($settleSkipBefore, $paintSkipBefore);
            $this->pipeline->endFrame();

            if ($this->frameTrace !== null) {
                FramePhase::end($this->frameTrace, self::skippedWhenEmptyViewport());
                $this->frameTrace = null;
            }

            return;
        }

        // 浮层布局段（逐层自尺寸 + 钉锚点 + 夹进客户区）—— 见 placeOverlays()
        $this->stage(FrameStage::PLACE_OVERLAYS, function () use ($constraints): void {
            $this->overlayLayout->placeOverlays($constraints, $this->lastTimestampMs);
        });

        // `settle` 是标记不是真段：计时在 `Frame::run()` 里跨越整段、夹着早退，包不进闭包，
        // 这里只补位置。它是唯一不经 `stage()` 的段名。
        if ($this->frameTrace !== null) {
            $this->frameTrace[] = FrameStage::SETTLE;
        }
        if ($this->devFacts !== null) {
            $this->devFacts['stages'][] = FrameStage::SETTLE;
        }

        // 本帧要不要画：`Frame` 只看树，看不见应用级叠加。取跑帧前的目标 ——
        // paint 只会画跑帧前那个环 / 那份叠加目标。
        //
        // ★ 高亮必须并进这一条判据。只把它交给 `afterPaint` 而不管登记位，
        //   表现是"设了高亮但屏幕上什么都没有"：`Frame` 发现树没变就整帧跳过，
        //   闭包根本不跑。
        $ringBefore = $this->interaction->ringTarget();
        $overlayBefore = $this->debug->target();
        if ($this->overlayPaintPending($ringBefore, $overlayBefore)) {
            $this->pipeline->markNeedsComposite();
        }

        // 窗口帧：约束来自客户区，"内容比窗口大"是合法状态 ⇒ C5/C6 降级为裁剪 + diagnostic，
        // 不中止进程。直接调 `Frame::run()` 的测试仍按严格口径，写错布局照样红。
        $painted = LayoutTolerance::withinWindow(fn(): bool => $frame->run($root, $constraints, $timestampMs, $this->overlayHost->overlays()->all(), function (Canvas $canvas) use ($overlayBefore): void {
            // 顺序即语义（A81）：焦点环是应用自己的绘制（非调试时也在），跟着内容算；
            // 快照必须落在**任何调试标记之前**，否则底图记的是"我上一秒点了谁"；
            // 调试叠加压在最上层，只上屏、不进图。
            $this->paintFocusRing($canvas);
            $this->debug->capture($canvas);
            $this->noteOverlayDrawn($this->debug->paint($canvas, $overlayBefore));
        }));

        // 真的上屏才记账；跳过或 paint 抛异常 ⇒ 不记账 ⇒ 下一帧继续请求。
        if ($painted) {
            $this->interaction->markRingPainted($ringBefore);
            $this->debug->markPainted($overlayBefore);
        }

        // ⑤ 迟到挂载补 tick：④ 在 settle 之前跑，而页面挂在 settle 段 ⇒ 新挂上的 State 当帧
        // 从未被 tick ⇒ `$animating` 为假 ⇒ 帧时钟不上膛 ⇒ 之后没输入就永远静止。
        // 只 tick 登记表（其他 State 已在 ④ 访问过），并跳过已卸载的。
        $this->stage(FrameStage::TICK_LATE_MOUNT, function () use ($timestampMs): void {
            foreach ($this->pipeline->takeMounted() as $mountedState) {
                $mountedElement = $mountedState->element();
                if ($mountedElement === null || !$mountedElement->isActive()) {
                    continue;
                }

                if ($mountedState->tickFrameStamped($timestampMs, $this->frameSerial)) {
                    $this->animating = true;

                    // 已在动就必须进活跃表，否则下一帧只走表、没人再 tick 它，动画停在第一帧。
                    if (!$mountedElement->isAnimationActive()) {
                        $mountedElement->markAnimationActive(true);
                        $this->activeTicks[] = $mountedElement;
                    }
                }
            }
        });

        // 每帧重建焦点链：settle 可能换掉子树，旧链会握着已移除的 Element（按键静默丢给死节点）。
        // 浮层是第二棵树，也要进链，否则菜单项永远 Tab 不到。
        $this->stage(FrameStage::FOCUS_COLLECT, function (): void {
            // ★ 捕获者卸载 ⇒ 必须释放：settle 换掉子树后，指针事件全发给死节点（静默冻住）。
            $captureNode = $this->input->captureNode();
            if ($captureNode !== null && !$captureNode->isMounted()) {
                Errors::report(sprintf(
                    '指针捕获：捕获者已卸载但仍握着指针 —— 自动释放。'
                        . "\n" . '修法：在控件自己的卸载路径里先调 releasePointer()，'
                        . '或把捕获挂在会被卸载的子树外面。',
                ), Errors::DIAGNOSTIC);
                $this->input->releasePointer();
            }
            $this->focus?->collect($this->treeRoots(), $this->overlayHost->focusTrapRoots());
            // 链重建完才判"焦点有没有走出菜单"：它拦着层外指针，键盘却还能退到那些
            // 控件上（裁决在 `dismissLightPopupOutsideFocus()`）。
            $this->overlayHost->dismissLightPopupOutsideFocus($this->focus?->focused());
        });

        // 每帧末经 sink 交出语义树（无 sink ⇒ 不建，零开销）。
        $this->stage(FrameStage::PUMP_SEMANTICS, function (): void {
            $this->semantics->pump();
        });

        // 放在语义推送之后：语义推送里若改状态，本帧不会再 settle，须算帧外。
        $this->continueFrame($settleSkipBefore, $paintSkipBefore);
        $this->pipeline->endFrame();

        if ($this->frameTrace !== null) {
            FramePhase::end($this->frameTrace);
            $this->frameTrace = null;
        }
    }

    /**
     * 只跑 IO / 任务 / 定时器三个泵，不重建、不排版、不绘制。
     *
     * 帧时钟尚未到本窗下一帧时由 `EventLoop` 调：定时器与异步结果不能因为
     * 没到动画帧点就不消费，但提前跑整套帧会让低刷窗在高刷唤醒下多画。
     * 泵发生在两帧之间，不记入帧追踪 / 分阶段耗时（记进上一帧会污染阶段账）。
     *
     * @internal 框架主循环专用
     */
    public function pump(float $timestampMs): void
    {
        if ($this->root === null || $this->frame === null) {
            return;
        }

        $this->assertUiThread('pump');
        Pipeline::scoped($this->pipeline, function () use ($timestampMs): void {
            $this->lastTimestampMs = $timestampMs;
            $this->runPumps($timestampMs, false);
        });
    }

    private function runPumps(float $timestampMs, bool $record = true): void
    {
        // ① 外部数据先到，回调里 setState 的脏标记由紧随的 settle 消费。
        $this->stage(FrameStage::PUMP_IO, function (): void {
            $this->pumps->pumpIo();
        }, $record);

        // ② 必须在 settle 之前：回调只标脏，放到 settle 之后会让"loading → ready"多闪一帧空。
        $this->stage(FrameStage::PUMP_TASKS, function (): void {
            $this->pumps->pumpTasks();
        }, $record);

        // ③ 同理，`after()` 回调里的 `setState()` 同帧生效。
        $this->stage(FrameStage::PUMP_TIMERS, function () use ($timestampMs): void {
            $this->pumps->pumpTimers($timestampMs);
        }, $record);
    }

    /**
     * 零视口帧跳过的段：泵段已跑（动画与定时器照常推进），没有像素可布局/绘制/观察。
     *
     * @return list<string>
     */
    private static function skippedWhenEmptyViewport(): array
    {
        return [
            FrameStage::PLACE_OVERLAYS,
            FrameStage::SETTLE,
            FrameStage::TICK_LATE_MOUNT,
            FrameStage::FOCUS_COLLECT,
            FrameStage::PUMP_SEMANTICS,
        ];
    }

    /**
     * 跑一段帧阶段：段名推进 trace + 交给 `SurfaceProfile` 计时。
     *
     * 两个出口只能在同一处写，否则清单会漂（trace 有、计时没有，成本落到「未归属」而无人报错）。
     * `$record = false` 给帧间的 `pump()`：泵不属于任何一帧。
     *
     * @param string $stage `FrameStage` 的常量之一
     * @return mixed `$body` 的返回值
     */
    private function stage(string $stage, \Closure $body, bool $record = true): mixed
    {
        if (!$record) {
            return $body();
        }

        if ($this->frameTrace !== null) {
            $this->frameTrace[] = $stage;
        }
        if ($this->devFacts !== null) {
            $this->devFacts['stages'][] = $stage;
        }

        return SurfaceProfile::time($stage, $body);
    }

    /**
     * 帧末续跑：把四条"跑完这一帧才知道"的判据变成调度请求。
     *
     * 前两条（动画、轮询）用 `scheduleNextFrame()` 按帧节奏反复醒，给 `0` 就是能跑多快跑多快；
     * 后两条（焦点环、面板落后）用 `scheduleFrame()`，多等一个帧间隔就是肉眼可见的延迟。
     *
     * 另报空转：要了帧（`consumed > 0`）但 settle 与 paint 都整段跳过，说明有人无条件 schedule。
     *
     * @param int $settleSkipBefore 本帧开始时的 settle 跳过计数
     * @param int $paintSkipBefore 本帧开始时的 paint 跳过计数
     */
    private function continueFrame(int $settleSkipBefore, int $paintSkipBefore): void
    {
        // 两条出口（正常 / 零视口）都会到这里，跳过标记只在这里落一次。
        if ($this->devFacts !== null) {
            $this->devFacts['settleSkipped'] = $this->pipeline->settleSkipCount() > $settleSkipBefore;
            $this->devFacts['paintSkipped'] = $this->pipeline->paintSkipCount() > $paintSkipBefore;
        }

        // 浮层进出场与控件动画同等对待：都靠"下一帧"推进，不排就停在半透明。
        if ($this->animating || $this->overlayHost->isAnimating() || $this->pumps->hasPolledAsync()) {
            $this->pipeline->scheduleNextFrame();
        }

        // `panelsLagBehind()` 只在这里有效：`frame()` 里那段在 settle 之前，
        // `placeOverlays()` 刚更新过 `seenAnchor` ⇒ 恒假。跑到这里主树已重建，
        // 锚点换了新 Widget 而 `seenAnchor` 还是旧的，才是真的"面板没跟上"。
        // 不传叠加目标 ⇒ 判据用**当前**状态（"还欠不欠一帧"），与 `frame()` 传快照
        // 的用法是同一个判据的两种问法。
        if ($this->overlayPaintPending($this->interaction->ringTarget())
            || $this->overlayLayout->panelsLagBehind()
        ) {
            $this->pipeline->scheduleFrame();
        }

        $consumed = $this->pipeline->frameConsumed();
        $this->pipeline->noteIdleSpin(
            $consumed > 0
            && $this->pipeline->settleSkipCount() > $settleSkipBefore
            && $this->pipeline->paintSkipCount() > $paintSkipBefore,
        );

        if ($this->pipeline->idleSpinFrames() === 3) {
            Errors::report(
                '帧调度：连续 3 帧有人要求重画，但 settle 与 paint 都整段跳过 —— '
                    . '某个变更点在"什么都没变"时也无条件调了 scheduleFrame()'
                    . '（这会让帧时钟永不上闸、CPU 空转且收不到输入）。'
                    . "\n" . '修法：在标记之前先做同值早退（参考 RenderObject::setHovered()）。',
                Errors::DIAGNOSTIC,
            );
        }
    }

    /**
     * 应用级叠加有没有变到需要重画。
     *
     * 两样都不住渲染树（焦点环与调试叠加都是 afterPaint 画的），`Frame` 看不见，
     * 只能由壳举手。`frame()` 传跑帧前的目标（决定本帧画不画），`continueFrame()`
     * 传当前目标（决定要不要下一帧）—— 两处共用一个判据，分开写两份必然漂移。
     */
    private function overlayPaintPending(?Element $ring, ?DebugOverlayTarget $target = null): bool
    {
        return $this->interaction->ringPending($ring) || $this->debug->paintPending($target);
    }

    /**
     * 把"这一帧真的画了哪几层"记进 devFacts（调试简报读它）。
     *
     * 片只回答画了什么，记账归壳：`devFacts` 是壳的账本，片不该认识它的形状。
     * 拖动重排那条路**不调**它 —— 那一帧不进录制，记了也会被下一帧覆盖。
     *
     * @param list<string> $layers `inspect` / `highlight`
     */
    private function noteOverlayDrawn(array $layers): void
    {
        if ($this->devFacts === null) {
            return;
        }

        foreach ($layers as $layer) {
            $this->devFacts['overlays'][$layer] = true;
        }
    }

    /**
     * 拖动 resize 专用的轻量重绘：不跑泵、不推进画、不重建焦点链、不推语义树。
     *
     * 它会被壳在 WM_SIZE（模态循环内）同步调回，能碰的状态越少越安全。时间戳复用上一帧的 ——
     * 这是"同一时刻换个尺寸再画一次"，自己读钟会破坏 `frame()` 的单一时钟来源。
     *
     * 由平台壳的拖动重排入口调（`src/Platform/Win32/ResizeHook.php`）
     */
    public function repaintForResize(BoxConstraints $constraints): void
    {
        $root = $this->root;
        $frame = $this->frame;
        if ($root === null || $frame === null) {
            return;
        }

        $this->assertUiThread('repaintForResize');

        // 零视口：`tight(0,0)` 会让 Text 每字一行 ⇒ C6 Fatal。这里不跑泵，跳过整段是对的。
        if ($constraints->maxWidth <= 0.0 || $constraints->maxHeight <= 0.0) {
            return;
        }

        // 拖动中的重排同样是窗口帧：裁剪 + 留痕，不弹 Fatal 打断拖动。
        // ★ 必须在管线作用域内：`placeOverlays()` 会经 `RenderBox::setBase()` /
        //   `bumpStructure()` 往管线记账。多窗口下若不切，这一轮重排的 paintEpoch
        //   记到**上一个跑帧的窗口**账上 ⇒ 本窗静默不重绘。
        Pipeline::scoped($this->pipeline, function () use ($constraints, $frame, $root): void {
            $this->repaintForResizeInScope($root, $frame, $constraints);
        });
    }

    /** `repaintForResize()` 的本体（零视口已在外层早退；上下文已切到本窗管线）。 */
    private function repaintForResizeInScope(Element $root, Frame $frame, BoxConstraints $constraints): void
    {
        // 档位若变了得先重建树 —— 放在跑帧之前，同帧生效（否则会闪一帧旧布局）。
        $this->adoptWindowSize($constraints);

        LayoutTolerance::withinWindow(function () use ($constraints, $frame, $root): void {
            $this->overlayLayout->placeOverlays($constraints, $this->lastTimestampMs);
            $target = $this->debug->target();
            $painted = $frame->run(
                $root,
                $constraints,
                $this->lastTimestampMs,
                $this->overlayHost->overlays()->all(),
                function (Canvas $canvas) use ($target): void {
                    $this->paintFocusRing($canvas);
                    // ★ 拖动帧**不拍照**：这条路没有 `beginFrame/endFrame`，录制器帧号
                    //   停在上一帧，而布局已经按新尺寸排完 ⇒ 拍出来的图配上一帧的框，
                    //   就是"底图与线框错位"。宁可在拖动期间不动底图。
                    // 也不记 devFacts：那一笔只会被下一帧覆盖，靠"别人会重置"成立的
                    // 正确性是隐式的。
                    $this->debug->paint($canvas, $target);
                },
            );
            // 重排这条路也要记账：不记的话，下一帧的 `paintRequested` 仍认为没上屏，
            // 白画一次（并让 `overlayDrawn` 说"没上屏"而实际已经在了）。
            if ($painted) {
                $this->debug->markPainted($target);
            }
        });
    }

    // ------------------------------------------------------------------
    // 异步泵 API 委托壳：实现在 {@see PumpHost}，API 位置不动 —— 调用方照旧按 Application 调。
    // frame() 的 PUMP_* 段直调 PumpHost，不经这些委托壳。
    // ------------------------------------------------------------------

    /**
     * 排一个一次性延时回调。
     *
     * 时间基准是上一帧的时间戳，不是环境时钟；在 `frame()` 之外调用会早一个帧间隔（≤一帧）。
     * 回调在 `frame()` 内、settle 之前跑 ⇒ 里面的 `setState()` 同帧生效。
     * 有定时器在等 ⇒ `nextDeadlineMs()` 给等待层一个到期时刻，按时叫醒阻塞的消息泵。
     *
     * @param int $milliseconds 延时（毫秒；负数按 0 处理 ⇒ 下一帧就触发）
     * @return int 定时器 id（`cancelAfter()` 用）
     *
     */
    public function after(int $milliseconds, \Closure $callback): int
    {
        return $this->pumps->after($milliseconds, $callback);
    }

    /** 撤销一个延时回调（已触发 / id 不存在 ⇒ 无事发生，幂等） */
    public function cancelAfter(int $id): void
    {
        $this->pumps->cancelAfter($id);
    }

    /**
     * 本应用还需要下一帧吗 —— 自适应帧时钟的唯一判据。
     *
     * 消息泵是阻塞的，没人说"还有活"，平台就不起定时器。所有来源都有界（任务回贴完、
     * 动画跑完 ⇒ false），故空闲不空转。别在这里加判据 —— 想加就去变更现场调 `scheduleFrame()`。
     *
     * 组合根每帧调一次（`FrameClock` 就是这么用的）
     */
    public function wantsFrame(): bool
    {
        return $this->debug->onDemandPaint() || $this->pipeline->wantsFrame();
    }

    /**
     * 欠的账是"立刻跑"那一档吗（像素脏 / 焦点环没画 / 面板落后）。
     *
     * 为真 ⇒ 等待层给 `0`；为假但 {@see self::wantsFrame()} 为真 ⇒ 给帧间隔。
     *
     * `FrameClock::nextWaitMs()` 每轮问一次
     */
    public function needsFrameImmediately(): bool
    {
        return $this->pipeline->wantsFrameImmediately();
    }

    /**
     * 下一个到点的定时器（绝对毫秒，与 `Platform::now()` 同一时基）；`null` = 没有。
     *
     * 只算 `after()` 的延时回调：任务 / socket 可读没有到点时刻（那是轮询）。
     * 定时器不算"要帧"，由等待层与 `wantsFrame()` 取较早者。
     *
     * 等待层（`FrameClock::nextWaitMs()`）每轮问一次
     */
    public function nextDeadlineMs(): ?float
    {
        return $this->pumps->nextDeadlineMs();
    }



    /**
     * 本应用的帧管线。
     *
     * @internal 给测试 / 探针 / devtools 精确读某一应用的数字。业务代码不该读它。
     */
    public function pipeline(): Pipeline
    {
        return $this->pipeline;
    }

    /**
     * 本窗即将被销毁（`EventLoop` 在 `WindowHost::destroy()` 之前调）。
     *
     * ★ 壳只标记管线：清场是各持有者**登记在管线上的关闭钩子**，由 `close()` 同栈跑完
     *   —— 壳不认识 `IoPoller` / `CurlMultiTransport`，也不该认识（A185）。
     * ★ 不能只标记、等"存活窗下一帧顺带扫"：最后一窗关掉后没有下一帧，条目连同它
     *   钉住的整棵树留到进程退出，丢弃诊断也不出。
     * ★ 不标记的后果不是"泄漏一点内存"：归属本窗的完成事件永远等不到帧，
     *   `inFlight()` 永不为 0 ⇒ 存活窗口的帧时钟再也不休息。
     *
     * ★ 表面归本窗：先 `release()` 释放画布（`SkiaCanvas` 不靠析构）与设备级光栅缓存，
     *   否则多窗关掉一窗后原生资源要等进程退出才回收。
     *
     * @internal 框架生命周期，应用不直接调
     */
    public function willDestroy(): void
    {
        // 关窗清场钩子里的错误 / 诊断要归本窗（上下文可能停在上一个跑帧的窗口）。
        Pipeline::scoped($this->pipeline, function (): void {
            $this->surface?->release();
            $this->surface = null;
            $this->pipeline->close();
        });
    }

    /**
     * 一帧的完整事实（一次取快照）。
     *
     * 分八次读会拿到不同帧的数 —— 耗时只有帧结束才知道。
     *
     * @internal 诊断读面；应用侧用 `Application::frameStats()`
     */
    public function frameStats(): FrameStats
    {
        return new FrameStats(
            $this->frameSerial,
            $this->frameCostMs,
            $this->worstFrameMs,
            $this->overBudget,
            $this->zeroViewportFrames,
            $this->animationVisits,
            \count($this->activeTicks),
            $this->devFacts ?? [],
        );
    }

    /** 当前帧预算（毫秒）：帧时钟按刷新率写入，直调默认 60Hz。 */
    public function setFrameBudgetMs(float $budgetMs): void
    {
        if (\is_finite($budgetMs) && $budgetMs > 0.0) {
            $this->frameBudgetMs = $budgetMs;
        }
    }

    public function frameBudgetMs(): float
    {
        return $this->frameBudgetMs;
    }

    /** 记一次帧耗时（诊断 / 语义推送节流的输入） */
    public function noteFrameCost(float $milliseconds): void
    {
        // 量坏了（NaN / 负值）⇒ 不立超预算：一次坏样本会把语义推送白白节流几帧。
        if (!\is_finite($milliseconds) || $milliseconds < 0.0) {
            return;
        }

        $this->frameCostMs = $milliseconds;
        if ($milliseconds > $this->worstFrameMs) {
            $this->worstFrameMs = $milliseconds;
        }

        if ($milliseconds <= $this->frameBudgetMs) {
            $this->overBudgetStreak = 0;
            $this->overBudget = false;

            return;
        }

        $this->overBudgetStreak++;
        $this->overBudget = $this->overBudgetStreak >= Application::OVER_BUDGET_FRAMES;

        // 只在刚立起来的那一帧报：每帧报一次会把只有 100 条的环形缓冲刷满。
        if ($this->overBudgetStreak === Application::OVER_BUDGET_FRAMES) {
            Errors::report(sprintf(
                '连续 %d 帧超过 %.1fms 预算（本帧 %.1fms，最差 %.1fms）'
                    . ' ⇒ 语义推送降到每 4 帧一次（焦点变化仍立即推）。'
                    . "\n" . '耗时预算分组：%s —— 超了先砍语义推送，layout / paint / present 永不砍（`06` §3.3）。'
                    . "\n" . '修法：① 打开分段计时看哪一段超了；'
                    . '② 检查本帧是否 rebuild 了整棵子树（动画应该用 setCompose 而不是 markDirty）。',
                Application::OVER_BUDGET_FRAMES,
                $this->frameBudgetMs,
                $milliseconds,
                $this->worstFrameMs,
                self::stageBudgetText($this->frameBudgetMs),
            ), Errors::DIAGNOSTIC);
        }
    }





    /** 耗时预算分组拼成一行（诊断文案用；60Hz 基表按当前周期缩放） */
    private static function stageBudgetText(float $budgetMs): string
    {
        $scale = $budgetMs / Application::BUDGET_MS;
        $parts = [];
        foreach (Application::STAGE_BUDGET_MS as $name => $ms) {
            $parts[] = sprintf('%s %.1f', (string) $name, $ms * $scale);
        }

        return implode(' / ', $parts);
    }

    /**
     * 语义片的本体（UIA 推送 / 动作回写 / 档位）。
     *
     * @internal 片间与门面的唯一口子，不是应用扩展点
     */
    public function semantics(): SemanticsRuntime
    {
        return $this->semantics;
    }

    /** @internal 语义片的宿主口子：帧内是否还有动画在跑 */
    public function isAnimating(): bool
    {
        return $this->animating;
    }

    public function isOverBudget(): bool
    {
        return $this->overBudget;
    }

    /**
     * 推进本帧的动画，回答还有没有动画在跑。
     *
     * ★ 浮层是第二棵树：只走 `$root` 的话菜单里的 Spinner 永远不转，且不报错。
     *
     * ★ 两条路径一帧只走一条：全树发现用于首帧 / 结构变化 / 悬停切换，其余帧
     *   只走活跃表（O(在动节点)，通常 0–5）。绝不能两条都走 —— 盒的
     *   `tickAnimations()` 没有帧戳，同一帧推两次就是动画快进一帧；所以是 if / return。
     */
    private function tickAnimations(float $timestampMs): bool
    {
        // ★ 队列必须**每帧消费**：走全扫时它被全扫覆盖（取走丢弃），走表时并入。
        //   漏消费 ⇒ 下一帧重复入表 ⇒ 同一个盒被推进两次。
        if ($this->pipeline->takeAnimationScan()) {
            $this->pipeline->takeActiveAnimations();

            return $this->collectActiveAnimations($timestampMs);
        }

        return $this->updateActiveAnimations($timestampMs);
    }

    /**
     * 全树发现：重建活跃表，并回答"还有人在动吗"。
     *
     * ★ 每一棵树都要走（根 + 每个浮层）—— 见 `tickAnimations()` 的第一条。
     */
    private function collectActiveAnimations(float $timestampMs): bool
    {
        // ★ 不是"并入"而是**重写**：全扫看得到整棵树，它给出的表才是完整答案。
        //   并入会让已停止的旧表项永远留着（出表只发生在 tick 返回 false 的那一帧，
        //   而全扫帧里它们未必被问到 —— 它们可能已不在树里）。
        $this->activeTicks = [];

        $busy = false;

        foreach ($this->treeRoots() as $element) {
            if ($this->scanSubtree($element, $timestampMs)) {
                $busy = true;
            }
        }

        return $busy;
    }

    /**
     * `collectActiveAnimations()` 的递归体。
     *
     * ★ **不许短路**：即使已经知道 `$busy` 为真，兄弟子树里的动画也必须收到这一帧，
     *   否则"整棵树里只推进第一个动画"——现象是多个 Spinner 只有一个在转。
     *
     * ★ **标记位与表必须同一个真理**：全扫是唯一"重写全表"的地方，所以它也是唯一
     *   把标记位写成 `false` 的地方 —— 队列被丢弃的那些节点靠这里对齐（它们的标记
     *   位已在 `State::markDirty()` 里置 true，但没进表；不在这里清回来，它们以后
     *   再 `setState` 就不会重新入队了）。
     *
     * ★ 返回值而不是 `bool &$busy` 出参：**tpc 不支持"按引用传固定类型的标量参数"**
     *   （`Cannot create a reference to variable ... of fixed type php::Bool`）。
     *   闭包里的 `use (&$busy)` 它支持 —— 原 `tickSubtree()` 一直是这个形状。
     */
    private function scanSubtree(Element $element, float $timestampMs): bool
    {
        $busy = false;

        $more = $this->tickElement($element, $timestampMs);
        $element->markAnimationActive($more);

        if ($more) {
            $this->activeTicks[] = $element;
            $busy = true;
        }

        $element->visitChildren(function (Element $child) use ($timestampMs, &$busy): void {
            if ($this->scanSubtree($child, $timestampMs)) {
                $busy = true;
            }
        });

        return $busy;
    }

    /**
     * 只走活跃表：合并新登记的，tick 表内的，停下的出表。
     */
    private function updateActiveAnimations(float $timestampMs): bool
    {
        // ① 把 `State::markDirty()` 报上来的并进来 —— O(新增)，不扫树。
        //   ★ 不 `instanceof Element` 验证：App 层不得认 Widget 的具体类（I2 闸门），
        //     而队列只有一个写者（`State`，它塞的是自己的 `element()`）⇒ 类型由
        //     构造保证。放错的后果是当场 `Call to undefined method`，不是静默。
        foreach ($this->pipeline->takeActiveAnimations() as $node) {
            /** @var Element $node */
            if ($node->isAnimationActive()) {
                continue;
            }
            $node->markAnimationActive(true);
            $this->activeTicks[] = $node;
        }

        // ② 只 tick 表里的人
        $busy = false;
        $next = [];

        foreach ($this->activeTicks as $element) {
            // ★ 卸载或**被 Offstage 摘出可见树**即出表（同 takeMounted() 的 isActive() 过滤）：
            //   不跳过就是给隐藏页发帧 —— 动画在没人看时烧 CPU，切回来相位还跑完了。
            if (!$element->isActive()) {
                $element->markAnimationActive(false);
                continue;
            }

            if ($this->tickElement($element, $timestampMs)) {
                $next[] = $element;
                $busy = true;
                continue;
            }

            $element->markAnimationActive(false);
        }

        $this->activeTicks = $next;

        return $busy;
    }

    /**
     * 推进**一个**节点上的两处动画，回答"它还要下一帧吗"。
     *
     * ★ **State 与盒在同一次访问里推进**（`RenderObject::tickAnimations`）：
     *   悬停过渡这类"盒态"动画住在 Render 层、不进 State，分开走两遍就是两次
     *   O(树)。两处的 busy 在这里合成一个返回值，帧末 `continueFrame()` 据此
     *   记一次 `scheduleNextFrame()`。
     */
    private function tickElement(Element $element, float $timestampMs): bool
    {
        ++$this->animationVisits;

        $more = false;

        $state = States::of($element);
        if ($state !== null && $state->tickFrameStamped($timestampMs, $this->frameSerial)) {
            $more = true;
        }

        $box = $element->renderObject();
        if ($box !== null && $box->tickAnimations($timestampMs)) {
            $more = true;
        }

        return $more;
    }



    /** 非阻塞 I/O 轮询器（`null` = 未挂载）。 */
    public function io(): ?IoPoller
    {
        return $this->pumps->io();
    }

    /**
     * 输入路由的本体（命中链 / 指针捕获 / 拖动相位）。
     *
     * @internal 片间与门面的唯一口子，不是应用扩展点
     */
    public function input(): InputRouter
    {
        return $this->input;
    }




    /**
     * 窗口级事件（失活 / 主题）：不进命中链、不产生光标。
     *
     * 失活先于挂载守卫（手势不依赖树），主题在守卫之后（未挂载不换）—— 两条都是契约。
     *
     * @return bool 是否已消费
     * @internal 平台循环入口
     */
    public function handleSystemEvent(InputEvent $event, ?float $timestampMs = null): bool
    {
        // 平台循环在帧外派发系统事件；应用钩子里的记账 / 异步提交要归本窗。
        return (bool) Pipeline::scoped($this->pipeline, function () use ($event, $timestampMs): bool {
            return $this->handleSystemEventInScope($event, $timestampMs);
        });
    }

    private function handleSystemEventInScope(InputEvent $event, ?float $timestampMs): bool
    {
        if ($event instanceof WindowDeactivatedEvent) {
            Trace::input($event, $timestampMs);

            // 拖到一半切走时 up / leave 都不会来（系统不发消息），只能靠窗口级信号收口
            $this->interaction->cancelGestures();

            return true;
        }

        if ($event instanceof ThemeChangedEvent) {
            Trace::input($event, $timestampMs);

            // 先钩子、再换主题、再下发 —— 跑完 `theme()` 才是新值。
            // 后台应用（无树）也换 scope 主题，只是没有树可下发。
            ($this->onSystemThemeChanged)();
            if ($event->appearance !== null) {
                $this->scope->setTheme(ThemeData::forAppearance($event->appearance));
            }
            if ($this->root !== null) {
                $this->applyNewContext();
            }

            return true;
        }

        if ($event instanceof TrayActivatedEvent) {
            Trace::input($event, $timestampMs);

            ($this->onTrayActivated)($event->action);

            return true;
        }

        if ($event instanceof TrayMenuItemActivatedEvent) {
            Trace::input($event, $timestampMs);

            $handlers = $this->scope->trayMenuHandlers();
            if (!array_key_exists($event->id, $handlers)) {
                Errors::report(
                    sprintf('托盘菜单 id 未登记：id=%d（菜单与回调表不同步）', $event->id),
                    Errors::DIAGNOSTIC,
                );
            } else {
                // 表内为 null = 该项没绑回调（含分隔线）：点击无动作，不是不同步
                $handler = $handlers[$event->id];
                if ($handler !== null) {
                    $handler();
                }
            }

            return true;
        }

        return false;
    }

    /**
     * 喂一条平台事件。
     *
     * @param float|null $timestampMs 事件到达时刻；`after()` 的计时基准用它（不传 ⇒ 退回上一帧）
     *
     * @return CursorShape|null 指针事件 ⇒ 命中链解析出的光标形状（与焦点同一次命中，
     *   不重复走树）；其余 ⇒ `null`。应用它需要 `WindowHost`，框架不持平台 ⇒
     *   由组合根把返回值喂给 `setCursor()`。
     */
    public function dispatchInput(InputEvent $event, ?float $timestampMs = null): ?CursorShape
    {
        // 整个输入入口一个作用域：`handleSystemEvent` 钩子、语义事件与命中回调里的
        // `setState()` 都是帧外写，必须记到本窗账上；退出恢复外层上下文。
        /** @var ?CursorShape $result */
        $result = Pipeline::scoped($this->pipeline, function () use ($event, $timestampMs): ?CursorShape {
            return $this->dispatchInputInScope($event, $timestampMs);
        });

        return $result;
    }

    private function dispatchInputInScope(InputEvent $event, ?float $timestampMs): ?CursorShape
    {
        $epochBefore = $this->pipeline->paintEpoch();

        try {
            if ($this->handleSystemEvent($event, $timestampMs)) {
                return null;
            }

            // ★ 脚本在**唯一漏斗**上记，不在命令行里记：`--click=x,y` 是命令行语法，
            //   引擎看到的是 down + up 两条事件。记在漏斗上，任何驱动（CLI / 测试 /
            //   真窗口）录出来的脚本形状一致。
            //   ★ 必须在交互片 `annotate()` **之前**：脚本记输入、重放重算；记结果会让
            //   重放再标一次（双击变三击）。
            Trace::input($event, $timestampMs);

            return $this->interaction->dispatch($event, $timestampMs);
        } finally {
            // ★ 输入引起的像素变更必须有一帧来画：标脏落在帧内时 `bumpPaintEpoch()`
            //   不上膛（假定本帧 paint 会消费），而输入可能在 paint 之后到达 ⇒
            //   这笔脏要等下一条输入才画出来（"点第一下没反应、第二下才生效"）。
            //   只在真标脏且欠账丢了时补一刀：正常路径不动，不引入空转。
            if ($this->pipeline->paintEpoch() !== $epochBefore && !$this->pipeline->wantsFrame()) {
                $this->pipeline->scheduleFrame();
            }
        }
    }

    /**
     * 把焦点环画到最上层 —— 应用级叠加，不侵入任何控件。
     *
     * ★ 挂在 `Frame::run()` 的 afterPaint：树与浮层都画完之后再画，环才压在最上层。
     * ★ 不做成 `Modifier` 或各控件自绘：盒状态跨重建会丢，给 `RenderObject` 注入
     *   焦点查询也比这一处多。
     * ★ 形状由盒回答（`outlineRadius()`），这里只决定画不画与颜色：主题 `Accent`
     *   2px 外扩描边，圆角跟随控件。
     */
    private function paintFocusRing(Canvas $canvas): void
    {
        $focused = $this->interaction->ringTarget();

        if ($focused === null) {
            return;
        }

        $box = $focused->effectiveBox();

        if ($box === null || !$box->hasSize()) {
            return;
        }

        $box->paintOutline(
            $canvas,
            Paint::stroke($this->theme()->color(ColorToken::Accent), 2.0),
        );
    }

    /**
     * 派发一条命令。
     *
     * ★ 树内冒泡优先于应用级注册表：页面最知道这条命令是不是它的，返回 true 就停。
     * ★ 冒泡从根深度优先，不从焦点父链上溯。
     * ★ 门控在冒泡之前判一次 ⇒ 按键 / 点击 / 其它入口共用同一判定。
     */
    public function dispatch(string $name, ?CommandArg $arg = null): bool
    {
        // ★ 同 `dispatchInput()`：命令 handler 里的 `setState()` 也是帧外写。
        return (bool) Pipeline::scoped($this->pipeline, function () use ($name, $arg): bool {
            return $this->dispatchInScope($name, $arg);
        });
    }

    private function dispatchInScope(string $name, ?CommandArg $arg): bool
    {
        $arg ??= CommandArg::none();

        if (!$this->router->enabled($name, $arg)) {
            // 被拦要响亮：按了没反应且查不出原因是最难查的一类 bug。
            // 提前 return 不清浮层 ⇒ 禁用菜单项点完菜单仍开着（与 WPF/Qt 同形）。
            Errors::report(sprintf('命令 %s 当前不可用（门控拒绝）', $name), Errors::DIAGNOSTIC);

            return false;
        }

        $root = $this->root;
        $handled = false;

        if ($root !== null && $this->bubble($root, $name, $arg)) {
            $handled = true;
        } else {
            $handled = $this->router->dispatchRegistered($name, $arg);
        }

        // ★ 命令分发之后才关浮层 —— 菜单项的处理逻辑可能自己开关浮层，先关会把它关掉。
        // ★ 模态不走这条：模态里的按钮派完命令后模态必须还在（"校验失败留在框里"
        //   这种写法才做得到）；菜单则相反，点完就关。
        if ($handled && $this->overlayHost->isMenuOpen() && !$this->overlayHost->isModalOpen()) {
            $this->overlayHost->closeMenu();
        }

        return $handled;
    }

    /** 深度优先找第一个接得的 `State`（第 ①② 环） */
    private function bubble(Element $element, string $name, CommandArg $arg): bool
    {
        if (States::of($element)?->handleCommand($name, $arg) === true) {
            return true;
        }

        $accepted = false;
        $element->visitChildren(function (Element $child) use ($name, $arg, &$accepted): void {
            if (!$accepted && $this->bubble($child, $name, $arg)) {
                $accepted = true;
            }
        });

        return $accepted;
    }

    /**
     * @internal 测试与 devtools 用：注册一个 handler（不必进构造器）
     */
    public function register(string $name, CommandHandler $handler): void
    {
        $this->router->on($name, $handler);
    }

    // ── 应用内拖放：声明住 Widget，相位推进住 `InputRouter` ────────

    /**
     * 拖动状态机（读面：`isDragging()` / `active()` / `source()` / `hoverTarget()`）。
     *
     * ★ 相位推进只有一条路：指针序列。`down` 记阈值起点（按下 ≠ 拖动），`move` 过
     *   `DRAG_THRESHOLD` 才 `begin`，`up` 放下，`leave` / ESC 取消 —— 全在
     *   `InputRouter::dispatchPointer()` 里。壳与门面**不提供** `beginDrag()` 这类
     *   直调入口：多一个入口就多一套"拖动源是谁"的答案（一条是命中链上的声明者，
     *   另一条是 `lastHit()` 猜的），两条迟早不一致。
     */
    public function drag(): DragController
    {
        return $this->input->drag();
    }


    /**
     * @internal 测试：把根盒拿出来做几何断言
     *
     * ★ 用 `effectiveBox()`：应用根常是 `StatelessWidget`（无盒），能排的是它
     *   底下的容器 —— 用 `renderObject()` 会得到 null，看不出"到底是没排开
     *   还是根本没有可绘制内容"。
     */
    public function rootBox(): ?RenderBox
    {
        return $this->root?->effectiveBox();
    }
    // ------------------------------------------------------------------
    // 浮层域：整域一个口子。门面的转发与各片都直取片本体，壳不再逐方法代答 ——
    // 加一个浮层能力只改 `OverlayManager` 与 `Application` 两处，不是三处。
    // ------------------------------------------------------------------

    /**
     * 浮层片的本体（栈 / 菜单 / 模态 / 通知 / 控件面板都在里面）。
     *
     * @internal 片间与门面的唯一口子，不是应用扩展点
     */
    public function overlayManager(): OverlayManager
    {
        return $this->overlayHost;
    }

    /**
     * 调试装饰片的本体（高亮 / 检查器叠加 / 帧出口快照 / 录制器绑定）。
     *
     * @internal 片间与门面的唯一口子，不是应用扩展点
     */
    public function debug(): DebugRuntime
    {
        return $this->debug;
    }
}
