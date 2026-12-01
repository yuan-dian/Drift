# `src/App` 架构评审（2026-12-01）

> **范围**：`src/App/` 全部 67 个文件、14 608 行（含 `Io/`、`Restoration/`）。
> **取证**：静态阅读 + `grep` 计数 + 消费者反查，不跑基准。数字口径见 §7。
> **对照**：Flutter（Binding/BuildOwner/PipelineOwner）、Qt（QApplication/QWidgetWindow）、
> Compose（Popup 的 policy 与 position 分离）、浏览器（Window vs Document 的事件归属）。
> **一句话结论**：分层方向成立（片已拆、端口已收），但**抽象正在向 `Application` 与
> `AppShell` 两个类塌缩**——前者变成壳的镜子，后者变成上帝对象。问题不在功能，在
> "谁来承担这 100 个方法"。

---

## 0. 结论摘要

| 判断 | 依据 |
|---|---|
| 分层是对的 | 浮层四分离、任务三分离、`EventLoop` 只编排不碰 OS 调用，都符合成熟框架的形态 |
| 抽象在塌缩 | `Application` 88 个 public 方法里 46 个是纯转发；`AppShell` 67 字段 / 102 方法 / 5 个 Host 接口全由它实现 |
| 接口隔离只做了一半 | 片上收得干净（`InputHost` 4 个口子），但**宿主管家仍是一个类** ⇒ 拆的是接口，不是职责 |
| 帧增量判据在报警 | `Frame` 的注释里几乎每条判据都写着"少了这条就静默漏画"——那不是复杂度，是结构在说话 |
| 零消费者 ≠ 死代码 | `TaskDispatch` 的 3 个 `is*()` + `host()` 无示例调用，但属预留决策面（见 P2-2 的判据纪律） |
| 最贵的一笔改造 | 帧失效从"比对计数器"改"显式登记"，能删掉一半 `last*` 字段 |

---

## 1. 体检数字

| 对象 | 规模 | 问题读数 |
|---|---|---|
| `Application` | 766 行 | 88 个 public 方法；**46 个** 是 `return $this->shell->...`；11 处 `@internal` 调试方法在公共面 |
| `AppShell` | 2 205 行 | 67 个 `private` 字段；102 个方法；实现 5 个 Host 接口；`frame()` 编排 8 个 `stage()` 闭包 |
| `FocusManager` | 977 行 | 名字是焦点，实际还管命中测试 / 悬停 / 按下 / 光标 |
| `InputRouter` | 871 行 | `dispatchInputInner` 里 9 个 `instanceof` 分支，其中 4 个是 UIA 语义动作 |
| `Frame` | 353 行 | 10 个私有标量字段（7 个 `last*` 观测位）；`run()` 350 行；settle 3 信号 + paint 5 信号 |
| `AppScope` | 443 行 | 12 个可空槽，混合不可变配置 / 可换端口 / 惰性单例 / 运行时计数 |
| `OverlayManager` | 619 行 | 菜单 / 模态 / Tooltip / Snackbar 队列四类浮层在一个类里 |

---

## 2. 做对的（先确认，避免把对的改坏）

### 2.1 浮层四分离，比 Qt 干净

`OverlayPolicy`（7 个正交开关 + 具名预设）、`OverlayStack`（5 个操作、明确"没有改顺序"）、
`OverlayLayout`（几何）、`OverlayView`（只读接口）各司其职。policy 的注释明确写了
"同 Compose 把 `PopupProperties` 与 `PopupPositionProvider` 分开，而不是 Qt 那样塞进一组
window flags"——这是有意识的选择，不是巧合。

7 个开关逐个反查过消费者，最少 1 处、最多 3 处，**没有一个是摆设**。

### 2.2 任务抽象立得住

`Job`（做什么）/ `TaskHost`（在哪跑）/ `TaskDispatch`（策略值对象）三层，加
`cancelSupport()` 与 `needsPolling()` 两个能力声明。后者的价值在于把"我叫不醒你"写进
契约：`needsPolling() === false` 却叫不醒 = 挂死，所以后端必须回答。

对比 Flutter 的 `compute()`（只有"另开线程"一种语义）与 Dart 的 `Isolate.run`，这里的三态
（sync / reject / background）更诚实——"本应用没有后台端口"是一个合法状态，不该退化成
静默的同步执行。

### 2.3 `EventLoop` + `FrameClock` 的时序是诚实的

三态等待（`-1` 无限等 / `0` 立刻跑 / `>0` 定时）、按绝对时刻排程（不是每帧从"现在"再睡一帧，
避免把唤醒延迟逐帧叠成固定偏差）、模态挂起时长从帧间隔里剔除。这几条都是踩过坑之后写下的
判据，不是教科书复述。

`EventLoop` 里"窗口表空了就退出，不等壳的 Quit"也是一个正确的边界判断——否则
`nextWaitMs` 算出 `-1` 之后没有任何窗口能叫醒它，那是挂死不是退出。

### 2.4 `WindowSet` 的八步次序有明确契约

createWindow → makeApp → restore → surface → beforeAttach → resize(实际客户区) → attach → show。
每一步漏掉的后果都写了（"首帧被丢弃"、"黑窗闪一下才出内容"）。这种"次序即契约"的类在
成熟框架里通常叫 `WindowHost` / `WindowManager`，形态对。

---

## 3. 问题

### P0-1 `Application` 是壳的镜子

**现象**：88 个 public 方法，其中 46 个的函数体只有一行 `return $this->shell->sameName(...)`。
另有 11 处 `@internal` 调试方法（录制器、拾取、高亮、叠加层、帧观察者）混在应用公共面上。

**第一性原则**：应用开发者需要的只有四类东西——
① 声明（`buildRoot` / `title` / `commands` / `commandGates`）；
② 依赖（`http()` / `scope()` / `taskHost()` / `environment()` / `metrics()`）；
③ 动作（`requestFocus()` / `dispatch()` / `showModal()`）；
④ 观测（`frameCount()` / `frameCostMs()` / `overBudget()`）。

现在是 ①+② 约 15 个、③ 约 20 个、④ 约 30 个、调试约 11 个、纯转发约 12 个，全平铺在
一个类上。开发者按 IDE 补全找 `buildRoot()`，要先划过 87 个同类方法。

**成熟框架对照**：

- Flutter 不在 `State`/`Widget` 上开转发方法，能力走 `WidgetsBinding.instance`；
- Qt 的 `QWidget` 只暴露自身能力，应用级能力在 `QApplication` / `QGuiApplication`；
- 浏览器把 `window`（全局）、`document`（树）、`navigator`（能力）分得开。

**建议**：按受众切三面，而不是按"壳里有什么"切。

```php
abstract class Application implements ApplicationHost
{
    abstract public function buildRoot(): Widget;         // 声明
    public function runtime(): WindowRuntime;             // 动作 + 观测
    public function debugHandle(): ?DebugHandle;          // 调试（null = 没开会话）
    public function environment(): AppEnvironment;        // 能力
}
```

- 声明类保留在 `Application`（约 20 个）；
- 动作与观测搬到 `WindowRuntime`（`$app->runtime()->showModal(...)`）；
- 调试方法搬到 `DebugHandle`，`Application` 只留一个 `debugHandle()`。

**验收判据**：`php tools/lint.php --api` 的 `Application` 条数从 88 降到 30 以下；
`grep -c 'return \$this->shell->' src/App/Application.php` 为 0。

**代价**：应用侧调用点要改（`$app->showModal()` → `$app->runtime()->showModal()`）。
按项目已声明"兼容性可破坏"，这笔账可以付；也可以在 `Application` 上留一层
`@deprecated` 转发过渡一个版本。

---

### P0-2 一个能力，两套词汇

**现象**：同一批能力有两个入口，且**名字不同**——

| 能力 | `Application` | `AppEnvironment` |
|---|---|---|
| 通知 | `showSnackbar()` | `notify()` |
| 定时器 | `after()` | `delay()` |
| 模态 | `showModal()` / `closeModal()` | 同名 |
| 菜单 | `showMenu()` / `closeMenu()` | 同名 |

两者最终都转发到 `OverlayManager` / `PumpHost`。

**成因**（不是错误，是历史）：简单应用在 `start()` 里拿 `$app`，直接用 `$app->showSnackbar()`；
页面与 Store 拿构造注入的 `Environment`（showcase 的六个页面都是 `__construct(private readonly
Environment $env)`）。两条消费路径各有受众，于是各自长了一套词汇。

**第一性原则**：入口可以有两个，**词汇只能有一套**。开发者不该记"这里的通知叫 notify、
那里的通知叫 showSnackbar"。

**成熟框架对照**：Flutter 的 `ScaffoldMessenger.of(context).showSnackBar(...)` 与
`Navigator.of(context).push(...)` —— 全局入口是 `xxx.of(context)`，不是 Widget 上的方法，
所以不存在两套词汇。

**建议**（二选一）：

1. `abstract class Application implements Environment` —— 直接实现控件层接口，
   两套入口共用 `notify` / `delay` 这些名字；
2. 或保留 `Application` 的方法名，把 `Environment` 的方法改成同名（`showSnackbar` / `after`），
   接口方法名变更算破坏性改动，但只影响实现类（`AppEnvironment` 与测试替身）。

倾向方案 1：接口即契约，`Application` 已经是门面，多实现一个接口不增加心智。

**验收判据**：`grep -n 'function notify\|function showSnackbar' src/` 只剩一处定义。

---

### P1-1 `AppShell` 是上帝对象，接口隔离只做了一半

**现象**：`AppShell implements TextEditingHost, InputHost, OverlayHost, PumpHostHost, FocusHost`。
5 个 Host 接口的**唯一实现者都是它**。片上拆得干净（`InputHost` 只有 4 个口子，注释还记录了
从 8 个收窄到 4 个的过程），但宿主管家仍是一个 67 字段的类。

`frame()` 一个方法里编排 8 个 `stage()`，其中 `tickAnimations()`（80 行）、`pumpSemantics()`
（60 行）、`paintDebugOverlay()`（40 行）都长在壳上。

**第一性原则**：一个对象该有多大，取决于**它的状态变化是否同步**。

- 树 + 帧 + 管线 + 泵：随"这一帧"同步变；
- 输入 + 焦点 + 捕获 + 拖动 + IME：随"用户操作"变；
- 浮层 + 语义 + 焦点环 + 调试叠加：随"界面层级"变。

三组状态的变化时机不同，却住在同一个对象里 ⇒ 每加一个能力，三组都要重新确认一遍"会不会互相
干扰"，这正是 `frame()` 里那些"★ 顺序不可换"注释的来源。

**成熟框架对照**：

| 框架 | 拆分方式 |
|---|---|
| Flutter | `GestureBinding` / `SchedulerBinding` / `RendererBinding` / `SemanticsBinding` / `WidgetsBinding` 五个 mixin，各持自己的状态，`drawFrame()` 里每行一个 `flushXxx()` |
| Qt | `QApplication`（应用级）、`QWidgetWindow`（窗口）、`QWidget`（控件）、独立的 `QEventDispatcherWin32` |
| 浏览器 | `Document`（树）、`EventTarget`（派发）、Compositor（合成）、FrameScheduler（调度）各是一层 |

**建议**：拆成三个真实对象，`AppShell` 退化成组合器（约 200 行）。

```text
TreeRuntime        树 + 帧 + 管线 + 泵     ← Frame / PumpHost / Pipeline
InteractionRuntime 输入 + 焦点 + 捕获 + 拖动 + IME  ← InputRouter / FocusManager / TextEditingBridge
ChromeRuntime      浮层 + 语义 + 焦点环 + 调试叠加  ← OverlayManager / OverlayLayout / DebugOverlay
```

三个 runtime 各自持有需要的字段；Host 接口随之消失（片直接持有 runtime，不需要"宿主口子"
这层间接）。`AppShell` 只剩 `attach()` / `frame()` / 两个转发属性。

**验收判据**：`AppShell` 方法数 < 300 行；`src/App` 下不再存在 `*HostHost` 接口；
`Frame` / `InputRouter` / `OverlayManager` 的构造参数里出现 runtime 而不再是 Host 接口。

**风险**：这是破坏性最大的一步，会动到所有片的构造与所有测试的装配。建议单独一轮，
且**先补一份"片之间的调用图"**（谁在什么时候调谁），否则拆完会出现"两个 runtime 互相持有"。

---

### P1-2 窗口级事件走了两条路

**现象**：

- `CloseRequestedEvent` 在 `EventLoop::run()` 里判定（"不进命中链，是窗口级生命周期"）；
- `WindowDeactivatedEvent` / `ThemeChangedEvent` 却在 `AppShell::dispatchInputInner()` 里判定。

同一个层级（窗口/系统）的事件，两个入口、两套时序。`dispatchInputInner` 因此有 9 个
`instanceof` 分支：4 个 UIA 语义动作（Invoke / SetValue / Expand / Scroll）、Theme、Deactivate、
指针、键盘、滚轮。

**第一性原则**：事件按**归属**分三层——

| 层 | 事件 | 正确归属 |
|---|---|---|
| 进程/循环 | Quit、Close 请求 | `EventLoop` |
| 窗口 | Deactivate/Activate、Theme 变更、DPI 变更 | 窗口生命周期，`EventLoop` 或 `WindowSet` |
| 树内 | 键 / 指针 / 滚轮 / 拖放 / 语义动作 | `AppShell` → `InputRouter` |

现在窗口层被劈成两半，落在两个类里。

**成熟框架对照**：Qt 的 `QEvent` 全部经 `QApplication::notify()`，按 `QEvent::Type` 分派；
浏览器里 `resize` / `blur` / `visibilitychange` 归 `window`，指针与键归 `document`。没有哪个
框架把 `close` 放一处、`blur` 放另一处。

**建议**：抽 `SystemEventRouter`，`EventLoop` 一处判窗口级事件，`AppShell` 只接树内输入。

```php
// EventLoop 内
if ($router->handles($event)) { $router->dispatch($handle, $app, $event); continue; }
```

`SystemEventRouter` 收 `CloseRequested` / `WindowDeactivated` / `ThemeChanged`；
`dispatchInputInner` 从 9 个分支降到 3 个（指针 / 键盘 / 其他），4 个语义动作收成
`SemanticsActions::dispatch($event)` 一个入口。

**验收判据**：`dispatchInputInner` 里 `instanceof` 计数 ≤ 3；`CloseRequestedEvent` 与
`WindowDeactivatedEvent` 的判定出现在同一处。

---

### P1-3 帧增量靠"五个计数器互相观察"

**现象**：`Frame` 有 7 个 `last*` 观测位：`lastMarkedCount` / `lastSettleStructure` /
`lastBoxEpoch` / `lastPaintEpoch` / `lastOverlayIds` / 四个摊平的 `last*Width/Height`。
`needsSettle()` 比 3 个信号，paint 门控比 5 个信号。

注释里几乎每条判据都写着"少了这一条就静默漏画一帧"，并附一个真实通道：

- 浮层增删不进主树 ⇒ 三条信号一条都不动 ⇒ 关模态后遮罩永久残留；
- 帧外换盒不进 settle 计数 ⇒ 命中测试全落空；
- `paintEpoch` 不动但 `setOffset()` 跑了 ⇒ 只靠 layout 判据会漏画。

**第一性原则**：判断"要不要重做"，有两条路——

1. **观测**（现在）：每帧比较"上一帧的计数"与"这一帧的计数"，不等就做；
2. **登记**（Flutter/浏览器）：谁变了谁举手，维护 dirty 集合，帧里只消费集合。

观测的代价是：**每一个新的变更点都必须记得推进对应的计数器**，漏一个就是静默漏画。于是
每加一个能力（浮层、调试叠加、动画、语义）就要往 `Frame` 里加一个 `last*` 字段和一条判据。
这就是注释为什么这么长。

**成熟框架对照**：

- Flutter：`Element.markNeedsBuild()` → `BuildOwner._dirtyElements`；
  `RenderObject.markNeedsLayout()` → `PipelineOwner._nodesNeedingLayout`；
- 浏览器：layout/paint invalidation 也是 dirty bit + dirty rect；
- Qt：`QWidget::update()` 收集 dirty region，`paintEvent` 只重画脏区。

没有一个成熟框架是靠"比对五个全局计数器"来决定要不要重绘的。

**建议**：把"谁变了"改成登记，`epoch` 只保留作断言（"登记为空但 epoch 变了"应当响亮失败）。

```text
Pipeline:
  markNeedsBuild(Element)   → dirty.build[]
  markNeedsLayout(RenderObject) → dirty.layout[]
  markNeedsPaint(RenderObject)  → dirty.paint[]
  markNeedsComposite()      → dirty.composite（浮层 / 偏移 / 动画）

Frame::run():
  build 非空   ⇒ settle
  layout 非空  ⇒ layout
  paint / composite 非空 ⇒ paint + present
```

`last*` 字段全部删除；`needsSettle()` 变成 `!$pipeline->dirtyBuild()->isEmpty()`。

**收益**：

- `Frame` 的字段从 10 个降到 2 个（管线 + 表面）；
- 新增变更点不再需要"记得推计数器"——**忘记登记**只影响它自己，不会让整帧跳过；
- 调试叠加、焦点环这类"树外变更"有了明确的登记口（现在是靠 `paintRequested` 布尔硬塞）。

**风险**：这是最大的一笔改造，`Element` / `State` / `RenderObject` 的每个 `setState` 路径都要
接上登记。必须先补 AOT 量具（项目红线：热路径改动要有 AOT 数据），再分两步走：
先加登记、保留旧判据做双写断言；确认零漂移后再删旧判据。

**验收判据**：`Frame` 不再有 `last*` 字段；「双写期」里 `grep` 出一致性断言；
像素快照（`ir` 判据 + golden）零变化。

---

### P2-1 每帧 8 个闭包，与项目自己的 AOT 红线冲突

`frame()` 里 8 次 `$this->stage(FrameStage::XXX, function () { ... })`，外加
`LayoutTolerance::withinWindow(fn(): bool => ...)` 与 `afterPaint` 闭包，每帧至少 10 次
闭包分配。60fps ⇒ 600 次/秒。

项目已明确"闭包只在 AOT 热路径上是性能问题"，而帧循环就是最热的那条路径。

**建议**：`stage()` 改成成对调用。

```php
$token = $this->beginStage(FrameStage::PUMP_IO);
try { $this->pumps->pumpIo(); } finally { $this->endStage($token); }
```

或把 8 段收进一个 `match` 驱动的固定序列（无闭包）。**先补 AOT 量具再动**，否则不知道
这 600 次/秒值不值得用可读性换。

---

### P2-2 `TaskDispatch` 的查询面缺用途说明（不是死代码）

`isSync()` / `isReject()` / `isBackground()` / `host()` 在 `src/`、`apps/`、`devtools/`
里零消费者，只有单测在用。

**初判是错的**：一度打算按"零消费者"删掉，被用户纠正 —— 框架的公开面不是按"自家示例
有没有调用"来裁的。这四项是**留给调用点做决策**的能力：

- `isReject()`：没有后台端口时**提前**禁用按钮 / 给提示，而不是提交后拿到 rejected Future；
- `isBackground()`：决定要不要显示加载态、取消按钮；
- `host()`：直接观测 `pending()` / `drain()`，且它与 `AppScope::taskHost()` 语义不同
  —— `background($host)` 可以显式给另一个端口（测试替身 / 独立池）。

**判据纪律**（写进这里供以后复用）：公开 API 的「零消费者」有四种成因，不能一律删 ——
① 预留能力（示例没场景）；② 给外部使用者；③ 语义已被别处覆盖（**这才是冗余**）；
④ 真写完就没人用的废弃品。只有 ③④ 该删，①② 该**补文档 + 补判据**。

**建议**：保留 4 个方法，docblock 写清"什么时候用"（已补），并保留查询面单测
（`TaskDispatchTest::作用域把三态翻成显式策略`），另加一条"三态在提交行为上真的不同"
把契约面与行为面分开钉住。

---

### P2-3 `AppScope` 的装配时序只写在注释里

`setTaskHost()` 的注释："必须在第一个窗口 `attach()` 之前调 —— 端口在 `attach()` 时被
`PumpHost` 取走并缓存，中途换掉会让入队 / drain 分属两个队列。"

违反这条不会报错，只会静默分叉。成熟框架怎么处理：

- Rust：typestate / `Builder` 消费 `self`，编译期就不可能"装配后再改"；
- Flutter：`runApp()` 之前注入，之后没有公开的 setter；
- Qt：`QApplication` 的属性在构造后只读。

**建议**（低成本）：`attach()` 之后调 `setTaskHost()` 就 `Errors::report(..., FATAL)`，
或至少 `DIAGNOSTIC` + 一个 `attached` 标志。`AppScope` 已经有 `windows` 计数，
判据现成：`$this->windows > 0` 时拒绝改端口。

**验收判据**：新增一条单测"第二个窗口 attach 后 setTaskHost 必须响亮失败"。

---

### P2-4 `ImageAssets` 是静态服务定位器，与自己的原则冲突

`ImageAssets::$current` 静态、`Image::$source` 静态，链路是
`AppScope::setTaskHost()` → `ImageAssets::install()` → `Image::setSource()`。

而 `AppScope::restoration()` 的注释明确写着："应用侧唯一入口：显式 DI，不做向上查找
（§9.1 否决 `BuildContext::of()`）"。同一份代码里两种相反的原则。

成因是历史：`Image` 控件需要 `ImageSource`，但构造期拿不到 `BuildContext`（`BuildContext`
目前只有 `theme` / `metrics` / `windowSize`）。`Environment` 立起来之后没把这条链收进去。

**建议**：`Environment` 增加 `imageSource(): ?ImageSource`（或 `BuildContext` 增加），
`ImageState` 在 `build()` 时从 context 取。静态链可删，`ImageAssets::current()` 只剩测试
在用的现状也随之消失。

**代价**：`Image` 的 `asset()` 需要延迟到 `build` 期解析，控件内部要改一遍。优先级低于前三项。

---

### P2-5 第一个窗口的主题被静默吃掉

`AppScope::enter()`：

```php
if (++$this->windows === 1) {
    $this->theme ??= $theme;   // 第一窗只兜底
    return $this->windows;
}
if ($this->theme != $theme) { /* 报 DIAGNOSTIC */ }
```

第一个窗口覆写 `theme()` 时：若 scope 已有主题，窗口的主题被静默忽略且**不报诊断**；
第二个窗口不一致才报。同一个错误，第一窗静默、第二窗响亮。

**建议**：第一个窗口也报（条件改成"scope 显式设置过主题 且 窗口主题不同"），或把
"scope 主题优先"写进 `Application::theme()` 的文档并加一条测试钉住。

---

## 4. 与成熟框架的对照总表

| 维度 | Drift 现状 | Flutter | Qt | 判断 |
|---|---|---|---|---|
| 应用声明 | `Application` 抽象类（88 方法） | `StatefulWidget` + `WidgetsBinding` | `QMainWindow` 子类 | **偏宽**，应切三面 |
| 窗口运行时 | `AppShell`（67 字段） | 5 个 Binding mixin | `QWidgetWindow` + `QApplication` | **偏胖**，应拆 3 个 runtime |
| 浮层策略 | `OverlayPolicy` 7 开关 | `OverlayEntry` 无策略对象 | window flags（一组位） | **比两者都干净** |
| 任务 | `Job` / `TaskHost` / `TaskDispatch` | `compute()` / `Isolate.run` | `QThreadPool` + `QRunnable` | **更明确**（有能力声明） |
| 帧调度 | `FrameClock` 三态 + `EventLoop` | `SchedulerBinding`（vsync 驱动） | `QTimer` + `update()` | 等价，Drift 无 vsync 是诚实取舍 |
| 增量失效 | 比对 5 个计数器 | dirty 列表 | dirty region | **Drift 最脆** |
| 事件归属 | 窗口事件两条路 | `GestureBinding` 一处 | `QApplication::notify` 一处 | **应统一** |
| 能力注入 | `AppScope`（12 槽服务定位器） + 构造注入 | `InheritedWidget` + Binding | 单例 + `qApp` | 可接受，但静态单例是例外 |

---

## 5. 建议路径

按"风险从小到大、收益从快到慢"排。每阶段独立可提交、可回退。

### 阶段一：清理与统一（低风险，一个提交）

1. `TaskDispatch` 四个查询方法补用途 docblock（**不删**），查询面单测保留、另加一条行为单测；
2. `Application implements Environment`，统一 `notify` / `delay` 词汇（或反向统一为
   `showSnackbar` / `after`）；
3. 第一个窗口主题不一致也报 `DIAGNOSTIC`；
4. `AppScope::setTaskHost()` 在 `windows > 0` 时响亮失败。

**验收**：`verify --fast` 13/13、`lint --api` 条数下降、新增 3 条单测。

### 阶段二：事件归属收口（中风险）

1. 新增 `SystemEventRouter`，收 `CloseRequested` / `WindowDeactivated` / `ThemeChanged`；
2. `EventLoop` 一处判窗口级事件，`AppShell` 只接树内输入；
3. 4 个 UIA 语义动作收成 `SemanticsActions` 单入口。

**验收**：`dispatchInputInner` 的 `instanceof` ≤ 3；`InputChainOrderTest` 仍绿；
新增"窗口失活只在一处处理"的断言。

### 阶段三：`AppShell` 拆三个 runtime（大）

1. 先产出**片间调用图**（谁在什么时机调谁），作为拆分边界依据；
2. `TreeRuntime` / `InteractionRuntime` / `ChromeRuntime` 逐个抽，每抽一个跑一遍全量；
3. Host 接口全部删除，片改持 runtime；
4. `AppShell` 退化成 `attach()` + `frame()` + 两个转发属性。

**验收**：`AppShell` < 300 行；`grep -r '\*HostHost' src/` 为空；
`Application` 的方法数降到 30 以下（与阶段一的切片合并）。

### 阶段四：帧失效改登记制（最大，单独一轮）

1. 补 AOT 量具（帧耗时、构建耗时）；
2. `Pipeline` 加四个 dirty 集合 + `markNeeds*` 入口；
3. 双写期：新登记与旧判据并存，`grep` 一致性断言；
4. 零漂移后删 `Frame` 的 `last*` 字段与 `needsSettle()` 的多信号比较；
5. 顺手把 `stage()` 的 8 个闭包改成成对调用（同一轮量具复用）。

**验收**：`Frame` 无 `last*` 字段；golden / `ir` 快照零变化；AOT 帧耗时不变差。

---

## 6. 不建议做的

| 想法 | 为什么不做 |
|---|---|
| 为减少 `instanceof` 上 visitor / 双重分派 | PHP 的 `match` on class 不比 `instanceof` 快；那些分支多是系统生命周期，收成 `SystemEventRouter` 就够，别为 9 个分支引入一套模式 |
| 把 `AppScope` 改成通用 DI 容器 | 12 个槽是封闭集合，容器只增加间接层与反射成本；`setXxx()` 显式注入已经够用 |
| 为"纯函数帧"重写 `Frame::run()` | `LayoutSelfCheck` 已经守着 layout 的纯函数性；重写收益不明，风险很大 |
| 把 `FocusManager` 改名叫 `InteractionState` 了事 | 改名不解决职责问题；应在阶段三里把 hit/hover/cursor 分出去（`HitTester` + `HoverTracker`） |
| 给 `OverlayManager` 再拆 Snackbar 队列 | 四类浮层共享 policy 与栈，拆出去会造出第二个"谁在栈里"的真相源；等它超过 800 行再谈 |

---

## 7. 取证口径

```bash
wc -l src/App/*.php src/App/Io/*.php src/App/Restoration/*.php   # 67 文件 / 14 608 行
grep -c -E '^    (final )?public function ' src/App/Application.php      # 88
grep -c 'return \$this->shell->' src/App/Application.php                 # 46
grep -c '@internal' src/App/Application.php                              # 11
grep -c -E '^    (public|private|protected) (static )?function ' src/App/AppShell.php   # 102
grep -c -E '^    private ' src/App/AppShell.php                          # 67
sed -n '/private function dispatchInputInner/,/^    }$/p' src/App/AppShell.php | grep -c instanceof  # 9
grep -c -E '^    private (int|float|bool|\?)' src/App/Frame.php          # 10
grep -c -E '^    private \?' src/App/AppScope.php                        # 12
```

消费者反查用 `grep -rn '<符号>' src/ apps/ devtools/ tests/ --include='*.php'`，
只统计 `src/`、`apps/`、`devtools/` 命中（`tests/` 单独标注）。

浮层 7 个开关的消费者计数：`blocksOutsidePointer` 3、`paintsScrim` 2、
`dismissesOnTapOutside` 3、`dismissesOnEsc` 2、`trapsFocus` 1、`participatesInHitTest` 1、
`restoresFocusOnClose` 2。

★ 本文不写 `file:line`（遵循 `00-README.md` §6）：符号名不会随代码漂移。
