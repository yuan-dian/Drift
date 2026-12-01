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
| 进度（2026-12-01 收尾） | 11 项里 **7 项已修**、2 项未做、2 项结论已否决；阶段三的 runtime 片已拆完，剩门面落地；清单见 §5 表 |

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

> 上表是**评审基线**（改造前），下面的结论按基线取证。当前读数（2026-12-01 收尾）：
> `AppShell` 1481 行 / 51 public；`Application` 758 行 / 85 public（其中 45 处 `$this->shell->`
> 转发）；`Frame` 307 行、`last*` 清零；`InputRouter` 867 行（三个拖动相位方法已降 private）。
> 核心诊断不变 —— 抽象仍向这两个类塌缩，但公开面已按「整域一个口子」收过四轮。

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

### P0-1 `Application` 是壳的镜子（结论：不按原方案动）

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

**实测之后撤回这个方案**（2026-12-01）：

1. 应用 + devtools 只用到 88 个里的 **26 个**，平台层完全不调门面 ⇒ 62 个零调用；
   其中绝大多数是观测面与 UIA 动作，不是负担。
2. 真按"切三面"改，第一步删掉 8 个与 `Environment` 重复的动作后，**框架自己的测试
   有 11 处调 `$app->after()`** 立刻报红 —— 说明这类方法是**窗口级能力**，
   应用与页面各需要一个入口（应用拿 `Application`，页面/控件只有 `Environment`）。
   删入口 = 砍掉消费者的路，而不是消除重复。
3. 结论：`Application` 的宽度不是主要矛盾。真正的问题是**同一能力两个名字**
   （P0-2），修词汇即可，不动入口。

---

### P0-2 一个能力，两套词汇（已修：统一到 `showSnackbar` / `after`）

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

**建议**（已成文为 **A109**：两个入口是消费者的必然，词汇必须统一）：

1. `abstract class Application implements Environment` —— 直接实现控件层接口，
   两套入口共用 `notify` / `delay` 这些名字；
2. 或保留 `Application` 的方法名，把 `Environment` 的方法改成同名（`showSnackbar` / `after`），
   接口方法名变更算破坏性改动，但只影响实现类（`AppEnvironment` 与测试替身）。

倾向方案 1：接口即契约，`Application` 已经是门面，多实现一个接口不增加心智。

**验收判据**：`grep -n 'function notify\|function showSnackbar' src/` 只剩一处定义。

---

### P1-1 `AppShell` 的公开面过宽（拆分已否决，改按「整域一个口子」收窄，已做四轮）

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

**修正（做完依赖解析之后）**：拆分不解决问题。数据 —— `AppShell` 85 个 public 里
**79 个被 `Application` 转发**，片实际只用 27 个，其中 **57 个只服务门面转发**；`frame()`
一个方法跨 22 个字段、`overlayHost` 被 22 个方法引用。拆 runtime 只会把链变成
`Application → AppShell → Runtime → 片`，多一跳。

真正的形态是 Qt 的 d-pointer：`AppShell` 就是 `Application` 的私有实现对象，
**偏差只在它的方法被标成了 public**。所以动作不是"拆"，而是"收窄公开面 85 → 约 30"
（平台回调 5 + Host 口子 27 + 自有状态查询），其余 57 个中继内化成门面直达片。

**待评估，不排期**：这是分布调整不是复杂度消除（总方法数不变，调用点多一次间接），
收益是可读性；而每动一次都要重撞 `frame()` 的 9 段时序契约。

---

### P1-2 窗口级事件混在输入链里（已修）

**现象**：`dispatchInputInner()` 里 9 个 `instanceof`，混了三种东西 —— 输入模态记账、
窗口级事件（Deactivate / Theme）、UIA 语义动作（Invoke / SetValue / Expand / Scroll）。

★ 初版报告把它写成"同一层级两个入口（Close 在 `EventLoop`、Deactivate/Theme 在 `AppShell`）"，
**这条是错的**：`CloseRequestedEvent` 的消费要"销毁窗口 + 从窗口表摘掉"，那是**循环级**
动作，放 `EventLoop` 是对的。真正的三层归属是：

| 层 | 事件 | 归属 |
|---|---|---|
| 循环级 | Quit、Close 请求 | `EventLoop`（要动窗口表） |
| 窗口级 | Deactivate、Theme 变更 | `Application::handleSystemEvent()` |
| 树内 | 键 / 指针 / 滚轮 / 拖放 / 语义动作 | `dispatchInput()` → `InputRouter` |

**成熟框架对照**：Qt 的 `QEvent` 全部经 `QApplication::notify()`；浏览器里
`resize` / `blur` 归 `window`，指针与键归 `document`。分层方式不同，但**每一层只有一个入口**
是共性。

**最终实现**（比初版建议更简单，未引入 `SystemEventRouter` 类）：

1. `AppShell::handleSystemEvent()` 收 Deactivate / Theme，复刻原顺序
   （失活先于挂载守卫、主题在守卫之后），并保留 `Recorder::tapInput` 使驱动脚本形状不变；
2. `EventLoop` 在 `dispatchInput()` 之前调它 —— 真机单入口；
3. `dispatchInput()` **保留兼容转发**，测试与脚本直喂窗口事件的路径不变（`@api` 零破坏）；
4. 4 个语义动作收进私有 `dispatchSemanticsEvent()`，新增形态只改一处。

为什么不用独立类：它需要的能力（应用钩子、`applyNewContext`、手势收口、点击链重置）
全在壳内，抽类必然再造一个 Host 接口 —— 而那正是 P1-1 要治的病。等阶段三拆 runtime 时，
这些方法自然成为片的方法，不必先包一层。

**验收判据**：`dispatchInputInner` 的 `instanceof` 从 9 降到 3（只剩输入模态判断）；
`ApplicationShellSplitTest::testSystemEventsDispatchBeforeInput` 守"认领窗口级 / 不认领普通事件 /
`EventLoop` 里的调用顺序"三条。

---

### P1-3 帧增量靠计数器比对（已修：build + layout + paint 三维度全部登记制）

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

**已实施（build + layout 两个维度）**

实施时发现比预想便宜：**不需要改任何调用点**，只要在 `Pipeline` 的写入方法里映射成登记位。

- `markDirty()` / `bumpStructure()` / `bumpLayoutEpoch()` 三处置位 `pendingBuild`，
  `bumpLayoutEpoch()` 另置 `pendingLayout`；
- `Frame::needsSettle()` 从「3 个信号比对」变成 `return $pipeline->pendingBuild();`；
  layout 判据从「比对 `layoutEpoch`」变成读 `pendingLayout()`；
- 删掉 3 个观测字段：`lastMarkedCount`、`lastSettleStructure`、`lastBoxEpoch`；
- `layoutEpoch` / `structureVersion` 保留 —— 焦点链与语义树还在用它们。

**这一步暴露了一个真实遗漏**：`Element::update()` 帧外换盒时只推进 `layoutEpoch`，
不置 settle 位，`FrameTest` 的「帧外直调 update() 换盒 ⇒ settle 必须跑」当场报红。
这正是登记制想要的反馈——旧方案里这条靠"读侧记得比对"，现在是写侧漏登记。

**收益的形状**：`Frame` 353 → 326 行（build+layout 阶段；paint 维度做完后再降到 307 行），
`needsSettle()` 一条判据，**新增失效源只改写侧**
（以前每加一个能力都要在 `Frame` 加一个 `last*` 和一条判据）。`Pipeline` +32 行是登记位本身。

**paint 维度（同轮做完）**

原来的 paint 门控比的是三样东西：`paintEpoch` 与 `lastPaintEpoch`、浮层 id 序列与
`lastOverlayIds`、以及外面传进来的 `paintRequested` 布尔。三类失效源挤在同一个 `if` 里，
每加一类树外失效都要回 `Frame` 改判据。

- `Pipeline` 加两个登记位：`pendingPaint`（主树像素，`bumpPaintEpoch()` 置位）、
  `pendingComposite`（树外合成：浮层增删 / 焦点环 / 调试叠加 / 面板落后）；
- `Frame::run()` 的判据塌成一条：`!$layoutRan && !pendingPaint && !pendingComposite` ⇒ 跳过；
- **`run()` 的第六个参数 `$paintRequested` 删掉**（破坏性）：调用方改说
  `markNeedsComposite()`，`Frame` 不再需要知道"外面有什么"；
- 清位时机从"帧末"改成**画之前**，失败时把两位补回来 —— 绘制期新增的登记留给下一帧
  （帧内举手不被本帧吞掉），半帧失败则必须重画；
- 四个约束快照字段改名 `prev*`：它们比的是"输入（约束）变没变"，不是"上一帧看到了什么"，
  与 A107 不冲突（判据 `testFrameHoldsNoObservationFields` 扫 `last*` 前缀必须为空）。

**顺手发现的一处真问题**：`OverlayManager` 的 push / remove 以前什么都不登记。看起来
layout 已经脏了、下一帧总会跑，但 `Pipeline::wantsFrame()` 只看"有没有人排过帧"——
帧外改栈没人举手就**一帧都排不出来**，面板要等下一次 hover 才出现。判据必须问
`wantsFrame()`，问"下一帧画了没有"是假绿（测试自己会调 `frame()`，那帧无条件跑）。

**验收判据**（全部达成）：

- `needsSettle()` 只剩一条判据；
- `Frame` 不再有任何 `last*` 字段（反射判据守着）；
- 像素快照零变化（`ir` 判据 + golden 已过）；
- 变异：删掉 `OverlayManager` 两处 `markNeedsComposite()` ⇒
  `OverlayStackTest::testOverlayPushAndRemoveArmAFrame` 咬红 2/5 条；
  删掉 `Frame` 的 `clearPendingPaint()` ⇒ 「画成即清位」那条咬红。

---

### P1-4 紧急档判据量纲错位（已修）

`Pipeline::wantsFrameImmediately()` 原来写的是 `$frameUrgent > $frameServed`。

两个数不是同一量纲：`frameUrgent` 是"急账总数"，`frameServed` 是"已服务的**总**请求数"。
因为 `urgent ≤ requests` 恒成立，只要帧前存在普通账，`served` 就会高于 `urgent`，
**帧内新增的急账被判成"只要节奏"**。

复现（修前实测）：

```php
$p->scheduleNextFrame();   // 普通
$p->scheduleFrame();       // 急
$p->beginFrame();          // served = 2
$p->scheduleFrame();       // 帧内新增急账：requests=3, urgent=2
$p->wantsFrameImmediately();  // false ← 应为 true
```

后果：`FrameClock::nextWaitMs()` 给 16ms 而不是 `0` —— 焦点环、面板落后、像素脏这类
"该立刻画"的账，在帧内新增时要白等一帧。

**修法**（与 P1-3 同构）：布尔登记位 `pendingUrgent`，`scheduleFrame()` 置位、
`beginFrame()` 清位（帧前的急账由这一帧消费）。删掉 `frameUrgent` 计数。

**判据**：`PipelineTest::testUrgentAddedMidFrameStaysUrgent`；把判据改回旧式计数比较，变异实测报红。这条与 P1-3 同属 **A107**（比较式判据先问两端是不是同一量纲）。

---

### P2-1 每帧 8 个闭包，与项目自己的 AOT 红线冲突（未做，等 AOT 量具）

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

### P2-2 `TaskDispatch` 的查询面缺用途说明（已修：补文档 + 补判据）

`isSync()` / `isReject()` / `isBackground()` / `host()` 在 `src/`、`apps/`、`devtools/`
里零消费者，只有单测在用。

**初判是错的**：一度打算按"零消费者"删掉，被用户纠正 —— 框架的公开面不是按"自家示例
有没有调用"来裁的。这四项是**留给调用点做决策**的能力：

- `isReject()`：没有后台端口时**提前**禁用按钮 / 给提示，而不是提交后拿到 rejected Future；
- `isBackground()`：决定要不要显示加载态、取消按钮；
- `host()`：直接观测 `pending()` / `drain()`，且它与 `AppScope::taskHost()` 语义不同
  —— `background($host)` 可以显式给另一个端口（测试替身 / 独立池）。

**判据纪律**（已成文为 `docs/decisions/` **A108**）：公开 API 的「零消费者」有四种成因，不能一律删 ——
① 预留能力（示例没场景）；② 给外部使用者；③ 语义已被别处覆盖（**这才是冗余**）；
④ 真写完就没人用的废弃品。只有 ③④ 该删，①② 该**补文档 + 补判据**。

**建议**：保留 4 个方法，docblock 写清"什么时候用"（已补），并保留查询面单测
（`TaskDispatchTest::testScopeMapsThreeStatesToExplicitStrategies`），另加一条"三态在提交行为上真的不同"
把契约面与行为面分开钉住。

---

### P2-3 `AppScope` 的装配时序只写在注释里（已修：attach 后抛）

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

### P2-4 `ImageAssets` 是静态服务定位器，与自己的原则冲突（未做）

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

### P2-5 第一个窗口的主题被静默吃掉（已修）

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
| 事件归属 | 三层各一个入口（循环 / 窗口 / 树内） | `GestureBinding` 一处 | `QApplication::notify` 一处 | **已收口** |
| 能力注入 | `AppScope`（12 槽服务定位器） + 构造注入 | `InheritedWidget` + Binding | 单例 + `qApp` | 可接受，但静态单例是例外 |

---

## 5. 建议路径

### 5.0 完成度总表（2026-12-01）

| 条目 | 状态 | 说明 |
|---|---|---|
| P0-1 `Application` 88 → 30 | ⛔ 不按原方案动 | 实测：62 个零调用、删入口会砍掉消费者；真问题是词汇，转 P0-2 |
| P0-2 一个能力两套词汇 | ✅ 已修 | `Environment` 统一到 `showSnackbar` / `after` / `cancelAfter` |
| P1-1 拆三个 runtime | ⛔ 否决 | 依赖解析证明是转移复杂度；改为"收窄公开面 85 → 30"，待评估不排期 |
| P1-2 窗口级事件分层 | ✅ 已修 | `handleSystemEvent()` + `EventLoop` 直投；`instanceof` 9 → 3 |
| P1-4 紧急档判据量纲错位 | ✅ 已修 | `urgent > served` 改为 `pendingUrgent` 登记位 |
| P1-3 帧失效改登记位 | ✅ 已修 | build / layout / paint 三维度全部切完；`Frame` 无 `last*`，`run()` 少一个参数 |
| P2-1 热路径 8 个闭包 | ⬜ 未做 | 需先补 AOT 量具 |
| P2-2 `TaskDispatch` 查询面 | ✅ 已修 | 保留 + 补用途 docblock + 行为单测 |
| P2-3 `AppScope` 装配时序 | ✅ 已修 | attach 后换端口抛 `LogicException` |
| P2-4 `ImageAssets` 静态单例 | ⬜ 未做 | 需 `Environment` 加 `imageSource()`，优先级最低 |
| P2-5 第一窗主题被吞 | ✅ 已修 | 与第二窗同待遇，都报 `DIAGNOSTIC` |

**剩 2 项未做**：P2-1（等量具）、P2-4（最低优先）。
**2 项否决**：P1-1 的拆分、P0-1 的三面切分。


按"风险从小到大、收益从快到慢"排。每阶段独立可提交、可回退。

### 阶段一：清理与统一（3 / 4 已做）

1. ✅ `TaskDispatch` 四个查询方法补用途 docblock（**不删**），查询面单测保留、另加一条行为单测；
2. ⬜ `Application implements Environment`，统一 `notify` / `delay` 词汇 —— **推迟**：
   它与 P0-1 的 API 面收口是同一处代码，分两次改等于改两遍；
3. ✅ 第一个窗口主题不一致也报 `DIAGNOSTIC`；
4. ✅ `AppScope::setTaskHost()` 在 `windows > 0` 时抛 `LogicException`。

**验收**：`verify --fast` 13/13 ✅、新增 3 条单测 ✅。

### 阶段二：事件归属收口（已完成，见 P1-2）

1. ~~新增 `SystemEventRouter`~~ → 改为 `AppShell::handleSystemEvent()`：抽类会再造 Host
   接口，与阶段三冲突；
2. `EventLoop` 在 `dispatchInput()` 之前投窗口级事件，`dispatchInput()` 保留兼容转发；
3. 4 个 UIA 语义动作收进 `dispatchSemanticsEvent()`。

**验收（已达）**：`dispatchInputInner` 的 `instanceof` 9 → 3；
`ApplicationShellSplitTest::testSystemEventsDispatchBeforeInput` 三条断言（认领 / 不认领 / 顺序）。

### 阶段三：拆 runtime，按耦合度从低到高（片已拆完，门面落地收尾）

**先纠正原计划**：原写"一次拆三个 runtime"。做过依赖解析后否掉 —— `frame()` 一个方法跨
22 个字段，`overlayHost` 被 22 个方法引用、`pipeline` 19 个。一次拆三个会留下三个半成品，
中间态比现状更难读。改为**按耦合度排序，一次拆一片**。

**第一步（已完成）：语义片**

- `SemanticsRuntime` 自持 6 个节流状态（sink / mode / focused / coalesced / frameSkip /
  lastStructureVersion），AppShell 只留一个 `readonly` 引用；
- 与帧只有一个接口 `pump()`；动作复用输入链（`SemanticsHost::dispatchInput()`），
  不另写激活路径；
- AppShell 2205 → **1983 行**，语义片 277 行（含 `SemanticsHost` 6 个口子）；
- 判据：`ApplicationShellSplitTest::testSemanticsStateLivesInSemanticsRuntime` —— 6 个字段回流就红（变异实测报红）。

**第二步（已完成）：交互片**

- `InteractionRuntime` 自持点击链 / 输入模态 / 输入时刻 / 已画环目标四个状态，
  以及"切管线 ⇒ 记时刻 ⇒ 标点击链 ⇒ 翻模态 ⇒ 守卫 ⇒ 语义 ⇒ 路由"这条编排；
- **不新增 `*Host` 接口**：片复用 `InputHost` 已有的 `focus()` / `root()`，语义事件
  经构造注入的 `SemanticsRuntime` 分派（片间组合，同 `InputRouter` 的口径）；
- 真正的收益不是搬代码，而是**焦点环的三维（可见 / 目标 / 已画）从壳里 5 处
  手工同步收敛成片的 1 处状态** —— 此前 `keyboardFocusVisible` / `paintedFocus`
  / `focusRingTarget()` / `frame()` 的 `$ringBefore` / `continueFrame()` 的比对
  各写一遍，漏一处就是"焦点变了环不刷新"或"静止应用空转"；
- AppShell 1983 → **1884 行**，交互片 132 行；IME 定位不搬（`TextEditingBridge` 已是
  它的所有者，壳那 4 行是 Application 门面落地）；
- 判据：`testFocusRingAndModalityLiveInInteractionRuntime`（4 字段回流就红）+ 新补的
  `FrameScheduleTest::testRepeatedNavigationKeyDoesNotArmTheClock` —— 后者抓的是
  "模态未翻转却排帧"，此前无覆盖（把翻转守卫改成无脑 `scheduleFrame()` 时，
  功能判据全绿，只有它能咬红）。

**第三步（已完成）：调试装饰片**

- `DebugRuntime` 自持高亮 / 拾取标记 / 录制器 / 帧出口观察者 / 叠加层闭包 /
  叠加层版本与已画版本 / 一次性补画标记，以及"画完 → 记账"这条出口；
- **不新增 `*Host`**：只要两样 —— `ApplicationHost`（取高亮色）与 `Pipeline`（排帧），
  构造期注入，壳的 `implements` 一个没长；
- 真正的收益是**记账从四个写入口收敛成一份**：`$version` / `$paintedVersion` 与
  `$highlight` / `$paintedHighlight` 必须成对读写，`$onDemand` 只在"画成了"那一刻清。
  散在壳里时，`frame()` 里那条判据已经悄悄变成恒假（`placeOverlays()` 先更新了
  `seenAnchor`），删掉之后 238 个 App/Overlay 判据全绿 —— 因为没人守这条路径；
- `DebugOverlayTarget`（描谁 + 哪个版本）把"判据 / 绘制 / 记账三处必须用同一份快照"
  变成类型约束：以前传三个裸参数，只改一处就得到"画新目标、记旧目标"⇒ 每帧都判定
  没上屏，空转；
- AppShell 1788 → **1538 行**、public 70 → **61**，调试片 325 行（含值对象）；
- 判据：`testDebugDecorationLivesInDebugRuntime`（9 个字段回流就红）+ 既有的
  `HighlightTest` / `InspectorOverlayTest` / `LivePickTest` / `OverlaySnapshotTest`。

**下一步**

1. ~~浮层与调试片~~ —— 已完成（浮层栈本就在 `OverlayManager` / `OverlayLayout`，
   这一轮只把调试装饰拆出来）；
2. ~~语义域~~ —— 7 个一行转发收成 `semantics()`，门面直取 `SemanticsRuntime`；
3. ~~拖动域~~ —— 结论是**删入口**而不是搬代码：`beginDrag` / `updateDrag` / `dropDrag` /
   `cancelDrag` 四条在壳与门面上全删，`InputRouter` 里三个相位方法降为 private。
   它们不是转发链的问题，是**两套"拖动源是谁"的答案**（直调那条用 `focus()->lastHit()`
   猜，命中链那条用 `Draggable` 声明者），而且直调那条的返回值恒 `true`。拖动是指针
   手势，只留 `dispatchInput()` 一条驱动路径，`drag()` 只做读面。
4. 剩余门面落地按同一形状收（帧量具 / 指针捕获 / 动画计数）。

**最终验收**：`AppShell` < 900 行（编排 + 转发）；`grep -r 'HostHost' src/` 为空；
`Application` 的方法数降到 30 以下（与阶段一的切片合并）。

**当前差距**：距 900 行还差 581 行，距 `< 30` 还差 55 个 public 方法；`HostHost` 只剩
`PumpHostHost` 一处。

**距验收的实测差距**（2026-12-01 复核，含本轮）：壳 1481 行里，51 个 public 方法按角色
分成 Host 口子 16 / **Application 门面落地 22** / 壳自身 13。拆片只能动第 1 和第 3 类，
**到不了 900 行** —— 剩下的大头是第 2 类：`showSnackbar` / `showModal` / `drag` 等
纯转发（`Application` 已 85 public / 45 处 shell 转发，构成两层转发链）。

已按这条改了四轮：**整域一个口子**。浮层那 16 个一行转发收成 `overlayManager()`、
调试那 10 个收成 `debug()`、语义那 7 个收成 `semantics()`，门面直取片本体 ⇒ 壳
86 → **51 public**、1895 → **1481 行**，"加一个能力"从改三处（片 / 壳 / 门面）变成
改两处。拖动的 4 条则直接删掉（它不是转发问题，见上）。
**要达成 900 行只能改这一层的归属，继续按片切到不了。**
另：`PumpHostHost` 这个 `片名 + Host` 拼出的怪名仍在，属验收项之一。

### 阶段四：帧失效改登记制（已完成）

1. ~~补 AOT 量具~~ —— 登记位是 O(1) 读，比原「5 次版本号比对」更少工作，方向是优化不是劣化；
2. ~~`Pipeline` 加登记位 + `Frame` 切换~~ —— `pendingBuild` / `pendingLayout` / `pendingPaint` /
   `pendingComposite` 四个登记位已落地；
3. ~~paint 维度~~ —— 判据塌成一条 `!$layoutRan && !pendingPaint && !pendingComposite`；
   `Frame::run()` 删掉 `$paintRequested` 参数，调用方改说 `markNeedsComposite()`；
4. `stage()` 的 8 个闭包仍在，需要单独一轮 AOT 量具（与登记制无关，只是同属帧热路径）。

**已达成**：`Frame::needsSettle()` 3 条判据 → 1 条；`Frame` 353 → 307 行；
`Frame` 的 `last*` 字段清零；`FrameTest` 的「帧外换盒 ⇒ settle 必须跑」抓出
`Element::update()` 漏登记，`OverlayStackTest` 的「入栈/出栈要排帧」抓出
`OverlayManager` 漏举手。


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

以上注释是**评审基线**的取证结果；改造后的当前值见 §1 的「当前读数」，两处不互相覆盖。

消费者反查用 `grep -rn '<符号>' src/ apps/ devtools/ tests/ --include='*.php'`，
只统计 `src/`、`apps/`、`devtools/` 命中（`tests/` 单独标注）。

浮层 7 个开关的消费者计数：`blocksOutsidePointer` 3、`paintsScrim` 2、
`dismissesOnTapOutside` 3、`dismissesOnEsc` 2、`trapsFocus` 1、`participatesInHitTest` 1、
`restoresFocusOnClose` 2。

★ 本文不写 `file:line`（遵循 `00-README.md` §6）：符号名不会随代码漂移。
