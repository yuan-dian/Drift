# 审查简报 · 2026-12-09

> **快照锚点**：`main` @ `65712496`，与 `origin/main` 同步。上次简报（12-08，锚 `2468cca6`）
> 之后的 8 笔已合入；本简报覆盖这批，并追加 A169–A180 共 12 条裁决。
> **工作树不干净**：`docs/README.md`、`docs/decisions/README.md`、`docs/start/overview.md`
> 三份文档改动尚未提交（A180 + 概览过期事实修正），下方读数取自 HEAD，不含这 3 份改动的内容影响。
> `VERSION = 0.1.0`、tag `v0.1.0` 已打，但 **Unreleased 仍有大量未打 tag 的变更**，
> 本文描述的是**已落地的事实**与**已裁决的待办**，不构成 1.0 承诺。

---

## 1. 当前进度

### 1.1 全貌（全部在 main，无未合分支）

| 组 | 提交 | 裁决 |
|---|---|---|
| i18n / 语境值 / lint 判据（10 笔） | `33d33491` … `e84b6c69` | A146–A150，随包表 + 系统语言 + 占位符对账，3 笔 `feat!` |
| 滚动链（4 笔） | `d516b929` → `ad33f2a5` | A153–A156，见 12-08 简报；其两个「下一轮」已兑现 |
| 盒样式 / 主题 / 文本外观（13 笔） | `906b01b4` → `2468cca6` | A157–A168，见 12-08 简报 |
| **本轮新增（8 笔，12-08 → 12-09）** | `eecc8803` → `65712496` | **A169–A180**：macOS arm64 平台落地、三平台 deps-v3、Skia 消费侧、键位收口、盒样式声明/解析分家，下方展开 |

### 1.2 上轮 12 条裁决（A157–A168，按「症状 → 根因 → 落地」）

| # | 用户可见的症状 | 根因（第一性原则） | 关键落地 |
|---|---|---|---|
| **A157** | 筛选把内容截短后，偏移停在超上限的假值，「回到顶部」按钮一直亮 | `ScrollLane::set()` **不夹上界**（它不知道内容长度）；`build()` 算了夹值却不回写。偏移有三个写入口，只有用户滚动的 `move()` 是完整的 | 还原收进 `applyRestored()`：**先夹、再落、再报**；`LazyList` 的 `maxOffset()` 改用 Widget 算术（问盒会读到上一份内容）；夹后的值不在格边界 ⇒ 锚点跟着走 |
| **A158** | 宽表横向明明能滚，读屏答 `HorizontallyScrollable=false`、百分比恒 `-1`，拖不动 | 位置被当成**容器的属性**而只有主轴；A155 自己写下的失效条件被触发 | `scrollAxes(): list<Axis>`（结构性判据，非「当前是否溢出」）；载荷单值 → 位掩码 + 两轴各一组读数；C++ `scrollableOn()` 按位掩码与该轴 max 各答各的。真机：showcase 表格页 2 容器逐轴全绿，纵向写回仍驱动界面（`moved=35 becameVisible=18`） |
| **A159** | 「本机构建了」不等于「陌生人能构建」——配了 token 的机器跑绿的是 API asset id 路 | 匿名路径**不可证**：「这次没设 token」是环境状态，不是判据 | 取包侧**删掉整个 token 路径**（连 `--token=` / `--anonymous` 都不留），只走公开仓库匿名直链；发版写 token 拆到 `depsWriteToken()`。公开 CI 两岸 clean runner 全链绿，`tools/verify-fresh-clone.php` 一键复跑 |
| **A160** | 给一段文字换色要包一层 `ThemeScope` 改主题色（实验项目 37 处 `label()` helper） | 颜色有两条派生路：角色 → 色、角色 → 样式；同一件事两个来源，谁覆盖谁没有统一答案 | 颜色收进 `TextStyle.argb`（`-1` = 未指定）；`ReactiveText` 的 State 把覆盖口逐轴抄给内部 `Text`（两条派生路，不是一条） |
| **A161** | 应用无法改「按钮默认长什么样」，只能在每个调用点重写 `->background()->border()->radius()`（5 处逐字重复） | `Button::resolveBoxStyle()` 写死四份 `match` 的 `BoxStyle` | 变体 → 样式的**值**住 `ButtonTheme`（`ThemeExtension`，四个 `?BoxStyle`，`null` = 按全局主题推导），`Button` 只做分派；高度 / 内距不进表（那是 `Modifier` 的几何声明） |
| **A162** | 只读一个格子的值也要写 `Bind::make(fn (BuildContext $ctx) => ...)`，ctx 是纯噪声、值类型到渲染期才体现 | `Bind::make()` 的 builder 恒收 `BuildContext` | `Bind::of(Readable, $map)` 返回同一个 `Bind`，**值在前、ctx 在后**；读必须留 build 期（提到构造期则采集栈空、依赖登记不上 —— 变异咬红） |
| **A163** | 应用要测自己的控件树只能 import 内部 `Drift\Dev\*` 夹具；而 `src/` 会被 AOT 全量编进 exe，测试 API 不能放那里 | 测试面与框架面的物理边界没画 | 独立顶层 `testing/` + `Drift\Testing\` 前缀；`Harness::pump()` 真跑 `Frame::run()`（只 `settle()` 拿不到 `LayoutBuilder` 的树）；`Finder::text()` 认 `Text::content()` 与 **`Button::label()`**，并补叶子产盒的 `RenderText`（`LiveText`） |
| **A164** | 「试听」只有服务端 `downFileUrl`，点一次系统拒绝就把应用整关掉 | 该做的不是 `openPath`（零消费者）而是把 URL 交给系统处理器；平台拒绝被当成缺陷 `RECOVERABLE`，debug 下 `abort()` ⇒ `exit(3)` | `Launcher` 平台**薄桥**（Win32 `ShellExecuteW` / X11 `xdg-open`）+ `Environment::openUrl()` 门面收协议策略；系统拒绝报 `DIAGNOSTIC` 并返回 `false`；X11 **后台派发**不 `proc_close`（否则消息泵冻到浏览器关闭） |
| **A165** | `style(TextStyle::of(22)->withMaxLines(3))` 的行数被无条件盖成 0 —— 文档承诺、实现没兑现 | 四份平行字段表；其中 `maxLines = 0` / `ellipsize = false` 是**非空字段 + 隐含默认值**，是第二份基线而非覆盖 | `TextStyleSpec` 不可变声明（角色 + 基线 + 6 条**可空**覆盖轴）+ 12 个链式 setter；合并只在 `TextStyleResolution::resolvedStyle()` 一处；`ReactiveTextState` 的 12 段镜像塌成 `adoptStyleSpec()` 一行；`RichText` 并入同一对 trait |
| **A166** | `offset()` / `offset(null)` / `offset(Axis::Vertical)` 三种写法都是主轴，问错轴静默答 `0`，而 `0` 与「在顶部」同形 | 双轴能力买到了，但轴的指向只藏在可选参数里 | 成对出现：`offset()` / `offsetOn(Axis): ?float`、`maxOffsetOn()`、`scrollToOn()`、`animateToOn()`。**`null` = 没这根轴 ≠ 0**；覆写点迁到 `maxOffsetOn()`（否则两份答案） |
| **A167** | A160 说「换色只剩一条路」，但多行框的正文色压根不在样式里；四处各写 `argb === -1 ? 黑 : ...` | `RenderTextArea` 另收一个 `Color $textColor`，`TextAreaBox` 造的样式不带 `argb` | `TextAreaBox` 补 `withArgb()`、`RenderTextArea` 删构造参数、四处兜底收进 `Layout\TextPaint::color()`（唯一出口） |
| **A168** | 全盘 review 把 `Application` 的 40 个单句转发、`TableState` 的 2300 行列为「补丁式实现」 | 复核后判定是**形状对、只是长**：转发的手抄是 AOT 下唯一保类型的方法；`TableState` 剩下的交互/外观两要在**第二形态**才分得开 | **不拆**：`Application` 与 `TableState` 维持原状，等第二形态出现再立，不为「看起来重复」立项 |

### 1.3 本轮 12 条裁决（A169–A180）

| # | 触发点 | 根因 /取舍 | 关键落地 |
|---|---|---|---|
| **A169** | macOS 桥合进仓后，ABI 对账看不见 `.mm` 实现 | 收集器写死 `.cc`，Objective-C++ 后缀被漏掉；契约形同虚设 | `abi-check` 按扩展名族取实现（`.cc` + `.mm`），三平台编译门覆盖 |
| **A170** | deps 版本提升后，旧 tag 仍被当成可发布 | 「有没有构建通道」与「这个 tag 发不了」是两件事，一个 `published: bool` 回答不了 | 平台表记 `sinceTag`，锁住已发版本；deps-v3 三平台发布；bump commit 走 `paths-ignore` 避开旧锁假红 |
| **A171** | macOS 画面上不来 / 只画一半 | deps 包 `skia_enable_ganesh = false`，只有 CPU 光栅；为渲染另编 Metal 直贴会多一个构建维度 | 离屏 Skia + 整块 RGBA present（`MacosSkiaSurface`），按实例判后端、回退即红；ld64 无 `--start-group`，`.a` 列两遍 |
| **A172** | macOS 上 ⌘←/→ 不跳行首行尾，⌥ 组合被吞 | 桥把 AppKit 原始键位直送语义层，平台差异漏在半路 | 键位在平台层收口（A172–A176），平台差异只留在键位表 |
| **A173** | 菜单在 macOS 仍显示 `Ctrl+R` | `KeyChord::label()` 是调试写法，不按 OS 家族选显示 | `OsFamily` 决定显示 ⌘R 还是 Ctrl+R，语义不变 |
| **A174** | `⌥8`（™）、⌥ + 字母这类标准输入被吞 | 桥里 `if (ctrl || alt) return` 一刀切 | ⌥ 是输入修饰键、⌘←/→ 是行首/行尾；平台层换语义但不吞字符 |
| **A175** | `⌃A` 行首与 `⌘A` 全选分不开 | `⌃` 与命令位挤在同一个 `$ctrl` | `KeyChord` 加字面控制位 `$control`，Emacs 键走它 |
| **A176** | `⌘Backspace/Delete` 跨行删光 | 行级 intent 在边界返回 false 后降级到跨行 | 编辑收成「键位 → `TextIntent` → 动作」；行级 intent 被吞到底，行首/行尾后清 `goalX` |
| **A177** | 应用要逐处复述主题基线；截图又冒出多余边框 | 盒样式只有两态，没有「没设」与「明确无」之分，合并规则散在多处 | `BoxSpec` 三态声明 → `BoxStyle` 解析值，`BoxSpec::resolve()` 唯一合并点；`RenderBoxWidget::resolveBoxStyle()` final；自绘 chrome 由 `Element` 剥声明 |
| **A178** | 换子树主题要传整份 `ThemeData`；现造 `ThemeData::light()` 丢注册过的扩展 | 扩展读取形状不统一，派生没有从父主题出发 | `ThemeExtensionDefault` trait + `ThemeScope::derive()`，框架与应用写同一套；`withExtension()` 守卫 `key()` 等于类名 |
| **A179** | 接了通用 Radius 后 106 个无显式 radius 的 Card 从 2px 变 6px | Card 基线不区分「跨族共享」与「族内特征」 | 边框宽度走 `MetricToken::BorderWidth`，圆角 2.0 保留为族内默认值；变异双向咬红 |
| **A180** | 上一轮方案要建「机器可检能力矩阵」 | 能力语义已分家（判据 / ABI / 运行期能力位 / 现状叙述），压成一张表只多一个同步点，且无消费者 | 否决新表；改为修 `overview.md` 四条过期事实，`docs/README.md` 维护纪律指路 |

### 1.4 验证基线（`65712496` 同一棵树，本轮重跑）

| 门 | 命令 | 结果 |
|---|---|---|
| 全仓静态 | `php tools/lint.php` | **1708 文件 / 43 规则 / 0 error / 0 warn** |
| T1 日常 | `php bin/drift verify --fast` | **17/17 全过**（含 unit 全量） |
| Unit | `php tools/phpunit-run.php unit` | **1352 tests / 8455 assertions** |
| 运行期 | `php tools/phpunit-run.php feature` | **1547 tests / 10031 assertions，全绿** |
| 文档 | `php tools/doccheck.php` | 33 篇 / **208 条裁决 / 235 链接**，通过（含未提交的 A180） |
| music 应用 | 三态样式探针 + 整树帧探针 + `tests/contract.php` | 三态逐位等价、整树帧 `frame ok`、契约 **5/5**；AOT **474 文件 / 15.7 MB**，真机 `--close` 退出码 0 |
| 翻译层 | `php bin/drift codegen` | 上次读数 **663 文件 → 579 cc，0 skip**；本轮未重跑（macOS 桥与键位改动已由 CI 编译门覆盖） |
| T2 构建 | `php tools/drift-build.php hello` | 上次读数 `hello.exe` **433 文件 / 14.4 MB**，真机探针 **5/5**；本轮未重跑 |

> 分层口径：**T0** = 示例/文档（未碰 `src/`）；**T1** = 核心迭代（`--fast`）；**T2** = 提交前（`--fast` + 单应用 AOT + 文档对账）。
> 变异自证：A177/A179 双向（声明轴漏合并 / radius 接回通用 token 均咬红）；A157–A168 的上轮 5 向见 12-08 简报。
> 未闭合：任务 #148 三个前台依赖探针（`probe-press` / `probe-motion` / `probe-async`）退出码 2 是 LockApp 前台锁造成的 **SKIP**，不是通过。

---

## 2. 关键上下文（审查时最容易被误读的地方）

### 2.1 两个滚动接口仍不合并，但表达已经升级

`Scrollable`（收到 Δ 怎么办）与 `ScrollMetrics`（有绝对位置）**契约不同源**，合并会逼一个「只会动、不知道自己在哪」的容器造假偏移。A158 / A166 把后者从「单轴、可选参数」升级成「**每根轴各有一份读数**」：不带轴的 `offset()` 答 `scrollAxis()`，带轴的 `offsetOn(Axis)` 答 `?float`。上一版简报里「`Table` 的横向无处表达、UIA 次轴统一报不可滚」**已过时**。

### 2.2 绑定住在 State，不提到 Element

`Element::update()` 是「先落新描述 → `adoptWidget()` → `didUpdateWidget()`」；到 State 钩子时 `$this->widget` 已是新的，**没有旧 Widget 可问**。所以 `ScrollControllerHost` 比对的是「上次登记的那个句柄」（`$boundController`），不是旧描述。提到 Element 层要框架认识 `ScrollController` —— 把控件特性塞进框架核心。

### 2.3 trait 的字段归属：看 trait 服务谁

- **宿主行为 trait**（`ScrollControllerHost` / `SingleAxisScrollHost`）：只读写、不声明字段；宿主 State 显式声明 `$boundController` / `$lane`。理由是组合两个 trait 时不撞字段。
- **公开写面 trait**（`TextStyleSetters`）：字段**就住 trait**，`Text` / `ReactiveText` / `LiveText` / `RichText` 四个 Widget 经它拿到同一套 12 个 setter，避免四份拷贝；`Row` / `Column` 不组合它就不付费。

两条不矛盾：前者是 State 内部行为，后者是给多个 Widget 共用的写面。

### 2.4 `sync()` 没有「认主」守卫——因为变异咬不红

**想过、写了、撤回。** 报出去的值一律取自 `target`，串台根本不可能；按值去重会顺手吞掉「先绑的容器来报」。所有权只在 `detach()` 改，那里才需要认主。撤回后把「为什么不加」写进 `sync()` 注释。
> 方法论：**咬不红的判据要连判据带改动一起删**，不要留成装饰。

### 2.5 AOT / 层边界 / 诊断级别的红线

- `$this->可空字段?->m()` 是**静默读空**形状；`ScrollController` 四处已改成「先取局部变量再判空」。`instanceof` / `new` 漏 `use` 恒 false；同名变量跨类型复用会被钉死类型。
- **AOT 前必须 unset `CODEBUDDY_*` / `WORKBUDDY_*`**：宿主注入的环境块 33.5 KB > 32767，`CreateProcess` 截断 ⇒ `Unable to start curl module` + 退出码 `-2`，**不是代码问题**。
- **`§4.3` 硬边界**：`Widget` 不得依赖 `Theme`（唯一例外 `BuildContext.php`）。A165 的 `resolve(?spec, $roleStyle, $toneColor)` 因此返工：派生唯一处改成 `TextStyleResolution::resolvedStyle()`，`resolve()` 取消。A161 同理：分派留 `Button`、值住主题层。
- **系统拒绝 ≠ 缺陷**：`Errors::RECOVERABLE` 在 debug 下 `abort()` ⇒ `exit(3)`（A164 实测把应用关掉）；外部条件用 `DIAGNOSTIC` + 返回 `false`。

### 2.6 判据纪律（本轮新增一个假绿样本）

- **`check()` 是唯一观察出口**；`fwrite(STDERR)` + `assertTrue(true)` 不输出，框架报「一条断言都没跑」。
- **别用被覆盖的轴判被覆盖的东西**：A165 的「角色也转交」原先用 `title()->size(21)->tone()` 判，角色在主题里只落成字号与颜色、两样都被显式轴盖住 ⇒ 丢掉 role 也是绿的。改成一条不带 `size()` / `tone()` 的声明（18 vs 14）。
- **判据必须有牙**：纯展示表的 `focusedCell()` 当穿透判据是空转；要开探针并反向点一次证明它活着。变异双向（去正例变少、塞反例变多）。
- **形状归位**：源码形状归 lint（fast）、运行期行为归 smoke（feature）、真机像素归 probe。
- **协作约定**：提交信息不挂裁决号（标题与正文都不写 `A1xx`）；裁决号只留在 `docs/decisions/README.md` 与 CHANGELOG。

### 2.7 判据清单唯一事实源

`tests/Verify/VerifyPlan.php` 是清单的唯一事实源；静态门不写进 `verify.yml` 独立 step。判三态时用 0/1/2，**2 与 127 同类，不许当红**。

能力**不另建矩阵**（A180），按语义去各自的唯一事实源问：ABI 看 `.stub.php`，运行期能力看
`debug capabilities` 与能力位，平台 / 调试器现状看 `guides/platform-ports.md` /
`concepts/debugger-roadmap.md`。探针退出码 2 是 SKIP，不能由它反推「平台有能力」。

---

## 3. 下一轮后续（按优先级）

### 3.1 一条在途；四条老待办可捡

任务清单当前 **243 项（242 完成 / 1 在途）**。唯一在途是 **#148 补跑前台依赖真机探针**
（`probe-press` / `probe-motion` / `probe-async`；退出码 2 是 LockApp 前台锁 SKIP，五探针全绿才算 P1 真机闭环）。
日志里明确记下但未做的四条：

1. **`Harness::pump()` 的时间戳恒 16.0** —— 连续 `pump()` 不推进帧钟；要做动画 / 超时类测试会踩。
2. **`Harness` 不透传 `EnvironmentValues`** —— 公开契约测不到 i18n（`BuildContext::text()` 查表）。
3. **`ThemeData::$styles` 键不含 family 的失效条件补注释** —— 字体族变化时的缓存口径没写下来。
4. **`EdgeInsets::symmetric/only` 改命名参数** —— 现为裸 float 位置参数，框架 + examples + 应用共 23 处；
   左右 / 上下顺序踩过一次真实溢出。Flutter / Compose 都有现成方案，属「成熟约定没跟上」（见音乐体验复评 P0）。

本轮另有 3 份文档改动未提交：A180 裁决、`docs/README.md` 能力分家指路、`overview.md` 过期事实修正。

### 3.2 【已封闭】构建可达与 1.0 门槛之一

公开 CI 两岸 clean runner 跑通「匿名 clone → 取包 → composer → doctor → 全量 AOT → 真机 probe」（A159，run `47765307296` / `47765307387` / `47765307269`）。本机代理仍挡 git CONNECT 与 release 资产，属环境故障，不构成产品缺陷。

### 3.3 【不做】有失效条件才重开

- `ReactiveText` / `LiveText` 合并、`TableState` 按形态拆分：**等第二形态**，别为「看起来重复」立项（A168）。
- 把本项目当生产依赖前的「稳定承诺」（未过 1.0 门槛）；为对齐某框架而把 API 改得像它；提前加空壳 provider（`ITextProvider` / `WM_POINTER`）——零消费者的口子不预留。
- 不为 A165 的「每次改样式要填一堆参数」做类型体操：12 个 setter 已经是唯一公开写面。
- **不建第二张能力矩阵**（A180）：判据 / ABI / 能力位 / 现状叙述各有唯一事实源，再加一张表没人守。
- **不做 PHP/AOT 进程内二进制热补丁**：`drift-dev.php` 已是跨进程优雅重启 + `RestorationStore` 恢复，重复建设必返工。

---

## 4. 公开面与兼容

| 新增 / 变更 | 类型 | 说明 |
|---|---|---|
| `Drift\Testing\` 顶层包（`Harness` / `Finder` / `RecordingSurface`） | `@experimental` 公开 | 不绑断言库；不依赖 `Drift\Dev\*`。输入注入等第二个真实消费者再加 |
| `Bind::of(Readable, \Closure)` | 公开 | 返回同一个 `Bind`；`$map` 收 `(值, BuildContext)`，值在前 |
| `ButtonTheme`（`ThemeExtension`，四个 `?BoxStyle`） | 公开 | `null` = 按全局主题推导；主题表**整份替换**，不做字段级合并 |
| `TextStyleSpec` + 12 个 setter | `@internal` 声明 / 公开写面 | 声明不可变；每轴可表达「没设」；`resolve()` 已取消，派生唯一处 `resolvedStyle()` |
| `ScrollMetrics` 四对方法（`offsetOn` / `maxOffsetOn` / `scrollToOn` / `animateToOn`） | `@api`（Breaking，A166） | `?float` 的 `null` = 没这根轴；`0` 是在顶部，两者不可混 |
| `SemanticsNode::$scrollAxes` 位掩码 + 两轴读数 | `@api`（载荷 Breaking，A158） | 自定义平台解析旧单值键的要跟 |
| `Environment::canOpenUrl()/openUrl()`、`Platform::launcher()` | 公开（A164） | 只收 http(s)；不做 `openPath`（零消费者）；系统拒绝返回 `false` + DIAGNOSTIC |
| `Table::controller()` / `TextArea::controller()` | 公开（`@api`） | 与 `ScrollView::controller()` 同型；A166 后读数按轴显式 |
| `RecordingSurface` 兼容壳 | 已退场 | `Drift\Dev\Smoke\Frame\RecordingSurface` 已删，12 处引用改 `Drift\Testing\RecordingSurface` |
| `fetch-deps.php` 的 `--token=` / `--anonymous` | 已删（Breaking，A159） | 只走匿名直链；写 token 拆到 `depsWriteToken()` |
| 删掉 7 个未标注访问器 ×3 类 + `ReactiveText::roleInt()` 等 | 未标注 ⇒ 不算破坏性 | 判据改用 `textStyleSpec()`；公开面以 `lint --api` 清单为准 |
| `BoxSpec`（三态声明）+ `BoxStyle`（解析值） | `@internal` 声明层（A177） | `withBoxStyleIfBlank()` / `withoutBoxVisual()` / `fillColor()` / `gradient()` 已删；自绘 chrome 改 `withoutBoxSpec()` 剥声明 |
| `RenderBoxWidget::resolveBoxStyle()` | `final` 唯一合并点（A177） | 控件只覆写 `themeBoxStyle()`；应用里"本来无边框"的 Card 必须显式 `border(transparent, 0)` |
| `ThemeExtensionDefault` + `ThemeScope::derive()` | 公开（A178） | 扩展 `key()` 必须等于类名；子树换肤走派生，别现造 `ThemeData::light()` |
| `Card` 基线边框宽度走 `MetricToken::BorderWidth` | 行为变化（A179） | 圆角 2.0 不接通用 `Radius`，接了会把 Card 与 Button 绑到一个旋钮 |

`@internal` 成员改签名不算破坏性；preview 阶段破坏性变更只要求「登记进 CHANGELOG 的 Breaking 小节 + 一句迁移提示」，本轮 4 笔 `feat!` 已照办。

---

## 5. 如何复核

```bash
php tools/lint.php                      # 静态：43 条规则
php bin/drift verify --fast             # T1：17 项判据
php tools/phpunit-run.php feature       # 运行期：1547 条（约 2.5 分钟，给足超时）
php tools/doccheck.php                  # 文档：链接 / 结构 / 208 条裁决
php bin/drift codegen                   # 翻译层：663 文件，0 skip（AOT 前先 unset CODEBUDDY_*/WORKBUDDY_*）
php tools/drift-build.php hello         # T2：单应用 AOT + 真机 probe（不要一次建两个应用）
```

聚焦本轮判据：

```bash
php vendor/bin/phpunit -c phpunit.xml --testsuite=feature \
  --filter='ScrollHandleTest|ScrollControllerTest|SemanticsScrollTest|TextStyleSpecTest|TextColorTest|Win32LauncherTest|EnvironmentTest'
```

裁决原文与失效条件见 `docs/decisions/README.md` 的 A153–A180 行（本轮新增 A169–A180）；
能力边界见 `docs/start/overview.md`，平台与调试器现状见 `docs/guides/platform-ports.md` /
`docs/concepts/debugger-roadmap.md`；兼容承诺与 1.0 门槛见 `ROADMAP.md`；
破坏性变更逐条见 `CHANGELOG.md` 的 Unreleased 小节。
