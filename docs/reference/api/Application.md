# Application

> 应用声明与公共门面：应用只写 `buildRoot()` / `title()` / `commands()`。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\App` |
| 种类 | class |
| 层 | App |
| 源文件 | `src/App/Application.php` |
| 公开成员 | 76（方法 76 · 属性 0 · 常量 0） |

每窗口的根树、帧循环、焦点、输入与浮层住 `AppShell`；本类保留公共
入口，应用、组合根与测试的调用方式不变。

## 能力域索引（public 面按域读，不按声明顺序）

| 域 | 入口 |
|---|---|
| 内容与结构 | `buildRoot()` · `title()` · `root()` · `rootBox()` · `treeRoots()` · `treeRootOrigins()` |
| 生命周期与帧 | `attach()` · `frame()` · `repaintForResize()` · `willDestroy()` · `closeRequested()` · `exitRequested()` · `wantsFrame()` · `needsFrameImmediately()` · `nextDeadlineMs()` · `frameStats()` · `frameBudgetMs()` · `noteFrameCost()` · `lastTimestampMs()` · `lastInputMs()` |
| 命令与输入 | `commands()` · `commandGates()` · `router()` · `register()` · `dispatch()` · `dispatchInput()` · `handleSystemEvent()` · `input()` · `accelerators()` · `drag()` · `focus()` · `requestFocus()` |
| 主题与环境 | `theme()` · `environment()` · `environmentValues()` · `setEnvironment()` · `clipboard()` · `metrics()` · `scope()` |
| 异步与定时 | `after()` · `cancelAfter()` · `taskHost()` · `submit()` · `submitWith()` · `http()` · `io()` |
| 浮层与提示 | `showMenu()` · `closeMenu()` · `showModal()` · `closeModal()` · `dismissOverlay()` · `overlays()` · `closeAllOverlays()` · `overlayFade()` · `showSnackbar()` · `dismissSnackbar()` · `toggleWidgetPanel()` |
| 语义与无障碍 | `semanticsTree()` · `invokeSemanticsNode()` · `setSemanticsValue()` · `setSemanticsExpanded()` · `setSemanticsScroll()` · `setSemanticsSink()` · `setAnnounceSink()` · `announce()` · `semanticsMode()` |
| 调试与量具 | `setTraceSink()` · `traceSink()` · `setFrameObserver()` · `setDebugOverlay()` · `setDebugHighlight()` · `setDebugPickArmed()` · `debugPickArmed()` · `requestOverlayRepaint()` · `requestPaint()` · `pipeline()` |
| 线程与 IME | `uiThreadId()` · `assertUiThread()` · `imeCaretRect()` |
| 子类扩展点 | `buildRoot()`（抽象） · `onCloseRequested()` · `onExitRequested()` · `onSystemThemeChanged()` · `onTrayActivated()` |

## 方法（76）

### `__construct()`

```php
public function __construct(iterable $handlers = [], ?AppScope $scope = null)
```

| 参数 | 类型 | 说明 |
|---|---|---|
| `$handlers` | `iterable<string, CommandHandler>` | 构造期注册的本窗 handler |

### `buildRoot()`

```php
abstract public function buildRoot(): Widget
```

应用子树（只写这一个方法就能跑起来）

### `title()`

```php
public function title(): string
```

窗口标题

### `commands()`

```php
public function commands(): iterable
```

命令处理器：`命令名 => handler`，不是 `list<handler>`。

**返回** `iterable<string, CommandHandler>`

### `commandGates()`

```php
public function commandGates(): iterable
```

命令门控：`命令名 => CommandGate`。键必须与 `commands()` 对齐。

**返回** `iterable<string, CommandGate>`

### `onSystemThemeChanged()`

```php
protected function onSystemThemeChanged(): void
```

系统主题变了。应用自己持 screen 时在这里重读并更新 `theme()` 的来源。

调用时机在 `applyNewContext()` 之前 —— 钩子跑完 `theme()` 才是新值。

### `onTrayActivated()`

```php
protected function onTrayActivated(TrayActivation $action): void
```

托盘图标被激活（左键 / 双击 / 右键）。托盘是应用级，默认无事发生。

### `onCloseRequested()`

```php
protected function onCloseRequested(): bool
```

窗口被要求关闭 —— 回答“同意吗”。默认 `true`。

只在组合根声明了守卫的窗口上会被问；调用点在帧边界，故可安全弹模态框。

### `onExitRequested()`

```php
protected function onExitRequested(ExitReason $reason): bool
```

平台请求应用退出（系统会话结束 / 终止信号 / 系统要求退出）—— 回答"同意吗"。
默认 `true`；返回 `false` 会取消本次退出（Windows 会话结束会拦截系统关机）。

★ 与 `onCloseRequested()` 并列：那个是单窗关闭，这个是进程级退出。
★ 调用点可能在原生回调里（Win32 `WM_QUERYENDSESSION`）：实现必须同步、尽快返回，
  不要弹无限等待的确认框；确需延迟退出请先返回 `false` 取消本次请求，保存完成后再
  自行调用 `quit()`（本版本不支持 macOS `NSTerminateLater` 式异步应答）。

### `focus()`

```php
public function focus(): ?FocusManager
```

焦点链（`null` = 还没 attach）。

### `requestFocus()`

```php
public function requestFocus(Element $target): void
```

控件层请求焦点。

### `scope()`

```php
public function scope(): AppScope
```

应用作用域 —— 多窗口时共享字体 / 线程池 / IO / 主题。

### `http()`

```php
public function http(): AsyncHttp
```

异步 HTTP 门面（应用侧唯一入口）。

### `theme()`

```php
public function theme(): ThemeData
```

主题：默认取 `AppScope`。

★ 这四个能力（`theme` / `metrics` / `accelerators` / `clipboard`）的默认实现
  必须直接读 scope —— 壳是反过来调 `$app->theme()` 取覆写值的。改成转发
  `$this->shell->theme()` 就是无限递归。

### `environmentValues()`

```php
final public function environmentValues(): EnvironmentValues
```

根语境值：默认空（= 没装 i18n，控件用源码里的中文默认文案）。

装 i18n 在**构造期**调 `self::setEnvironment()`：

```php
parent::__construct();
$this->setEnvironment(EnvironmentValues::of(new Locale('zh-CN'))
    ->withKey(Messages::class, new ArrayMessages(['hello' => '你好'])));
```

★ 快照住 `AppShell`（门面只持壳，见 `ApplicationShellSplitTest`）。
★ `final`：唯一写入口是 `setEnvironment()`。覆写这个方法返回"每次现造一份
  快照"看起来无害，实际会让 `withEnv()` 的身份判等永远不成立 ⇒ 每次主题
  事件都全树重建。零覆写者的现在收口，比留一个静默性能坑划算。

### `setEnvironment()`

```php
final public function setEnvironment(EnvironmentValues $environment): void
```

换根语境值（换语言）：已挂载的树立刻按新语境重建。

★ 走 `pushContext()` 那条路（与主题、窗口档同一个下发口），不是"把快照变成
  订阅"：语境值不是响应式数据，由组合根**推**下来。
★ 未挂载时只记值 —— `AppShell::attach()` 建根上下文时读一次。
★ 传同一份快照 ⇒ 什么都不做（`Element::applyContext()` 按身份短路）。

### `taskHost()`

```php
final public function taskHost(): ?TaskHost
```

后台执行端口（应用级，一个进程一个池）。

### `submit()`

```php
final public function submit(Job $job): Future
```

提交一个后台任务，策略从 `AppScope` 读取。

### `submitWith()`

```php
final public function submitWith(TaskDispatch $dispatch, Job $job): Future
```

显式策略提交口：调用点自己决定同步 / 拒绝 / 后台。

### `lastTimestampMs()`

```php
public function lastTimestampMs(): float
```

上一帧的时间戳。

### `lastInputMs()`

```php
public function lastInputMs(): float
```

最近一次输入派发的时刻。

### `accelerators()`

```php
public function accelerators(): AcceleratorTable
```

加速键表（应用级）。

### `clipboard()`

```php
public function clipboard(): ?Clipboard
```

剪贴板端口（`null` = 本应用没有）。

### `environment()`

```php
public function environment(): AppEnvironment
```

应用侧唯一的能力入口。

### `metrics()`

```php
public function metrics(): TextMetricsProvider
```

字体度量（应用级，整个进程一份）。

### `router()`

```php
public function router(): CommandRegistry
```

本窗命令表（注册 / 门控查询）。

★ 派发请走 `self::dispatch()`：它先门控、再树内冒泡；注册表本身
  只有 `dispatchRegistered()`，不承担整条链。

### `attach()`

```php
public function attach(RenderSurface $surface, BoxConstraints $constraints, ?BuildContext $context = null, float $timestampMs = 0.0): void
```

挂载：建根 Element、整棵树挂上。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$timestampMs` | `float` | 首帧时间戳（平台单调毫秒）；首帧前起的动画与定时器以它为时基 |

### `quit()`

```php
final public function quit(): void
```

请求退出主循环（进程级：全部窗口与后台成员收工；`WindowSet::run()` 的收尾照常跑）。
可在托盘菜单 / 定时器 / 激活回调里调，也可在 `run()` 之前调（立即生效）。

### `root()`

```php
public function root(): ?Element
```

根 Element（挂载后才有）。

### `uiThreadId()`

```php
public function uiThreadId(): int
```

UI 线程 id（`0` = 未挂载）。

### `assertUiThread()`

```php
public function assertUiThread(string $where): void
```

UI 线程断言；未挂载不算失败。

### `imeCaretRect()`

```php
public function imeCaretRect(): ?array
```

IME 定位用的光标矩形。

### `frame()`

```php
public function frame(float $timestampMs, BoxConstraints $constraints): void
```

跑一帧：平台每帧调一次。

★ 帧内"当前录制器"= 本窗口那一份（`null` 也压，见 `Trace::enter()`）。
  不压的话，这个窗口的帧会从栈里拿不到东西、落到进程默认值上 —— 也就是
  **另一个窗口**的录制器：它的节点表会混进这一页的节点、帧号被推走、指纹
  跟着变，而两份报告各自看起来都正常。

录制边界必须成对，故收在这里而不是壳里（壳有零视口提前返回，散在壳里会漏掉
那一帧）。

★ `try/finally`：帧内抛异常时也必须 `endFrame`，否则 recorder 停在
  `open` 状态，**下一帧**的 `openCauses` 会把这一帧的残余一起吞进去 ——
  一条"看起来合理、实际跨越了两帧"的因果边。异常帧本身标 `aborted`：
  半截的 `rebuilt` / `costMs` 不能当正常帧读。

### `repaintForResize()`

```php
public function repaintForResize(BoxConstraints $constraints): void
```

拖动 resize 专用的轻量重绘。

### `traceSink()`

```php
public function traceSink(): ?TraceSink
```

这个窗口**绑定**的录制器（`null` = 没在录）。

与 `self::frame()` 实际用的那一份不同：帧里还可能借用无主的录制器
（测试 / bench），而"这个窗口有没有自己的会话"只看绑定的这一份。

### `after()`

```php
public function after(int $milliseconds, \Closure $callback): int
```

排一个一次性延时回调。

### `cancelAfter()`

```php
public function cancelAfter(int $id): void
```

撤销一个延时回调。

### `wantsFrame()`

```php
public function wantsFrame(): bool
```

本应用还需要下一帧吗。

### `needsFrameImmediately()`

```php
public function needsFrameImmediately(): bool
```

欠的账是“立刻跑”那一档吗。

### `nextDeadlineMs()`

```php
public function nextDeadlineMs(): ?float
```

下一个到点的定时器；`null` = 没有。

### `pipeline()`

```php
public function pipeline(): Pipeline
```

本应用的帧管线。

### `frameStats()`

```php
public function frameStats(): FrameStats
```

一帧的完整事实（一次取快照，见 `FrameStats`）。

### `frameBudgetMs()`

```php
public function frameBudgetMs(): float
```

当前帧预算（毫秒）：随窗口所在显示器的刷新率变化（未知或还没跑过帧时是 60Hz 的 16.7ms）。
与 `frameStats()` 同属帧事实；HUD、自适配策略读它，不自己假设 60fps。

### `noteFrameCost()`

```php
public function noteFrameCost(float $milliseconds): void
```

记一次帧耗时。

### `setSemanticsSink()`

```php
public function setSemanticsSink(callable $sink): void
```

注入语义树消费者；不注入 ⇒ 不建语义树。

### `announce()`

```php
public function announce(string $message, bool $assertive = false): bool
```

读屏实时播报（live region）：让读屏念一句短消息，不依赖选中、不弹系统通知。

`$assertive = true` 打断当前朗读（断言型），默认 `false` 排队等待（礼貌型）。
需先开 `Window::onSemantics()`；未开或消息为空白时返回 `false` 且不调桥。

**返回** `bool` — 是否交给了平台无障碍桥（已接播报消费者且消息非空白）

### `a11yAudit()`

```php
public function a11yAudit(): array
```

未命名交互控件审计：返回 `list<array{id:int, role:string, name:string, type:string, element:int}>`。

`role` 为空 ⇒ 可聚焦但未声明语义（Tab 停靠、读屏看不见；`id`=0，用 `element` 区分实例）；
否则为交互角色但缺可访问名（`id` 为语义节点 id，`type` 为控件短类名）。

**返回** `list<array{id:int, role:string, name:string, type:string, element:int}>`

### `semanticsTree()`

```php
public function semanticsTree(): SemanticsTree
```

现建语义树给 dev 内省（A77）；与 UIA 推送同口径，不进每帧、不进证据。

### `invokeSemanticsNode()`

```php
public function invokeSemanticsNode(int $id): bool
```

按语义节点 id 激活一次（id 见 `semanticsTree()` 的节点）。

### `setSemanticsValue()`

```php
public function setSemanticsValue(int $id, string $value): bool
```

按语义节点 id 写入一个值。

### `setSemanticsExpanded()`

```php
public function setSemanticsExpanded(int $id, bool $expand): bool
```

按语义节点 id 展开 / 折叠一行。

### `setSemanticsScroll()`

```php
public function setSemanticsScroll(int $id, float $horizontalPercent, float $verticalPercent): bool
```

按语义节点 id 把滚动容器滚到某百分比（两轴，`-1` = 该轴不动）。

### `semanticsMode()`

```php
public function semanticsMode(): string
```

上次语义推送的档位。

### `io()`

```php
public function io(): ?IoPoller
```

非阻塞 I/O 轮询器（`null` = 未挂载）。

### `dispatchInput()`

```php
public function dispatchInput(InputEvent $event, ?float $timestampMs = null): ?CursorShape
```

喂一条平台事件。

### `dispatch()`

```php
public function dispatch(string $name, ?CommandArg $arg = null): bool
```

派发一条命令。

### `register()`

```php
public function register(string $name, CommandHandler $handler): void
```

注册一个 handler（不必进构造器）。

### `drag()`

```php
public function drag(): DragController
```

拖动状态机（读面：`isDragging()` / `active()` / `source()` / `hoverTarget()`）。

★ 没有 `beginDrag()` / `updateDrag()` 这类直调入口：拖动是**指针手势**，
  相位只由 `dispatchInput()` 里的 `down` / `move` / `up` / `leave` 推进。
  程序化起拖会造出第二套"拖动源是谁"的答案（命中链上的声明者 vs `lastHit()`），
  两者迟早不一致 —— 需要拖动的地方一律声明 `Draggable`。

### `rootBox()`

```php
public function rootBox(): ?RenderBox
```

测试：把根盒拿出来做几何断言。

### `showMenu()`

```php
public function showMenu(Widget $panel, ?Element $anchor = null, ?float $atX = null, ?float $atY = null): void
```

打开浮层面板。

### `closeMenu()`

```php
public function closeMenu(): void
```

关掉菜单 / 下拉（模态、通知与提示不受影响）。

### `closeAllOverlays()`

```php
public function closeAllOverlays(): void
```

清空所有浮层（含模态 / 通知 / 提示）。

### `overlayFade()`

```php
public function overlayFade(float $ms = 140.0): void
```

浮层进出场动画时长（毫秒；`0` = 硬切，默认）。

★ 默认关是刻意的：既有像素基线与 feature 断言都按"浮层即时出现/消失"写。
★ 只影响之后入栈的条目 —— 已经在显示的浮层不会突然开始淡入。
★ 出场期间条目仍被绘制，但对命中 / 焦点陷阱 / `isMenuOpen()` 已经不存在了。

### `showSnackbar()`

```php
public function showSnackbar(Snackbar $snackbar): void
```

弹一条底部通知。

### `dismissSnackbar()`

```php
public function dismissSnackbar(): void
```

收掉当前通知。

### `hasSnackbar()`

```php
public function hasSnackbar(): bool
```

当前是否有通知在显示。

### `snackbarQueueLength()`

```php
public function snackbarQueueLength(): int
```

排队等待的通知条数。

### `snackbarEntry()`

```php
public function snackbarEntry(): ?OverlayEntry
```

当前通知的条目。

### `overlays()`

```php
public function overlays(): OverlayView
```

浮层栈的只读视图（开 / 关走 `showMenu()` / `closeMenu()` 等入口）。

### `isMenuOpen()`

```php
public function isMenuOpen(): bool
```

轻量弹出层（菜单 / 下拉 / 右键菜单）是否开着。

### `showModal()`

```php
public function showModal(Modal $modal): void
```

打开模态。

### `closeModal()`

```php
public function closeModal(): void
```

关掉模态。

### `dismissOverlay()`

```php
public function dismissOverlay(OverlayEntry $e): void
```

按条目关浮层。

### `isModalOpen()`

```php
public function isModalOpen(): bool
```

模态是否开着。

### `modal()`

```php
public function modal(): ?Modal
```

当前模态。

### `toggleWidgetPanel()`

```php
public function toggleWidgetPanel(Element $anchor, \Closure $factory): void
```

开 / 关控件声明的面板。
