# 路线图与兼容承诺

> 这份文件是**对使用者的预期管理**：什么可以依赖、什么随时会变、1.0 的门槛是什么。
> 现状能力边界见[框架概览](docs/start/overview.md)；现行裁决与失效条件见[裁决索引](docs/decisions/README.md)。

## 当前阶段：技术预览

项目尚未发布 1.0，`0.x` 均为技术预览（版本形如 `v0.1.0`，早期带 `-preview.N` 后缀），`1.0.0` 才是首个正式版。这一阶段的目标是把架构验证到能写真实业务应用（见 `examples/watermark`），而不是冻结 API。

**由此得出的兼容承诺**（只有这些，不多不少）：

| 你可以依赖 | 你不该依赖 |
|---|---|
| 三棵树 + 单向数据流的整体架构 | 具体控件的方法签名（可能变） |
| `php bin/drift verify` 作为验证入口 | 判据的项数与顺序（以 `--list` 为准） |
| `composer.json` 的 psr-4 命名空间 | 内部实现细节（未标 `@api` 的一切） |
| 版本号 - tag - CHANGELOG 三者一致 | 未打 tag 的版本构成对外承诺 |

未打 tag 时，任何版本号都只是"下一个 tag 的内容"，不是已发布承诺。只有 `@api` 标注的成员算公开面，删改按破坏性变更处理。

## 破坏性变更怎么对待

preview 阶段允许破坏性变更，但要守两条：

1. **登记**：写进 CHANGELOG 对应版本的 Breaking 小节；发版前完成，不做事后追认。
2. **迁移提示**：给出旧写法到新写法的路径，哪怕只有一句。

内部实现（`src/` 里未标 `@api` 的、`@internal` 的）改签名不算破坏性变更——它们本来就不是承诺。判断一处算哪类，用 `php tools/lint.php --api` 生成的清单，不用关键字数。

## 1.0 的门槛

技术预览转 1.0 需要同时满足，缺一不可：

- **平台**：至少一个非 Windows 平台端口通过 T2 真机验证（X11 端口已在公开 CI 通过端到端门：真窗口出现、关闭事件链、消息泵收工、干净退出；环境为 Xvfb + fluxbox，见[平台端口](docs/guides/platform-ports.md)）。
- **构建可达**：陌生人 clone 后能用公开渠道独立编出 hello，不依赖 token 或预先存在的本机二进制，见[环境搭建](docs/contributing/setup.md)（已由公开 CI 匿名门在 clean runner 上验证，见下方方向 1）。
- **公开面冻结**：`@api` 清单稳定一个完整版本周期，破坏性变更走 major 递增。
- **发布形态**：有可下载的 Release 产物与可复现的依赖包（Skia 来源 pin 到具体 commit）。
- **验证闭环**：公开 CI 覆盖核心能力，包括至少一条 AOT 编译 smoke；dev 绿不等于 AOT 绿的缺口在公开渠道被补上。

门槛是**充分条件清单**，不是时间表——我们不承诺"某月某日发 1.0"，只承诺"满足这些才发"。

## 方向（按优先级，非时间表）

下列是投入方向，不是承诺交付日期。每项开工前都要先过裁决索引，成熟 GUI 框架的做法只作借鉴，不照搬。

1. **分发与可复现构建**：让 clone 到 hello 的路径对所有人都通；依赖包公开可校验、来源可追溯。tpc 最低版本判据已在 doctor 落地（git 祖先判定，非版本号比对）。
   - **deps-v3 已三平台发布**：Windows / Linux / macOS 各一资产（win-x64 / linux-x64 / macos-arm64），共享 schema=2 单锁；三平台从同一 `SKIA_REVISION` 真编并回验，macOS 的 `args.gn` 钉住 `arm64` + `mac`，`DEPS_VERSION` 与 Release tag 均为 `deps-v3`。AOT / dev 壳分发包自带运行时、扩展依赖与可选字体，PHP 8.4/8.5 双矩阵产物已在公开 CI 验证。
   - **构建可达门槛已封闭（A159）**：公开 CI 的 `Windows x64` 与 `Linux x64` 在 clean runner 上跑完整条链 —— `php tools/fetch-deps.php` 明确输出 `取源 : 匿名直链（公开仓库，无 token 路径）` → `校验 : SHA256 一致（deps.lock.json）` → 解压 599 entry → composer → doctor → 全量 AOT → 真机 probe；三条 workflow（`Verify` / `Windows x64` / `Linux x64`）均 `completed/success`（commit `aac05ab7`，run 47765307296 / 47765307387 / 47765307269）。取包侧没有任何 token 路径（`--token=` / `--anonymous` 都不留；发 release 的写 token 拆到 `depsWriteToken()`），两个构建门不带 token、不带开关，所以这条绿证明的是陌生人路径，不是本机特例。`php tools/verify-fresh-clone.php` 仍可一键复跑（隔离 HOME / token、拒绝预置 vendor/cpp、失败分类网络 vs 产品）；本机代理仍挡 git CONNECT 与 release 资产，但环境故障不构成产品缺陷，也不再阻塞门槛。
   - **依赖发布的验证红窗已封闭**：`verify.yml` 与 `windows-build.yml` 的 push / pull_request 都 `paths-ignore: [DEPS_VERSION]`；bump commit 不跑 `version` / `genversion`，锁与派生副本由 `deps.yml` 的 `version --check` 守，发布成功后 Windows `workflow_run` 补真机门。`version --check` 另核 README 当前 DEPS_VERSION 行，避免哈希块更新而人读表停在旧 tag。
2. **开发者体验收口**：减少可组合 Future + 命令式状态机样板；异步资源控件保持一个 `asset()` 入口；新机制先算"每应用省几行、几处写者"。
3. **平台收口**：第二平台 Linux x64（X11）已过公开 CI 的 T2 端到端门；当前收窄能力差——Wayland / AT-SPI / 完整 IME 组合输入 / per-monitor DPI（X11 为每屏一值）未接；X11 系统色无统一 API（HC 用框架兜底配色）、材质空实现。已接 XSettings/环境外观跟随 + `ThemeChangedEvent`、zenity/yad 对话框、yad 托盘、XIM 插入符定位、xclip UTF-8 纯文本 `TARGETS` 探测，以及高 DPI（`X11Dpr` 全仓唯一换算入口）、标准 cursor font 光标、Motif hints 无边框 + EWMH 拖拽、主题变化推事件。第三平台等真实交付目标，不提前抽象。macOS 键位层已预判但**不实施**：`KeyChord` 缺 Meta 位、按词移动在 macOS 是 ⌥ 而非 ⌘、`Home` / `End` 无物理键 ⇒ 接通道时按"**动作 → 本平台键位**"重做（Qt `StandardKey` / Cocoa `NSResponder` selector 的形状），不做修饰键替换；同时 `AcceleratorTable::keyOf()` 的格式串要加一位，漏改会让 Meta 与 Ctrl 撞同一个键、静默解析到错误命令。

   **2026-12-08 更新（第三平台落地，裁决 P7）**：交付目标出现了 —— macOS arm64（AppKit）M1 已接窗口 / 事件 / 贴帧 / DPI / 主题 / 剪贴板 / 外部打开 / 错误框 / IO 池 / 图片解码，但**未在真机验证**，证据只有 `macos-build.yml` 的编译门（探针 + hello 全量 AOT 可达性）与探针门。上面那段键位预判已在 **2026-12-09 收口第一层（A172）**：不加 `$meta`（沿用既有裁决），`$ctrl` 就是命令位，macOS 上只认 ⌘；桥把 `⌃` 从键盘 `ctrl` 里摘出去（`⌃A` 不再误触发全选），方向键名从 `Arrow*` 统一成 `Left/Right/Up/Down`（X11 同病同修）；`⌘↑/↓` 落成 `Ctrl+Home/End`；`⌥←/→` 与应用的 `Alt+Left` 同名，不在平台层改写，交给 `TextKeymap` 认 `Alt+←/→`；`⌃` 整条丢弃（避免 `⌃A` 变成裸 `A`），键名优先当前布局字符（AZERTY / Dvorak）。`⌘←/→` 已落成 `Home/End`、`⌥` 特殊字符已放行（A174）；`⌃` 的 Emacs 键已接（A175，`$control` 独立位，`⌃Y` 要 kill ring 未做）；文本编辑已收成 `TextIntent`（A176，`⌘Backspace/Delete` 行级语义修正）。**2026-12-09 更新：渲染侧已接 Skia（A171）** —— `macos-deps.yml` 原生编出的 arm64 包随 `deps-v3` 发布，消费侧四件配套已落地：`MacosSkiaSurface`（照 `X11SkiaSurface`，每帧新建 + 显式 `dispose()`）、`MacosSurfaceProvider` 的 `function_exists('drift_skia_canvas_create')` 运行期探测、两个工程文件加 `.a` 链接项（ld64 无 `--start-group`，故整组列两遍；`-all_load` 会撞 freetype 重复符号）、`macos-build.yml` 与两个 `app-gate.sh` / `build.sh` 装配 `cpp/skia-macos`。探针新增 `[BACKEND] skia` 判据，回退软光栅即红。`dialog()` / `tray()` / 完整 IME / `NSAccessibility` 仍是 `null` 或 no-op。
4. **工具链**：调试出口以 `php bin/drift debug --help` 为清单（不在此写死数量，A78 的纪律），常驻宿主 / 控制面 / Web 视图 / 重开与命令手册都接进同一份声明，判据进日常验证；采集预算、绘制归因、规则注册表、基线回归与证据搜索已收口；协议升到 2，事件与响应同管并用 SSE 唤醒 Web 视图（A80），不设订阅动词的前提是 `MIN_VERSION = VERSION = 2`，出现仓库外消费者就要重开订阅设计。余项按[调试器成熟度路线](docs/concepts/debugger-roadmap.md)推进（live attach / 常驻黑匣子 / 内存·异步·无障碍）。`create` 脚手架仍不做：没有真实用例的机制不上。真机检查器三层叠加（`bounds` / `box-model` / `hud`）、持续拾取与 `↑/↓` 换层、Web 盒模型四层已落地（A81）；选中盒尺寸与盒模型数值在几何稳定帧上屏（A91），源码上下文可从节点卡按需展开（A92），属性面板按 owner 分组并与终端同源（A93）。请求 / 响应拦截已挂异步门面（A94，`AsyncHttp` 洋葱模型，短路自报 `mock`），网络面板补请求列表与响应头整值脱敏（A95），调试入口收敛到 `drift dev --web` 与分组帮助（A96）；对照 Chrome / Flutter / Android 的 26 项能力加权评分按 11-28 口径重算约 **7.5–7.6**（初评 7.2，成熟基线 8.75）：证据链持平，源码落点与只读属性面板已补；**评分只是能力对照，不是合并条件** —— 公开 CI 的 AOT 门（`Build + probe`，windows-2022）已随 PR 跑通，属性实时回写与真机 hover 跟随按架构冲突不做。逐项分见[对照评审](_legacy-docs/REVIEW-DevTools对照成熟检查器-2026-11-28.md)，余项按[调试器成熟度路线](docs/concepts/debugger-roadmap.md)的 P10 收敛。工具链本轮收口两件：判据按**形状**归位（A136：源码形状归 lint、运行期行为归 smoke、真机像素归 probe，不按里程碑装独立 runner），观测面按**入口形状**分工（A137：live 应用归 DevTools、离屏闸门归 `Golden\PageTree`；失败归因的树必须来自产出那批像素的同一次挂载，`Inspect/Snapshot` 退役）；`smoke.php` 的「已迁出」标记压成文件头一张落点表并清 70 条死 import（A138：523 个顶层变量里 30 个跨区，按域拆文件只会把隐式全局变成隐藏全局，继续按域迁 PHPUnit）。验收口径统一到 `php bin/drift verify --full`，17 项全过（含 feature / pages / smoke / reopen）。

5. **核心控件能力**：`Table` 族已按目录重组（`src/Widget/Table/`），`TableState` 按状态读写面拆出选区 / 编辑两个 trait；剪贴板 `Ctrl+C` / `Ctrl+V` / `Ctrl+X` 在非编辑态形成闭环（A100–A103，控件只算、应用写库）。渐变描边与 `borderGradient()` 已落地（A112），`Wrap::alignment(Stretch)` 已落地（A113，拉伸是分行**之后**的行内第二遍，不参与分行），隐式动画已落地（A114：机制住盒里，`Modifier::lerp()` + `RenderAnimatedProxy`，`AnimatedBox` 一个控件覆盖全部修饰），合成维也已从绘制维里分出来（A115：`DIFF_COMPOSE` 位掩码，改透明度不再白丢本盒的命令流；A114 的失效条件随之重开，结论是不合并 `AnimatedOpacity`）。`runAlignment(Stretch)` 也已落地（A116：余量按行均分，与行内拉伸是两条独立动作，共享"最终行高"这一个中间值）；min-content 内禀复核后不做（单一 max-content 口径，仓里没有最小宽消费者）。`AnimatedBox` 已进 `MotionPage`（悬停驱动：内距 / 圆角 / 底色 / 投影 / 上浮共用一条 `t`，几何 / 绘制 / 合成三维各走各的下游）—— 动的是**整页基线 `golden/page/MotionPage`**，不是 `ir` 快照（那份夹具是 `CustomPaint` 固定树）。下一轮候选：Table review 四项已收口 —— ④ 双轴虚拟化复核后只补了**高度**对账（宽早就有，高没有；两侧"拿不到上界"的口径必须一致，否则 0 高约束会每帧报漂移、节点表一路涨而画面不变），⑤ 列宽的"已用宽"改按**夹后**算（被 `max` 夹窄的列此前让 flex 列提前收窄、右侧留一条无人认领的空白），⑥ 键盘路由分层复核通过、订正一处注释（方向键是**归一成无修饰**再比，不是"只摘 Shift"），⑦ 订阅复核通过不做改动（滚动条淡出就地推盒不重建、选区走 `Readable` 读点）。`drift-build` 已把编译参数收口到 yml（不再命令行覆盖 `-m` / `-O` / `-j`），本机 `users --full` AOT 与真机看图可跑。`src/State` 复核收口（A117–A119）：`Machine` 不再有命令通道（`Effects` 删除，`dispatch()` 返回新状态）、退订只剩 `Subscription::cancel()`（删按属主反查，那是 `spl_object_id` 复用误退的来源）、build 的三件副作用收进 `State::runBuild()`。三项都是**删机制**，被否决的是 `AsyncCommand` 去值化（会把"列表不闪空"从框架保证降成每个应用自己写）与 `Readable` 三分（今天只有两个分支，属预防性抽象）。输入层已复核（只读）：抽象主体不动，排了 6 项 —— **P0** 是浮层命中三条路（指针 / 滚轮 / 文件）不一致（只有指针判"不参与命中"，tooltip 会吞滚轮与拖放）与 `elementAt` 每次 move 全树重建映射（实测 0.48ms / 2000 元素）—— 两条均已收口：三条路都先过 `OverlayHost::hitAt()`，`elementAt()` 的 `盒 → Element` 映射按 `(内容版本, 根)` 缓存（稳态帧必中）；**P1** 是 `TextKeymap` 缺 `Ctrl+Home/End`（已补：单行 / 多行 / 扩选四条，多行框不再把 `Ctrl+Home` 当行首）。UIA 索引一项复核后**改了判断**：原判"结构变未推时会打错节点"的窗口不可达 —— `push()` 与 C++ `uiaNodes` 是同一次 sink 调用，两侧永远同一代；真正的错位来自平台手里的 adapter 比快照活得久（读屏缓存元素，跨很多次推送再 `Invoke`），而下标不带代次 ⇒ PHP 侧判不出来，记签名 / 按 key 重解析都是死代码。根治要让节点带**稳定 id** 走线（而不是位置），跨 PHP + C++ + 载荷格式，已单开一轮做完：`Pipeline::nextSemanticsId()` 单调发号（只涨不回，杜绝 ABA）、`Element::$semanticsId` 跨推送不变、`SemanticsTree::findById()` 取代按下标取（0 / 找不到 ⇒ 拒绝，不猜近的）、C++ 各 adapter 构造时捕获 `m_id` 并投 `m_id`。载荷字段直接改名 `idx` → `id`、不留回落（dev 壳指纹含 C++，改了必重编；X11 无 AT-SPI）。`target()` 仍要建一次树才能拿到几何与 `expandState`，要砍掉得先把"id → Element"单独缓存 —— 动作只有几十次/分钟，单列不做。输入层这一轮同时收掉三项：翻页键策略搬出 `FocusManager`（`KeyboardScroll`，无状态、能单独喂）、读焦点单独成 `FocusReadHost`（滚动片不再握着剪贴板）、以及顺着"浮层挡住指针"那根轴查出来的键盘同款洞 —— 轻弹层拦着层外指针却让 `Shift+Tab` 能退到那些点不到的控件上，改成"焦点走出单元（弹层树 ∪ 锚点子树）就收起它"（A122）。滚轮与焦点显现随后收成**滚动链**（A153）：原来"只滚最近的 `Scrollable`"，内层装得下（`maxScroll == 0`）或已到头时收下增量却什么都不做 —— 表单页里的短列表、滚到底的表格，轮子转它不动、页面也不动。现在沿父链找第一个**真能滚**的，判据是 `ScrollBarHost::canScrollBy()` 的三态（`null` = 盒没排过，当"能"，不许猜）；`revealFocused()` 也从硬编码 `RenderScrollView` 改成逐层 `ensureVisible()`，`Table` / `TextArea` 在页面里时不再直接早退。滚动条随后收成**整条可交互**（A154）：只接管 thumb 时轨道是个洞 —— 点表格右缘会选中格子、点按钮右缘会激活按钮，且没有翻页；现在轨道几何与 thumb 同源（`ScrollBarGeometry::trackRect()`）、一屏步长问盒（`ScrollBarHost::pageStep()`，表格扣表头、多行框扣内边距），命中沿整条父链**从外到内**问（内层装得下、没有条时不再挡住外层那根）。「有绝对位置」随后补齐到四个容器（A155）：`ScrollMetrics` 原先只有 `ScrollView` / `LazyList` 实现，读屏 `IScrollProvider`、`ScrollController`、翻页键兜底三条路对 `Table` / `TextArea` 静默缺席（读屏拖不动表格、日志表格没法 `jumpToBottom()`）；现在两个 State 都兑现，并补上同形的 `controller()`。换句柄随后跟着声明走（A156）：绑定原先只有挂载与卸载两个时刻，`didUpdateWidget` 那一处缺失 ⇒ 重建时换新句柄**静默失效**（新句柄读到恒 0、命令石沉大海，旧句柄还挂在活容器上）；现在四个容器在三个时刻各对齐一次（`ScrollControllerHost`，幂等换绑：先解旧的再挂新的）。

## 明确不做（除非有失效条件触发）

- 把本项目当生产依赖前的"稳定承诺"：见上面 1.0 门槛，没过就不承诺。
- 为对齐某个框架而把 API 改得像它：借鉴排坑，不为形似。
- 提前加空壳 provider（`ITextProvider` / `WM_POINTER` 等）：零消费者的口子不预留，等真实需求。

## 失效条件

本文件的承诺随以下事件重评：

- 打了 `v1.0.0` tag ⇒ 整份兼容政策改写为稳定版口径；
- Linux X11 不再通过 T2 真机门（或出现可复现回归）⇒ 1.0 门槛第一条重新按未满足处理；第三平台进入 T2 不改变本清单其余项。
- 公开渠道的依赖包被撤回或长期不可取 ⇒ "构建可达"重新评估，1.0 门槛按未满足处理。
