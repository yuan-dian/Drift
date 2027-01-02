# Changelog

本文件记录 Drift 的发布变更。**0.x 均为技术预览**，API 不保证向后兼容；`1.0.0` 起
才是正式版并适用稳定版兼容承诺（见 [ROADMAP](ROADMAP.md)）。

## 版本号规范

**唯一真相源是根目录 [`VERSION`](VERSION) 与 [`DEPS_VERSION`](DEPS_VERSION)**，格式与
升级流程见[依赖与发布](docs/guides/dependencies-and-release.md#版本锚点文件与生成物)，派生副本由 `tools/gen-version.php` 生成、
`tools/version.php --check` 判据。本节只记约定，不另存一份版本值。

- 格式：`v<major>.<minor>.<patch>`，可带 `-preview.<N>` 后缀（`VERSION` 里不带 `v` 前缀）。
  `0.x` 是预览（带不带后缀都是），`preview.N` 只是历史预览序号；`1.0.0` 为首个正式版。
- **发布方式**：`git tag v<VERSION 内容>` 并推送即发布。
- **未打 tag = 未发布**：本文件里尚未打 tag 的版本只表示"下一个 tag 的内容"；
  `git tag -l` 为空时，任何版本号都不构成对外承诺。
- **破坏性变更**：预览阶段允许；变更记入对应版本的「Breaking」小节，并在发版前于
  在本文件对应版本的 Breaking 小节登记。
- 发版前验收：`drift-build --full` 绿 + `probe-window` 5/5（T2 全过）。

## Unreleased

- **简单 LTR 文本单 run 整形快路（A323）**：`DeterministicShaper::shapeSimpleLtr()` 对纯 ASCII 可打印 / 汉字 / 中文标点（排除组合音调符 U+302A–302F）、不混排、LTR 且段落 bidi 全 0 级、首面全覆盖的输入跳过字素分组 / bidi / 脚本分段 / 逐簇选面，与通用路径等价（传入非零 bidi 级别的富文本 span 仍走通用路径）；同机解释器 A/B `fresh` 48.78 → 34.75 µs/cell（−29%）、`shape alone` 35.55 → 25.45 µs/cell（−28%）；`TextShapingTest` 增等价、回退与段落 bidi 级别判据。
- **背景模糊局部化（A324）**：`DisplayList::backdropRects()` 收集根坐标系模糊矩形（含 `3σ+1` 采样光晕、折算嵌套流与内置图层；不含模糊的合成位移 / 裁剪层跳过，仅无法静态展开的自定义层返回 `null` 退整帧）；`Frame::expandDamageForBackdrops()` 仅在损伤碰到模糊矩形时闭包并入该矩形。Scenes `backdrop` p50 8.43 → 3.70ms、p95 12.74 → 6.48ms、原因 `backdrop-blur` 120 → `local` 120；`DisplayListBoundsTest` / `DamageFrameTest` 增光晕、变换、无关层跳过、图层展开与逐字节像素等价判据。
- **修复后基准复采（A318 补记）**：`A319–A322` 落地后的同一台机结果（`build/bench-scenes.txt` / `bench-m4.txt` / `bench-first.txt` / `table-frame.txt` / `bench-out.txt`）：4K 满屏 p50 13.69 / p95 15.47ms（present 44.2%，边界不变）；长列表（含滚动输入）p50 2.63 / p95 11.29 / mean 3.64ms、`layout-full` 65→11；模态 blur p50 8.43 / p95 12.74ms；双窗 p50 6.07 / p95 7.82ms；M4 6.95ms（`op:shadow` 2.57ms，surface 链 22.9%）；FirstFrame 度量初始化 3.7ms + attach 50.9–51.4ms；TableFrame +10px 2.9–3.4ms（含 `scrollBy`）、大跨窗 16.7–26.9ms（PHP `settle` + `layout` 仍占 63–75% ⇒ 不触发 GPU 判据）；M3 滚动帧 6.14 → 0.25ms。结论不变：A287 ① 不成立，1.0 CPU 档边界仍是 4K 每帧整屏重绘。
- **撤掉 Skia 阴影遮罩缓存，恢复直画（A319，撤回 A219）**：同一 AOT 二进制实测 9 次 1028×124 blur 3.54 的卡片阴影——缓存命中（2700/2709）时 `op:shadow` 8.3–8.5ms/帧、端到端 13.6–14.0ms，直画 `drawPath` + `SkMaskFilter::MakeBlur` 只 2.7ms/帧、端到端 6.87–6.95ms；布局坐标多为小数无法退化 nearest，缓存只多一层 premul RGBA 双线性采样。删 `ShadowMaskKey` / `ShadowMask` / `g_shadowMasks` / `DRIFT_NO_SHADOW_CACHE` 开关，stub 与 M4 注释同步。
- **滚动损伤按视口矩形一次登记 + 量具纳入 `scrollBy`（A320）**：`RenderBox::setOffset($x,$y,bool $trackDamage=true)`，滚动容器（`RenderScrollView` / `RenderTable`）偏移真变时调 `setOffset(..., false)` 并 `noteDamageRect(windowRectOf(容器))` 一次，不再每步对子树逐盒扫两次外接框（探针 Table `scrollBy(40)` 3.85 → 0.02ms、LazyColumn `scrollBy(24)` 3.38 → 0.015ms）；`subtreeWindowRect()` 在 `clipsContent()` 节点止步、`old===null` 时直接整帧不扫新位置，`noteDamageRect()` 改 protected；`TableFrame` / `Scenes` 把 `scrollBy()` / `advance()` 纳入计时区间（M3 同口径），`TableFrame` +10px 2.9–3.4ms（含滚动）、Scenes scroll p50 2.63 / p95 11.29ms。
- **LazyList 默认 overscan 200px（A321）**：与 `Table::cacheExtentPx` 默认值对齐，缓冲带内滚动只改偏移不重建窗口；Scenes scroll `layout-full` 65→11/120、p50 5.70→2.63ms（含滚动输入），M3 滚动帧 6.14→0.25ms；`overscan(0)` 保留「窗口恰好覆盖视口」最小节点模式；`LazyListTest` 默认缓冲带/显式 0 双断言，钉整窗几何的夹具显式 `overscan(0)`，`TreeViewTest` 适配。
- **系统字体面惰性加载（A322）**：新增 `@internal` `Drift\Text\LazyFontCollection`（`src/Text/LazyFontCollection.php`）：`AppScope::metrics()` 启动只注册 `fontFiles()` 包内/回退面与内置位图面，首个**命名家族**未命中或 `faceFor()` 当前链缺字（emoji 等）时才 `FontLocator::faceFiles()` 枚举全部系统面并切换内层集合（只一次）；`LazyFontCollectionTest` 钉四条。`FirstFrame` 把首次 `metrics()` 初始化单列（3.7ms）并修正「未归属=建树」误归因：attach 375–555ms → 50.9–51.4ms（冷启动合计约 54.6–55.1ms）。
- **四场景帧时实测与 GPU 触发判据回执（A318）**：新增 `dev/bench/src/Scenes.php`（文件开关 `build/scenes.on`；四场景：4K 满屏动画 / 长列表滚动 / 模态 BackdropFilter / 多窗同动；每帧记 p50 / p95 / max / mean、`beginFrame` / `paint` / `present` / `layout` / `settle` 分段、present 占比与整帧退化原因分布）与驱动 `tools/bench-scenes.py`（按进程量 CPU / RSS，同 `bench-coldstart` 口径；汇总 `build/bench-scenes.txt` 并回填各场景 JSON）。`build/base.yml` 的 `job` 按当前 4 核 8 逻辑核机器改为 8（bench 工程自身 `job: 4` 防 MSVC C1060）。实测：A287 ① 不成立，GPU 主路径继续延后；1.0 CPU 档边界写成「4K 每帧整屏重绘」（p50 13.03 / p95 15.53ms，首轮 p95 16.82ms 贴边，present 44.0%），长列表 / 模态模糊 / 双窗 p95 7.2–8.9ms。同构建重采 M3 / M4 / FirstFrame / TableFrame 旧帧账数字（`build/bench-out.txt` / `bench-m4.txt` / `bench-first.txt` / `table-frame.txt`，`beginFrame` / `present` 不再恒 0）：M4 表面链仅 16.6%（paint 83.6%，阴影占 67%）；TableFrame 大跨窗超 16.7ms 但瓶颈在 PHP settle + layout（63–69%），非光栅 / 合成，GPU 路径仍不触发。
- **macOS Skia 直贴局部化（A317）**：桥内每窗持久像素缓冲 + `CFDataCreateWithBytesNoCopy` 建 CGImage（不复制），整帧 / 局部共用同一张图；局部帧只拷损伤行并 `setNeedsDisplayInRect:`（首次 / 尺寸变化 / 图缺失自动退整帧，越界夹取、夹空 no-op）。新增 `drift_macos_present_skia_rect()`（stub / `tools/fakes/macos.php` 同步，`abi-check` 通过），`MacosPresenter` 覆写 `presentNativeRect`；`DriftView -dealloc` 先释图再丢缓冲，软光栅路径替换图时清掉该窗 Skia 缓冲；`macosFakeReset` 补清 `PRESENT_SKIA` / `PRESENT_SKIA_RECT`。**macOS 真机未验**，本机仅 PHP 路由单测 + CI 编译门。
- **整帧退化原因可观测（A316）**：`Frame::run()` 去掉布尔 `$full`，改为一条退化链产出原因（`Pipeline::FULL_*`：`first` / `layout-full` / `no-damage-support` / `damage-empty` / `damage-full` / `backdrop-blur`），`Pipeline::notePaintRegion()` 同写 `lastPaintFullReason()`（局部帧清为 `null`）；`PerfHud` 整屏损伤行显示「损伤：整屏（原因）」（未知 code 原样显示），`inspect` 回执与 `debug-inspect --json` 增 `perf.fullReason`；`debug-web` 文档同步修帧预算口径（实际 `frameBudgetMs()` 而非固定 16.7ms）。
- **帧账补全（A315）**：`Frame::run()` 给 `beginFrame` / `present` 计时（`FrameStage::BEGIN_FRAME` / `PRESENT`）并从 `paint` 段扣除——此前这两段只有名字与 `dev/bench` 读取点、实际恒 0，而 `paint` 把首尾帧全包了进去（`dev/bench` 的 M3 / M4 / 首帧 / TableFrame 旧数字需重采，不再引用；`M3` / `M4` / `FirstFrame` / `Runner` 同步去掉旧口径：不再二次扣减 surface 段、present 单列）；`FrameStage::timedOnly()` 暴露只计时段。`Application::frameBudgetMs()` 公开实际帧预算（随刷新率），`PerfHud::values()` 按它判超预算与回填 `budgetMs`（此前写死 `Application::BUDGET_MS` 16.7ms，高刷 / 低刷屏算错），`Hud::stageText()` 增「呈现」段；`SurfaceProbe` 增 `beginDelayUs` / `endDelayUs` 测试钩子给首尾帧计时判据造可区分耗时。
- **读屏实时播报 `Application::announce()`（live region，A314；Breaking：`WindowHost` 接口新增 `announce()`，外部平台实现需补上）**：`SemanticsRuntime` 增播报通道（`setAnnounceSink()` / `announce()`），`Application::announce(string $message, bool $assertive = false): bool` 让读屏念一句短消息——不依赖选中、不弹系统通知、不进语义树；与语义树共用 `Window::onSemantics()` 开关（未接或空白消息返回 `false` 且不调桥）。三端桥：Win32 `drift_win_uia_announce()` 走 UIA `UiaRaiseNotificationEvent`（动态解析，Win10 1709+ 才有；`$assertive` → `ImportantMostRecent` / `MostRecent`）、macOS `drift_macos_a11y_announce()` 走 `NSAccessibilityAnnouncementRequestedNotification`（High / Medium）、X11 `drift_x11_a11y_announce()` 走 AT-SPI `Announcement`（`detail1` = `AtspiLive` 1 / 2）；`A11yProtocolTest` 增三端接线与桥锚点判据（6 tests / 24 assertions），新增 `AnnounceTest`（4 tests / 14 assertions）；平台矩阵增「读屏实时播报」行；三端真机读屏均未验。
- **修复 X11 AT-SPI 桥私有 D-Bus 连接未关闭导致关窗 abort**：`cpp-src/x11/a11y.cc` 用 `dbus_bus_get_private()` / `dbus_connection_open_private()` 开的私有连接在 `dbus_connection_unref()` 前没有调用 `dbus_connection_close()`，libdbus 在最后一个引用释放时触发断言 abort（退出码 -6）；`hello` 未启用 `onSemantics()` 所以未触发，`users` 应用门暴露。现补 `dbus_connection_close` 动态符号：临时会话连接、注册失败路径与最后一个窗口销毁时的主连接一律先 `close` 再 `unref`（主连接释放后复位 `g_tried`，同进程后续开窗可重连）；`A11yProtocolTest` 增桥锚点判据。
- **平台退出请求可拒绝、统一落盘（A311；Breaking：`PlatformHooks` 接口新增 `setExitHandler()` / `consumeExitReason()`，外部实现需补上）**：新增 `Drift\Platform\ExitReason`（`ApplicationQuit` / `SessionEnd` / `Signal`）与 `Application::onExitRequested(ExitReason): bool`（默认 `true`，返回 `false` 取消退出）；`PlatformHooks` 增 `setExitHandler()` / `consumeExitReason()`，`EventLoop::approveExit()` 去重询问全部窗口应用与后台应用；`WindowSet::run()` 抽幂等 `flushPersistentState()`，正常退出与原生同步退出钩子共用。三端：Win32 `WM_QUERYENDSESSION` 同步回调新全局入口（一次会话只问一次，`WM_ENDSESSION(0)` 复位；`WM_ENDSESSION(TRUE)` 只叫醒不 `PostQuitMessage`）、X11 `SIGTERM`/`SIGINT` 经安全标志 + 唤醒管道投 `exit-request`、macOS `DriftAppDelegate::applicationShouldTerminate` 取消终止并投 `exit-request`；`Application::quit()` 仍为应用显式即时退出。新增 `ExitRequestTest`（5 tests / 18 assertions，含事件路径同意 / 拒绝）。
- **dev 热更语法预检（A312）**：`drift-dev.php` 抽出 `businessFiles()` 文件表与 `syntaxProblems()`；监听变动后先用当前 CLI PHP 跑 `php -l`，语法不过只打印错误并保留旧进程与 `--web` 面板，记录 `$knownBad` 在后续改动中一并复检，全部通过才走原优雅重启。`drift-dev --selftest` 增 2 条判据（29 条全绿）。
- **真机检查器叠加新增 `repaint` / `perf` 两层（A313）**：沿用现有 `Inspector` 分层与 `inspect` 协议，不另建并行 HUD。`repaint` 按盒身份着彩虹描边（`RepaintBoundary` 加粗、上一完成帧重建节点最粗；统计 `boxes / boundaries / rebuilt`）；`perf` 不依赖选中，右上角面板报最近 60 帧均值 / 最差耗时 / 最差帧 / 超 16.7ms 预算帧数 / 重建 / 渲染段与最近绘制帧损伤区（局部损伤同时描矩形，整帧写「整屏」）；不报墙钟 FPS（事件驱动帧循环静止不画帧，live attach 唤醒会造假数字）。`Pipeline` 增 `notePaintRegion()` / `lastPaintRegion()`，由 `Frame` 在最终 `$region` 定稿时登记；`inspect` 回执与 `debug-inspect --json` 新增 `perf` / `repaint`，人读输出附性能行；CLI 帮助 / `debug-web` 文档同步。新增判据覆盖无选中上屏、与帧记录 / 损伤区同源、关层回基线、彩虹边界统计与 `Pipeline` 区域登记。

- **窗口状态持久化加固（Breaking：`WindowStateStore::restore()` 公开签名新增可选 `?Screen` 参数，旧两参调用仍兼容）**：写回走同目录临时文件 + `LOCK_EX` 校验字节数 + `rename` 原子替换（失败清理临时文件并报一条 Diagnostic）；恢复时若传入 `Screen`，先按 `Screen::monitors()` 工作区与 `scale()` 把几何适配到可见范围——尺寸封顶到工作区并集包络，选交叠最大 / 最近 / 主屏优先的工作区，完全不相交移到工作区原点、部分越界整体平移（与 Win32 §5.4 同口径，不缩普通窗口）；`Screen::monitors()` 为空或缩放非法则原样恢复。`WindowSet::open()` 提前取得屏幕端口并必传；Win32 桥原有夹取保留为平台精修。修复 X11 / macOS 恢复几何可能落到屏幕外或脏数据撑出超大窗口的问题。A307。
- **状态文件原子替换抽成 `AtomicFile`，业务恢复状态同步加固**：`Drift\App\AtomicFile::write()`（`@internal`）统一承担同目录临时文件 + 字节数校验 + `rename` 原子替换；`WindowStateStore::persist()` 与 `RestorationStore::persist()` 共用。`RestorationStore` 原先是直接 `file_put_contents` 覆盖，崩在写一半会让业务状态（表单 / 页面 / 滚动 / 选中）下次冷启动整份回空；现在失败报一条 Diagnostic、保持 dirty、不抛异常。A309。
- **`DRIFT_PROFILE_DIR` 统一 profile 隔离，取代探针 `StateStash` 与单实例放行开关**：新增 `Drift\Platform\ProfileDir`（`@internal`），三端 `Platform::configDir()` 优先返回非空的 `DRIFT_PROFILE_DIR`，窗口几何、业务恢复、激活 mailbox、X11/macOS 文件锁与 `WindowSet::file()` 全部隔离到 `<profile>/<app>/`；Win32 命名 mutex 的锁 id 在覆盖模式下按基础目录哈希作用域化（不同 profile 不互抢、同 profile 仍互斥 + 唤起）。撤回 `SingleInstance::claim()` 的 `DRIFT_NO_SINGLE_INSTANCE` 分支；`probe_win.py` / `probe-x11.py` 为子进程注入本次探针专属的临时 profile（同一探针内多次启动共享、退出清理），并删除 `StateStash` 与 `App(isolate_state / state_name)` 参数；`probe-two-windows.py` / `bench-coldstart.py` 改走临时 profile。A310。
- **单实例文件锁 close-on-exec**：`FileInstanceLock` 以 `fopen($path, 'c+e')` 打开锁文件，防止 `proc_open` 起的 worker 继承 flock 句柄导致主进程退出后锁仍被占用。A308。

- **`bin/drift new` 脚手架与独立工程的命令自动定位**：新增 `php bin/drift new <目录> [--name=<名字>] [--template=hello]`（composer 别名 `composer new`），模板住 `tools/Scaffold/templates/hello/`，生成 `main.php`、`src/Application.php`、`bin/Bootstrap.php`、`project.yml`、`composer.json`、`.gitignore`、`README.md`；命名空间按应用名推导为 `App\<Pascal>`，`project.yml` 版本取框架 `VERSION`，`composer.json` 的 path 仓库指回当前框架。目标目录必须不存在且不能在框架仓库内；同父目录临时目录写完再 `rename` 原子落盘；模板残留未替换占位符即失败。`bin/drift` 的 `new` 相对目录按调用者 cwd 解析；`dev` 无参数且站在独立工程（`main.php` 或 `entry.php`）里时自动补 `--project` / `--entry`，生成工程里 `php vendor/bin/drift dev` / `build` 直接可用。生成物统一 LF 行尾（模板渲染时把 CRLF 归一，`.gitattributes` 把 `*.tpl` 钉成 `eol=lf`），避免 Windows 检出把 CRLF 带进新工程。A305。

- **CI 应用门扩多应用**：`linux-build.yml` 与 `macos-build.yml` 的应用门由只编 `hello` 改为逐应用跑 `hello` / `users` / `showcase`（同一 `app-gate.sh`，每应用独立工作区；Linux 编译 + 真窗口 + 标题尺寸/像素探针，macOS 编译可达性），失败现场与日志上传按应用展开；两条门的 paths filter 补 `examples/users/**`、`examples/showcase/**`；`assert-workflows.php` 增对应锚点。A306。

- **版本锚点与文档口径补口**：`tools/version.php --check` 增 README 版本表 `VERSION` 当前值行核对（缺行或与 `VERSION` 不符即红，`VersionAnchorTest` 补判据）；`doccheck` 的安装口径哨兵文案改为不绑定旧版本号；`docs/start/quickstart.md` 示例版本与 `0.2.0` 对齐。`docs/guides/platform-ports.md` 能力矩阵补「应用级原生菜单栏」「全局快捷键（应用失焦时生效）」「应用链接 / 文件关联」三行（三端均不支持），并增「桌面整合边界口径」（应用级菜单 16 项 / 单应用一个全局快捷键且键位不与 A303 的 `Ctrl+Alt` 冲突 / deep link 的 scheme 与队列限制）与 `docs/decisions/platform.md` P8。

- **切页转场可叠加缩放 / 滑动（`PageTransition`）与 `Router::lastAction()`**：新增 `Drift\Routing\PageTransition`（`fade()` 默认 / `scale(float $from = 0.96)` / `slide(float $fraction = 0.25)`，越界抛 `InvalidArgumentException`）；`PageHost::transitionEffect(PageTransition $effect)` 在 `transition()` 基础上叠加合成变换，`PageHostState::slot()` 用 `Opacity::make(...)->scale(from + (1-from)*alpha)` 或 `->translate(dir * (±1) * width * fraction * (1-alpha), 0)`（绘制期变换/合成槽不重排，恒等不写 transform，首帧/收口零开销；默认 fade 行为与像素基线不变）；`Router::lastAction(): ?NavigationAction` 记录最近成功导航动作（守卫拦下 / 栈底失败 / `fromArray` 不改），slide 方向按页记录（Push/Forward 从右、Pop 从左，Replace/Reset 或无 Router 源退化 fade；已在本轮转场的页保留原方向，打断时从当前位移继续，收口清空）；`api-surface.json` 与生成式 API 参考同步。

- **错误占位显示异常位置与上下文**：`Errors::location()` 给 `basename:行`（`Errors::formatLocation()` 在文件为空或行号 ≤ 0 时返回 null；`describe()` 无位置时退化回纯消息，不拼 `（:0）`）；`ErrorPlaceholder::make($message, $source = null, $label = null)` 次行按消息表显示 `位置：…` / `上下文：…`（新增内置键 `error.placeholder.source` / `.label`）；`ErrorBoundary::make($child, $label = null)` 透传上下文，`PageHostState` 传页面 id、`OverlayManager` 传 `overlay#<id>`；`ErrorBoundaryElement` 增 `caughtSource()` / `caughtLabel()`。AOT release 默认无源码跟踪（`traceDebugInfo` 仅 `--debug` 生成），位置为 null 时占位只显示消息与上下文；`api-surface.json` 同步。

- **核心审查修复：盒生命周期统一收口、未处理拒绝延后判定、State 定时器清理泄漏与浮层全清复位**：
  - `Element::syncBox()` 成为全仓唯一的盒创建 / 复用收口（`createBox()` / `reuseBox()`，`StatefulElement` 覆写接 State 直产盒）：`StatefulElement` 的旧 `syncBox()` 绕过 `bumpLayoutEpoch` / `noteReplaced` / `bindPipeline` / `bindElement` / `inheritRuntimeState` / `markLayoutDirtyUp` 与方向化修饰，导致顶层 `LiveText` 等 State 叶控件值变后不重排也不重绘、`Spinner` 动画每帧换盒并重排父级、`mount()` 双造盒；现全部走同一协议。新增 `@api` `StatefulWidget::updateRenderObjectFromState()` 做同配置复用判定（`LiveText` / `Image` 实现；`Spinner` 经 `RenderSpinner::setStep()` 就地推进纯绘制步进，`RenderImage::matchesConfiguration()` 供判定）。
  - `Future` 未处理失败判定从「结算瞬间无 `links`」改为**延迟登记**：帧末 / `EventLoop` 每轮 / `Future::flushUnhandled()` 统一报 Fatal，`chain()` 认领即销号；修 `CurlMultiTransport::submit()` 同步 `reject()` 后调用方 `then()->catch()` 被当场误杀（`AsyncHttp` 的 add_handle 失败路径）。
  - `State::after()` 改为单一清理闭包 + `pendingAfter` id 集合（触发 / `cancelAfter()` 即清），不再每次排期追加一个 `onDispose` 闭包（长寿命页面此前单调累积）。
  - `OverlayManager::closeAllOverlays()` 取消未到点的 Tooltip 排期并清 `tooltipTarget` / 排队 `Snackbar`（此前 500ms 内全清后旧提示仍会弹回）。
  - `Pipeline` 的 `dirtyLayout` / `constraintObservers` / `closeHooks` 改 `spl_object_id` 键映射：去重、注销 O(1)，保持登记顺序。

- **tpc / phpx pin 同批升级，修 Windows AOT 的 C2280**：此前 pin 的 phpx `21239324` 在 `typephp_array_write.h` 里把 `ValueCapture` / `ArrayDimAssignment` 按值传给 `typephp_assign_dim` / `typephp_assign_string_dim`，MSVC 因 union 的拷贝构造被隐式删除而报 31 处 `error C2280`（`67d13f17` 起即存在，本轮新增诊断去重再增 2 处）。三平台 workflow 同批升到配对的 `TPC_REF 9a849f44` / `PHPX_REF 0fda55b7`（与编译器 vendor 解析出的 dev-master 一致），新版改按右值引用绑定快照，消除 MSVC 拷贝。

- **CI 判据修复与日志收口**：debug 的 a11y 挂载补审会先建语义树并给节点发号，`PipelineIsolationTest::testSemanticsIdsIssuedFromOwningWindow` 改为清零根 ID 后只手推一次 A 的序列，不再依赖"挂载不建树"的旧前提；`KnownRedTest` 子进程改以 `env=null` 继承父环境并用 `putenv` 传 `DRIFT_KNOWN_RED_FILE`，修 Windows 上拼 `$_ENV + $_SERVER` 致子 PHP curl 启动失败（exit -2）。`verify.php` 新增 `--report=<file>`：完整 JSON 落盘，stdout 只打逐项摘要与失败尾部（30 行 / 4000 字节），`verify.yml` / `release.yml` 从 `--json | tee` 迁到该模式，`--json` 原样保留；`assert-workflows.php` 纳入 `--report` 参数对账，新增 `ReportModeTest`。

- **快捷键边界收口与 AltGr 防护（`AcceleratorTable`；Breaking：`Ctrl+Alt` 组合绑定改 Fatal）**：不另设 ShortcutRegistry / owner 作用域 —— `AcceleratorTable` 继续是唯一「chord → 命令」表，上下文可用性归 `CommandGate`。`bind($chord, $command, $label = null)` 增可选帮助标签，新增 `shortcutHelp(?OsFamily)` 稳定输出 `[shortcut, label, command]` 行（本地化显式收 `OsFamily`）；新增 `ShortcutResolution` 枚举与 `resolveShortcut(KeyChord)` 纯函数（`Matched` / `Conflict` / `NotAccelerator` / `None`），`InputRouter` 加速键阶段改按 `Matched` 派发。`Ctrl+Alt` 与 Windows AltGr 输入字符同形（AltGr+E = €），`bind()` 对 `ctrl && alt` 直接 Fatal（`accel-altgr` 子进程判据）。非拉丁布局：Win32（VK）与 macOS（keyCode 回退）本已按物理位，X11 桥在 `ctrl||alt` 且 keysym 无 ASCII 名时按标准 keycode 表补物理键名（`physicalKeyName`，覆盖 A–Z / 0–9，`BridgeKeyNamesTest` 对账）。判据：`AcceleratorTableTest` 增状态解析、帮助快照与 AltGr Fatal；A303。

- **文档-API 反向审计与平台能力矩阵（`doccheck` 扩充）**：`tools/doccheck.php` 增现行文档符号审计（`Drift\Dev\Lint\DocSymbols`：`token_get_all` 扫全库类型成员索引，反引号里的 `Class::member` / `Class::method()` / `Class::$prop` 必须在源码命中；覆盖继承 / 接口 / trait / 构造提升属性 / 枚举 case；类不在仓库内按外部符号跳过；`docs/decisions/` 历史快照不查；刻意引用已删旧 API 的行尾标 `<!-- doccheck:allow-missing: 理由 -->`，理由必填）并修正实测 10 处现行文档旧名 / 不存在引用（`Trace::networkStart`、`RenderBox::paintOutline`、`Application::setSemanticsSink()` 与 `WindowHost::pushSemantics()`、`AnimatedOpacityState::tickFrame()`、`Pipeline::layoutEpoch()` 等）。`docs/guides/platform-ports.md` 的「平台现状一览」拆为平台状态短表加 24 行「能力支持矩阵」（Win32 / X11 / macOS 三态：支持 / 退化 / 不支持，逐格可判），原细节移入「平台细节」表保留；`Drift\Dev\Lint\PlatformMatrix` 校验三平台列、三态、能力名去重与行数下限。`php tools/doccheck.php --selftest` 跑两套自测；A302。

- **已知红注册表（fail-closed 例外账本）**：`tests/Verify/baseline/known-red.txt` 只登记测试自身无法拥有的非确定性（墙钟预算抖动），每条带原因与追踪卡 `[card: <token>]`，按 `[default]` + 平台段分组；注册表非空时 `verify.php` 才对 PHPUnit step 追加 `--log-junit`（开跑前校验注册表，畸形立即失败；空表零额外开销），仅豁免 XML 精确命中的登记用例，注册表 / JUnit 畸形或构建失败一律不豁免；PHPUnit 的 `2`（测试异常）按红归一，不与探针协议的 `2`（没测到）混淆；`--full` 报 `NOW GREEN` 提醒退场；`DRIFT_KNOWN_RED_FILE` 可覆盖路径，`--step` 退出码原样透传；空注册表时 `verify` 行为与 `--json` 结构不变。新增 `KnownRed` 纯函数模块与 `KnownRedTest`（8 条，含子进程 fail-closed / NOW GREEN / JSON 兼容判据）。

- **未命名交互控件审计（`Application::a11yAudit()` / `SemanticsRole::isInteractive()`）**：`SemanticsRole` 增 `isInteractive()`（穷尽 `match`：交互角色 = Button / TextField / ComboBox / Checkbox / Radio / Switch / Slider / MenuItem / TreeItem，其余结构角色不要求名字）；`SemanticsRuntime::audit()` 返回 `list<array{id:int, role:string, name:string, type:string, element:int}>`：已发布交互角色节点缺名（含空串；禁用控件仍进 UIA 树照报）与可聚焦却未声明语义的控件（`role` 为空、`id` 为 0、`type` 为控件短类名、`element` 为 `spl_object_id` 区分实例；禁用与 `inert()` 子树不算）；`SemanticsBuilder::descend()` 对 `inert()` 自身也整棵跳过（补齐 A232）；`Application::a11yAudit()` 暴露给应用 / 测试，`Harness::a11yAudit()` 委托；debug 下结构 / 内容 / 可聚焦集合变化时审计一次（首帧早于焦点链，挂载收尾补审）并经 `error_log`（stderr）去重报出；`api-surface.json` 与生成式 API 参考同步；新增 `A11yAuditTest`（具名通过 / 空名报 / 禁用空名报 / inert 不发布 / 可聚焦无语义报且按实例区分 / 挂载补审 / debug 只警告一次）。

- **`Drift\Testing` 补齐语义驱动测试面（`@experimental`）**：`Harness` 内部改挂真实 `Application`（`attach()` 即跑首帧，之后 `pump()` / `advance(ms)` 推进测试时钟，时间注入不 sleep），新增输入注入 `click()` / `doubleClick()` / `activate()` / `focus()` / `press(KeyChord)` / `typeText()` / `scroll()` / 低层 `pointerDown/Move/Up`（`click` 为节点中心 move→down→up，`doubleClick` 同刻两次点击触发 `clickCount=2`，`activate` 走读屏 `Invoke` 路径），以及语义查询 `semantics()` / `node()` / `nodes()` / `expect()`；新增 `Expectation`（`exists/absent/count/role/name/value/text/enabled/disabled/focused/checked/selected/expanded/node`，全部返回 bool，状态断言要求恰好一个匹配，不绑定断言库）。`Harness::make()` 语义随之变为「挂载并跑首帧」（此前需手动 `pump()` 才建树）；`ContractTest` 与 `docs/guides/testing.md` 同步；新增 `SemanticsDriverTest`（点击/激活/禁用/焦点与 Tab/输入/勾选/长按 `advance`/多匹配）8 条判据。

- **TypePHP 0.12.0 适配：像素缓冲改用 `std::writeBuffer` / `std::readBuffer`，tpc/phpx pin 同批升级**：`RasterCanvas` 的 `$pixels` 由 `\buffer` 改为 `\Std\WriteBuffer`（读统一走 `toString()` 快照、混合循环前取一次，写走 `seek()` + `writeBytes`，新增 `replacePixels` / `writeBytesAt` / `putPixel`，`blend()` 增 `$snapshot` 参数）；`tools/fakes/buffer.php` 重写为解释器侧 `Std\WriteBuffer` / `Std\ReadBuffer` 与 `std::writeBuffer` / `std::readBuffer`；`TPC_MIN_COMMIT` 升到 `b2c0f870`，三平台 workflow 的 `TPC_REF` / `PHPX_REF` 同批升级；`RenderFlex` 诊断短类名与 `Element` 类型名改 `get_class()`（去掉反射与动态 `::class`）；预算基线 `srcPhpBytes` 重录。`examples/hello` 裁剪构建 627→437 retained / 190 pruned，真窗 5/5。

- **值对象路由 + Router 栈 + 静态导航清单（Breaking：删除 `#[Route]` / `Drift\Route\` / `PageRegistry` / `NavigationStack` / `RouteTable::routeArgs()`；`RouteTable::route()` 改为按路由类登记；`Router` 守卫改为三参 `(Route $to, ?Route $from, NavigationAction $action)`，解码器由单个闭包改为按 `Route::kind()` 注册的解码器表）**：导航身份不再是注解，而是页面自身的 `public static function route(): NavItem`（id / 标题 / `IconName` / `pageClass` / 静态工厂）；新增 `Drift\Routing\Route` 值对象契约（`kind()` / `key()` / `toArray()` / `fromArray()`）、`NavigationAction`、`NamedRoute`、`NavItem`（`$build` 可空：带依赖页传 `null`，由 `navItems` 的 `pageFactories` 覆写；缺工厂注册即报 FATAL）与实现 `Readable`（`get(): ?Route`）的 `Router`（当前路由 + 历史栈 + 守卫 + 存档 + `push/pop/forward/replace/reset`）。`Router` 修正空栈 `replace`；守卫收到目标 / 来源 / 动作且 `pop`/`forward` 的重定向写回栈槽位；当前路由格子按 `key()` 判等、替换成同一路由不通知，状态无变化不触发 `onChange`；`fromArray` 按 `kind` 查解码器表，未知 `kind` 或解码失败写 degraded 诊断后回 `$home`。`RouteTable` 支持 `route($routeClass, $factory)` 强类型带参工厂、`named($id, $factory)`、`navItems($items, $pageFactories)`（统一 `Page::host()` 包装与按页面类覆写工厂）、`namedIds()` / `routeClasses()`。`PageHostState` 以 `Route::key()` 为缓存键（锚点保留 `page:<id>` / `page:route:<key>`），源是 `Router` 时具名页保活、参数路由随栈裁剪（前进历史保留，`push` 截断 / `replace` / `reset` 后释放）；`PageHost` 删掉废弃 `currentPage()`。`gen-route-manifest.php` 改扫描静态 `route(): NavItem`（容忍 FQCN 返回类型），只产出 `CLASSES` + `[XPage::route(), ...]` 编译期清单（AOT 不能运行期扫目录），改标题/图标/工厂不必重跑生成器，只有增删页才重跑。`examples/users` 落地 `UserDetailRoute` 参数路由闭环（列表「详情」→ 携带 `userId` 入栈并存档 → 详情页渲染 → `nav.back` 返回）并对当前页重复导航短路；showcase 36 页与相关判据、文档同步迁移，新增 `docs/guides/routing.md` 与 `RouterTest` 守卫/存档/空栈/幂等判据、`PageHostTest` 留存判据。生成式 API 参考增补路由 6 篇（`Router` / `Route` / `NamedRoute` / `RouteTable` / `NavItem` / `PageHost`，共 16 篇）。A289；`api-surface.json` 1593 条。

- **时间维度手势：长按与双击进入竞技场（新增 `Widget::onLongPress()` / `Widget::onDoubleTap()`）**：`GestureArena` 增 `downMs` / `poll(nowMs)` / `nextDeadlineMs()`，`GestureRecognizer::claims()` 增 `elapsedMs` 并新增 `longPress()`（判定统一为 5 参闭包）；`move` 先时间后位移，`poll` / `up` 只做时间裁决（位移只归 `move`，抬起坐标不触发 drag）；长按到点 claim，位移先过拖动阈值则让位给 drag；`TapTracker` 的 `clickCount` 与挂起单击配对实现双击，仅声明 `onDoubleTap()` 的控件才延迟单击到连击窗口过期（其余控件 up 即激活，零回归）；挂起后非连击的新 down 一律作废不兑现（一次点击不同时触发两个控件）；长按胜出 / `up` 收口 / Esc 清 `doubleTapArmed`；`AppShell::nextDeadlineMs()` 合并手势截止时刻、`runPumps()` 在 `PUMP_TIMERS` 段内先 `tick()` 再 `pumpTimers()`，指针不动也能到点唤醒；leave / Esc / 失活清挂起。A301；`api-surface.json` 1565 条。

- **性能与包体预算门（软门，只锁机器无关量）**：`VerifyPlan` 新增 `budget` step（`behavior/fast`，进日常与 CI 三平台），`tools/ci/budget-gate.php` 采 idle 12 个不脏帧的零工作不变量、固定合成树 10 / 40 行的节点数 / 盒数 / 全量重排次数，以及 `src/` PHP 与 `cpp-src/` C++ 的文件数与行尾归一后字节数，与 `tests/Verify/baseline/budget.json` 逐值精确比对（有意演进须 `--update` 重录并 review 差异）；墙钟帧时跨机器 / 跨 AOT 波动大，只观测不卡阈值。`tools/ci/aot-package-files.php` 增 `--json` / `--max-mb` / `--baseline` / `--write-baseline`，Windows CI 打包段挂 `--max-mb=120` 宽松上界拦数量级暴涨，原有人读输出与退出码保持兼容。新增 `BudgetGateTest`（向纯比对函数注入变异值自证 + 入库基线与真实采集对上）；`verify.yml` 的 `gate-fast` / `gate-behavior` 断言钉住 `budget`；A300。

- **Skia 桥按渲染上下文分槽（Breaking：新增 `drift_skia_context_create/destroy`，`drift_skia_canvas_create` 与 `store_path/release_path/image_upload/release_image/release_layer_image` 首参加 `$context`；`SkiaCanvas` 构造新增可选 `?SkiaContext`）**：原先 34 个导出入口共用一把 `g_skiaMutex` 与一组进程级表（画布 / 复用槽 / 路径 / 图像 / 层图 / 阴影 / 字体面），窗口之间资源共享且销毁互不隔离。现在每窗口（`CanvasSurface`）一份 `SkiaContext`：画布槽位、复用槽、路径/图像/层图资源表归上下文、每上下文一把锁；字体面 / 阴影遮罩 / 文本整形字体面仍是共享纯函数缓存、各自加锁（锁序 `画布表 → 上下文表 → 上下文锁 → 字体/阴影锁`）。`drift_skia_surface_pixels(int $canvas, ...)` 与画布类入口签名不变，平台三桥零改动；`CanvasSurface::release()` 释放上下文（`discardFrame()` 保留），独立 `SkiaCanvas` 自建上下文并在 `dispose()` 释放，`rasterizeTile` 临时画布共用主画布上下文；资源对象（`PathResource` / `ImageResource` / `RasterTile`）记上下文句柄以便释放；画布分配 / 清底与阴影遮罩构建在锁外做（画布表写锁只护表项插入 / 摘除），上下文建失败不留粘性状态（下一帧重试）；fake 桥同步签名并单列上下文释放计数；`skia-bridge-selftest` 改为每线程独立上下文并发；A299；`abi-check` 190/190。

- **管线归属彻底结构化：游离对象落 `Pipeline::detached()`，树内对象与窗口服务不再读 `Pipeline::current()`**：`Pipeline::current()` 改为只反映执行作用域（`active() ?? detached()`），5 处兜底（`Frame` 构造 / `FocusManager` 无注入 / `Element` 父链 / `RenderObject` / `State` 未挂载）全部改落游离管线 `Pipeline::detached()`，多窗口交错时游离对象不再把账记到正在跑帧的另一个窗口；`resetDefault()` 改名 `resetDetached()`；`FrameTaxMeasure` / `LocalFrameCost` 改读 `$app->pipeline()`（此前在 `scoped()` 退出后读 `current()` 一直在量默认实例，增量恒 0），`smoke.php` 配对计数改读 `$root->pipelineOf()`；A298；`PipelineIsolationTest` / `PipelineScopedTest` / `BlackBoxTest` 判据同步（新增未绑定节点 / 无参 `Frame` / 未挂载 `State` 落 `detached()` 断言）。

- **多格式剪贴板（Breaking：`Clipboard` 接口改为 `formats()/has()/read()/write()` 四方法，删 `readText()/writeText()/hasText()`；`Environment` 新增 `clipboardFormats()/clipboardRead()/setClipboard()`）**：端口从纯文本三件套改成按 MIME 协商（`Clipboard::TEXT` = `text/plain`、`Clipboard::HTML` = `text/html`）；Win32 增 `RegisterClipboardFormat("HTML Format")`（写包 CF_HTML 头、读剥头取片段）、macOS 增 `NSPasteboardTypeHTML`、X11 读经 `TARGETS` 枚举并可按 `text/html` 读（写只 `text/plain`，xclip 单 target）；`TextEditingBridge` 的 Ctrl+C/V/X 改走 `Clipboard::TEXT`；`Table::tsvToHtml()` 提供 TSV→HTML，showcase 表格 `onCopy`/`onCut` 双写 plain + html；`FakeClipboard` / `FakeEnvironment` / 三端 bridge stub 与 fakes 同步；新增 `ClipboardFormatTest`（多格式读写、X11 写退化、门面投影、TSV→HTML 转义、桥锚点），`ShowcaseTableClipboardTest` 增双写断言；A297，`api-surface.json` 更新。

- **`State::after()`：State 内定时器随卸载自动取消，回调异常文案带归属**：`State` 新增 `after(int, \Closure)` 与 `cancelAfter(int)`（`@api`，经 `Pipeline::timerHost()` 调到本窗 `PumpHost`，`onDispose()` 登记取消兜底；回调异常仍走 `RECOVERABLE`，`$owner` 取 State 类名只进诊断文案，不改错误出口分级、不参与生命周期）；`PumpHost` 实现内部接口 `TimerHost`（`afterOwned()`），`AppShell::attach()` 绑本窗管线。异步失败的用户可见反馈仍走 `AsyncCommand` / `AsyncView` 错误态（可重试），不并入 `ErrorBoundary`（A296）；A295 失效条件② 随之改写。新增 `StateAfterTest`（卸载自动取消 / 到期触发 / 手动撤 / release 异常文案带 State 类名）。

- **回调异常边界：用户回调异常归 `RECOVERABLE`，组合根按 `DRIFT_DEV_SHELL` 分发布态与开发壳**：此前 `PumpHost::guarded()` 与 `InputRouter` 的窗口拖动 / 指针捕获回调异常按默认 `FATAL` 报 —— 发布态（AOT 产物）里一个定时器 / IO / 窗口拖动回调抛异常就杀掉整个应用，且同批已摘出的其余定时器 / watcher / 完成项跟着丢。现在三个泵（定时器 / 后台结果 / IO·HTTP）与输入回调（窗口拖动 / 指针捕获 / 文件拖放）统一报 `RECOVERABLE`（debug 中止、release 写日志 + 黑匣子面包屑后继续），并逐条隔离：`pumpTimers()` 逐条 `guarded`、`pumpTasks()` 每条完成项逐条 `guarded`、`pumpIo()` 的归属结算 `drain` 进 `guarded`、`IoPoller::poll()` 每个 watcher 与 `CurlMultiTransport::pump()` 每个完成项单独 try/catch（坏监听不饿死排在后面的）；`Frame::run()` 的 settle / layout / paint 段无边界冒泡仍是 `FATAL`。`AppEntry::run()` 在未置 `DRIFT_DEV_SHELL=1` 时置 `Errors::setDebug(false)`（AOT 产物 = 发布态），开发壳 `dev/dev-entry.php` 置该变量保留开发态；测试进程不经 `AppEntry`，默认仍 debug（`ProcessState::reset()` 复位）。新增 `CallbackExceptionBoundaryTest` 与 `fatal_cases` 的 `timer-callback-boom` / `task-drain-boom`，`AppEntryTest` 补发布态 / 开发壳判据；开发态判定经 `AppEntry::isDevShell()`（可覆写显式指定模式，不靠环境变量嗅探；新增 `@api` 扩展点，`api-surface.json` 同步）。

- **内距三入口收口（Breaking：`Widget::paddingOnly()` 没给的边 = 0、参数 `?float` → `float`；`Flex::paddingAll()` 覆写删除）**：`padding()` / `paddingAll()` / `paddingOnly()` 全部收敛到虚方法 `padding()`，`Column` / `Row` / `LazyColumn` / `LazyGrid` / `PopupPanel` 只覆写一处即全家族生效——此前 `paddingAll()` / `paddingOnly()` 直写 `$mods` 绕过容器覆写：`PopupPanel::paddingAll(8)` 与默认内距 4 叠加成 12、`LazyColumn::paddingAll(8)` 落成盒修饰（视口内距不随内容滚动）、`Column::paddingOnly()` 内距不进 Flex 排布；`paddingOnly()` 的"`null` = 保留上一次"与 `EdgeInsets::only()` / `Padding::only()` 的"没给的边 = 0"同词两义，统一为后者。`Flex::paddingAll()` 覆写删除（基类同一实现），`api-surface.json` 基线同步（`Flex::paddingAll()` 从声明面消失，调用侧无感）。新增 `PaddingFamilyTest`（未给边归零、容器三入口尺寸一致且不写 `$mods`、`LazyColumn` 落 `insets()`、`PopupPanel` 覆盖默认内距）；`migration.md` 给 before/after，`layout.md` 记口径。
- **生成式 API 参考（`docs/reference/api/`）**：新增 `tools/Lint/ApiReference.php` 与 `tools/api-doc.php`（`--write` 刷新 / `--check` 比对 / 无参打印清单），从源码 `@api` 标注与 docblock 渲染十个核心类的逐成员参考（`Widget` / `State` / `BuildContext` / `Application` / `ThemeData` / `Table` / `TextField` / `LazyColumn` / `Text` / `Canvas`）。成员集合与签名取自 `ApiSurface::scan()`（与 `php tools/lint.php --api` 同源，不另立口径），trait 成员按 `use` 递归展开并标注来源；参数 / 返回 / 异常从 `@param` / `@return` / `@throws` 成表（类型按括号深度切分，`array<string, bool>` 这类带空格类型不再被截断）；输出不含行号、排序稳定（自有成员按声明顺序，trait 成员按 trait 名分组在后）。`--check` 挂 `VerifyPlan` 的 `static/fast` 档 `apidoc`；`docs/README.md` 增「核心类 API 参考」索引（每页直接可达，doccheck 无孤儿），`docs-site` 侧栏加「API 参考」分组，`docs/reference/api-surface.md` 增「逐类参考（生成）」一节说明生成口径与 `@api` 覆盖面边界。
- **Skia / 文本桥线程安全化（并发渲染前置）**：`drift_skia.cc` 的 34 个导出入口与 `drift_skia_surface_pixels` 统一加 `g_skiaMutex`，`drift_text.cc` 的 `php_drift_text_shape` 加 `g_textMutex`（覆盖字体面 / 路径 / 图像 / 层图 / 阴影遮罩 / 句柄表与复用槽 / HarfBuzz 字体面的查插删）；字形提交的两处函数内 `static std::vector` 复用缓冲改 `thread_local`，阴影缓存环境开关改线程安全的静态初始化。当前单线程调用开销可忽略，后续按 surface / 线程分槽时把锁范围收窄到各自的表。新增独立 C++ 自检 `tools/skia-bridge-selftest/`（`run.php` 编 `main.cc` + 两个桥源文件；4 线程 × 25 轮并发创建/销毁画布、绘制、上传/释放资源、整形与两代字形提交，逐字节比对像素与整形输出；修复前实测段错误，修复后全过），挂 `VerifyPlan` 的 `manual/device` 档 `bridge`。
- **参考光栅器基线：golden 支持 `--backend=skia`（Skia CPU + 真字体 + HarfBuzz 整形）**：像素 golden 的参考档从 PHP 软光栅测试替身换成生产渲染/文本栈 —— `skia` 后端经原生开发壳（内嵌 ZendVM + 真 Skia / HarfBuzz 桥，脚本在纯 PHP 下自动换壳）渲染，文本用包内 Noto TTF + `NativeTextShaping`，并禁扫系统字体；`soft` 保留为无桥开发替身。基线按 `(场景, 后端, 环境指纹)` 分开存：`expected.<backend>.rgba.gz` + `meta.<backend>.json`（后端 profile / 字体哈希 / Skia 修订 / 依赖包 tag / 字模哈希），`--check` 先对账指纹（`env-mismatch` / `no-meta` 不混进像素 diff），派生 PNG 统一落 `_build/golden-png/`；失败现场按 `actual/<backend>/`、`diff/<backend>/`、`inspect/<backend>/` 分开。`windows-build.yml` 在 AOT 构建后编 dev 壳跑 `--check --pages --backend=skia`。判据：`GoldenEnvironmentTest`（指纹随字模 / 字体 / Skia 修订变化、缺资产响亮失败、路径按后端分离）；45 场景 skia / soft 双基线全绿且跨进程逐字节可复现（skia 基线重录后 `--check` 全绿）。

- **`AppShell` 拆协作者与输入域端口收拢**：`AppShell` 从 1746 行降到 1429 行（只留组合根 + 帧编排），抽出三个单职责协作者：`AnimationScheduler`（活跃表 / 全树发现 / 迟到挂载补 tick / 帧序号与访问计数）、`FrameBudgetMeter`（预算 / 最近与最差帧耗时 / 连续超预算诊断）、`CommandBubbler`（门控 → 树内冒泡 → 注册表 → 菜单收口）；焦点环绘制 `paintFocusRing` 并入 `InteractionRuntime::paintRing()`（环的三维状态与绘制同主）。宿主端口按域收拢：`TextEditingHost` 与 `ShellTextEditingHost` 删除，剪贴板口子并入 `InputHost`（`extends FocusReadHost`），`TextEditingBridge` 与 `InputRouter` / `InteractionRuntime` 共用 `ShellInputHost`；只读焦点的 `ScrollInputRouter` 仍只收 `FocusReadHost`（`ShellFocusHost`），不拿剪贴板。判据：`ApplicationShellSplitTest` 扩反射边界（壳不再持动画/预算字段与实现方法、三个协作者 final 且构造面收窄、`InputHost` 含剪贴板而滚动片适配器不实现它）；`CommandGateTest` 源码判据改读 `CommandBubbler`；`FrameTest` / `AnimationActiveSetTest` / `BudgetTest` / feature 全量绿。
- **`Pipeline` 作用域化与显式注入**：`Pipeline::enter()` 原来只切换不恢复，帧内回调驱动另一个窗口会把外层上下文永久劫持到内层（后续记账 / 排帧 / 错误归属 / 异步归属错树且无报错）。新增 `Pipeline::scoped(Pipeline, \Closure)`（保存旧值 → 设置 → `finally` 恢复；嵌套退出发现当前管线不是本作用域的记一条 `[DX] pipeline/scope-leak`），`AppShell` 的 attach / attachBackground / tickBackground / setEnvironment / adoptWindowSize / frame / pump / repaintForResize / willDestroy / handleSystemEvent / dispatchInput / dispatch、`InteractionRuntime::dispatch()`、`Application::submit()/submitWith()` 全部改走作用域入口；`enter()` 只留测试夹具。树内节点 / 宿主自持管线（`Element::pipelineOf()`），`FocusManager` 改构造注入，`SemanticsBuilder` 从节点取发号器；`IoPoller::watch()` / `CurlMultiTransport::submit()` 在窗口作用域外不再回落默认管线假装可唤醒，改记 `[DX] io/watch-without-owner` / `http/submit-without-owner`；无宿主动画控制器回落 `Pipeline::active()`（不造默认管线）。`Pipeline::current()` 只作树外观察者 / 纯单测兜底（默认实例单独存放，不写回活跃槽，`active()` 不会被一次 `current()` 冒充成有活跃窗口），帧后读计数改用 `$app->pipeline()`。判据：新增 `PipelineScopedTest`（设置/恢复、异常恢复、LIFO 嵌套、混用 `enter()` 的泄漏诊断）与扩充 `PipelineIsolationTest`（帧内回调静态写点归属、焦点管理注入、语义 id 按归属窗发号、IO 回调作用域、提交归属）；`SmokeTestCase` 每个用例重置默认管线（防跨用例观察者登记串扰）。
- **`Http` 响应体上限与落盘，`Paragraph::$packed` 私有化**：`Http` / `AsyncHttp` 选项新增 `maxBytes`（字节，0 = 不限）与 `sink`（文件路径）：给了任一项走 `CURLOPT_WRITEFUNCTION` 分块收（`BodyCollector`），`maxBytes` 超限当场中止传输并抛带明确文案的 `HttpException`，`sink` 不在内存攒 body（`HttpResponse::body()` 为空串），写到同目录临时文件 `<target>.part.<pid>.<rand>`、传输成功后由 `Http::finish()` 原子替换目标文件（失败 / 超限 / 断流只删临时文件，目标路径不留半截、旧文件不被截断）；都不给时保持原 `CURLOPT_RETURNTRANSFER` 路径逐字节不变。`Paragraph::$packed` 改私有，新增 `@internal packedRuns()` 给后端读 —— 内部 20 字节二进制格式不再挂在 `@api` 公开字段上。判据：新增 `HttpLimitsTest`（选项校验 / 收集器超限与落盘 / sink 打不开报错）与本地服务器端到端验证（64KB：普通、未超限、超限报错、sink 落盘一致）。
- **进程任务宿主的大载荷流式读写**：`ProcessTaskHost` 原先每帧每 worker 只 `fread(8192)` 一次（256KB 回复要 32 帧、1MB 约 2s），且 stdin 阻塞写（单条 JSON 行超管道缓冲时卡 UI 帧）。现在 `readReplies()` 在帧预算内循环读到管道空 / EOF / 预算耗尽（块 64KB、单帧硬上限 4MB/worker），`send()` 改为非阻塞写 + 每 worker outbox 按字节续写，`pumpOutbox()` 在一帧内循环写直到写完 / EAGAIN / 断管 / 64 轮硬上限（与读侧 `MAX_READ_CHUNKS` 对称；部分写 / EAGAIN 留到下一帧 `flush()`，管道写失败仍回队首由 `reap()` 收尸）；入队即记在途，超时仍从派发时刻起算。新增 `NamedEchoJob` 夹具与 `ProcessTaskHostStreamingTest`（256KB 回复 ≤ 8 帧、1MiB 参数 `submit()` < 100ms 且往返逐字节一致）；变异自证：退回 8KB/帧时 39 帧必红。
- **文本属性查询按码位记忆化（`UnicodeData`，不改 API）**：非 ASCII 码位的 UAX 属性查询原为每次二分查范围表，塑形/双向/断行/字素每个字符各查多次；新增每属性 4096 条上限的记忆化（超限停写不失效，ASCII 仍走字节表），`DeterministicShaper` / `BidiResolver` / `LineBreaker` 同享。真机 AOT `TableFrame`：新行文本 fresh 46.3→40.3µs/格（-13%），`+1000px` 换窗端到端 16.77→15.94ms（60Hz 预算 95%）。判据：`ScriptTest` / `BidiTest` / `GraphemeTest` / `LineBreakTest` 全量 UCD 一致性不变。
- **渲染热路径：录制期折叠偏移与段落字形预打包下沉（不改公共 API 签名）**：真机 AOT TablePage 换窗帧里 `replay` 871–1062 条 op 中 738–903 条是盒级 `save/translate/restore`，`op:glyph-pack` 约 1.0ms 是每帧 PHP 逐字 `round`+`pack`。① `RecordingCanvas` 录制期折叠纯平移：`save/translate/restore` 只维护本地偏移栈，绘制 op 坐标直接带偏移；`drawPath` / `pushClipPath` / `drawShadow` / `drawLayer` / `drawList` / `pushClipRegion` / 非平移 `transform` / 带渐变 `Paint` 的绘制先把当前偏移落地成 `OP_TRANSLATE`（落地前补录 `OP_SAVE`、对应 `restore()` 补 `OP_RESTORE`，回放端可还原）。② `Paragraph` 新增 `readonly array $packed`（构造可选参数，默认自动生成）：排版期按行/run 预打包每字 20 字节（`l` 字形号 + 两个 `d` 相对段落原点的逻辑坐标，含行对齐偏移与基线，行内多 run 笔位连续）；`SkiaCanvas::drawParagraph()` 改调新桥 `drift_skia_draw_glyphs_packed`（桥内按 `round((origin + rel) × dpr)` 取整建 TextBlob，与旧路径逐字节等价），旧桥与现打包回退路径保留。判据：`CanvasTransformTest` 增折叠与落地补 SAVE/RESTORE 用例、新增 `ParagraphPackedTest`（结构 + 与现打包 fake 桥记录逐字段一致，多 run 夹具）、IR 基线按新命令流重生成、golden 36/36 逐字节不变；真机 TablePage op 871→136（换窗 1062→162）、`op:glyph-pack` 消失、paint 段 4.6–4.9→3.4–3.6ms；端到端换窗多轮中位与改前基本持平（+400px 14.0ms / +1000px 16.77ms；改前 13.0–14.7 / 15.8–17.4ms）。

- **文本排版快路径（热路径、不改 API）**：真机 AOT 实测单格排版 60–76µs 几乎全在 PHP 侧（HarfBuzz 桥仅 ~1µs），按四处最短路径收口：① `BidiResolver::resolve()` 纯 LTR 快路（仅 L / EN / ES / ET / CS / WS / ON 且段方向 LTR ⇒ 全 0 级、逻辑序即视觉序，其余类落回完整 UAX #9）；② `Grapheme::isStandalone()`（`@internal`）标记独立成簇码位，`DeterministicShaper::shape()` 簇分组改为纯单码位簇单遍直出，免逐偏移 `isBoundary()` 重解两侧；③ `TextStyle::cacheKey()` 构造期预计算（共享样式跨格复用，`Paragraph::keyFor` 命中路径不再逐次拼接）；④ `TextLayout::layoutRuns()` 单行直出（全 0 级、无字距、无硬换行、放得下且无尾空白裁剪 ⇒ 直接建 `TextLine`/`Paragraph`，跳过平行数组摊平、断行与视觉重排），`visualRuns()` 全 0 级按 run 级早退。实测（同一 50 格真实表格文案）：解释器 `TextLayout::layout` uncached 57.3→26–29µs/格、`metrics->layout` 清缓存 50.5→23.4µs/格；真机 AOT `TableFrame` fresh 60–76→36–44µs/格、cached 2.1–2.6→0.67–0.76µs/格；TablePage 换窗 `layout` 段 +400px 4.2–5.1→2.8–3.7ms、+1000px 9.8–13.0→6.5–6.8ms（端到端 +1000px 17.1–22.9→15.8–17.4ms）。判据：Bidi/Grapheme 官方全量一致性不变；新增 `BidiTest::testPlainLtrFastPathResultsAndFallback`、`GraphemeTest::testStandalonePredicate`、`ParagraphGeometryTest::testSingleLineFastPathWithMultipleRuns` / `testLetterSpacingSkipsSingleLineFastPath`；`verify --tier=pr` 21/21、golden 36/36 逐字节不变。
- **表格交互帧去重建与 `Text::align()`**：① `TableBuilder` 去修饰壳——`Text` 格直接落 `width()`/`padding()`/`background()`，对齐改用新暴露的 `Text::align()`（`TextStyle` 早已有 `align` 且进排版键，只差控件写侧），行容器直接用 `Row` 的尺寸修饰；其余自定义 `cell()` 控件保留旧包装（可能自带尺寸语义）。TablePage 实测盒数 510→147，行区 `RenderProxy` 313→15。② 行底色（整行选中 / 悬停 / 斑马）移入 `RenderTable` 在行区子盒之下绘制，`TableChrome` 承载绘制配置；悬停与光标/焦点框经 `RenderTable::setHoverRow()` / `setFocusRects()` 直接改盒重绘，不再 `setState` 重建整表；`TableBox::updateRenderObject()` 在几何不变时就地复用盒（保住重排边界与层缓存），`RenderTable` 偏移存夹后值。③ `DeterministicMetricsProvider::advance()` 加两代有界缓存（原来 `intrinsicWidth` 每次整形）。实测（解释器 1200×800，TablePage）：悬停换行 7.4–8.2ms→0.34–0.44ms，换窗滚 400px 14.4–18.8ms→7.9ms，稳态滚 10px 持平，整页 golden 36/36 逐字节不变。判据：新增 `PaintPathTest`（悬停/光标移动重建 0·重排 0·盒同对象、几何变才换盒）与 `MetricsCacheTest` 宽度缓存、`TextStyleSpecTest`/`TextTest` 对齐轴；既有 `ChromeTest`/`DragSelectTest` 的斑马/拖选断言由行控件 mods 改为像素与盒绘制口径。
- **动态刷新率：平台刷新率驱动每窗帧周期与到期门控（Breaking：`Screen` 新增 `refreshRate(): ?float`，`FrameClock::STALL_MS` 移除、`FrameClock::advance()` 移除 `$suspendedMs` 参数）**：桌面不再固定 60Hz。① 三端桥新增 `drift_win_refresh_rate` / `drift_x11_refresh_rate` / `drift_macos_refresh_rate`（Win32 `MonitorFromWindow` + `EnumDisplaySettingsW`；X11 RandR CRTC mode 估算；macOS `CGDisplayModeGetRefreshRate` 回退 `NSScreen.maximumFramesPerSecond`），`0` / 非法值由 `Screen::refreshRate()` 归一为 `null`，帧时钟回退 60Hz；`Screen` 接口新增方法需三端实现与测试替身同步。② `FrameClock` 默认仍为 `FRAME_MS`（60Hz），新增 `setRefreshRate()`（1–1000Hz，周期变化清相位）与 `shouldAdvance($app, $now)`（急账立即；节奏帧须同时有欠账 `wantsFrame()` 且到点；无欠账清 `nextFrameAt`）；绝对时刻排程不变，卡顿阈值按 4 个当前周期缩放（冻结 500ms 仍绝对），模态挂起统一经 `noteSuspended()` 记账；`advance()` 把周期交给应用作帧预算，分阶段预算与异步任务泵按周期缩放。③ `EventLoop` 每秒重查每窗刷新率、等待取最急窗口；唤醒并派发输入后只有 `shouldAdvance()` 成立才 `advance()`，否则调内部接口 `Application::pump()`（`@internal`）只跑 IO / 任务 / 定时器（不重建、不排版、不绘制，也不记入帧追踪与阶段耗时）：定时器与异步不被高刷/别的窗叫醒延迟，低刷窗口不在高刷节奏下提前重绘，无欠账时定时器唤醒不产生空帧，泵内 `setState()` 按急账立即出帧；IME 同步只在渲染后做。④ 真 vsync（Win32 DXGI/DwmFlush、X11 Present、macOS CVDisplayLink）依赖 GPU/交换链，随 P4 延后；当前定时器路线 120Hz 以内可用，240Hz 有 1ms 级抖动。判据：新增 `RefreshRateTest`（周期/回退/相位/卡顿与预算缩放、120Hz 等待、早醒定时器只泵不画、无欠账定时器唤醒不跑空帧、泵内标脏立即出帧、144+60Hz 多窗各自到期）与 `RefreshRateCapabilityTest`（三端桥与 fake），既有 `EventLoopTest` 按「无视觉变更不产生空帧」更新。
- **修复 `quit()` 退出路径跳过窗口/后台的资源收尾**：`EventLoop::run()` 原先只在关窗路径（关窗请求 / 壳销毁）调 `willDestroy()`；`quit()`、平台 `Quit`、异常退出时仍存活的窗口被跳过 ⇒ 管线不 close（`SettleQueue` 在途项钉住死窗）、surface 不 release（A288「关窗随设备释放」在这些出口失效）。在 `EventLoop` 的 `finally` 里对仍在表的窗口统一补 `willDestroy()`，后台应用也一并收（幂等）；`WindowSet` 不再重复调后台的。判据：存活窗口 / 后台在 quit 后 `pipeline()->isClosed()`。
- **X11 语义树补读 parent 并加字段对账；激活载荷拒收坏 cwd**：① X11 `driftX11A11yPush()` 漏读语义节点的 `parent`（PHP 发的是父节点**数组下标**，下游再换成节点 id），默认 `-1` ⇒ 所有节点挂到窗口根，读屏看到一棵平铺树且 C++ 不报错；补上读取，并给 `cpp-bridge-check` 加 `cpp_bridge_a11y_common_fields()`——macOS / X11 两端 push 的 `a.get()` 键必须覆盖三端共同字段（含 `parent`），selftest 里两端漏读 `parent` 的变异都验红（`ScrollAxes` / `acceleratorKey` 等 UIA 专有字段不强制）。② `ActivationPayload::fromArray()` 对坏 `cwd`（数组 / 对象）原先静默转成字符串 `"Array"`，与「坏数据不当载荷直接丢弃」的约定不符；补 `is_string()` 校验与单测。
- **无障碍语义桥：macOS NSAccessibility 与 X11 AT-SPI 接入（Breaking：wire 事件 `uia-*` 统一改名 `a11y-*`）**：`WindowHost::pushSemantics()` 在 macOS 建 `NSAccessibilityElement` 代理元素树（角色映射、frame 转屏幕坐标、press / set-value 动作、状态 / 属性变更通知），在 X11 经 dlopen `libdbus-1.so.3` 连 AT-SPI 总线（`org.a11y.Bus.GetAddress` → `Socket.Embed` → 每窗口对象路径 + 节点对象，实现 `org.a11y.atspi.Accessible` / `Component` / `Action` / `Value` 与 `StateChanged` / `PropertyChange` / `BoundsChanged` / `ChildrenChanged` 事件；缺库或无会话总线时静默关闭）。三端动作回传统一发 `a11y-invoke` / `a11y-set-value` / `a11y-expand` / `a11y-scroll`，经各端 `translate()` 转成既有 `Semantics*Event`。新增 `drift_macos_a11y_push` / `drift_x11_a11y_push` / `drift_x11_a11y_available` 桥函数；`cpp-bridge-check` 对账 `SemanticsRole` 与两端角色映射表（双向封闭）。边界：AT-SPI 应用根未实现 `org.a11y.atspi.Application`，macOS `switch` 与 `checkbox` 共用 `NSAccessibilityCheckBoxRole`。**真机验收**：macOS VoiceOver / X11 Orca 人工门未跑（CI 只有编译门与协议单测，D-Bus 签名错误只能靠真客户端暴露）。
- **X11 桥：补 `XUnmapWindow` 声明**：`php_drift_x11_hide()` 调了未声明的 Xlib 函数（手写声明块只列实际用到的函数），Linux AOT 门报 `XUnmapWindow was not declared in this scope`；补上声明后三平台编译恢复。
- **零窗口后台循环（Breaking：`EventLoop::run()` 增第三参 `?Application $background`；`Platform::input(0)` 改为独立应用级队列，不再回落主窗；`Application` 新增 public `attachBackground()` / `tickBackground()` / `hasPolledAsync()` / `quit()`；`WindowSet` 新增 `background()`）**：循环不再以窗口表为唯一成员——`WindowSet::background($app)` 登记独立后台 `Application`（不建树不挂表面），零窗口或最后一窗关闭后循环继续：按 `nextDeadlineMs()` / `hasPolledAsync()` 计等待并跑 `tickBackground()`（IO / 任务 / 定时器泵，不排版不绘制），`Application::quit()` 进程级退出；无窗口且无后台成员 ⇒ `EventLoop::run()` 立即返回（不进无限等待）。应用级事件（托盘激活 / 菜单 / 无 hwnd 主题）走 `input(0)`，交后台应用（优先）或首个窗口应用；单实例激活载荷同口径。壳只叫醒不判退：Win32 最后一窗 `WM_DESTROY` 改 `drift::win32::requestWake()`（`io_wake` 新增 `requestWake()`，`wakePump(NULL)` 投线程消息；托盘事件 `hwnd = NULL`）、macOS `windowWillClose` 推 `wake` 事件并删 `g_quit` 且 `wait` 先 `ensureApp()`、X11 本就无自动退出。托盘 / 托盘菜单回调不再要求 `root !== null`，后台应用可注册 `commands()` 与菜单回调。`@api` 面：新增 `Application::quit()`、改 `EventLoop::run()` 签名；`model.md` 能力索引 / `platform-ports.md` / `app-anatomy.md` / `api-surface.json` 同步，可照抄的组合根 / 菜单 / 命令 / 退出接法见 `guides/background-app.md`。边界：后台应用不能同时 `attach()` 到窗口；运行中动态 `open()` 窗口与 Win32 零窗口主题广播不在本轮。
- **单实例激活载荷（Breaking：`SingleInstance::claim()` 增可选 `ActivationPayload`，`Application` 增 public `activateFromPayload()`）**：第二实例把 `args/cwd/token` 短寿命写入能力目录 mailbox，再请求已有实例前置；主实例在 `EventLoop` 唤醒时取走一次并回调 `onActivation()`。默认空实现，老应用零改动；`model.md` 能力索引与 `api-surface.json` 同步。
- **窗口生命周期（Breaking：`WindowHost` 新增 `hide()` / `focus()` 两个契约）**：三端桥补 `drift_*_hide` / `drift_*_focus`；Win32 隐藏走 `SW_HIDE`、聚焦在 `SetForegroundWindow` 被拒时闪烁，X11 走 `XUnmapWindow` + `_NET_ACTIVE_WINDOW`，macOS 走 `orderOut:` + `makeKeyAndOrderFront`。`Window` 增 `hide()` / `focus()` 组合根包装；`FakeWindowHost` 与三端能力测试记录调用。`api-surface.json` 基线同步。
- **平台桥：修 IME 转换层的顺序 / 坐标 / 选区问题**：macOS 组字中可打印键不再抢发 key 事件（避免第二键提交预编辑串），`setMarkedText` 按 `selEnd` 映射光标与左侧选区；Win32 高 DPI 下 `SetCaretPos` 用逻辑坐标、`ClientToScreen`/`IMECHARPOSITION` 用设备坐标，`rcDocument` 转屏幕坐标，建窗 caret 改合法透明位图并检查 `CreateCaret` 返回值；`TextDraft` 组字开始/取消打断撤销合并，每次 IME 提交独立成一步；组字中 Esc 只取消组字（表格不退出编辑）。新增 `TextDraftImeTest` 三条、`TextFieldImeTest` / `EditImeTest` Esc 用例与 `ImeProtocolTest` 桥锚点。
- **平台桥：修 X11 / macOS 的 IME 编译错误**：IME 合入时只在 Windows 本地编译，X11 / macOS 桥仅做静态锚点检查；CI 的 AOT 门实测两个 native 文件编译失败——X11 手写 Xlib 声明块缺 `XPointer` typedef，macOS `MacEvent` 的 IME 阶段字段与指针事件的 `int phase` 重名。分别补 `typedef char *XPointer;`、把 IME 字段改名 `imePhase`，三端 wire 口径不变。
- **修复输入空格"要等下个字才显示"（Breaking：`TextMetricsProvider::layout()` 与 `Paragraph::keyFor()` 增可选参数 `preserveTrailingWhitespace`）**：根因不在 IME 事件链，而在排版层——`TextLayout::trimWhitespace()` 对每一行都裁掉尾部空白，静态文本这样是对的，但编辑框复用同一几何后，用户刚打下的空格没有宽度、`caretX()` 也不推进，表现为"空格没上屏，输入下个字才跳"。定案：排版请求显式带 `preserveTrailingWhitespace`，编辑框（`RenderTextField` / `RenderTextArea` 与命中换算）传 `true`，只对**最后一行**保留尾空白（多行中间行的换行点空白照裁）；静态文本默认 `false`、几何零变化，缓存键加维度防串用。新增 `TrailingWhitespaceLayoutTest` 钉住两口径差异与多空格累加；IME 三组测试 21/21。
- **Windows IME 真机复核：组字起点多一根竖线**：`WM_IME_STARTCOMPOSITION` 里创建的是 1×1 **可见**系统 caret（原为了 `GetCaretPos` 有位置、避免候选窗贴屏幕左上角）；框架自绘预编辑串与插入符后，它在组字起点多画一根竖线，与末尾的框架 caret 并存（表格里两处分离，表单里恰好重合）。改用透明 2×2 caret 位图作锚点（Qt 同款）：`GetCaretPos` 仍有效、候选窗定位不变，可见竖线只剩框架那一根。新增 `ImeProtocolTest` 源码判据；`EditImeTest` 补真实拼音序列与竖线绘制位置（caretX 命中往返）判据。
- **平台完整性 S1：IME 框架自绘预编辑串（Breaking：`EditableText` 接口新增 `applyIme(ImeEvent)`；`TextChange` 新增 `Compose` 枚举值；`@api` 新增 `ImeEvent` / `ImePhase` 与 `TextDraft` 组字方法）**：三端桥统一把原生输入法回调译成 `type=ime`（`preedit` / `commit`，UTF-8 字节偏移）→ `ImeEvent`，经 `InputRouter` / `TextEditingBridge::dispatchIme()` 只投给焦点里正在编辑的 `EditableText`。`TextDraft` 持未提交组字区间：`committedText()` 去掉组字，`TextChange::Compose` 只重画不触发 `onChanged`，组字不进撤销栈，提交 `commitComposing()` 还原后走一次普通输入（长度上限 / 格式化 / 一步撤销），非 IME 编辑先取消组字，失焦按原样提交；`EditableTextState` / `TableState` 同口径收口。`TextFieldBox` / `TextAreaBox` / `InlineEditorBox` 传组字区间，`RenderTextField` / `RenderTextArea` 画 1px 底线。桥：Win32 读 `GCS_COMPSTR` + `GCS_CURSORPOS` 并把 `GCS_RESULTSTR` 改发 `ime commit`、`WM_IME_ENDCOMPOSITION` 发空 preedit；macOS `DriftView` 实现 `NSTextInputClient` + `firstRectForCharacterRange:`（`drift_macos_ime_set_caret` 接线，`MacosPlatform::imeCaret()` 不再 no-op）；X11 优先 XIM `XIMPreeditCallbacks`（不支持时回退 `XIMPreeditPosition` 系统自绘）。新增 `TextDraftImeTest` / `TextFieldImeTest` / `EditImeTest` / `ImeProtocolTest`；Windows 输入法已由用户真机验证可用（2026-12-21）；macOS / Linux 输入法人工门未做。
- **CI 探针：抓图兜底扩成三级并留逐路诊断**：`probe-window.py` 的 `capture()` 原先用 `alt["nonwhite"] > stats["nonwhite"]` 判断要不要接管，主路径 `BitBlt(GetDC)` 读到纯色块时 `nonwhite` 已满格，真正的文字只有几百像素，兜底永远不生效——表现为「非白像素 100%、1 色、抓图=BitBlt」的第 ③ 条假红。改为只看兜底自己的 `alt["ok"]` 后 CI 仍红，说明 `PrintWindow(2)` 在该 runner 上也读不到内容；现扩成 `PrintWindow(2)` → `PrintWindow(0)` → 屏幕 DC 直抓（只裁客户区，标题栏不算内容），任一级量出内容才接管，仍是白纸/纯色或抓图失败则保留主路径结论，判据阈值不变。每级都打印 `ok/非白/色数/接管`，下次 CI 能直接分清哪条路失败。新增 `--selftest-capture` 用合成像素走真 `capture()`，覆盖纯黑/全白主路径、flag=0 与屏幕 DC 接管、三路纯色、`ok=False`、主路径已画不空跑兜底（7/7）；`ProbeContentTest` 在 cp1252 下执行该自检。
- **评审收口二：渲染表面 / 设备收敛并接线关窗释放（Breaking：删除 `@api extension` 的 `RenderDevice` 与 `CanvasSurface::device()`，`RenderSurface` 增 `release()`）；三平台去重**：① A287 延后 GPU 后 `RenderSurface` 与 `RenderDevice` 几乎同形、`CanvasSurface` 只做逐条转发、`RenderDevice::isLost()` 零调用 ⇒ 把 `CpuRenderDevice`（持久后缓冲、损伤清屏、呈现、`RasterCache`）合并进 `CanvasSurface`（仍实现 `RenderSurface`，`@internal rasterCache()` 供量具 / 测试），`AppShell::willDestroy()` 调 `release()` 释放 Skia 画布并清空缓存，兑现「窗口关闭随设备释放」（A288；`api-surface.json` 基线同步）。② 三平台重复收口：`QueueInputSource` 取代三份逐行相同的 `Win32InputSource` / `X11InputSource` / `MacosInputSource`；`ModalTiming` trait 收拢三份相同的 `Dialog::modal()` 计时与 `consumeModalBlockedMs()`；`RgbaPresenter` 上提 `present()` 模板（校验 → 原生直贴整帧 / 损伤矩形 → RGBA 兜底），三个 Presenter 只留桥调用。③ 过期注释清理：`OverlayManager` 去掉已不存在的 `menu*` / `modal*` 兼容方法说明，`Application`「兼容门面」改为「公共门面」。新增 `CanvasSurfaceTest` 释放 / 关窗接线判据、`RenderSurfaceLifecycleTest`（原 `CpuRenderDeviceTest`）改按表面命名。
- **评审收口：GPU 主路径延后（A287）、过期像素基线刷新与桥侧字体缓存预算**：① 新增 A287——P2/P3 已收口（Scene + 损伤区、保留层、设备资源表、`RenderDevice` 契约），GPU 档只是同契约的另一执行档（`skia-gpu`），但 deps 关闭 Ganesh、无三平台交换链、CI 无 GPU，且 800×600 局部帧 1.1–2.5ms 无帧时证据 ⇒ P4 保留方向但**延后**，触发条件为真实帧时证据或 GPU 消费者；路线图 P1 状态改「已收口」、P4 改「延后」并同步 `rendering.md` 口径。② 刷新 `golden/widget` 与 `golden/custompaint` 两张过期基线（差异复核仅文字笔画，3855 / 964 px），`golden-raster.php --check` 恢复 45/45。③ `drift_skia.cc` 的 `g_typefaces`（64 条 LRU）与 `drift_text.cc` 的 `g_textFaces`（64MiB / 32 条 LRU，按字体文件长度记账，逐出时销毁 `hb_font_t` / `hb_face_t`）加预算，避免动态可变轴 / 多字体场景无限累积。④ `overview.md` 去掉「无增量布局与 damage rect」旧口径，`KeyResult` 注释去掉已过时的键盘缺口举例。
- **CI：verify 增加 deps 换包红窗守卫**：`paths-ignore` 只挡「只改 DEPS_VERSION」的提交，换包修复提交会同时改构建脚本而触发 verify，在 `deps.lock.json` 回填前误红；新增 `deps-state` 作业按文件内容比对，`gate-fast` / `gate-behavior` / `gate-full` 三作业在窗口内跳过，由 deps.yml 自己的 `version --check` 守，锁回填后自动恢复。
- **依赖包 deps-v4：显式打包并链接 HarfBuzz（修 Windows AOT LNK2019）**：deps-v2 同时裁掉 PDF 与 skshaper 后，`skia_use_harfbuzz = true` 不再把 HB 目标并入默认 `skia` 目标，本地旧包靠 PDF 子集才有 `hb_*`，CI 新包链接报 18 个未解析；`build-skia.sh` 按上游单文件 amalgamation `src/harfbuzz.cc` 独立编译 `harfbuzz.lib` / `libharfbuzz.a`（裁剪后唯一引用 harfbuzz 的 pdf 目标被关闭，GN 图里不存在该目标；v1 未裁剪时靠 pdf 依赖自动带出），不改 Skia 源码树，三平台工程链接清单补 `harfbuzz.lib` / `-lharfbuzz`，`Platforms.php` minLibs 10→11，工作流断言改为正判据，`DEPS_VERSION` 升 `deps-v4` 触发三平台重打包。另补 `text/features-ignored` 的诊断判据，`diagnostic-check` 9/9、unit 1666 全绿。
- **文本 / 布局分支 review 收口（Breaking：`ColorGlyphFace::colorGlyphLayers()` 的轮廓点改为 `[x, y, onCurve]`；字体匹配顺序按 CSS 规范调整）**：① `RenderWrap` 竖直 RTL 改为坐标镜像（先按 LTR 算完全部坐标再翻交叉轴，列推进方向一起翻，修掉竖直 Wrap 列仍从左起排），`Wrap` 补 `updateRenderObject()` + `RenderWrap::matchesConfiguration()` 盒复用；② `Paragraph::indexAt()` LTR 右缘浮点舍入夹到簇尾（与 `caretXInLine()` 互逆）；③ `DeterministicFontCollection` 改按 CSS Fonts 4 §5.2 匹配（字宽 → 倾斜 → 字重，400/500 特例与斜体/倾斜次选），可变面 `slnt` 取 fvar 轴负向极值、Normal 回默认值（去掉 `-12.0` 魔数）；④ 彩色字形轮廓保留 TrueType 点（`TtfFace` 删字体层扁平化），`RasterCanvas` 用 `Path::quadTo` 交给画布细分；⑤ 稳健性：`Normalization::equals()` 同串快路 / `composePair()` 去空表短路 / `readVarint()` 越界守卫，`TtfFace` 字形与轮廓缓存上限 + `ensureGlyf()` 否定缓存，无整形端口且 `features` 非空时记 `text/features-ignored` Diagnostic。判据：`DirectionalityTest` 补竖直 Wrap RTL 与盒复用、`ParagraphGeometryTest` 补右缘 1ulp 命中（变异回旧写法红）、`FontCollectionTest` 补 CSS 顺序、`TtfFaceColorTest` / `RasterCanvasColorGlyphTest` 按保留曲线更新并补二次曲线填充；unit 1665 / feature 1617 / smoke 463 全绿、lint 0/0、api-check 一致、doccheck / abi / cpp-bridge 绿。
- **文本线 P1 收口：UAX #15 规范化（`@api` 新增 7 条 / Breaking 0 条）**：新增 `Normalization::nfc()` / `nfd()` / `nfkc()` / `nfkd()` / `equals()` / `isNormalized()` 与 `NormalizationForm` 枚举；`@internal NormalizationData`（UCD 16.0.0 生成物，`tools/gen-normalization-table.py` 读 UnicodeData / CompositionExclusions / DerivedNormalizationProps；CCC 934 / DECOMP 2081 / COMPAT 3832 / COMPOSE 961，varint 差分编码），Hangul 音节按算法分解/合成、NFKD 先兼容分解再规范递归，`UnicodeData::decodeTable()` 暴露解码器。**规范化不接管渲染管线**：文本引擎保留原始字节偏移，HarfBuzz 靠 GPOS 定位 NFD 组合符，避免 ccc 重排打破 cluster 单调契约。判据 `NormalizationTest.txt` 全量 19971 行 / 439238 断言通过，变异自证（去掉 Hangul 分支）立刻红；unit 1660 / feature 1617 / smoke 463 全绿、lint 0/0、api-check 1552 条、doccheck / abi / cpp-bridge 绿、hello AOT 构建 18.4MB + 探针 5/5。
- **文本线 P1：彩色 emoji（Breaking：`FontManager` 接口新增 `registerFallback()`；`@api` 新增 4 条）**：新增 `@api ColorGlyphFace`（`colorFormat()` 报 `colr` / `cbdt` / `sbix` / `null`，`colorGlyphLayers(int)` 给 COLR v0 图层 = 调色板色 + em 空间闭合轮廓，`argb=-1` 用文字前景色）与 `@api FontManager::registerFallback()`（全局回退面追加到每条解析链末尾，主链缺字才落到它）。`TtfFace` 解析 COLR v0 基字形/层记录与 CPAL 调色板 0（BGRA）、`glyf` 简单/复合轮廓与二次曲线扁平化，轮廓按 gid 缓存；`RasterCanvas` 对彩色字形逐层 `drawPath` 填色，非 COLR 格式退回 `rasterizeGlyph()` 位图并按字体诊断一次；`AppScope` 把扫到的彩色字体自动挂全局回退链，Skia 后端按 `fontKey + glyphId` 原生画彩色字形（真机确认 ZWJ 家庭合成单一字形）。新增 `TtfFaceColorTest`（手搓最小字体）与 `RasterCanvasColorGlyphTest`（可控替身），扩展 `FontCollectionTest` 回退链；unit 1657 / feature 1617 / smoke 463 全绿、lint 0/0、api-check 1545 条、doccheck / abi / cpp-bridge 绿、hello 真机彩色 emoji 5/5。
- **文本线 P1：字体身份、样式匹配、TTC、可变字体、script 分段与整形请求（Breaking：`FontFace` 增 `width()`；`FontCollection::resolve()` / `faceFor()` 增字宽与显式轴坐标参数；`TextShapingPort::shape()` 改为收 `ShapeRequest`；`TtfFace::fromFile()` 增 `faceIndex` 且 `$family` 默认改 `null`；`BitmapFontFace::fromGlyphs()` 增字宽参数；`drift_text_shape()` 增 `features` / `script` 参数；`@api` 新增 8 条 / 改签名 5 条 / 移除误标私有 `TtfFace::$parsed`）**：`fontKey` 升级为 `ttf:<faceIndex>:<轴坐标>:<路径>`（轴坐标如 `wght=600,wdth=75`）；`TtfFace` 支持 TTC 集合（`fromFile(..., int $faceIndex = 0)` 解析 `ttcf` 目录、`faceCount()`）、`OS/2` `usWidthClass` → `FontWidth`（1–9）、`name` 表家族名、`fvar` 轴表（`VariableFontFace::axes()` / `withVariations()`：越界夹紧、默认值不入键、派生实例按坐标缓存），构造只读文件头与小表、cmap/hmtx 惰性读取；`FontLocator::faceFiles()` 扫描包内与系统字体目录全部字体面（含 TTC 每个 face），`AppScope::metrics()` 以真实家族名注册，`DeterministicFontManager::registerFile()` 落地。样式匹配：`FontFace::width()` 新增，`TextStyle` 增 `width` / `features` / `variations` 与 `withWidth()` / `withFeatures()` / `withVariations()`，`TextStyleSpec` / `TextStyleSetters` 增 `weight()` / `slant()` / `fontWidth()` / `features()` / `variations()`；`FontCollection::resolve()` / `faceFor()` 增 `FontWidth` 与显式轴坐标参数，排序键 =（倾斜匹配、字宽距离、字重距离、注册序），可变面按请求自动派生 `wght` / `wdth` / `slnt` / `ital` 坐标。整形请求收成 `ShapeRequest`（fontKey + 区间 + 方向 + `features` + `script`），`drift_text_shape` 增 `features` / `script` 参数；`DeterministicShaper` 按 `(face, bidi 级别, script)` 切 run（Common / Inherited 继承相邻强脚本）；新增 `@internal ScriptData`（UCD 16.0.0 `Scripts.txt` + `PropertyValueAliases.txt` 生成物，`tools/gen-script-table.py`，171 脚本 / 975 区间 / 3.3KB）与 `UnicodeData::script()`；HarfBuzz 桥补 `hb_buffer_set_script` / `hb_font_set_variations` / 特性列表，Skia 桥按 `makeFromFile(path, ttcIndex)` 或 `SkFontArguments` 应用集合下标与轴坐标。新增 `TtfFaceTtcTest` / `ScriptTest`，扩展 `FontCollectionTest` / `TextStyleTest` / `TextStyleSpecTest` / `TextShapingTest`；unit 1650 / feature 1617 / smoke 463 全绿、lint 0/0、abi-check / cpp-bridge-check 绿、hello AOT 构建 + 探针 5/5。
- **AOT / T2 真机复核**：`drift-build showcase --full` 581 文件全量编译（0 cached，288.4s，showcase.exe 19.8 MB）成功，新增的 Skia 区域裁剪桥在 Windows 全量编译与链接无回归；`probe-window.py showcase` 5/5（客户区 960×640、非白像素 38.9%、1084 色、DPI V2、关窗退出码 0）。
- **整页像素基线刷新**：36 页 `golden/page/*/expected.rgba.gz` 按新文本/渲染管线重生成。刷新前差异 579240 像素 / max Δ=246，人工复核差异图：全部集中在文字笔画与文字位置，少数页面有由文本宽度驱动的 1px 竖直分割线位移，图标、图片内容、配色与整块面板无变化；`golden --check --pages` 恢复 36/36 绿（PR 档 `pages` 门恢复）。
- **CI 判据对齐字体发现归属**：X11 接 Skia 链路判据去掉 C++ 桥里已退役的 Windows 专属头与 `/proc/self/exe` 字体定位锚点——字体发现与字形身份已归 PHP 的 `FontLocator` / `fontKey`（桥只按 `fontKey + glyphId` 画）；改守桥的 `fontKey` 入口、PHP 侧字体发现入口，并补两条反向判据拦住平台头或字体真值源搬回 C++。`verify workflows` 恢复绿。
- **文本字形身份分离与镜像归属（Breaking：`FontFace::rasterize()` 改为 `rasterizeGlyph(int $glyphId, float $pixelSize)`；`Glyph::$codepoint` 语义收口为源码位）**：`Glyph::$codepoint` 恒为源文本簇首码位（逻辑、未镜像、未 GSUB 替换，供断行 / 编辑 / 诊断），`Glyph::$glyphId` 是渲染字形号（后端只按它取字形）。RTL 镜像只做一次：有整形端口时由 HarfBuzz 自己做（`DeterministicShaper` 不再预镜像，送原文 + RTL 方向），逐码点回退在 `glyphId` 与步进上选镜像码位且仅当该面覆盖镜像字形——修掉 AOT 真机上 RTL 括号被二次镜像回原形的静默差异。`BitmapFontFace` 以码位作字形号、`NotdefFontFace` 恒 null、`TtfFace::rasterizeGlyph()` 反查 cmap（format 12 组区间 / format 4 段反推，结果记忆化）得代表码位后委托位图字形源（无码位映射的 GSUB 字形不画错字）；软光栅 `drawParagraph()` 与 `GlyphMask` 键改按 `fontKey|glyphId|pixelSize`。顺带把「字节逆映射」与「指针命中」拆开：`Paragraph::indexAt()` 仍是 `caretX()` 的字节逆映射（可落簇内字节，供 ligature 光标往返），新增 `Paragraph::hitTestIndexAt()` 按字形中点吸附到 cluster 边界（点「乙」右半落在字后而不是三字节汉字中间）；`RenderTextField` 删自写中点循环、`RenderTextArea` 一并改用新命中口，单行/多行与表格双击共用同一换算。新增 `TextShapingTest` RTL 端口用例、`BidiLayoutTest` 改判源码位与字形号、`ClusterCaretTest` 单字节中点；`DeviceResourcesTest` / `LayerRasterCacheTest` 计数面按 glyphId。
- **损伤区裁剪下沉画布与帧叠加按损伤裁剪（Breaking：`Canvas` 新增 `pushClipRegion()`；`DisplayList` 新增 `OP_PUSH_CLIP_REGION`，op 上界 20；`drift_skia_push_clip_region()` 新桥）**：新增 `Canvas::pushClipRegion(DamageRegion)`（与 `pushClip` 共用裁剪栈、`popClip` 弹栈；整帧只压栈不改裁剪，空区裁光）。`RecordingCanvas` 录新 op 并计入 `clipDepth`；`RasterCanvas` 实现为设备像素行掩码（与已有 `clipRows` 求交、外接框缩到并集）；`SkiaCanvas` 走 `SkRegion` 并集 + `clipRegion(kIntersect)`（变换模式退化为外接框裁剪）。`Scene::replay()` 局部帧改一次裁剪重放整张命令流（原按损伤矩形逐块重放）；`Frame::run()` 的 `afterPaint`（焦点环 + 调试叠加）在非整帧时按损伤裁剪，修掉半透明/抗锯齿叠加在持久缓冲旧像素上逐帧重复混合。`DisplayList::replay()` 嵌套守卫改静态计数（原 `$depth` 参数永远为 0），删除两个画布重复的 `$pictureDepth`。新增 `DamageClipTest`（并集/求交、命令流往返、Skia 桥打包、Frame 局部帧 afterPaint 不重复混合）；`DisplayListOpCoverageTest` 栈方法对账 8 个。
- **`TransformLayer::bounds()` 与 `replay()` 同序**：外接框按 offset → matrix → 合成平移计算（原先把 `offset+dx` 合并后乘矩阵，矩阵非空且带偏移/平移时与回放结果不一致）；`DisplayListBoundsTest` 补矩阵+偏移用例。
- **文本线 P1：UAX #9 双向文本与布局方向性（Breaking：`TextStyle` / `GlyphRun` 构造末尾新增参数、`TextShaper::shape()` / `TextShapingPort::shape()` / `TextKeymap::apply()` 签名变更、`drift_text_shape()` 增 `rtl` 参数、`WidgetModifiers::padding()` / `alignContent()` 与 `Align` / `Center::make()` 放宽为联合类型；`@api` 新增 24 条 / 改签名 9 条）**：新增 `@internal BidiData`（UCD 16.0.0 生成物，`tools/gen-bidi-table.py` 读 DerivedBidiClass / BidiBrackets / BidiMirroring，输入 sha256 记头；ASCII 128 字节直查，非 L 区间、括号、镜像用 varint 差分表，镜像两端 UTF-8 等长由生成器断言）与 `@api` `BidiResolver::resolve()` / `BidiResult`（单段落 UAX #9：P2/P3、X1–X10 显式栈与隔离、W1–W7、N0 括号栈 BD16、N1/N2、I1/I2、L1/L2；X9 删除字符级别记 -1）；官方 `BidiCharacterTest.txt` / `BidiTest.txt` 同版入库，`BidiTest` 全量通过。`TextDirection` 移到 `Geometry`（文本与布局共用）；`TextStyle` 增 `direction` 与 `withDirection()`，`GlyphRun` 增 `level`（glyphs 恒逻辑顺序）；`DeterministicShaper` 按（face、bidi 级别）切 run、RTL run 按 L4 镜像码位后送端口并反转回逻辑顺序、格式控制字符生成零宽占位；`TextLayout` 跨 span 解析全文 bidi，行内 `visualRuns()` 做 L1/L2 重排、`alignOffset()` 按方向处理 Start/End；`Paragraph` 的 `indexAt()` / `caretX()` / `selectionRects()` 改按视觉顺序与 cluster 区间映射。布局方向性新增 `@api` `EdgeInsetsDirectional` / `AlignmentDirectional` / `Directionality` 与 `BuildContext::textDirection()`：`Modifier` 方向化字段在 `Element::syncBox()` 用当前子树方向解析，`Align` / `Center` / `Stack` 对齐与 `Flex` / `Wrap` / `LazyList` / `LazyGrid` / `PopupPanel` 内边距接受方向化类型，`RenderFlex` / `RenderWrap` 在 RTL 下镜像主轴并从右缘起排、翻转垂直容器交叉轴；`Text` / `RichText` / `LiveText` / 输入框样式默认取 `Directionality`（`direction()` 可显式覆盖），`IconName::mirrored()` 在 RTL 互换左右箭头并由 `Icon` 应用；`EditableTextState` / `TextKeymap` 按方向镜像左右与词移动键，`RenderTextField` 改走段落视觉几何做插入符、选区与点击命中。新增 `BidiLayoutTest` / `DirectionalityTest`，`ModifierTest` 补方向化字段；`BidiTest` 跑官方全量用例。
- **Unicode 资源层统一与紧凑表编码**：新增 `@internal Unicode\UnicodeData`（`VERSION = '16.0.0'` 单一版本锚 + 属性查询入口：`lineBreakClass` / `lineBreakFlags` / `graphemeClass` / `graphemeIncb` / `graphemePict`），属性表迁入 `src/Text/Unicode/Data/`（`LineBreakData` / `GraphemeBreakData`），生成链抽 `tools/ucd.py` 公共库（两个 `gen-*.py` 只留属性解析，生成前校验版本锚），官方判据迁到 `tests/Data/UCD-16.0.0/`。表编码从 PHP 常量数组改为 varint 差分三元组 + ASCII 直查字符串（首次查询解码进静态数组缓存，之后与数组常量同速）：`LineBreakData` 2259 行 / 83KB → 83 行 / 29.6KB（表数据 6.6KB）、`GraphemeBreakData` 1136 行 / 44.6KB → 57 行 / 15.8KB（表数据 3.3KB），AOT 只读数据段按原始字节计。`LineBreaker` / `Grapheme` 改走 `UnicodeData`；`@api` 面不变，行为不变（官方字素 / 断行测试与真机探针全过）。
- **文本线 P1：UAX #14 完整断行（Breaking：删除 `Utf8::canBreakBetween()` / `Utf8::allowsLineBoundary()`；`@api` 新增 `LineBreaker` / `LineBreaks`）**：新增 `@internal LineBreakData`（UCD 16.0.0 生成物，`tools/gen-linebreak-table.py` 读 LineBreak / DerivedGeneralCategory / EastAsianWidth / emoji-data，LB1 在生成期解析；主表非 AL 区间 + ASCII 直查，引号 Pi/Pf、东亚宽、未分配 emoji 走 FLAGS 位掩码）。新增 `@api LineBreaker::scan()` 返回逻辑顺序可断字节偏移与强制断点（先按 LB9/LB10 折叠基字单元，再逐条套 Unicode 16.0 的 LB4–LB31），`hasHardBreak()` / `isHardBreak()` 供排版快路与跳过换行符。`TextLayout::breakLines()` 改为消费断点偏移：强制换行（BK/CR/LF/NL）不进入行内容、CRLF 只算一次、单行放得下且无硬断不建断点表；省略号 / 对齐 / 行高不变。删除 `Utf8` 的两张禁则表与断行谓词（断行规则只此一处），U+2028 / U+2029 由软换行空白改为强制换行。新增 `LineBreakTest` 跑官方 `LineBreakTest.txt`（16000+ 用例）加应用侧用例；`GraphemeLineBreakTest` 夹具的 cluster 字节长度修正为 5。`@api` 面新增 5 条 / 删除 2 条。
- **渲染重绘架构第五批：设备资源表与字形 / 图像 / 路径缓存（A57）**：`RasterCache` 升级为设备级光栅资源表（仍归 `CpuRenderDevice`，窗口关闭随设备释放）：层瓦片 / 字形掩码 / 图像 / 路径四类共享 32MiB 字节预算与全局 LRU，类条目上限 64 / 4096 / 64 / 512，新增分类命中 / 未命中 / 逐出统计；`@internal DeviceResource` 统一 `bytes()` 与 `release()`。字形：`GlyphMask` 按 `fontKey + glyphId + codepoint + 像素字号` 缓存覆盖率掩码并预摊非零墨点表（颜色不参与键，换色复用；命中只遍历墨点、内联 source-over，与直画逐字节同式；软光栅同字形同字号只光栅一次，层瓦片离屏光栅共用同一表；Skia 字形掩码沿用引擎内部 strike cache）。图像：软光栅 `ImageTile` 按 `图像身份 + 源区 + 目标设备尺寸` 缓存最近邻采样后的紧凑 RGBA，不透明快路整行切片，与直画逐字节相同；Skia `ImageResource` 把 `SkImage` 句柄归设备表，淘汰 / 清空调新桥 `drift_skia_release_image()`，删除桥侧进程级 64MiB LRU。路径：`Path::signature()` 提供改动即失效的命令表指纹；软光栅 `PathGeometry` 缓存设备空间扫描线跨度表（填充与描边对称差统一成每行像素区间，裁剪在绘制时夹取），Skia `PathResource` 用新桥 `drift_skia_store_path()` / `drift_skia_draw_stored_path()` / `drift_skia_release_path()` 跳过每帧打包与 `SkPath` 重建；超预算或未配资源表时退回原直画路径。新增 `DeviceResourcesTest` 覆盖字形 / 路径 / 图像缓存像素与直画逐字节一致、颜色 / 裁剪 / 平移复用、就地修改失效、跨类共享预算 LRU、Skia 设备隔离与句柄释放；`LayerRasterCacheTest` 改按资源类断言。`@api` 面不变。
- **渲染重绘架构第三批：层内容光栅缓存与局部更新帧成本量具（Breaking：`Canvas` 新增 `drawPicture()`；`@api` 新增 `DisplayList::id()` / `bounds()` / `isSelfContained()` 与 `Layer::bounds()`）**：新增 `@api extension` 方法 `Canvas::drawPicture(DisplayList)`（`RecordingCanvas` 录 `OP_DRAW_LIST` 引用，`PictureLayer::replay()` 改走它），`DisplayList` 新增不可变身份 `id()`、保守外接框 `bounds()` 与自足判定 `isSelfContained()`（含 `OP_DRAW_LAYER` 活层引用或 `OP_BLUR_BACKDROP` 背景采样 ⇒ 不缓存），`Layer` 及六个层子类新增 `bounds()`（组并集 / 透明度 0 为空 / 变换平移与矩阵 / 裁剪求交 / 路径裁剪保守取子层）。设备侧新增 `@internal` `RasterCache` / `RasterTile`（归 `CpuRenderDevice` 持有，随设备释放；默认 32MiB / 64 条 LRU，单瓦片 ≤ 1M 像素）：键 `<内容id>@<dx0,dy0,dw,dh>@<dpr>`，首次只登记、第二次才光栅成位图；`RasterCanvas::drawPicture()` 未命中直画时把平移吸附到设备像素网格（`round(offset·dpr)/dpr`），位图按零偏移设备网格光栅、回放偏移 `(-dx0/dpr, -dy0/dpr)`，命中按预乘 source-over 合成（不透明整行切片一次拼接）与直画逐字节等价；`SkiaCanvas::drawPicture()` 走新桥 `drift_skia_canvas_snapshot_image` / `drift_skia_draw_layer_image` / `drift_skia_release_layer_image`（`SkImages::RasterFromPixmapCopy` 保留 alpha，1:1 nearest 合成），缓存淘汰与设备释放调 `drift_skia_release_layer_image`。`RasterCanvas::clearRegion()` 与 `blitTile()` 改按行切片一次拼接（小损伤区逐像素原地写），消除整画布逐行拷贝。第三方 `Canvas` 实现需补 `drawPicture()`；`@api` 面新增 5 条；新增 `LayerRasterCacheTest`、`DisplayListBoundsTest`、`RetainedLayerRasterTest` 与量具 `tools/local-frame-cost.php`（整帧 / 局部损伤 / 层缓存动画 / 滚动帧 + `--check` 确定性不变量）。
- **渲染重绘架构第二批：保留式图层树与真离屏层（Breaking：`Canvas` 新增 `drawLayer()`；`RasterCanvas` 离屏层改为真离屏；`Modifier::diff()` 把 `transform` 归合成维）**：新增 `@api` 抽象 `Rendering\Layer` 与 `PictureLayer` / `GroupLayer` / `TransformLayer` / `OpacityLayer` / `ClipRectLayer` / `ClipPathLayer`（属性可变，回放读当前值；`containsOp()` / `countOp()` 计入层自身发出的 op）；`Canvas::drawLayer()` 在 `RecordingCanvas` 录 `DisplayList::OP_DRAW_LAYER`（op 上界 19），`RasterCanvas` / `SkiaCanvas` 直接展开回放，`DisplayList::replay()` / `containsOp()` / `countOp()` 递归层。`RasterCanvas::pushLayer()` / `popLayer()` 改为真离屏：层内先画进独立缓冲，弹出时整层按 alpha 预乘 source-over 混合（重叠子不再双乘变淡），`CanvasCapabilities` soft-raster `OP_LAYER` 升 `exact`。`RenderBox` 合成槽住 `TransformLayer` → `OpacityLayer` → 内容 `PictureLayer`：`applyCompose()` / `applyTransform()` 就地改层字段，仅恒等 ↔ 非恒等切换才失效外层边界缓存（变换/透明度动画不重录外层）；`Modifier::diff()` 把 `transform` / `transformCentered` 归 `DIFF_COMPOSE` 并让 `applyTransform()` 补 `bumpPaintEpoch()`；`RenderBox::paint()` 裁剪改为 `ClipRectLayer` → `PictureLayer`；`LayerCache` 持有稳定 `PictureLayer`，新增 `beginRecordQuiet()` / `endRecord(..., bool $replay)` / `pictureLayer()` / `recorder()`。第三方 `Canvas` 实现需补 `drawLayer()`；`@api` 面新增 12 条；`golden/opacity` 按真离屏语义更新。新增 `RetainedLayerTest`，`AnimatedOpacityTest` 改判为不重录，`DisplayListOpCoverageTest` 上界改 `OP_DRAW_LAYER`。
- **渲染重绘架构第二批：自动 relayout boundary 与局部布局帧（A54）**：`RenderBox::layout()` 末尾按入参约束判定重排边界（根 / 父给紧约束 / 两轴显式尺寸；有基线的文本盒不作边界），`markNeedsLayout()` 只上传到最近边界并登记进 `Pipeline` 脏表（`noteLayoutDirty()` / `hasDirtyLayout()` / `takeDirtyLayout()` / `forgetLayoutDirty()`），`Frame::run()` 只在首帧 / 根约束变 / 结构变化 / 约束反馈轮 / 自校验开启时整树重排并回退整帧，其余只排脏边界（`RenderBox::layout()` 顶层入口收口脏边界，直调路径同样生效）。边界用上次入参约束（`rawConstraints()`，修饰收紧前）重排，尺寸真变才上传父；局部布局帧的损伤只登记尺寸变化盒的旧/新外接框（`setOffset()` 失效外层层缓存，`Element::syncBox()` 换盒时旧盒 `noteReplaced()` 标 detached 并撤掉脏登记，避免旧盒重排覆盖复用子盒的偏移）。新增 `RelayoutBoundaryTest` 覆盖边界判定、单点局部重排与像素逐字节一致、边界尺寸上传父。`RenderBox::noteReplaced()` / `rawConstraints()` 与 `Pipeline` 脏表方法均为 `@internal`，`@api` 面不变。
- **渲染重绘架构第一批：每帧不可变 `Scene` + 损伤区 + CPU 档 `RenderDevice`（Breaking：`RenderSurface` / `SurfacePresenter` / `SurfaceCanvas` 契约变更）**：`Frame::run()` 先把主树与浮层录成一张 `DisplayList`（`RecordingCanvas`），连同本帧损伤区构成不可变 `Scene`，再 `Scene::replay($canvas)` 回放到表面；局部帧按每个损伤矩形裁剪重放，未损伤像素保持上一帧。新增 `@api` 值对象 `Geometry\DamageRegion`（窗口逻辑坐标，最多 4 块、重叠合并、超过收敛为外接框、`full` 标记整帧）与 `Rendering\Scene`；`Core\Pipeline` 增损伤登记（`noteDamage()` / `noteFullDamage()` / `takeDamage()`，布局帧 / 浮层 / 背景效果 / 整帧合成一律回退整帧）。`RenderBox` 在 `setOffset()` / `setBase()` / `layout()` / `applyCompose()` / `applyTransform()` / `markPaintChanged()` 登记窗口逻辑坐标视觉外接框（盒矩形 + `Modifier::paintBounds()` 阴影描边外扩 + `paintOutset()` 自绘外扩；被裁剪祖先按 `clipsContent()` 求交；遇浮层根或非盒祖先回退整帧），`Rect` 新增 `union()`、`Scale` 新增 `outwardRect()`。新增 `@api extension` 接口 `Rendering\RenderDevice`（`profile/capabilities/resize/setBackground/needsFullFrame/beginFrame/endFrame/discardFrame/isLost/release`）与 `@internal` `CpuRenderDevice`：持一张跨帧持久后缓冲，`beginFrame($timestampMs, ?DamageRegion)` 只清损伤区底色（首帧 / resize / 换底色 / 丢弃后重建 / 布局帧整幅清屏），`endFrame()` 把物理像素损伤矩形交给 Presenter；`CanvasSurface` 改为薄适配（`device()` 暴露设备）。`RenderSurface` 新增 `capabilities()` / `supportsDamage()`（本帧能否局部重绘；设备需整帧重建时返回 false）并把 `beginFrame()` 改为 `beginFrame(float $timestampMs, ?DamageRegion $damage = null): Canvas`；`SurfaceCanvas` 新增 `clearRegion(Rect $rect, Color $color)`（替换写，不受裁剪影响；`RasterCanvas` 预乘替换、`SkiaCanvas` 走新桥 `drift_skia_clear_rect`）。`SurfacePresenter::present()` 尾参新增 `?Rect $damage = null`（物理像素；`null` = 整帧，零面积不贴屏），Presenter 不再释放画布（由设备 `dispose()`）；Win32 / X11 的 Skia 直贴按损伤矩形走新桥 `drift_win_present_skia_rect` / `drift_x11_present_skia_rect`，macOS 与软光栅仍整帧贴。`RecordingCanvas` 构造新增 `$flattenLists`（测试录制面展平子流），`DisplayList` 新增 `appendFrom()` / `containsOp()`（存在 `blurBackdrop` 时局部帧回退整帧）。第三方 `RenderSurface` / `SurfacePresenter` / `SurfaceCanvas` 实现需按新签名补齐；`@api` 面新增 `DamageRegion` / `Scene` / `RenderDevice` 及 `RenderSurface::capabilities()` / `supportsDamage()` / `SurfaceCanvas::clearRegion()`，`RenderSurface::beginFrame()` 改签名。
- **词边界按字素簇扫描**：`TextBoundary` 的 `at` / `endingAt` / `firstAtOrAfter` 此前按码位扫描，组合字素的基字与变音符可能分属不同词类（中=CJK、U+0301=LATIN），词边界从字素中间劈开——从 mark 处双击只选半个音标、Ctrl+← 落进簇内。现改为按 `Grapheme` 簇返回单元（簇首定类、整簇进出），四个公开算法主体不变；单码位字素与预组合字符（café 的 é）行为逐值不变。新增 `GraphemeWordBoundaryTest` 用分解形式组合字素验证四方法不裂簇；变异自证有效。
- **caret 与命中按 cluster 区间细分**：`Paragraph::caretXInLine()` 与 `indexAt()` 此前只认字形左缘 / advance 中点，一个字形覆盖多字节（ligature、组合字素）时光标落不进区间内部、点击也命不中该字节。现按字节在 cluster 区间的比例于字形 advance 上线性插值，两法严格互逆；单字节簇与零宽 mark 退化为吸附簇首，不除零。新增 `ClusterCaretTest`（可控字形序列、往返互逆、零宽不崩）；两项变异自证有效。
- **断行与省略号回退按字素收敛**：`TextLayout::breakLines()` 登记断点前先问字形边界是否为字素边界——相邻字形 cluster 区间首尾相接才断，簇内重叠（组合重音、ZWJ emoji 摊成多字形）不登记，避免把基字留在上一行、重音甩到下一行行首。省略号截断的回退改为整字素一起退，不再留下孤立基字或孤立 mark。新增 `GraphemeLineBreakTest` 用可控字形序列验证簇内不断、簇间断、省略号整簇退；变异自证两项均有效。
- **字体回退单位从码位上移到字素**：`DeterministicShaper` 先按 `Grapheme` 边界分组，再整字素选面——取回退链上第一个覆盖整组的面，没有则退回基字面；基字与 mark 不再被切到不同 run，HarfBuzz 的 mark 定位与连字得以在同一面内生效。单码位字素维持原有选面与 run 切分；端口不可用时的逐码点度量回退不变。新增 `GraphemeFallbackTest` 用可控覆盖面验证整字素同面、链首优先、无整组覆盖时退回基字与相邻 run 各自整形。

- **文本整形端口：HarfBuzz 做同面内 GSUB/GPOS，不可用退回逐码点**：新增 `@api extension` 接口 `TextShapingPort`（`shape(string $fontKey, string $text, int $start, int $length): list<ShapedGlyph>`，度量是字体单位）、值对象 `ShapedGlyph` 与 AOT 实现 `NativeTextShaping`（调新桥 `drift_text_shape()`）；`DeterministicShaper` 构造新增可选 `?TextShapingPort`（默认 null 保持逐码点），给了端口且 face 是 `ttf:` 面时按 run 整形：kerning、ligature、mark 定位生效，字体单位按 `unitsPerEm` 换算成逻辑单位，cluster 区间由相邻字形推导（同 cluster 共享终点），`codepoint` 取 cluster 起点；端口返回空、cluster 越界或不在码位起点时退回逐码点。新 C++ 桥 `cpp-src/skia/drift_text.cc` + `drift_text.stub.php` 手写 HarfBuzz 最小 C 声明（HarfBuzz 符号静态并入 `skia.lib`，deps 不打包 `hb*.h`），按 `fontKey` 打开并缓存 `hb_face_t` / `hb_font_t`，强制 LTR，返回每字形 20 字节二进制；`DRIFT_TEXT_SHAPE_TRACE=1` 写整形诊断；解释器替身 `tools/fakes/text.php`。`AppScope::metrics()` 在桥存在时注入 `NativeTextShaping`。
- **文本中立字形：`fontKey` + `glyphId` 过桥，后端不选字体（Breaking：`FontFace` 接口新增方法、`Glyph` 构造签名、Skia 桥签名变更）**：字体发现与字形解析归文本系统。`FontLocator::fontFiles(?string $exeDir = null)` 先找包内 `fonts/`（Noto Sans SC 常规 / 粗体），再按平台取系统字体（拉丁面与 CJK 回退面、各含常规与粗体，只收单 face TTF/OTF）；`AppScope::metrics()` 把找到的文件逐个注册为 `TtfFace`，一个都找不到才退回内置位图面并记 Diagnostic；`DRIFT_DISABLE_BUNDLED_FONTS` / `DRIFT_DISABLE_SYSTEM_FONTS` 改由 PHP 读取。`FontFace` 新增 `fontKey(): string` 与 `glyphId(int $codepoint): int`（`TtfFace` 返回 `ttf:<路径>` 与 cmap 字形号并公开 `glyphId()`；位图面返回 `bitmap:*` 与码位本身；兜底面 `notdef` 与 `0`），`Glyph` 增 `glyphId`（构造第 2 参）。`SkiaCanvas::drawParagraph()` 每 run 传 `fontKey + glyphId + 位置`，`drift_skia_draw_glyphs(int $canvas, string $fontKey, float $fontSize, int $rgba, string $data, int $count)` 按 `ttf:` 打开并缓存 `SkTypeface`，直接用给定字形号提交 `SkTextBlob`，不按 `family / bold / codepoint` 选面或回退，`glyphId = 0` 不画；删除 `drift_skia_font_ready()` 与桥内整套字体探测，`SkiaCanvas` 不再做缺字警告。第三方 `FontFace` 实现需补 `fontKey()` / `glyphId()`，直接构造 `Glyph` 的代码需按新签名传字形号。

- **文本布局 DPR 无关与 SurfaceCanvas 契约（Breaking：文本/布局公开签名去掉 `Scale`，画布上屏契约收口）**：`TextShaper::shape()`、`TextMetricsProvider::layout()` / `layoutSpans()` / `advance()`、`Paragraph::keyFor()` / `keyForSpans()`、`RenderTextField::offsetAtX()` 去掉 `Scale` 参数，排版与度量统一在逻辑单位完成，缓存键变为 `(text, style, maxWidth)`，跨 DPI 复用；设备像素换算只留在绘制侧。`Glyph` 增 `clusterEnd`（`clusterEnd()`）表示字形在源文本里的字节区间，`Paragraph::caretXInLine()` 按区间吸附，不再依赖设备像素取整。新增 `@api extension` 接口 `SurfaceCanvas extends Canvas`（`isValid()` / `nativeHandle(): ?int` / `toRgba()` / `dispose()`），`SkiaCanvas` / `RasterCanvas` 实现它；`SkiaCanvas::handle()` 改名 `nativeHandle(): ?int`；`SurfacePresenter::present()` 与各平台 Presenter 只认 `SurfaceCanvas`，删除 `instanceof SkiaCanvas / RasterCanvas` 分派与未知画布诊断。第三方 `Canvas` 实现若需上屏须实现 `SurfaceCanvas`，自定义文本后端需按逻辑单位塑形并填 `clusterEnd`。
- **能力表按 profile 声明（Breaking：`Canvas::capabilities()` 返回 `CapabilityTable`）**：`CanvasCapabilities` 从「Raster / Skia 两列布尔 + 位掩码」改为 `PROFILES`（`soft-raster` / `skia-cpu` / `skia-gpu` 三个 profile，逐 op 登记 `exact` / `approximate` / `unsupported`）加 `NOTES`；新增 `CapabilityLevel` 枚举与 `CapabilityTable` 值对象（`level()` / `supports()` / `isExact()` / `fingerprint()` / `equals()`），`CanvasCapabilities::forProfile()` 取表，未知 profile 抛异常。删除 `CanvasCapabilities::CAP_*` / `SEMANTICS` / `ALL_MASK` 与 `RasterCanvas::supportedCapabilities()`；`RecordingCanvas` 构造参数改为 `?CapabilityTable`（默认 `soft-raster`），`LayerCache` 按能力表指纹判定是否重录；`ShadowPainter` / `RenderImage` 改查 `supports()`。`skia-gpu` 目前只声明档位，未启用（deps 未开 Ganesh）。
- **删除零消费者 `AsyncView::widget()` 兼容别名（Breaking，A212）**：`AsyncView` 本身是 Widget，直接当子控件挂即可；预览期调用点已清零（框架、示例、文档均无调用），按 A212 失效条件直接删除，不发弃用通知。`AsyncViewTest` 去掉别名路径。
- **X11 IME 组字走 XIM，修正 `XEvent` 字段错位（A275）**：X11 编辑态（`imeCaret` 可见）建 XIC，`XNextEvent` 后 `XFilterEvent` 过滤组字中的键，KeyPress 经 `Xutf8LookupString` 取提交串（多字符提交串暂存为 `char` 事件，`XBufferOverflow` 按所需字节重试）与键名；预编辑串与候选窗由 XIM 输入法自绘，不新增 `ImeEvent` / `TextDraft` 组合区间。`XOpenIM` 前先 `setlocale(LC_CTYPE, "")` + `XSetLocaleModifiers("")`（PHP 进程默认 POSIX locale 下必返 null），spot 坐标缓存避免每帧重发 XIM 协议消息；无 XIC / 无输入法服务器（Xvfb 门）退回 `XKeycodeToKeysym` 键位表（含 Shift / CapsLock）。顺带修正 `union XEvent` 漏写 `root`（key / button / motion）与 `event`（configure）导致字段整体错位 8 字节（真实键鼠事件的 `state` / `keycode` / `button` 与 `x` / `y` 此前读错），探针 `probes/linux_x11/send_input.py` 同步改到真实偏移。

## v0.2.0（2026-12-18）

- **PageHost 懒挂载（A271，Breaking：首帧只挂当前页）**：`PageHostState` 只为访问过的页建槽（按路由表顺序、Key 稳定），未访问页不调工厂、不构造、不挂载，首帧只付当前页成本；访问过的页仍走 `Offstage` 保活。`PageHost` 页的 `initState()` 改为首次进入才跑（`onActivate()` 语义不变：首次可见跑一次），未访问页的挂载异常推迟到首次进入才出现。`Offstage` / `TabView` 语义不变。
- **删除零消费者 `Locale::isRtl()`（Breaking，A129）**：RTL 已裁决不做，`isRtl()` 在框架与示例中零消费者（仅单测调用），按「零消费者不预留」删除 `Locale::isRtl()` 与 `RTL_LANGUAGES` 表；真做 RTL 时按 A129 的方向化类型 + 布局期解析重做，不复活这个只按语言级判的辅助方法。
- **IME 光标坐标契约修正（A270，Breaking：`EditableText::caretRect()` 语义）**：`EditableText::caretRect()` 改为返回**窗口逻辑坐标**，由各实现自己找到编辑盒并加绝对原点（`EditableTextState::windowRect()` 走 `RenderBox::absoluteOrigin()`；`TableState` 对行内编辑盒同法），`TextEditingBridge::imeCaretRect()` 只投影成 `[x, y, h]`，不再按焦点元素 `effectiveBox()` 猜锚盒。修复带 `label` 的 `TextField` / `TextArea` IME 候选窗纵向偏一个 label 高（实测 `[77, 28, 16.8]` → `[77, 46.4, 16.8]`）；`CoordinateChainTest` 改为精确坐标并补带 label 的 `TextArea`。第三方 `EditableText` 实现需自行加绝对原点。
- **Table 热路径优化与分层守卫（A269，无公开面变更）**：选区命中索引化——`TableRange` 构造时建归一化键集 `rowSet` / `colSet`，`TableSelection::has()` / `covers()` 由线性扫变 O(1)（2 万行全选 × 400 次 `covers()` 实测 87.3 ms → 0.23 ms）；选择语义改吃 `TableModel` 按需取行 key（`TableGridPicker`；非 Shift 点击不再摊平整份行序，`TableClipboard::anchorAt()` / `pasteAnchor()` 直接按下标取），`TableSpec` 预存 `columnKeyList` 与 `columnKeys` 下标映射；`TableBuilder` 一帧只取一次交互态快照与主题（不再每行 / 每格问 `TableHost`）；编辑会话存活校验只在声明变化 / 新开会话时做（打字不再每键全表扫），`isEditingCell()` 复用 `TableEditSession::matches()`；清理死接口 `TableHandlers::none()` / `TableSpec::columnCount()` / `TableHost::focusedCell()`；新增 `TableValueObjectsTest` / `TableLayeringTest`（Builder 不引用 `TableState`、`TableHost` 唯一实现、`TableSpec` 无闭包字段）。
- **Table 重设计第二阶段：交互值对象 + 剪贴板纯函数 + 渲染外置（A268，无公开面变更）**：`TableState` 从"什么都干"拆成编排层 —— 交互状态收进值对象 `TableCursor`（光标三元组与夹取）、`TableRowDrag`（拖动锚点 / 当前格 / 起判阈值）、`TableColumnDrag`（列宽拖拽临时量与分割线高亮）、`TableEditSession`（编辑格 key / 草稿 / 原文本 / 文字拖选），剪贴板计算收进纯函数 `TableClipboard`（`selectionAsTsv()` / `selectedCellKeys()` / `parseTsv()` / 行序与落点），渲染收进 `TableBuilder`（只看 `TableSpec` + `TableGeometry`，经内部接口 `TableHost` 查询交互态与回发指针 / 悬停 / 排序 / 调宽事件）；`TableState` 只剩滚动、几何缓存、输入路由与事件分发。`TableStateSelection` / `TableStateEdit` 两个 trait 退役（方法并入 `TableState`，状态改由上述值对象持有）。
- **Table 重设计第一阶段（A268，Breaking：`Table::keyOf()` 删除，改用 `keyField()` / `TableModel`）**：数据源从裸 `$rows` + 身份闭包改为 `TableModel`（`rowCount()` / `rowKey(int)` / `rowAt(int)`，对标 Qt `QAbstractItemModel` / Swing `TableModel` / GTK `GListModel` / Flutter `DataTableSource`）；数组行用默认 `ArrayTableModel`，`Table::make($columns, $rows)->keyField('id')` 等价旧写法，自定义数据源传 `TableModel` 或 `->model($model)`。`TableSpec` 成为一帧一份的只读快照（`Table::toSpec()`，按 `Table` 实例缓存），`TableContract::assert()` 从 `TableState::build()` 热路径挪到快照构造；8 个事件闭包收进 `TableHandlers`（`Table::handlers()`），快照内不再有任何闭包字段。删除 22 个与 setter 1:1 的纯转发 getter（`columnList()` / `rowList()` / `rowHeightPx()` / `keyMapper()` / `sortState()` / `selectionModeValue()` 等），改读 `TableSpec` 字段；`TableState` / `TableStateEdit` / `TableStateSelection` 统一经 `spec()` + `handlers()` 取事实。`@api` 面：`Table::make()` 第二参放宽为 `array|TableModel`，新增 `@api` 接口 `TableModel` 与实现 `ArrayTableModel`。
- **Widget 层命名空间按族与角色归组（A267，Breaking：命名空间变更）**：`src/Widget/` 根目录只留通用控件与核心机制（`Widget` / `Element` / `State` / `BuildContext` 等），专门族与角色进子命名空间 —— 时间值对象 `LocalDate` / `LocalTime` / `LocalDateTime` / `YearMonth` / `DateFormat` 下移 `Drift\Text`；`Drift\Widget\Semantics`（语义协议）、`Drift\Widget\Interaction`（交互协议，并入原 `Drift\Widget\Drag` 的 `Draggable` / `DragTarget`）、`Drift\Widget\Animation`（`Curve` / `AnimationController` / `AnimatedScalar` / `AnimatedBox` / `AnimatedOpacity` + State）、`Drift\Widget\Picker`（`DatePicker` / `DateTimePicker` / `CalendarPickerState` / `CalendarView` / `TimeView` / `PickerPanelSignal`）。控件层仍平铺（与 Flutter / Swing / JavaFX 同形），分组规则与登记表由 `WidgetNamespaceTest` 守；`api-surface.json` 用短名做键，无快照 diff；应用侧只需改 `use` 行。
- **平台桥与渲染口径 review 修正（A266）**：X11 XDND 读类型列表改用规范属性 `XdndTypeList`（`XdndEnter` 的 `data[1]` 高字节是版本、bit0 是「超过三种类型」标志而非属性名），源类型超过三种且 `text/uri-list` 排在前三种之后时不再误判拒收；`SurfaceProfile::$opArea` / `addOp()` 与 M4 的 `ms/Mpx` 统一按设备像素口径说明（dpr≠1 读数比逻辑口径小 dpr²，跨 dpr 比较先乘回 dpr²）。
- **画布长度量口径修正（A265，Breaking：`Canvas` 语义）**：`Scale` 新增 `deviceLength(float $logical): float`（只乘 `dpr`，不偏移不取整），圆角半径、描边宽度、字号、阴影四量、模糊、渐变半径、虚线统一经它换算；两个后端的画布实现不再有裸 `* $dpr`。此前 `drawRect` 的 `$radius` 与 `drawRect` / `drawEllipse` / `drawLine` / `drawPath` 的 `strokeWidth` 未乘 `dpr`（dpr≠1 时边框与圆角缩水 1/dpr，与 `Shadow::$cornerRadius` 不一致）；两个后端口径相同所以 conformance 与 dpr=1 golden 都未发现。`Canvas` 类注释写明单位契约（矩形/坐标是逻辑坐标，长度参数是逻辑长度），删除「描边宽度不乘 dpr」的旧说法。dpr=1 逐字节不变（36 页 golden 全绿）；第三方 `Canvas` 实现需把长度参数乘 `dpr`。
- **平台桥 review 修正（A264）**：X11 `php_drift_x11_wait()` 跳过壳内已消化的 `noop` 事件（XDND 悬停 / 滚轮 release / `MapNotify` 等不再把事件循环当帧唤醒，整段等待共用一个截止时刻）；X11 `alert()` / `confirm()` 与崩溃弹框的 zenity 分支补 `--no-markup`（`&` `<` `>` 不被 Pango markup 吃掉或让助手报错）；macOS `NSAlert` 按钮文案改由 PHP 按系统首选语言传入（`zh*` ⇒ 好 / 是 / 否，其余 OK / Yes / No，`fatalBox` 同步），不再写死英文；`drift_macos_instance_activate()` 按「按 pid 认到进程并已请求激活」返回（裸可执行文件上 AppKit 拒绝激活不再误报失败，探针 `[ACT] activate=1` 不再依赖激活回执）；`Monitor` / `Screen::monitors()` 文档写明 macOS 混合缩放按主屏 factor 折算的例外。
- **平台实现选择收进 `PlatformFactory`，应用组合根单份（A263）**：新增 `@api platform` 类 `Drift\Platform\PlatformFactory::create(?RenderBackend $renderer = null): Platform`，按产物里编进来的桥（`drift_win_create` / `drift_x11_create` / `drift_macos_create`）选 `Win32Platform` / `X11Platform` / `MacosPlatform`，三桥都无抛 `LogicException`；平台名只出现在这一处。`examples/hello` 的三份 `bin/<os>/Bootstrap.php` 合成一份 `bin/Bootstrap.php`（`PlatformFactory::create()`，不认识平台名），`composer.json` 的 PSR-4 改为 `bin/`，`project*.yml` 去掉 `bin/<os>` 条件 sources 与 `app/bin/*` ignore。`app-bootstrap-loop` 路径正则兼容新旧两种形态；`drift-dev` 组合根检查、Linux `app-gate.sh` 拷贝路径与 `assert-workflows` 锚点/并存守卫同步。`showcase` / `tutorial` / `users` / `watermark` 同步迁移到单份 `bin/Bootstrap.php`（`bin/win32/WindowCommands.php` → `bin/WindowCommands.php`），各补 `project.linux.yml` / `project.macos.yml` 与 `project.yml` 的 macOS 条件项；`probes/{linux_x11,macos_apple}/app-gate.sh` 支持 `DRIFT_APP=<app>` 选应用（默认 hello，Linux 门按应用给 title/size）；`assert-workflows` 禁止旧 `bin/<os>/Bootstrap.php`、要求每个示例有平台工程且 `name` 匹配。
- **平台判据补齐与组合根对齐（A258 / A260 后续）**：macOS 探针补 `workArea` 断言（`[MON] work=WxH` 非空且落在 bounds 内）、`tray() !== null` 与同进程 `[ACT] activate=`（`drift_macos_instance_activate(getmypid())` 带 2s 重试，失败进 verdict，`build.sh` 加 grep）。`drift_macos_system_color()` / `drift_win_system_color()` 未知槽位或解析失败返回 `-1`，`MacosScreen` / `Win32Screen` 折成 `null` 走 forced-colors 兜底，不再把纯黑当系统色。X11 `_NET_WORKAREA` 按 `_NET_CURRENT_DESKTOP` 取当前桌面的四元组（最多认 64 个桌面，越界退回第 0 个）。`examples/hello/bin/{x11,macos}/Bootstrap.php` 与 win32 根对齐（`SingleInstance::claim` + `DRIFT_FULLSCREEN` / `DRIFT_TWO_WINDOWS` 探针钩子）；`Platform` 接口注释与平台端口指南同步到 19 个方法的实际清单（含 `hooks()` / `fatalBox`）。
- **X11 显示器工作区与 macOS 系统色（A258 / A260）**：X11 `Screen::monitors()` 的 `workArea` 不再等于 `bounds` —— 桥逐屏扣面板 strut（根子树里带 `_NET_WM_STRUT_PARTIAL` 的窗口，旧 `_NET_WM_STRUT` 按整条边算；中间悬浮的条不扣），没有 strut 时退 `_NET_WORKAREA` 与每屏求交，两者都没有才回落到 `bounds`；三条枚举路径（RandR / Xinerama / root）收成同一个发射口，工作区算法只一份。macOS `Screen::appearance()` 在 `highContrast` 时从 AppKit 语义色读四槽（`drift_macos_system_color()`，槽号与 Win32 共用 `SystemColor`，非 HC 不读）。X11 每屏 DPI（A259）、两端无障碍语义树（A261）、X11 托盘 SNI/dbusmenu（A262）按裁决记录为延后，不写半截实现。

- **Linux/X11 与 macOS 补齐单实例、显示器、全屏 / 置顶（A255）**：`Platform::instanceLock()` 在 X11 / macOS 接公共 `FileInstanceLock`（`<configDir>/<id>/instance.lock` + `flock`，主实例写 pid、锁文件不 unlink；非主实例最多 10×50ms 重试后唤起主实例：X11 经 `_NET_CLIENT_LIST` / `_NET_WM_PID` 找窗并 `_NET_ACTIVE_WINDOW`，无 EWMH 回退 `XQueryTree`；macOS `NSRunningApplication activateWithOptions:`）。`Screen::monitors()` 在 X11 依次用 `dlopen` 的 RandR → Xinerama → root 几何（`Xft.dpi/96` 定 scale，初版 workArea = bounds、后由 A258 改为逐屏扣 strut，构建链不新增库），macOS 用 `NSScreen.screens`（左上原点物理像素、主屏 index 0）。`WindowHost::setFullscreen()` / `isFullscreen()` / `setAlwaysOnTop()` 在 X11 走 EWMH `_NET_WM_STATE_FULLSCREEN` / `_NET_WM_STATE_ABOVE`（`window_state` 读回 `topmost`），macOS 用 borderless + `screen.frame` + `presentationOptions` 引用计数（避开 `toggleFullScreen:` 的嵌套 runloop），`DriftWindow` 让 borderless 仍可成为 key / main 窗口，置顶 `NSFloatingWindowLevel` ⇄ `NSNormalWindowLevel`。
- **macOS 对话框 / 系统通知与 X11 崩溃弹框（A256）**：`MacosPlatform::dialog()` / `notifier()` 接原生实现 —— `NSOpenPanel` / `NSSavePanel` / `NSAlert`（`runModal`，`blockedMs` 计原生模态占用供 `consumeModalBlockedMs()` 剔除）与 `UNUserNotificationCenter`（前台也弹 banner，裸可执行文件无 bundle id 时 `notify()` 返回 `false`；工程补 `-framework UserNotifications`）。新增 `@internal DialogFilters` 收口三端筛选文本解析（`Label\tPattern` 行 / `\n` 路径串 / 扩展名表），Win32 / X11 / macOS 共用；macOS 桥只收 `\n` 分隔扩展名串再设 `allowedFileTypes`。X11 `fatalBox()` 先写 stderr，再经 `zenity` 或 `xmessage`（`DRIFT_X11_FATAL_BIN` 覆盖）展示，默认 10s（`DRIFT_X11_FATAL_TIMEOUT_MS`）超时强杀，避免崩溃路径挂死。
- **三平台文件拖放与 X11 坐标 DPR 统一（A257）**：X11 接 XDND v5（`XdndAware = 5`、`XdndEnter/Position/Leave/Drop/Status/Finished`、`XConvertSelection` 取 `text/uri-list` 并解析 `file://` URI），macOS 接 `NSView` 文件 URL 拖放（`registerForDraggedTypes:@[NSPasteboardTypeFileURL]`），与 Win32 统一发 `Input\FilesDroppedEvent(pathsText, x, y)`（逻辑像素）。同时修复 X11 `pointer` / `wheel` / 拖放事件未除 `X11Dpr` 的缺口（HiDPI 下坐标与命中错位），三者在 `translate()` 统一按逻辑像素落事件。
- **架构门面治理（A252，Breaking：移除 `Image::setSource()`）**：`ImageAssets` 不再用进程静态 `install/current/reset` 注入，实例归 `AppScope` 持有（`imageAssets()`），`AppShell::attach()` 把它绑进本窗 `Pipeline`，`ImageState` 经管线取源 —— 多 scope / 测试不再互相覆盖；`Image::setSource()` / `Image::imageSource()` 删除。`AppShell` 不再 `implements` 六个片接口，改为 `Shell*Host` 窄适配器（`ShellTextEditingHost` / `ShellInputHost` / `ShellOverlayHost` / `ShellPumpHostHost` / `ShellFocusHost` / `ShellSemanticsHost`），片只握各自接口。`Application` 类注释补能力域索引（内容 / 生命周期 / 命令输入 / 主题环境 / 异步定时 / 浮层 / 语义 / 调试 / 线程 / 扩展点）。
- **动画起手直接入活跃表（A251）**：`AnimatedValue` 可绑宿主元素（`RenderObject` 加 Element 回指，`AnimatedScalar` / `ScrollMotion` / `ScrollBarFade` / `AnimationController` 绑 `State::element()`）——`toward()` 起飞直接 `noteActiveAnimation(宿主)`（O(1)），不再 `requestAnimationScan()` 全树扫描；302 节点树悬停起手访问数从 302 降到 1。未绑宿主的驱动回落旧的全树发现。X11 `php_drift_x11_wait()` 把 `0 ≤ timeout < 1ms` 夹到 1ms（`select(0)` 空转 ~300fps），`PumpHost` 定时器总数超 256 报一次 Diagnostic。
- **托盘菜单项身份改为显式 `id`（A250，Breaking：`TrayMenuItemActivatedEvent::$index` 改名 `$id`）**：`Tray::setMenu()` 的标量数组由四键扩为五键 `id / label / enabled / checked / separator`，`id` 由 `AppEnvironment::setTrayMenu()` 单调分配（从 1 起，0 留给原生菜单的"取消"）而不是列表下标；`AppScope::trayMenuHandlers()` 改为 `id => ?Closure` 映射；Win32 / macOS / X11 桥直接透传该 `id`（Win32 `AppendMenuW` 菜单 id、macOS `NSMenuItem.tag`、X11 yad `menu:<id>`），`TrayMenuItemActivatedEvent` 改收 `$id`，未登记 id 报 Diagnostic。壳侧以后过滤 / 重排 / 插项不会让点击错位到别的回调。
- **首帧时基统一到平台单调钟（A249，Breaking：`@api` 签名变更）**：`WindowSet::open()` 把 `Platform::now()` 传给 `Application::attach(..., float $timestampMs = 0.0)`（尾参可选，直接调用默认 `0.0` 保留合成时基），`AppShell` 在 mount 前记下它并用它跑首帧 —— 此前首帧硬编码 `0.0`，与平台单调钟（Win32 QPC / X11 `CLOCK_MONOTONIC` / macOS `steady_clock`，均自开机起算）不同源：attach 前 `after(N)` 在首个真实帧立即判过期，起手动画把起点钉在 0、次帧直接跳到终点。`PumpHost` 把首帧前的 `after()` 存为相对延时，到首帧 `pumpTimers()` 再落 `due = 帧戳 + delay`。`AppScope::setImageCache()` 改用 `taskHost()`（只调它也能接默认 `SyncTaskHost`，不再装成 `null` 让网络图静默 rejected）并加 `attach()` 后守卫（抛 `LogicException`）；新增 `ImageAssets::host()` 自检读法。`FramePhase::end()` / `assertOrder()` 增可选跳过名单（尾参），报告加 `skipped` 行；`AppShell` 零视口早退带跳过名单调用，帧量具不再漏计。
- **托盘菜单 review 修正**：X11 清空菜单改为按保存的 tooltip / icon 重装 yad 助手（yad 的 stdin `menu:` 遇空值直接忽略，写空串清不掉旧菜单），并校验 `fwrite` 写满全长、短写返回 `false`；`--no-markup` 让 tooltip 按纯文本显示；macOS `NSMenu.autoenablesItems = NO`，否则 AppKit 会按 target/action 把 `enabled=false` 的项重新启用。

- **Linux/X11 托盘与原生右键菜单（A247）**：`X11Tray` 补齐 `Tray::setMenu()`，与 Win32 / macOS 共用 `label / enabled / checked / separator` 四键 IR 和 `tray` / `tray-menu` 事件协议（下标即 id，含分隔线），不扩端口、不改 `TrayActivation`。事件回灌走桥内 FIFO：yad 的左键 activation 与菜单动作写 `click` / `menu:N` 行，`php_drift_x11_wait()` 把读端并入 `select()` 并翻译成统一事件，保持一个写端避免 EOF 空转。yad 只支持 name/action/icon，四键 IR 降级渲染为 `✓ ` 前缀、` (禁用)` 后缀与空 name 分隔线；控制字符 `\x1e` / `\x1f` 防文案打断协议，GTK 助记符把字面下划线双写；动作用 `sh -c` 包裹，因为 yad 经 `g_spawn_command_line_async()` 执行、不解释 `>` 重定向。仍是 XEmbed / GtkStatusIcon 路径，`install()` 只证明助手进程启动；没有 XEmbed 托盘宿主的桌面不保证图标出现，SNI / dbusmenu 另起裁决。

- **原生托盘菜单路线与 macOS 托盘 / 菜单（A246）**：确认托盘菜单继续走系统原生渲染，不再讨论用应用内浮层替换；`TrayMenuItem` → `Tray::setMenu()` 的 `label / enabled / checked / separator` 四键标量数组作为唯一跨平台菜单 IR，`onSelect` 仍留在应用作用域。macOS 补齐 `NSStatusItem + NSMenu` 原生托盘与右键菜单：设菜单后左键 / 右键弹系统菜单，清空后左键 / 双击 / 右键回灌 `click` / `double-click` / `context`，菜单项按下标回灌，和 Win32 共用同一套事件协议；不引入自绘托盘菜单，不扩图标 / 子菜单 / 主题 token。

- **托盘 / 通知 / 图标与 apiface 的 review 修正（A245）**：Win32 托盘回调改用 `NOTIFYICON_VERSION_4`（同 Qt）——`NIN_SELECT` / `NIN_KEYSELECT` 发 `click`、`WM_LBUTTONDBLCLK` 发 `double-click` 并吞掉随后的重复 `NIN_SELECT`（双击不再出两次 click，键盘激活不再被当右键）、`WM_CONTEXTMENU` 用回调 `wParam` 锚点坐标；监听 `TaskbarCreated` 广播（Explorer 重启后重加图标，提权进程动态放行 UIPI）；托盘事件入队后 `wakePump()`（explorer 以同步消息发回调，WndProc 在 `GetMessageW` 内执行，不叫醒泵事件会滞留到下一则消息）；气泡 `app` 图标按 `SM_CXICON` 取（配 `NIIF_LARGE_ICON`），托盘按 `SM_CXSMICON`。X11 `notify-send` 参数加 `--`（标题 / 正文以 `-` 开头不再被当选项）；`Environment::notify` 系统未受理时留一条 Diagnostic、`removeTray` 缺端口真正静默；`Win32Platform::translate()` 缺 `action` 字段也报 Diagnostic。`SvgPathParser` 拒绝 `Z` 开头的非 M 路径并补 `\f` 分隔符；`IconSet::path()` 缓存 0..1 基准路径（解析 0.030 → 0.001 ms/次，返回副本防污染）。`ApiSurface` 契约判定改按修饰符集合（补回 `abstract public` / `final public` / `abstract public static` 与接口省 `public` 的 28 条漏收：`Application::buildRoot()`、`StatefulWidget::createState()`、`RenderObject::paint()` 等）。

- **SVG path 子集与图标数据源（A244）**：`Path` 新增三次贝塞尔 `cubicTo()`（`CMD_CUBIC`）与 `Path::fromSvg(string $d): self`——支持 SVG path `d` 子集 `M/m L/l H/h V/v C/c S/s Q/q T/t A/a Z/z`（隐式参数重复、相对 / 紧贴 / 指数数字；椭圆弧按 SVG 1.1 转 ≤ 90° 三次贝塞尔；语法错抛带字节位置的 `InvalidArgumentException`）。命令表由 5 槽扩为 7 槽 `[cmd, x1, y1, x2, y2, x3, y3]`（**破坏 `Path::commands()` 返回形状**，短命令尾部补 0）；Skia 桥 `coords` 每命令由 4 个 float 改 6 个（24 字节步长，C++ `buildSkPath` 认 `CUBIC`），Raster 三次曲线按 24 段扁平化。`IconSet` 22 个内置图标的图形数据改为 SVG `d` 串（几何等价，页面基线不变），`Icon` 新增 `svg(string $d, float $size = 16.0, float $viewBox = 24.0)`（标准 24 方格图标数据的直接入口，`viewBox` 非正抛异常）。

- **托盘右键菜单（A242）**：`Platform\Tray` 新增 `setMenu(array $items): bool`（空数组 = 清除菜单；项为 `label` / `enabled` / `checked` / `separator` 四键标量数组）；Win32 用系统原生菜单（`TrackPopupMenuEx`，不缓存 `HMENU`），设了菜单后右键直接弹菜单、不再发 `TrayActivation::Context`，清空后回到 `context`。选中项回灌 `tray-menu` 事件（`id` = 下标）→ `Input\TrayMenuItemActivatedEvent` → 应用侧登记的回调（`Widget\Environment::setTrayMenu(list<Widget\TrayMenuItem>)`，`TrayMenuItem::make()->onSelect()` / `separator()` / `enabled()` / `checked()`，回调表存 `AppScope`）；非法 id / 越界下标报 Diagnostic 并丢弃，没绑 `onSelect` 的项点击无动作（端口只传标量，`onSelect` 回调留应用层）；Win32 托盘 helper 窗为隐藏顶层 tool window（非 `HWND_MESSAGE`，可作菜单 owner）、`label` 按纯文本显示（`&` 不作用助记符）。X11 `setMenu()` 返回 `false`（yad 事件通道未接）；macOS 仍无托盘。showcase `TrayPage` 增「托盘右键菜单」分区（设置 / 清除菜单 + 安静模式勾选）。

- **托盘与系统通知（A240）**：`Platform` 新增可空壳服务 `notifier(): ?Notifier`
  （`Notifier::notify(string $title, string $body, string $icon = 'info'): bool`），与 `Tray`
  分开 —— X11 上托盘走 `yad`、通知走 `notify-send`，可用性互不依赖。`Tray` 补齐 Win32
  实现（`Shell_NotifyIconW`，隐藏消息窗收回调）；托盘激活回传为
  `Input\TrayActivatedEvent`（`click` / `double-click` / `context`）→ 新增
  `Application::onTrayActivated(TrayActivation $action)` 钩子（`@api`，默认空）；
  `TrayActivation` 是 string-backed enum，`value` 即 C++ wire 值，未知值报 Diagnostic
  不静默当 `click`（A241，0.x 预览期破坏兼容）。Win32 通知走
  `NIF_INFO` 气泡（Win10+ 显示为 Toast），未装托盘图标时自动补一个默认图标；X11 通知走
  `notify-send`（缺失时 `notifier()` 为 `null`），后台派发不等助手退出以免冻泵（A241）；
  macOS 两者当时仍为 `null`（后由上方 A255 / A256 补齐）。
  `Widget\Environment` 门面新增 `installTray()` / `removeTray()` / `notify()`（缺端口各留
  一条 Diagnostic），`AppScope` 增 `tray()` / `notifier()` 槽（`setTray()` / `setNotifier()`）。
  新增 showcase 页「托盘与系统通知」（`TrayPage`，route id `tray`）作为唯一消费者。

- **`@api` 基线补上接口 / 抽象类的实例契约（A239）**：此前 `ApiSurface` 只收「独立 `@api` 标注的成员」和「类级 `@api` 的静态工厂」，接口的 public 方法、抽象类的 `abstract protected` 契约方法全部漏在基线外 —— 给 `Platform` / `WindowHost` / `RenderSurface` 加一个方法，`api-check` 一声不吭。现在这两类无条件进快照，自带 `@internal` 的方法仍排除；普通具体类维持只收工厂（避免基线暴涨）。基线一次性 +405 条、零删除 / 改签名。不是破坏性变更：没有改任何公开方法的签名，只是把本就存在的契约显式登记。A245 补修：判定改按修饰符集合（原精确前缀匹配漏掉 `abstract public` / `final public` / `abstract public static` 与接口省 `public` 的写法），再补 28 条（`Application::buildRoot()`、`StatefulWidget::createState()`、`RenderObject::paint()` 等），基线合计 1450。

- **组合框语义角色与展开态（A238，Breaking）**。`Select` 的触发框从前报 `button`、
  `ComboBox` 的可编辑框从前报 `textfield`；两者现在都报 `combobox`，`name` 取框上文字、
  `value` 取当前选项 / 字段文字（未选中为空串）。展开态由 State 在 `build()` 期用
  `semanticsState(expanded:)` 现算，开合各标脏一次；`uia.cc` 的 ControlType 映射与
  `InvokePattern` / `ValuePattern` 条件同步扩到 ComboBox，`Select` 实现
  `SemanticsValueEditable`（按选项值或显示名走受控回调，不匹配返回 `false`）。
  `SemanticsRuntime::setExpanded()` 新增回退：没有 `SemanticsExpandable` 的控件
  （组合框 / 菜单）把「展开」翻译成「激活」，已是目标态则幂等返回 —— 否则挂了
  `ExpandCollapsePattern` 却调不动。`SemanticsRole` 新增 `ComboBox` case。
- **语义树收森林：浮层进语义树（A237，Breaking）**。菜单项 / 下拉选项从前在树外 ——
  A236 给了 `menuitem` 角色，但浮层是第二棵渲染树，Element 树上够不着主树，读屏读不到。
  `SemanticsBuilder::build()` 首参从 `?Element $root` 改成 `list<Element> $roots`
  （主树在前、浮层按栈序在后，各根 `parent = -1`、`depth` 从 0 起算，不伪造虚拟根）。
  命中判据同步从「深度最深」改成「**前序里最后一个**包含该点的节点」：多根之后深度不再是
  可靠的序（浮层根从 0 重起算，菜单项 d=1 会输给主树里的按钮 d=3，读屏的鼠标追踪就指到
  菜单下面去了）；C++ 侧 `ElementProviderFromPoint` 同改，顺带删掉全文件唯一一处带成环
  保护的 `parent` 链上溯。出场中的浮层**不进树**（A235）：`AppShell::treeRootOrigins()`
  自己跳过 `isClosing()` 的条目，语义片因此没有第二份浮层遍历（`SecondTreeTest` 守）。
  另修一处静默缺口：`SemanticsRuntime::target()` 原按坐标在主树上反查元素，浮层节点会
  解析成它下面那个控件 ⇒ `SetValue` / `Expand` / `Scroll` 改到别人身上；改按 id 走新增的
  `SemanticsBuilder::elementById()`。新增 `SemanticsOverlayTest` 四条判据（进树 / 命中取
  最上面 / 出场中不进树 / 按 id Invoke 真的跑），四条都做过变异自证。
- **字体子集化：分发体积 −15.3 MB**。`cpp/fonts` 的 Noto Sans SC 从全字库（30,890 码位 /
  20.13 MB）子集到 GB2312 + 拉丁 + 标点（9,397 码位 / 4.82 MB）。字体是运行时分发体积的
  58%（exe 才 15.2 MB），这是包体积最大的一块。**排版不受影响** —— 度量走
  `DeterministicMetricsProvider` 的内嵌点阵（`CjkGlyphData` / `LatinGlyphData`），一次都不查
  TTF；子集化只删字形、不改保留字形的 advance，所以几何逐值不变（`pages` 35 场景全绿）。
  子集之外的字（生僻字、emoji、用户输入）由系统 CJK 面兜底：`drawGlyphs` 逐字判
  `cachedGlyphId(latin) == 0` 才切面，这条回退链本来就有；缺的是「包内字体命中时
  `g_faceCjk` 恒空」—— `ensureFont()` 原来在包内分支直接 `return`，子集缺字会画成方块。
  现在两个分支都调 `ensureSystemCjkFallback()`。生成脚本 `tools/font-subset.py`
  （产物入库，与 `CjkGlyphData` 同一模式），`--check` 校验 GB2312 全集覆盖并单列
  「字体本身不支持」的字面量字符（⚠ 不红）。

- **整页像素基线进 PR 门（A231）**：`verify --tier=pr` 现在包含 `pages`（35 个 showcase 页离屏出图、
  逐字节比，实测 10.5s），`--full` 只补 `reopen` 这类交互慢项。理由是一笔实证：`65712496`（Card 边框改读
  `MetricToken::BorderWidth`）与 `bf0d4496`（构造收骨架）都是显式有意改动，但都只跑了 `fast` / `pr`，
  5 页基线因此过期 4 天且无人发现 —— 判据留在 `full` 里的失效形态是「没人知道它红了」，不是「它没红」。
  CI 的 `gate-behavior` 报告断言同步加 `pages`（真跑过才算过）。同时把过期基线更新到当前渲染，
  并在测试指南补「像素基线红了怎么分诊」（按差异形状分三档，禁止裸跑 `--update`）。

- **修正（A227 / A228 / A229 的漏）**：

  - `RenderText::baseline()` / `RenderRichText::baseline()` 漏加内容原点：段落画在内容盒坐标系
    （`paint()` 已按 padding 平移），基线却是裸行基线 ⇒ 带 `padding` 的文本在
    `Row(cross: FlexAlign::Baseline)` 里整体偏下 `padding.top`，锚点也算小同样多。现在口径统一成
    「盒顶到基线」，**含内边距**。
  - `TableColumn::numeric()` 声明在 `cell()` 列上原本**静默无效**：分组要读原始数值，而闭包交回
    的已经是画好的 Widget。改为挂载期失败（与 `editable()` + `cell()` 同一条结构纪律），报错给
    「改用 `field()`」与「在闭包里自己格式化」两条修法。新增 `TableColumn::isNumeric()`。
  - `RenderFlex` 的基线锚点改为**惰性**求值：交叉轴不是 `Baseline` 的 `Row`（绝大多数）不再逐子
    问一次 `baseline()`。

- **交叉轴基线对齐（A229）**：`FlexAlign` 新增 `Baseline`，`Row::make()->cross(FlexAlign::Baseline)`
  把一组混排（图标 + 文字 + 徽标）的**首行基线**摆到同一条线上 —— 按中心对齐总差几像素、按底对齐
  被下行字母带偏，基线是唯一"看起来齐"的那条线。基线只有一个来源：文本盒的首行（新 `@api` 协议
  `RenderBox::baseline(): ?float`，`RenderText` / `RenderRichText` 已实现）；**没有基线的盒按底边
  当基线**参与，所以 `SizedBox` 图标不会跑到文字腰上，也不用给图标补基线。三种退路都有声响：
  `Column` 上声明、`Wrap` 上声明各留一条 `[DX]` 诊断（`flex/baseline-on-column` /
  `wrap/baseline-unsupported`）；一个基线都没有时按 `Start` 排（原地不动，不会整排上移出盒）。

- **数字按 locale 分组（A228）**：新公开类 `Drift\Text\NumberFormat`（`format(int|float, ?int $decimals)`
  + `NumberFormat::of(?Locale)`）与 `BuildContext::numberFormat()`：`1234567.5` 在英文是
  `1,234,567.5`、德文 `1.234.567,5`、印地语 `12,34,567.5`（3/2 分组）、法文 `1 234 567,5`（窄空格）。
  `TableColumn::numeric(?int $decimals)` 让数据列按语言分组并按语言用小数符，默认右对齐
  （显式 `align()` 优先）；**只影响显示** —— `Ctrl+C` 与原地编辑仍是原值 `1234.5`。
  `TableColumn::buildCell()` 增加可选第三参数 `?BuildContext`（缺省 = 根格式）。
  数据是 CLDR 49 `decimalFormats` 派生的生成物（`Text\NumberFormatData`，生成器
  `tools/gen-number-format-table.py`）。不做非拉丁数字、货币 / 百分比 / 紧凑形态，负号恒 ASCII。

- **日期 / 时刻按 locale 排版（A227）**：`DatePicker` / `DateTimePicker` 的触发框不再直接显示
  `2026-10-29`，改走 `BuildContext::dateFormat()` —— 英文 `10/29/2026`、德文 `29.10.2026`、
  中文 `2026/10/29`，时刻分隔符也跟着语言（`fi` 是 `.`、`fr-CA` 是 ` h `）。新公开类
  `Drift\Widget\DateFormat`（`date` / `time` / `dateTime`，静态入口 `DateFormat::of(?Locale)`）；
  数据是 CLDR 49 短格式派生的「顺序 + 分隔符」，生成物入库（`Text\DateFormatData`，生成器
  `tools/gen-date-format-table.py`）。回退链与随包消息表同一条，没收录的语言读**根格式**
  `2026-10-29` / `09:05` —— 与改前逐字相同。`LocalTime::label()` / `LocalDateTime::label()`
  收成这条根格式（界面显示别再用它）。不做月名 / 12 小时制 / 非拉丁数字 / 时区。

- **文本编辑边界按字素簇（A226）**：插入符 / 选区端点 / 退格 / 逐字移动改用 UAX #29
  **字素簇**边界，emoji（ZWJ 家庭、肤色、国旗）、组合记号（越南语、泰语）、谚文 jamo、
  Indic 连写不再被切掉半个，光标也不会停在簇内。新公开类 `Drift\Text\Grapheme`
  （`before` / `after` / `isBoundary`）；`Utf8::boundaryBefore/After` **保持码位语义**
  不变（那是断行与宽度用的），`TextDraft::boundaries()` 成为字素边界的参照定义。
  输入长度上限仍按码位计（`limit()` 的容量语义未变）。

- **控件构造语法分层（A224，Breaking）**：容器 `make` 收骨架 —— `Column::make(children: [...], spacing: 12.0)`、
  `Row` 同、`Wrap` 收 `children` + `spacing`（`runSpacing` 留链：相邻两个 `float` 的位置实参无法自解释）、
  `Stack` 收 `children`；单子控件收 `child`。链式方法（`->children()` / `->spacing()` / `->cross()` …）
  **一个都没删**，条件追加仍靠它们；构造入口与链式共享同一份 `configure()`。
  ★ 位置写法仍可用（PHP 没有仅命名参数），但**不再作为推荐写法**：`make` 每加一个参数就永久冻结
  「一个位置 + 一个名字」，而参数名没有 `@deprecated` 通道。
  同时把 `@api` 类的 **`public static function`（静态工厂）** 纳入 `--api-check` 基线
  （625 → 979 条，其中 `::make` 93 条）—— 此前 `::make` 条目为 0，改参数名**不会报红**。

- **一个概念一个词：`kid` 全部退场（A225，Breaking）**：`kid` 是后漂移出来的第二套词
  （`SingleChildRenderObjectWidget::child()` 的注释自己写着「历史签名」）。根因是名字被占 ——
  `NullableChildRenderObjectWidget::child(Widget): static` 是 fluent 写口，PHP 无重载 ⇒ getter
  只能退让成 `kid()`，于是一个概念长出四种表达，公开面都不一致（`Padding::make(child:)` 配 `->child()`，
  `Align::make(child:)` 配 `->kid()`）。现在按「一个概念一个词」收干净：

  | 旧 | 新 |
  |---|---|
  | `$kid` / `$kids`（字段、参数、局部） | `$child` / `$children` |
  | `kid()`（`Opacity` / `Align` / `AspectRatio` / `Card`） | `child()`（继承基类，重复实现已删） |
  | `NullableChildRenderObjectWidget::child(Widget): static` | **删除**（结构本就不可变；构造期直接落字段） |
  | `kidList()` | `buildChildren()`（与 `build()` 同族） |
  | `Dock::slotKid()` | `slotChild()` |
  | `Modal::child(Widget $body)` | `Modal::body(Widget $body)`（死的 `body()` getter 已删） |
  | `Wrap` 的 `$gap` / `$runGap` | `$spacing` / `$runSpacing`（与 `RenderWrap` 对齐） |

  **破坏面**：`->child($x)` 这个 fluent 换子入口没了 ⇒ 改用构造参数 `Center::make($x)` /
  `SizedBox::make($x)->height(...)`；`kid()` / `kidList()` / `slotKid()` / `Modal::child()` 改名。
  位置实参一字不改，`music`（`type: path` 跨仓消费）零改动。`ErrorBoundary` / `AnimatedOpacity`
  顺带恢复构造属性提升 —— 改名让代码变短，不是变长。

- **字形整段 `SkTextBlob`（A223）**：`draw_glyphs` 内部此前逐字 `drawSimpleText`——每个字
  一次 canvas 调用、各自建一个单字 glyph run。现在按 face 分段（一个 run 最多 2 段：
  拉丁缺字回退 CJK）后一次 `MakeFromPosGlyphs` + `drawTextBlob`。`DRIFT_NO_TEXTBLOB=1`
  退回逐字做 A/B；showcase 与 users 两条路径的客户区像素**逐字节相同**（sha256 一致，
  且与改动前一致）。实测 showcase `op:glyph` 1.115 → 1.061 ms/帧（−5%）：showcase
  只有约 400 字，收益随文本量线性增长，不是它的目标场景。

- **异常帧不再泄漏画布（A222）**：`Frame` 的 catch 路径此前既不 `endFrame` 也无释放入口，
  而 Skia 画布是原生资源（不靠 `__destruct`）⇒ 每次绘制抛异常就永久漏一张 w×h×4 位图。
  `RenderSurface` 新增 `discardFrame()`（不贴屏、只释放），`CanvasSurface::endFrame()`
  用 `try/finally` 兜 presenter 自己抛异常的后半段；`Frame` 的 catch 调它。

- **X11 / macOS 的 Skia 直贴（A222）**：此前只有 Win32 走零拷贝，X11 / macOS 每帧
  走一次 `read_pixels`（百万次逐像素 swizzle）+ 4MB PHP 字符串。现在两者都有
  `present_skia` 桥，直接从 Skia 位图取指针：X11 的 XImage 32bpp `0xAARRGGBB` 与
  N32 在小端逐字节同布局，指针直接交给 `XCreateImage`；macOS 改
  `PremultipliedFirst | 32Little`，省掉 `read_pixels` 与字符串，`view.image` 仍复制一份
  （系统重绘会再读，不能持有 Skia 指针）。

- **图像按身份缓存（A222）**：`drawImage` 此前每帧把整幅像素过桥并
  `RasterFromPixmapCopy`（整幅拷贝 + unpremul→premul）。`ImageHandle` 加进程内自增
  `id()`，Skia 侧按 id 缓存 `sk_sp<SkImage>`（64MB / 64 条，最近使用淘汰）；命中时只传几何。

- **字形 cmap 缓存（A222）**：`draw_glyphs` 每个字形问两次 `unicharToGlyph()`（拉丁面 +
  CJK 面）。cmap 是静态表 ⇒ 按 face 分桶缓存码位→glyph，稳态只剩一次哈希。绘制路径未动。

- **M4 加单位面积成本（A222）**：`op:shape 6.9µs/次` 混着全窗背景与 16px 图标，按次比较
  不可行动。`SurfaceProfile::addOp()` 增加覆盖像素数，M4 多输出一列 `ms/Mpx`。

- **表面生命周期收口（A221）**：六个 surface 类里 `resize` / 底色 / `beginFrame` / `endFrame` 逐字重复，真正差异只有"造哪种画布"与"怎么贴屏"。收成 `CanvasSurface`（一份生命周期）+ `RenderBackend`（造画布）+ `SurfacePresenter`（贴屏）：Win32 Skia 直贴仍是独立 `Win32Presenter`，X11 / macOS / Win32 软光栅共用 `RgbaPresenter`。新增平台只写一个 presenter，新增后端只加 enum case + 一处 match；`RenderSurface` 只新增 `discardFrame()`（见上）。

- **软阴影遮罩缓存（A219）**：`drift_skia_draw_shadow()` 原来每次调用都
  `SkMaskFilter::MakeBlur` + `drawPath` —— 对同一张卡片**每帧重做一次完整高斯模糊**。
  真机量到 `op:shadow` 是 paint 段的单项最大项（8 次/帧 1.49ms = 33%）。现在模糊结果
  按 `(w,h,radius,sigma,argb)` 的位模式做键，烘成一张 premul 图像缓存，命中就
  `drawImage` 一次 blit；超预算按最近使用淘汰，blit 用线性采样（默认 nearest 会在
  滚动 / 动画时让阴影边缘跳像素）。
  只缓存 `blur > 0`（硬边走 `drawRRect`，比查缓存还便宜）；缓存上限按字节（16MB / 32 条）；
  离屏表面建不出来时按老路画，不丢阴影。
  实测（同一份二进制，`DRIFT_NO_SHADOW_CACHE=1` 做对照）：端到端 **5.21 → 3.86ms**，
  `op:shadow` **1.49 → 0.32ms**。像素：showcase 全窗 `ink_all_pct` 与改动前逐位相同
  （38.7），逐像素最大通道差 **1/255**（全落在模糊尾巴的取整上）。
- **`M4` 新增 `op:*` 拆分**：`SkiaCanvas` 给每个绘制原语加分类计时（`op:shape` /
  `op:glyph` / `op:glyph-pack` / `op:shadow` / `op:path` / `op:image` / `op:clip` /
  `op:layer` / `op:backdrop`），`M4` 报告按每帧毫秒降序输出并给出「残差 = PHP 侧盒树
  遍历/取整/打包」。`op:*` 的口径统一是「跨界 + C++ 光栅」，唯一例外 `op:glyph-pack`
  是纯 PHP。顺带修掉 `M4` 的一个分母错位：端到端样本从 `WARMUP` 之后取，段计时却含预热帧
  ⇒ 现在同一帧起算。
  **op 账单独一个桶（`SurfaceProfile::$ops`）**：op 的时间落在 `paint` 段**内部**，
  混进段账 `$ns` 会让 `FrameRecord::unattributedMs()` 把 paint 内部耗时再算一遍
  ⇒ 段外恒归零、"段外"这一行从调试报告里消失（账目看起来合理但错）。
  `SurfaceProfile::selfTest()` 加了「两桶互不串门」判据，变异成混桶立刻红。
- **字形绘制批量化（A218）**：`SkiaCanvas::drawParagraph()` 原来每个字形一次跨界调
  `drift_skia_draw_glyph`，C++ 侧每次重建 `SkFont` / `SkPaint` 并重查 cmap。现在整段 run
  打包成一条 12 字节/字形的交错缓冲，一次 `drift_skia_draw_glyphs()` 画完：跨界次数从
  「字形数」降到「run 数」，`SkFont` / `SkPaint` 每段只造一次。面选择逐字保持原判据
  （拉丁面缺字才回退 CJK），只在变化时 `setTypeface` ⇒ 像素不变。
  **PHP 侧必须「数组攒 + implode」**：AOT 下 `$data .= pack(...)` 会写坏二进制串
  （真机字全没、解释器全过，同 `packPath()` 那条坑）。
  判据：smoke P2/P3 数 `draw_glyphs` 批次数（5 字形 1 次、两行 2 次），变异回逐字立刻红。

- **渲染后端选择收口（A217）**：三平台各写了一份"选哪个光栅后端"，而且各缺一半 ——
  `Win32Platform` 有显式偏好 `?string $renderer` 却没有桥探测兜底（纯 PHP 下默认 skia 直接
  `Fatal error`），`X11Platform` / `MacosPlatform` 有 `function_exists()` 探测却没有显式参数
  （强制不了软光栅，golden / conformance 拿不到确定性后端）。合并成 `RenderBackend::resolve()`
  一处：偏好 `Skia` / `Soft`（`null` = 默认）× 桥可用性（可注入，不必真删桥），
  六种组合直接钉住。三个 Platform 的构造器统一接 `?RenderBackend`（`new X11Platform(RenderBackend::Soft)`
  现在能用了）。**行为变化**：纯 PHP 下 `new Win32Platform()` 不再 Fatal，自动降到软光栅；
  显式 Soft 在 X11 / macOS 上从此真的生效。形状由 `assert-workflows` 的反向锚点守
  （provider 不许再内联探测）。

- **可拖动分栏 `SplitView`（A213）**：桌面壳最硬的结构缺口 —— `Dock` 五槽固定、`Flex` 只按
  `grow` 分，做不出「拖中间那条改两侧比例」。`SplitView::make($first, $second)` 按 `fraction`
  分两栏、`minFirst` / `minSecond` 给像素下限、拖动经 `onChanged(float)` 回报，与 `Slider`
  同一条受控纪律。只做两栏，多栏由**嵌套**表达（VS Code / IntelliJ 的面板树本来就是嵌套的）。
  三处关键分家：`fraction` 不进 `matchesConfiguration()`（判了它 ⇒ 拖动期每帧重建整棵子树、
  掉 State/焦点；**不是**为保指针捕获 —— 捕获钉在 `Element`，造新盒不断捕获，那条假设已被
  变异证伪）、拖动期临时比例住渲染盒（受控值要等应用写回）、分隔条是子控件 `SplitHandle`
  而不是盒内坐标判据（光标与悬停按控件解析，`hover()` 只给进/出没有坐标）。没给 `onChanged`
  时分隔条整条交互链都不挂 —— 光标是"这里能拖"的承诺，不许空许；固定分栏用 `Dock` / `Flex`。
  受控写回链路（`onChanged → Cell → Bind → setFraction → endDrag`）另有 feature 判据真帧走一遍。
- **字段排版 `Field`（A214）**：`TextField` / `TextArea` 有 `label()`，`Select` / `ComboBox` /
  `DatePicker` 没有 —— 表单里一半字段有标签一半没有。根因不是漏了 setter，是排版散在
  `TextFieldState::build()` 里。`Field::make($control)->label(...)->note(...)->error(...)`
  包任意控件，`Field::layout()` 是唯一排版实现（`TextFieldState` 直接调它，**零额外层**：
  没标签没提示时返回控件本身）。不持值不校验 —— 不做拥有值的 `Form` 那条边界不变。
- **控件面「不做」清单（A215）**：`ListTile` / `EmptyState` / `Badge` / `StatusBar` /
  `Table` 分页五项按四条判据核过，全部不做，理由逐项写进裁决（重复度不够 / 一句组合能表达 /
  两份应用侧形态不同 / 合并规则是业务知识）。省下的是 API 面，不是工作量。
- **主轴对齐（A209）**：`Column` / `Row` 从前只有交叉轴对齐（`FlexAlign`），主轴靠固定间距凑
  （实验工程里 `Row::make()->spacing(198)` 就是在手算两端对齐，窗口一变就错位）。新增
  `MainAlign`（`Start` / `Center` / `End` / `SpaceBetween` / `SpaceAround` / `SpaceEvenly`）
  与 `->main()`；两轴不合成一个枚举 —— `Stretch` 在主轴无意义、`SpaceBetween` 一系在交叉轴
  无意义，合成后每个消费点都要写一遍"这个 case 在这里不合法"。语义边界：**只在有界主轴且
  子项没吃满时起作用**（有 `grow` 子时剩余已被分光，对齐自然退化），溢出时也不参与 ——
  对齐是分配之后的落位，不是第二种分配。`spacing` 先扣在剩余之前。第六构造参数追加在
  `$overflow` 之后（必填项在前），现有位置实参一处都不用改。

- **尺寸区间修饰（A210）**：`->widthIn($min, $max)` / `->heightIn($min, $max)`（`null` = 该端不设），
  落在 `Modifier` 而不是新增 `ConstrainedBox` 控件 —— `width` / `height` / `boxSize` / `aspect`
  已经是修饰字段，约束区间是同一件事的区间形态；做成包装控件会引入 `Expanded(ConstrainedBox(x))`
  与 `ConstrainedBox(Expanded(x))` 的顺序陷阱。区间在 `tighten()` 里**先于**定值施加 ⇒ 区间是
  本地窗口、定值是窗口里的一个点（`width(500)` 配 `widthIn(_, 400)` 得 400），父更紧时听父的。
  **不加 `constraints(BoxConstraints)`**：它与 `width()` 的优先级无公认答案，而两次 `widthIn` /
  `heightIn` 已覆盖全四边。

- **自绘图标（A211）**：`Icon::path(Path, size)` / `IconButton::path(Path, label)` / `Button::iconPath(Path)`，
  坐标口径是 **0..1 归一化**（与 `IconSet` 一致），由新增的 `Path::scaled()` 在构造期乘到目标尺寸 ——
  `Button` 的图标尺寸随字号推（`$fontSize + 4`），调用方无从预知，所以不能用"逻辑像素"口径。
  `Icon::iconName()` 放宽为 `?IconName`（`null` = 自绘），既有 `=== IconName::X` 断言不受影响。

- **`AsyncView` 变成真 Widget（A212）**：从前 `AsyncView::of()` 返回 `self` 但不是 Widget，
  必须写 `->widget()` 收尾，内部再包一层 `Bind` + 闭包。现在它自己就是 `StatefulWidget`，
  可直接当子控件传、进 `Each`、出现在 `kidList` 里。`widget()` 保留为 `return $this` 的兼容别名
  （`@deprecated`，调用点清零后删）。★ 必须是 `StatefulWidget`：`StatelessWidget` 的 `build()`
  里读格子**不订阅**（`Tracker` 只在 `State::build()` 开帧），值变了永远不重建。

- **`@api` 面机器基线（A208）**：`@api` 是承诺，从前只有一份 1394 行清单写着"当前无自动闸门，靠人工审查"。新增 `api-surface.json`（符号 => 归一化签名）与 `--api-snapshot` / `--api-check`，后者挂进 `verify` 的 `apiface` step，本地与 CI 跑同一条命令。三类差异（`removed` / `changed` / `added`）都退出 1——加一条 `@api` 该是有意识的决定，且放行 `added` 会让基线悄悄过期。**改参数名也算破坏**（PHP 8 的 named argument 会断）。签名归一化让"一行写完"与"跨行 + trailing comma"产出同一份文本，纯格式化不误报。

- **`JobArgs::FIELDS` 一致性 lint（A207）**：`FIELDS` 是构造器参数表的手抄镜像，`fromArgs()` 按位置填，抄错一位即"参数错位但类型都对"的静默错值。新增 `job-fields` 规则，报错直接给出该抄的正确字面量。写规则时发现一个既有缺陷：`SourceFile` 把类体的 `use JobArgs;` 当成文件级 import，覆盖了真正的 `use Drift\App\JobArgs;`，导致所有按 FQN 判的规则静默判否（探针第一次跑出"扫到 0 个 Job"，0 error 是假绿）——已修为"见过类型声明之后的 `use` 不是 import"。

- **`AsyncCommand::scoped()` / `scopedArg()`**：用协程体造命令从四层嵌套收成一行——从前每个命令都要手写 `make(fn () => AsyncScope::task(fn ($co) => …))`，调用点得同时知道"本类收 `Future`"与"`AsyncScope::task()` 产 `Future`"两件事。两个入口是**纯加法**，旧写法照常可用；命名遵守 [AOT 约束](docs/reference/aot-constraints.md#五闭包-arity)的 arity 族规则（基础名不收那个参数，后缀标明多收什么）——反射在 AOT 下不可用，"按 arity 自动判断"这条路不存在。

- **控件选型表（A206）**：控件是齐的（`src/Widget` 下 148 个文件），缺的是"要做 X 该用哪个"——
  一次真实站点复刻里模型选择用 `Button` 轮播、登录页签手拼，都是"没用上"而不是"没有"。
  `docs/guides/widgets.md` 补六张「要做什么 → 用哪个」表（文字 / 点一下 / 输入 / 列表与表格 /
  布局 / 容器装饰浮层 / 状态异步），第三列写**别用它**的边界。表会烂，所以 `doccheck.php`
  加了哨兵：每行第二列点名的类型必须解析到 `src/` 下真实存在（把名字改成 `TreeViewX` 当场红），
  另加下限哨兵（点名数 ≥ 40，现状 84）—— 表被删空时逐项检查会全部通过。

- **脚手架不进框架仓（A205）**：新工程要手抄六个文件，其中 `project.yml` 的 `sources` 是十一项、
  抄错就是翻译期 `Duplicate class`。试过 `drift new` 字符串模板（生成物端到端跑通），但字符串
  模板永远进不了仓的判据——实测生成的 `use` 漏了子命名空间，是"生成完在工程里跑 lint"才抓到的。
  方向改为独立 skeleton 仓 + `composer create-project`（远端已是公开仓库，不必等 packagist）。

- **回退链缓存按值查表（A203）**：`DeterministicFontCollection::resolve()` 原来把四个轴
  拼成 `名字|L|400|normal` 当缓存键，命中路径 423ns —— 其中拼键本身 307ns，真正的查表
  只有 116ns。而它每次排版要被问两遍（塑形一遍、行高与基线一遍），中文更惨：链首（拉丁面）
  不覆盖 CJK ⇒ 每个字都走 `faceFor()` ⇒ 每字一次 `resolve()`。改成四层嵌套数组按值查表、
  零分配 ⇒ **140ns（3×）**。中文塑形 1200 → 1014ns/字符，20 字符段落 19.25 → 18.08µs。

- **断行摊平成平行数组 + 单行快路（A201）**：`TextLayout::layoutRuns()` 原来把字形摊成
  `['g'=>Glyph, 'r'=>GlyphRun]` 的数组，而断行、量宽、切 run、trim 要逐字走四趟 ——
  每趟一次哈希查找加一次对象跳转。实测 20 字符段落 **40.2µs**，其中「断行 + 成行」
  占 1.12µs/字符（塑形才 0.6µs/字符）。现在摊成四个平行数组（含前缀和，行宽 = 两次减法）、
  放得下且无硬换行就不进断行循环、单 run 全覆盖且无字距时直接复用塑形出的 run。
  20 字符 **40.2 → 19.3µs**（2.1×），3600 字符 6160 → 4916µs，断行段 1121 → 768ns/字符。

- **排版缓存两代有界，键不再做摘要（A202）**：`DeterministicMetricsProvider` 的缓存
  原来只增不减，而键里有文本（每次按键一个新键、日志页每行都不同）⇒ 长会话里只涨不落
  且没有症状。改成两代各 512 条，满了降代重开、命中上一代就提回（不整批清空 —— 那会让
  下一帧把所有文本重排一遍）。`Paragraph::keyFor()` 不再 `hash('sha256', …)`：3.6KB 文本上
  摘要本身就要 2.08µs，而缓存命中的唯一成本就是算键；PHP 数组键本来就按键逐字节比较，
  摘要只是让键变短。`keyFor()` 3600 字符 **3.39 → 1.05µs**。

- **cmap 摊平成数组 + 按码位记忆（A199）**：`TtfFace::glyphId()` 此前每次调用都在 10.1MB 的
  字体字符串上二分 1065 组（format 12），每步比较两次 `ord()`；而 `DeterministicShaper::shape()`
  每个字符要问两遍（`faceFor()` 判覆盖 + `glyphAdvance()` 取步进），实测 4.5µs/次。
  现在 `decodeCmap()` 在解析期把段表摊平成 PHP 数组（一次性 0.53ms），`glyphId()` 命中即记忆、
  `glyphAdvance()` 按 gid 记忆，塑形器改成一次 `resolve()`、链首覆盖就直接用链首。
  实测 1000 字符 **8.79 → 1.70ms**、3000 字符 **27.14 → 4.27ms**（约 6×），单次查表
  4527 → 40ns。`Paragraph` 有 cache，受害的是首次布局、每次按键、每次换数据。
  新增 `TtfFaceCmapTest` 覆盖 format 4 的 `idDelta` 与 `idRangeOffset` 两条分支
  （仓里只有 format 12 的真字体，这条分支没有真实样本能走到），
  量具 `tools/text-throughput.php` 判每字符上限与线性度。

- **字体资源进程级缓存（A200）**：`AppScope::metrics()` 每次 `new AppScope()` 都重造
  `latinFace()` / `cjkFace()` 与两份 `TtfFace`，约 9ms + 11MB。字体面本身只读，唯一可变状态
  是光栅缓存（产物 `GlyphBitmap` 是 `readonly`），共享反而提高命中率 ⇒ 改成静态单例，
  `TtfFace::fromFile()` 按「路径 + mtime + 大小 + 家族 + 字形源家族名」记忆（失败记 `false`）。
  实测第二个 scope 的 `metrics()` **6.40 → 0.16ms**，峰值内存 **44 → 18MB**。

- **语义树不再每帧重建（A196）**：`SemanticsRuntime::pump()` 此前只有「结构或焦点变了」走
  `full`，其余分支**每帧都整棵重建**——与 `SemanticsBuilder` 类注释和
  [语义指南](docs/guides/semantics.md) 里写的"不进每帧"相反，且所有示例都接了
  `setSemanticsSink()`，属生产路径。现在按**四个事实**门控：结构版本、内容版本
  （`Element::update()` 里 bump）、布局计数（`RenderBox::layout()` 里 bump）、焦点元素；
  四者都没变且不在动画 ⇒ 新增 `none` 档，不建树、不推送。实测 12000 盒的页面
  从每帧 6543µs（帧预算 39.2%）降到四次整数比较。判据 `SemanticsPushTest`
  新增两条：8 个空闲帧只推首帧、`bumpContent()` 后推一次且随即回到空闲。

- **`$this->可空字段?->m()` 的 AOT 禁令作废（A197）**：`aot-constraints.md` §六与多处源码
  注释断言该形状在 AOT 下"按运行时类名查表读属性、静默读成 `null`"。建最小探针实测
  （同实例 / 跨实例 `private` / 继承 `protected` 三种形状）**全部正确**，断言对当前 tpc
  不成立。全仓该形态 83 处，此前每处都被迫写成显式判空。新增常驻探针
  `probes/aot_nullsafe`（6 个翻译单元、`build.sh` 与 `aot_micro` 同约定）守回归，
  文档与注释改口径。

- **命中测试零分配（A198）**：`RenderBox::hitTest()` 每个节点都 `visitChildren(闭包)` +
  建 `$children` 数组 + `array_reverse()`，三次分配；`layout()` 的对齐平移同样。把
  `Element` 早就有的 `childCount()` / `childAt()` 上移到 `RenderObject`（默认 `0` / `null`
  = 叶子），`MultiChildBox` / `RenderProxyBox` / `RenderDock` / `RenderTable` 四个有子节点的
  盒覆写，**索引序 = `visitChildren()` 的绘制序**（`RenderDock` 抽 `PAINT_ORDER` 常量，
  `visitChildren()` 与 `childAt()` 共用一份）。实测 12000 盒的页面命中测试 811.7µs。
  覆写漏一处 ⇒ 子节点收不到指针事件（画面正常、点不中），判据在 `HitPartitionTest`
  与 `FocusRoutingTest`。

- **文档口径对齐与起点路径补全**：根 README 不再把 i18n 列为缺失，平台状态统一为"已过真窗口探针门、未做人工真机验收"；5 分钟上手改用固定文件名并说明 composer.json 只补 autoload；快速开始补上从自己的 Composer 项目出 exe 的完整 project.yml 模板。文档检查新增口径哨兵，修过的结论回潮时当场报红。

- **示例与实验项目统一读点写法（A195）**：`examples/users` 的列表页 / 注册页 / 状态栏改用
  `Bind::on` + 具名方法引用，列表改用 `Each::on`；组合根的纯 UI 回调用箭头函数与方法引用。
  `music` 的两个 Store 清掉 `$store = $this` 别名与 `static function use ($store)`，业务语义不变。
  指南补上读点 API 选择表，示例本身作为开发者可直接照抄的样板。

- **`Bind` 的 builder 释放落在 Element 私有副本（A192）**：A16 的 `releaseBuilder()`
  在卸载时直接改 `Bind` 的 builder，破坏了 `Widget` 可复用的契约；同一个 `Bind` 挂两处，
  卸一处会让另一处渲染成 `SizedBox::zero()`。新增 `Widget::copyForElement()`（默认零拷贝），
  `Bind` 覆盖为「封存模板 + clone」，`Element` 构造 / `update()` 取副本；释放只改副本，
  A16 的页面对象图回收与退出码探针不变。判据：`BindOfTest::testSameWidgetCanMountTwice`。

- **`Each::on` 补齐读方法列表入口（A193）**：与 `Bind::on` 对称，Store 只导出
  `visible(): array` 时不必手写 `Bind::make` + `Each::make`；key 仍必填。

- **读点收成「源或读方法 + 方法引用」（A191）**：`Bind` 加 `on(callable $read, \Closure $map)`，
  与 `of` 对称 —— Store 只导出返回值（`authLabel(): string`）时也能一行订阅，不必为了订阅
  改 Store 的公开面。`of` 收源、`on` 收读方法；编辑回调用方法引用（`$this->resetFlow(...)`）
  或箭头函数，`static function ... use (...)` 与 `$x = $this->x` 别名在应用层归零。
  分组值对象的下游统一收参数，不再二次订阅同一源；高频的 `progress` 从 `flow` 里拆出独立订阅
  （此前能刷新只因 `runFlow` 恰好同时写了 `message`）。music 试点：闭包 21→0、别名 19→0、
  `Bind::make` 9→0，AOT 探针 5/5、退出码 0。

- **帧税量具重新量得动重排（A6）**：`FrameTaxMeasure` 的 `layoutUs` 自 2026-11-21
  （`9abcea88` 给 `RenderBox::layout()` 加了「未标脏 + 约束相同 ⇒ O(1)」的快速路径）
  起量的是**干净树的早退** —— 2000 与 12000 节点都是 0.2µs，连带 `frame_tax_aot` 的
  S③/S⑤ 恒绿（S③ 判的是跨档比值，两边一起退化 ⇒ 自归一化照绿）。现在 ② 段先逐盒标脏，
  `layoutUs` 回到「全量重排」语义；新增 `walkUs`（单叶子脏的整树走查）= 一次输入的真实
  成本，A6 的判据改用它。**AOT 实测**：2000 盒 1293us / 12000 盒 9439us
  （0.79us/盒线性、与视口无关；解释器同口径 536 / 3587us）。
  判据改用 `Pipeline::layoutCount()` 增量这个**精确不变量**（全量 12002 盒 / 走查 4 盒，
  早退时是 0），不再靠机器相关的 us 阈值。**退役 P④**（`rebuild.layout ≥ 全量/2`）：
  盒复用之后 27 页里 8 页重建不重排，前提已反、两个方向都不成立。
  顺带修好 `probes/frame_tax_aot/project.yml`：12-08（`6b39b81d`）`RecordingSurface`
  挪进 `testing/` 后这里没跟上，探针已编不起来两周。

- **`Pipeline` 收口：删零消费者访问器，约束不收敛落黑匣子（A189）**：`lastConstraintDrift()`
  有写无读，而且它在**收敛的正常路径**上也写（稳态 2 轮是设计值）⇒ 读出来必是过期值，
  连同 `noteConstraintDrift()` 与字段一起删；`inFrame()` / `pendingAnimationCount()` 零调用，
  也删。约束反馈不收敛以前只进 `Errors` 与日志，现在同时落一条黑匣子告警
  （`noteRecoverable`，不用 `noteFailure` —— 那是崩溃根因槽且「只留第一条」）。
  三条「帧外举手必须叫醒帧时钟」的通道（标脏 / 树外合成 / 像素变更）以前各抄一份
  `if (!$inFrame) scheduleFrame()`，收进 `wakeOutsideFrame()`，新通道默认就是对的。
  **否决「从 `Pipeline` 抽 `FrameMetrics`」**：零依赖变化、且量具要给黑匣子的
  「整段跳过」判据供快照，抽走后每帧多跨两次边界（理由见裁决表）。

- **删掉 IME 的假扩展点（A188）**：`Drift\Text\TextInputClient`（`@api extension`，5 个方法）
  全仓零实现零调用，是「框架自绘组字」这条已否决路线留下的残留 —— Win32 壳只读
  `GCS_RESULTSTR`、`GCS_COMPSTR` 明写不读，`TextDraft` 也没有组合区间。真实的 IME 能力只有
  候选窗定位一条：`TextEditingBridge::imeCaretRect()` → `Application::imeCaretRect()` →
  `Platform::imeCaret()`，`CoordinateChainTest` 守着。三处文档（`concepts/rendering`、
  `start/overview`、`guides/text-and-theme`）已改成描述这条真路径，并写明预编辑串与
  macOS / X11 的组字是**未做**而不是留了口子。顺带修 `Clipboard` docblock 两条过期陈述
  （「M1 不实现，Win32 返回 `null`」与「第一个消费者是 `TextInputClient` 的 Ctrl+C/V/X」）。

  **Breaking（预览期）**：`Drift\Text\TextInputClient` 删除。没有实现者，迁移动作是
  「不再需要实现这个接口」；候选窗定位走 `Application::imeCaretRect()`，框架内部已接，
  应用侧通常不需要自己调。

- **渲染侧收掉三处系统性重复（A181）**：输入盒（单行 / 多行 / 格内编辑）的井外观收成
  `TextInputChrome` 一份值对象，构造器 14 → 9 个位置参数（4 个 `Color` 混排的位置错位
  从「静默错像素」变成类型不匹配）；自绘底 / 边收进 `PaintsOwnBoxChrome`（顶条 /
  两个输入盒 / 按钮，按钮另加悬停影子）；三个滚动宿主的协议实现收进
  `ScrollBarHostDefaults`，公式仍只在 `ScrollBarGeometry`、`$barOpacity` / `$thumb`
  留宿主。净 −327 行，golden 零漂移。输入井的态层从「整盒填充」改为「沿边描一圈」
  走 `RenderBox::interactionStrokeWidth()` 钩子，不再靠两个盒各覆写 20 行。

- **Io 层三处边界收口（A182 / A183 / A184）**：
  ① 响应头按 `name → list<string>` 存，折叠只在 `headers()` 一个读口。同名多值不再被
  `", "` 合并 —— `Set-Cookie` 的 `Expires=Wed, 21 Oct…` 原来会被逗号切成两半且取不回原文；
  新增 `HttpResponse::headerAll(name): list<string>` 给不可合并的字段（`Set-Cookie` /
  `WWW-Authenticate`）。`header()` / `headers()` 的折叠视图保留，老读法不改。
  ② worker 路径的 HTTP 失败恢复成 `HttpException`（带 `status()` / `url()`）：原来被通用
  边界压成 `Failure`，`instanceof HttpException` 会随 body 跨过 64KB 静默失效。
  wire 形状收成 `HttpResponse::toWire()/fromWire()` + `HttpException::toWire()/fromWire()`
  一对声明，job 只搬 `['response'|'failure']`。
  ③ I/O 完成事件按窗口归属：`IoPoller` 记注册窗、只派发本窗监听（同一事件不再被每个窗口
  各派发一次），`curl_multi` 的完成项由 `SettleQueue` 交回提交它的那一帧结算
  （`then()` 里的 `setState` 不再跑在别人窗口的 settle 段里）。

  **Breaking（预览期）**：`AsyncHttp::INLINE_BODY_LIMIT` 删除 → 用
  `HttpRouting::DEFAULT_INLINE_LIMIT`，或给 `AsyncHttp` 构造器传 `new HttpRouting($limit)`
  （阈值从此可调，测试不必造 64KB body）；`HeaderCollector::all()` → `lines()`
  （返回 `array<string, list<string>>`）；worker wire 去掉 `elapsedMs` 兜底（worker 与 UI
  同一份 exe，不存在旧 worker）。另：`followRedirects > 0` 与 multipart 同时给会当场抛
  （307/308 需要回卷流，本类没有 `SEEKFUNCTION`，原来会静默失败或重发残体）。

- **完成事件的归属补上「生命周期」与「第二条路」（A185）**：A184 只切分了**派发**，
  还差三处 ——
  ① **关窗**：归属窗被销毁后，它的事件永远等不到帧，`inFlight()` 永不归零 ⇒ 存活窗口的
  帧时钟再也不休息、`setTransport()` 永久抛。`EventLoop` 现在在 `WindowHost::destroy()`
  之前调 `Application::willDestroy()`，把本窗 `Pipeline` 标成已关闭；`SettleQueue` /
  `IoPoller` / `CurlMultiTransport` 在下一次 pump / poll 里把死窗的项**丢掉**
  （不 resolve 不 reject —— 没人接的 reject 会走 Fatal 序列，而窗口已关时应用通常不会再挂
  `catch`）。这与 Win32 丢弃给已销毁 hwnd 的消息同一条规矩。
  ② **后台任务的完成事件（此前完全没切）**：`Completion` 带 `owner`（提交时的
  `Pipeline::active()`），`PumpHost::complete()` 发现归属别的窗就转交；归属队列从
  `CurlMultiTransport` 提到 `AppScope::settles()`，两条路共用一份 —— 各持一份就是两套
  归属，其中一条迟早会漏（正是本条的由来）。
  ③ 队列 `drain()` 的恢复改到 `finally` 并记住"跑到第几条"：链上一旦抛，没跑到的项不能
  跟着丢。

  顺带：`IoPoller` 里注册在首帧之前（`owner === null`）的监听由**第一个轮询它的窗**认领
  （原来它会永远被每个窗各派发一次）；`HttpException::fromWire()` 与兄弟同纪律，缺键 /
  `status` 类型不对当场抛（原来会兜成"一条空消息的传输失败"）；`HttpRouting::inlineLimit()`
  删除（零生产消费者，测试改判 `needsWorker` 的边界行为）。

- **壳直接销毁的窗口补上同一条收尾，跨窗共享 Future 定性（A186）**：
  ① `EventLoop` 的 `!isAlive()` 分支（没有关闭守卫的窗口是壳自己 `DestroyWindow`）原来只摘表、
  不调 `willDestroy()` ⇒ 归属它的完成项永远等不到帧 ⇒ 存活窗口的帧时钟再也回不到无限等。
  两条关窗路径现在走同一条收尾；`Application::willDestroy()` 收成 `final`（壳销毁时 HWND
  已经没了，覆写者在这里碰窗口就是 `0×0` 紧约束 Fatal）。
  ② 丢结果不再静默：`settle/abandoned-owner`（已算完、等结算的；`PumpHost` 与 `SettleQueue`
  两条路共用一句文案）与 `http/abandoned-inflight`（还在途、整条请求被放弃）各报一条 `[DX]`。
  ③ A186：**跨窗口不共享 `Future`** —— 所有权是单值，这是帧归属的推论；两窗 `then()` 同一条时
  B 的回调跑在 A 的帧里、A 关窗时 B 永久 pending、任一窗 `cancel()` 剪掉另一条链。要共享就共享
  State/Store 或已结算的结果值。

- **文本编辑收成「键位 → `TextIntent` → 动作」（A176）**：`TextKeymap` 不再把 Win/Linux 键位
  当语义键位、靠 macOS 补丁；平台差异只在 `intentOf(KeyChord, OsFamily)` 一处。
  `⌘Backspace` / `⌘Delete` 现在正确删到行首/行尾（此前误当删词）。行级动作由
  `TextAreaState` 执行，其余落 `TextDraft`；单行框降级文档两端。

- **`⌃` 升级为独立语义位，macOS Emacs 键落地（A175）**：`KeyChord` 加 `$control`（字面 Control，
  与命令位 `$ctrl` 分开——`⌃A` 行首、`⌘A` 全选）。桥不再丢弃 `⌃`，`⌃F/B` 字符移动、
  `⌃D/H` 删前后、`⌃A/E` 行首行尾、`⌃K` 删到行尾、`⌃N/P` 上下行；行级走 `TextAreaState`，
  单行走 `TextKeymap`。`⌃Y`（yank）需要 kill ring，未做。

- **`⌥` 特殊字符与 `⌘←/→` 行首行尾（A174）**：桥之前把 `⌥` 和 `⌘` 一起当命令键，
  `⌥8` 的 •、`⌥` + 字母的 å 都被吞；现在只挡 `⌘`，`⌥` 继续产生文本。
  `⌘←/→` 落成裸 `Home/End`（多行框走 `moveToLineEdge`），`⌘↑/↓` 仍是文档首/尾。

- **菜单快捷键按平台显示（A173）**：`MenuItem` 原来直接印 `label()`，macOS 上显示 `Ctrl+R` /
  `Alt+Left`。新增 `KeyChord::nativeLabel(OsFamily)`：macOS 用 `⌥⇧⌘` + 键名符号（`⌘R` /
  `⌥←` / `⌘↩`），Win/Linux 保持 `Ctrl+Shift+Key`；`OsFamily::current()` 读宿主家族。
  桥键名判据升级为白名单（`BridgeKeyNamesTest`），替代只抓已知错的 `Arrow*` / `BackSpace` 黑名单。

- **新增第三平台 macOS arm64（AppKit），M1 未在真机验证（P7）**：`src/Platform/Macos/` 与
  `cpp-src/macos/` 一套壳 + 适配器，接窗口生命周期、事件泵、贴帧、DPI、系统外观、剪贴板、
  外部打开、错误框、IO 池与图片解码。端口形状一个没改 —— 新平台只加壳与适配器。
  - 桥是 Objective-C++（`.mm` + `-fobjc-arc`），ABI 仍只传原语、句柄是不透明 `int`。
    `tools/Abi/Contract.php` 的收集器因此按**扩展名族**取实现（`.cc` + `.mm`，A169）。
  - 坐标口径统一为「**ABI 边界一律物理像素**」：AppKit 的点↔像素换算只在桥内按
    `backingScaleFactor` 做一次；`place()` 与 `position()` 都按客户区左上角，往返自洽。
  - 渲染已接 Skia（A171）：`MacosSurfaceProvider` 按 `function_exists('drift_skia_canvas_create')`
    运行期探测，有桥走 `MacosPresenter` + `CanvasSurface`（每帧新建 + 显式 `dispose()`），否则退回软光栅；
    两个工程文件链 `cpp/skia-macos`（10 个 `.a` 整组列两遍 + system framework；ld64 无
    `--start-group`，`-all_load` 会撞 freetype 重复符号），`macos-build.yml`
    从 deps-v3 取包，探针新增 `[BACKEND] skia` 判据 —— 回退软光栅即红。
    `dialog()` / `tray()` 返回 `null`，材质 / `NSAccessibility` / IME 候选窗是显式 no-op。
  - 新增 `probes/macos_apple/`（探针门 + hello 编译可达性门）与 `.github/workflows/macos-build.yml`；
    `examples/hello` 加 `bin/macos` 组合根与 `project.macos.yml`。
  - **键位已收口（A172–A176）**：不加 `$meta`，`$ctrl` 是命令位，macOS 只认 ⌘；`$control`
    是字面 ⌃ 的独立位（`⌃A` 行首、`⌘A` 全选），方向键名统一成 `Left/Right/Up/Down`，
    键名优先布局字符；`⌘↑/↓` → 文档首/尾、`⌘←/→` → 行首/行尾，菜单按平台显示 `⌘R` / `⌥←`。
    编辑键收成「键位 → `TextIntent` → 动作」，平台差异只在 `intentOf()` 一处；`⌥` 特殊字符放行。
  - **已知缺口**：`Wait` 光标回落箭头（macOS 无公开 busy 光标 API）；滚动方向符号按 Apple
    文档取正，真机需复核；`⌃Y` / `⌃W` 的 kill ring 未接；`⌘Backspace` 在行首的并行动为
    （当前吞掉不删，macOS 原生会合并行）留待真机验证。

- **macOS 有了 Skia 构建通道，资产自 `deps-v3` 起随包发布**：新增 `.github/workflows/macos-deps.yml`
  （`macos-15` / Apple Silicon 原生编，不交叉编译），与 Windows / Linux 两条通道同形 —— 只产
  artifact，不写锁、不打 tag、不发 Release；`deps.yml` 因此多一个构建作业、第三份解包与第三次
  打包，提交信息变成三个平台。
  - `tools/skia/build-skia.sh` 加 `--platform=macos`：删 `-MT`（clang 里那是"给依赖文件指定
    target"）、把 `target_cpu` 改成 `arm64` 并追加 `target_os = "mac"`；Windows / Linux 的 gn args
    与改前逐字一致（dry-run 三平台逐一核对）。输出目录仍是 `out/Release-x64` —— 名字里的 x64 是
    历史包袱，架构只在 `args.gn` 里，CI 断言这两行都在。
  - `drift_skia.cc` 的 `exeDirA()` 补 `__APPLE__` 分支（`_NSGetExecutablePath`，macOS 没有
    procfs）。不补就是静默降级：字体还在（系统里找得到），只是确定性渲染的那份 Noto 不再生效。
  - **平台表改用 `sinceTag`（A170）**：`published: bool` 同时回答"能不能打包"和"这个 tag 发不发"，
    两件事在 macOS 上第一次分开，合在一个布尔上只能谎报。`version --check` 与 `sync-lock-anchors`
    的期望改按 `Platforms::releasedAt($tag)` 算，README 的哈希块从"按位置替换"改成
    "`# <平台 id>` + 哈希成对、按锁整段重写"。

- **deps-v3 三平台依赖包已发布**：`Cross-platform deps` run `48213832571` success，Release `deps-v3` 含 win-x64 / linux-x64 / macos-arm64 各 zip + sha256；发布提交 `bfa78db2` 上 `version --check` 绿。Windows `workflow_run` 补跑 `48215779090` success。
  - 依赖版本提升的 Verify 红窗已收：`verify.yml` 与 `windows-build.yml` 对 `DEPS_VERSION` 做 paths-ignore；bump commit `2475b66e` 上的旧锁不再被当作产品失败，锁与派生副本的真实性由 `deps.yml` 自己的 `version --check` 守。
  - `version --check` 增加 README 当前 DEPS_VERSION 行校验 + 变异自证，避免哈希块是 v3、人读表还停在 v2 的静默缺口。

- **Breaking：文本外观收成一份声明（A165）**：`Text` / `ReactiveText` / `LiveText` / `RichText`
  各有 7 条平行字段、`RichText` 是第 4 份半套、`TextStyleResolution` 要 7 个 abstract 访问器、
  `ReactiveTextState` 用 12 段分支把声明逐轴抄给内部 `Text` —— 加一根轴要改 5 处。
  更要紧的是其中两根轴被写成了"非空字段 + 隐含默认值"（`maxLines = 0` / `ellipsize = false`）：
  那不是覆盖，是**第二份基线**，于是 `style(TextStyle::of(22)->withMaxLines(3))` 的行数被无条件
  盖成 0（文档承诺了、实现没兑现）。
  - 新增 `TextStyleSpec`（不可变，角色 + 基线 + 6 条可空覆盖轴）与 `Traits/TextStyleSetters`
    （12 个链式 setter + 一个读口，字段住 trait ⇒ `Row`/`Column` 不为它付费）。合并规则只在 `Traits/TextStyleResolution::resolvedStyle()`
    一处（两次主题查表 + `TextStyleSpec::applyTo()` 的逐轴矩阵），矩阵在 Unit 层一张表判完。
  - `TextStyleResolution` 从 7 个 abstract 收到 1 个（77 → 27 行）；`ReactiveTextState` 的拷贝塌成
    `$text->adoptStyleSpec($widget->textStyleSpec())` 一行 —— 以后加轴不必记得改这里。
  - `RichText` 并入同一对 trait，**净得** `style()` / `color()` / `tone()` / `bold()`（此前整段换色
    只能给每个 `Span` 各写一次）。
  - **删掉 7 个未标注的访问器 ×3 类**（`explicitSize()` / `explicitBold()` / `maxLinesValue()` /
    `ellipsizeValue()` / `explicitStyle()` / `explicitColor()` / `toneToken()`）、`ReactiveText::roleInt()`
    与 `RichText::maxLinesValue()` / `ellipsizeValue()`；判据改用 `textStyleSpec()` 的字段。
  - `maxLines()` / `ellipsize()` 现在**只在自己被调过时**覆盖基线：`style()` 里带的这两个值生效，
    旧行为是缺陷。

- **Breaking：滚动读数按轴显式（A166）**：`ScrollMetrics` 的四个方法原本是 `?Axis $axis = null`
  （省略 = 主轴）—— 读代码看不出在问哪根轴，问错还静默答 0。改为成对出现：
  `offset()` / `offsetOn(Axis): ?float`、`maxOffset()` / `maxOffsetOn(Axis): ?float`、
  `scrollTo()` / `scrollToOn(Axis, float)`、`animateTo()` / `animateToOn(Axis, float, float, Curve)`。
  `?float` 的 `null` 才是"本容器没有这根轴"（`0` 与"在顶端"同形）。`LazyList` 的覆写点从
  `maxOffset()` 迁到 `maxOffsetOn()`，`maxOffset()` 一律由它派生 ⇒ 不会再出现"读主轴是 A、读轴是 B"。

- **正文色只剩一条路（A167）**：`RenderTextArea` 曾另收一个 `Color $textColor`，而 `TextAreaBox`
  造的 `TextStyle` 压根不带 `argb` ⇒ 多行框的正文色不在样式里，A160 的"换色只剩一条路"对它不成立。
  `TextAreaBox` 补 `withArgb()`、`RenderTextArea` 删掉那个参数；`argb === -1 ⇒ 黑` 的四份复写收进
  `Layout\TextPaint::color()`。

- **`Drift\Dev\Smoke\Frame\RecordingSurface` 兼容壳退场**：12 处引用改用 `Drift\Testing\RecordingSurface`。
  留着就是同一物两个类名，`::class` 比较不相等。

- **复核修复：外部打开不再冻住 UI，公开契约能查到 `LiveText`**：
  X11 的 `xdg-open` 是同步脚本（多数实现末行前台跑浏览器），初版用 `proc_close` 等退出码 —— 点一次「试听」消息泵就冻住到浏览器关闭。改成后台派发，返回值只表示「已交给系统」（Win32 仍能从 `ShellExecuteW` 读到拒绝码，两侧语义差异写进 `Launcher` / `Environment` 的契约注释）。工具探测从 `shell_exec('command -v …')` 改为纯 PATH 扫描并缓存结论：能力发现会在装配期与 build 期反复问，每次 fork 一个 `sh` 是白付的；三个 X11 端口（zenity/yad/xdg-open）共用 `X11\Tool::find()`。
  `Finder::text()` 补上第三类来源 —— 叶子产盒的 `RenderText`：`LiveText` 没有 `build()`、树里没有 `Text` 子节点，此前按可见语义查不到（`ReactiveText` 却能查到，两条同义路径行为不一致）。

- **外部打开能力 `Launcher` + `Environment::openUrl()`（A164）**：
  `Platform::launcher()` 是第四个可空壳服务（Win32 `ShellExecuteW` / X11 `xdg-open`），
  `AppScope::setLauncher()` 一处装配。应用只认 `Environment::canOpenUrl()` / `openUrl(string)`：
  只收 http(s)，平台不支持 ⇒ `false` + 一条 DIAGNOSTIC。协议策略只在门面一处，平台实现是薄桥；
  系统拒绝打开是外部条件而非缺陷，只留诊断并返回 `false` —— `RECOVERABLE` 在 debug 下会
  `exit(3)`，曾让「试听」失败直接退出应用。当前没有本地文件路径的消费者，故**不做 `openPath`**。

- **公开测试契约 `Drift\Testing\`（A163，@experimental）**：应用此前要测自己的控件树，只能 import 内部的 `Drift\Dev\*` 夹具 —— 那些不对外承诺，而且 `src/` 会被 AOT 全量编进 exe，测试 API 不能放那里。新增独立顶层包 `testing/`：
  - `Harness::make(Widget, w, h, ?theme)->pump()`：真跑 `Frame::run()`，不是只 `settle()` —— `LayoutBuilder` 的 builder 挂在帧的约束回路上，只 mount+settle 拿到空树。
  - `Finder::text()/key()/type()/semantics()`：按可见语义查，不按渲染盒。`text()` 同时认 `Text::content()` 与 `Button::label()` —— 按钮标签是控件字段、树里没有 `Text` 子节点。
  - `RecordingSurface`：实现提升到公开包（内部引用已全部改用这个 FQN，兼容壳已退场）。
  - 公开面不绑定断言库；`check()` / `SmokeTestCase` 是框架内部搬冒烟段的转接器。当前只有 pump + 查询 + 绘制命令表，输入注入等第二个真实消费者再加。

- **`Bind::of(Readable, $map)`：把读点的值当参数递进来（A162）**：
  `Bind::make()` 的 builder 恒收一个 `BuildContext`，于是"只读一个格子的值"也要写成
  `Bind::make(fn (BuildContext $ctx) => Text::make($cell->get()))` —— ctx 是纯噪声，
  值的类型只在渲染期才体现。新增 `Bind::of()`：

  ```php
  // 之前
  Bind::make(fn (BuildContext $ctx): Widget => Text::make('已选 ' . \count($rows->get()) . ' 项'))
  // 现在：类型标注就是断言，ctx 只在真需要时补第二个参数
  Bind::of($rows, fn (array $rows): Widget => Text::make('已选 ' . \count($rows) . ' 项'))
  ```

  ★ `$map` 收 `(值, BuildContext)`，**值在前** —— 只用值时写 `fn ($v)` 就够。
  ★ 不新增类型、不新增订阅路径：它返回同一个 `Bind`，读仍在 build 期发生，依赖由基座
  采集。★ **读不能提到构造期**：那样采集栈是空的，依赖登记不上、值变了永远不重建
  （判据钉这一条，变异会咬红）。不做类型检查、不做读时兜底 —— 写错在 `$map` 调用处
  响亮失败。

- **按钮的盒样式归主题：`ButtonTheme` 让应用能改"按钮默认长什么样"（A161）**：
  `Button::resolveBoxStyle()` 原先写死 `match ($variant)` 的四份 `BoxStyle`，应用没有
  任何入口改默认外观，只能在每个调用点重写 `->background()->border()->radius()`
  （实验项目 5 处逐字重复）。现在变体 → 样式的**值**住 `ButtonTheme`（`ThemeExtension`，
  四个 `?BoxStyle` 字段，`null` = 按全局主题推导），`Button` 只做"变体 → 字段"的分派：

  ```php
  $theme = ThemeData::light()->withExtension(new ButtonTheme(
      default: new BoxStyle($green, $border, 1.0, 8.0),
  ));
  ```

  ★ 主题表是**整份替换**该变体，不做字段级合并 —— 应用要能表达"去掉描边"，而
  `BoxStyle::mergedOver()` 的 `hasBorder()` 语义表达不了"清掉"。字段级合并只发生在
  **显式修饰 vs 主题表**那一次（`->background()` 只压底色，描边仍取主题表），合并实现
  仍只有 `BoxStyle::mergedOver()` 一处。

  ★ 高度 / 内距**不进**这张表：它们是 `Modifier` 的几何声明，`->height(46)` 与
  `->width(104)` 同级，是调用点的布局决策。收进来会让"一个按钮想矮一点"变成必须再注册
  一份变体。

  ★ 为什么不是 `ThemeData::buttonStyle(ButtonVariant)`：`ButtonVariant` 住 `Drift\Widget`，
  而 §4.3 的 `Theme|Widget` 环写明"反向只走 `BuildContext.php` 一条文件例外"。分派留在
  `Button`、值住主题层，与 `TableTheme` 同一个样板。

  判据四级各一条（`tests/Unit/Theme/ButtonThemeTest.php`）：未挂扩展 ⇒ 内置 token 推导；
  挂了但没给该变体 ⇒ 仍走内置；给了 ⇒ 主题表赢（含"无描边"）；显式修饰 ⇒ 压过主题表且
  只压声明的维度。变异两向全咬红。

- **颜色是样式的字段：`TextStyle` 收编 `argb`，换色不再需要 `ThemeScope` 壳（A160）**：
  文本原先被拆成**两条轨** —— `ThemeData::textStyle(role)` 给字形、`textColor(role)` 给
  颜色，`RenderText` 再把颜色当构造参数单独收。结果是"给一段文字换个色"必须**绕开
  `Text`** 包一层 `ThemeScope`（实验项目里那个壳叫 `label()`，37 处），而颜色映射存在
  两处 ⇒ 漂移即"判等说相同、实际画不同"。现在颜色进 `TextStyle`：`textStyle()` 返回
  含色的完整样式，`textColor()` 降级为同一映射的糖；`Text` / `ReactiveText` / `LiveText`
  各加三个覆盖口 —— `style()`（整份替换）、`tone(ColorToken)`（随主题）、`color(Color)`
  （硬色），派生逻辑三控件共用 `TextStyleResolution` 一处。

  优先级固定一次：`style()` 整份替换 → 样式没带色时继承角色色 → `tone()` → `color()`
  → `size()` / `maxLines()` / `ellipsize()` / `bold()`。**"换字号不该把字变黑"是显式
  保住的行为**，靠第二步。

  ★ 颜色**不进 `cacheKey()`**：它只参与绘制、不影响塑形，放进来只为"颜色属于样式"这
  一个来源，排版缓存键仍按排版输入算。★ 表示用 `int argb` 而非 `Color`：`Drift\Text`
  不得依赖 `Drift\Rendering`（§4.3，这条由 `dependency-direction` 规则当场咬红过一次），
  `-1` = 未指定，与 `TextSpan::$argb` 同一条表示。`ThemeData::$styles` 静态驻留样式实例，
  键为 `(字号, argb)` ⇒ 相邻两帧同一实例，`RenderText::matchesConfiguration()` 走身份比较。

  判据：`textStyle()` / `textColor()` 全角色同源；换色**判不等但缓存键不变**（两个方向
  都断言）；同角色解析出**同一个实例**；`tone()` 跟随主题、`color()` 不跟随。变异三向
  全咬红（argb 进 `cacheKey()` / `color()` 不生效 / 去掉样式驻留）。

  **Breaking**：`RenderText` / `RenderRichText` / `RenderTextField` 构造去掉 `Color` 参数
  （颜色从 `TextStyle` 取；`RenderTextField` 的占位符色仍是独立参数 —— 那是同一个样式的
  另一个状态色）；`TextStyle` 构造末位新增可选 `int $argb = -1`（位置参数调用不受影响）；
  `ThemeData::textStyle()` 现在**带颜色** —— 若外部代码把它当"纯排版样式"再自己配
  `Paint`，颜色会被样式里的值覆盖。新增 `TextStyle::withArgb()`、
  `Text` / `ReactiveText` / `LiveText::style()/tone()/color()`。

- **构建可达的匿名路径可证了：取包删掉整个 token 路径 + 一键端到端验证器（A159）**：
  1.0「构建可达」要求陌生人 clone 后不靠 token 编出 hello，但 `depsToken()` 默认会读
  `GITHUB_TOKEN` / `GH_TOKEN` / `~/.git-credentials` —— 在配了 token 的机器上跑绿的是
  API asset id 路径，不是匿名直链。仓库公开 ⇒ 取包侧**不再有任何 token 路径**：
  `fetch-deps.php` 删掉 `--token=` / `--anonymous` 两个开关与 API asset id 分支，
  `githubSource()` 只走匿名直链；发 release 的写 token 拆到 `depsWriteToken()`。
  Windows / Linux 两个公开构建门的取包步骤不带 token、不带开关，干净 runner 上的
  全流程因此就是"陌生人的机器"证据。新增 `php tools/verify-fresh-clone.php`：从
  `origin` 的公开地址匿名 clone，拒绝已带 `vendor/` / `cpp/` 的 checkout，在隔离
  `HOME` / `COMPOSER_HOME`、清空 token 的子进程里依次跑匿名取包 → composer → doctor
  → 全量 AOT → 真机探针，逐步打印 exit 并把失败分成「网络/公开渠道」与「产品/工具链」。
  单测三向：取包遇到两个 token 参数都报未知参数，发 release 仍从参数 / 环境变量 /
  凭据文件取到写 token。**门槛已由公开 CI 封闭**：clean runner 上 `Verify` /
  `Windows x64` / `Linux x64` 三条 workflow 全绿，Windows 日志写明
  `取源 : 匿名直链（公开仓库，无 token 路径）` → SHA256 一致 → 解压 599 entry →
  AOT + 真机 probe 成功。本机代理仍挡 git CONNECT 与 release 资产，属环境故障。

- **位置是每根轴的属性：`ScrollMetrics` 按轴读数，宽表横向终于能报给读屏（A158）**：
  `ScrollMetrics` 原先只表达**主轴**（`Table` ⇒ 竖向），次轴在 C++ 侧统一报"不可滚" ——
  宽表横向明明能滚，读屏的 `IScrollProvider` 却报 `HorizontallyScrollable=false`、
  百分比恒 `-1`，拖不动也没有进度。现在接口新增 `scrollAxes(): list<Axis>`（首个是主轴），
  `offset()` / `maxOffset()` / `scrollTo()` / `animateTo()` 统一加 `?Axis $axis = null`
  （省略 = 主轴 ⇒ 现有调用点零改动；认不得的轴返回 0 / 空操作）。`Table` 报两根轴
  （竖向主轴 + 横向次轴），其余三个容器各报一根。语义载荷 `scrollAxis:int` 改成位掩码
  `scrollAxes:int`，`scrollOffset` / `scrollMax` 拆成 `scrollOffsetH/Hmax/OffsetV/MaxV`；
  C++ 侧按位掩码判"该轴可滚"，`Scroll()` / `SetScrollPercent` 两轴各算各的（一根都滚不动
  才报不支持），滚动位置变更事件也按轴分别 raise。顺手把 `tools/probe-uia.py --verify-scroll`
  从"钉住横向必须不可滚"改成逐容器逐轴按 UIA 契约判（不可滚 ⇒ `NoScroll` + 视口 100），
  并加了空转闸（一个可滚的都没有就不算过）；校验挪到点击**之后**跑 —— 首页往往没有溢出内容。

  **Breaking**：`SemanticsNode::$scrollAxis/$scrollOffset/$scrollMax` 改名为
  `$scrollAxes`（位掩码 `1` 水平 / `2` 垂直）+ `$scrollOffsetH/$scrollMaxH/$scrollOffsetV/$scrollMaxV`，
  `SemanticsTree::toArrays()` 的载荷键同步改名（自定义平台侧解析这组键的要跟）；
  `ScrollMetrics` 新增 `scrollAxes()`，四个方法各多一个可选的 `?Axis $axis`。
  实现了 `ScrollMetrics` 的第三方容器补一个 `scrollAxes()` 即可（单轴返回 `[$this->scrollAxis()]`）。

- **内容筛短后偏移不再是假值：夹取即通知，`maxOffset()` 不再答上一份内容（A157）**：
  虚拟列表的偏移在"内容变化后还原"这条路上只 `set()` 不夹 —— 内容被筛短时留下一个超过
  新上界的值，`ScrollController::offset()` 读到越界位置、`onChanged` 也不响，应用按
  `offset >= max - 8` 判"到底了"会误判成真（"回到顶部"按钮一直亮着）。现在还原走
  **先夹、再落、再报**（`LazyListState::applyRestored()`），并让锚点跟着夹后的偏移走
  （否则下次内容变时按旧格判，会差一行甚至跳回顶部）。`maxOffset()` 在 `LazyList` 上
  改用"项数 × 格长 − 视口"的算术，不再问盒 —— 内容刚变、盒还没重建时问盒会答上一份
  内容的上界。`build()` 仍回写夹值兜底同帧换视口，但不触发回调（build 期不能跑应用代码）。
- **换句柄不再静默失效：绑定跟着声明走（A156）**：`ScrollController` 只在容器挂载时登记、
  卸载时解绑 —— **"声明变了"那一处没有**。重建时给容器换一个新句柄，新句柄的 `target`
  从未登记（`offset()` 恒 0、`jumpTo()` 石沉大海），旧句柄还挂在活着的容器上，两头都不
  报错。现在四个滚动容器（`ScrollView` / `LazyList` / `Table` / `TextArea`）都在
  `didUpdateWidget` 里重新对齐绑定（`bindScrollController()`，幂等：先解旧的再挂新的），
  逻辑收在新的 `ScrollControllerHost` 里。顺带：`ScrollController` 的四个
  `$this->target?->m()` 改成"先取局部变量再判空"（AOT 点名的静默读空形状，而 `offset()`
  每次滚动都跑）；`Table` / `TextArea` 的偏移通知改成无条件调（去重是 `sync()` 的职责）。
- **「有绝对位置」补齐到四个滚动容器：读屏能滚表格、句柄能驱动表格与多行框（A155）**：
  `ScrollMetrics`（偏移 / 上限 / 定位 / 主轴 / 视口）原先只有 `ScrollView` / `LazyList` 实现，
  `Table` / `TextArea` 只实现 `Scrollable` —— 而读屏 `IScrollProvider`、`ScrollController`、
  翻页键兜底三条路都只认前者，于是对这两个容器静默缺席：读屏拖不动表格、日志表格没法
  `jumpToBottom()`。现在两个 State 都实现 `ScrollMetrics`（视口取行区 / 可见区，与
  `pageStep()` 同口径），并给 `Table` / `TextArea` 补上与 `ScrollView` 同形的
  `controller()`；`ScrollController` 因此可挂到它们上（`onChanged` 照常回调）。
- **滚动条整条可点：轨道空白处翻一屏，且不再穿透到内容（A154）**：条是 `paint()` 画的、
  不是子盒，命中测试看不见它 —— 旧实现只接管 thumb，轨道于是成了洞：点表格右缘会选中
  那一格、点按钮右缘会激活按钮，且没有任何反馈。现在**整条轨道**归它自己：落在 thumb 上
  拖动，落在空白处往那一侧翻一屏（步长问盒：表格扣表头、多行框扣内边距），两种都吞掉
  按下、不穿到内容。轨道几何与 thumb 同源（`ScrollBarGeometry::trackRect()`），内容装得下
  时不画条也就不占像素。命中同时改成沿**整条父链**、从最外层问：内层装得下（没有条）时
  不再挡住外层的条，两层条重叠时归画在上面的那根（A153 同一族）。
- **滚轮与焦点显现都走滚动链（A153）**：原来「只滚最近的 `Scrollable`」，于是内层
  **装得下**（`maxScroll == 0`）或**已经滚到头**时，最近的那个收下增量却什么都不做 ——
  表单页里的短列表、滚到底的表格，轮子转它不动、页面也不动，且不报错。
  改成沿父链找**第一个真能滚这个方向的**视口：`ScrollBarHost::canScrollBy(axis, delta)`
  返回 `true` / `false` / `null`，只有 `false`（真到头）才往上层找；`null`（盒没排过）
  当「能」处理 —— 那时 `maxScroll` 恒 0 是「还不知道」不是「装得下」，按 `false` 处理会让
  首帧前的滚轮越过内层。内层还能动就绝不越过它，所以「外层不吞内层事件」不变。
  焦点显现同步收口：`revealFocused()` 原来硬编码 `RenderScrollView`，`Table` / `TextArea`
  在页面里时直接早退；改成沿父链**逐层** `ensureVisible()`，目标矩形每层按该层内容坐标
  重算 —— 焦点在折叠线下的列表里时，外层会把它带进视口。
  新增 `tests/Feature/App/ScrollChainTest.php`（5 条）与夹具 `NestedScrollApplication`。

- **界面文案落点表带参数位置，表本身由自测双向守（A152）**：`ui-text-literal` 原来只认
  5 个方法名的第一个实参 —— `semanticLabel` 是化石（`src/Widget/` 没有这个方法），
  `helper` / `tooltip` / `semantics` 是真实落点却漏登记，`Text::of` 的前后缀位置判不到。
  改成「方法名 => [实参下标, 角色]」，按位置取实参；`new` 刻意不收（第一跑误报 6 条
  异常消息，而 `new Text(...)` 在本仓 0 用法）。`selftest` 守两条：夹具条数 == 表条数、
  表里每个方法名在 `src/Widget/` 真实存在（化石会红）。
  落地抓到真货：`TableState` 的行无障碍名硬编码中文（`行 3`），改成 `table.row` +
  `:number` 占位符，随包 `en` 表补 `Row :number` —— 英文界面的读屏不再念中文。

- **lint 自测不再空转，且进了唯一清单（A151）**：`tools/selftest.php` 用 `$expected[$name] ?? []`
  取值，把「没登记」与「登记为空」压成同一个 `ok` —— 5 条规则（3 条未登记、2 条显式写 `[]`）
  一直在报「该响 0」，**它们能不能响从来没被证过**。改成注册表 / 期望表 / 产出三向对账：
  空数组一律算没验过，期望表里留着规则名而注册表没有也会红。
  补夹具时暴露两个真 bug：① `namespace-mismatch` 在夹具世界**结构性不可测** —— 夹具
  `composer.json` 的 psr-4 dir 写物理目录（`Drift/`），而 `SourceFile::path()` 是投影后的
  `src/…`，`expectedNamespace()` 恒 `null`；让 dir 与投影对齐即恢复射程，不改量具、不加豁免表。
  ② `lane-owner` 把注释当代码 —— 新增 `SourceFile::codeOnly()`（注释字符换空格、换行保留，
  与 `code()` 逐字节等长），规则改用它。
  `lint --selftest` 原先是孤儿入口（CI 与 `verify` 都不跑），新增 `lintrules` fast step。
  fast 16 ⇒ 17 步。

- **文案的第二维：占位符（A150）**：日视图标题不再取 `YearMonth::label()`（算出来的中文串），改成
  `:year 年 :month` 两个占位符，`:month` 取的是 `calendar.month.N`（**月名**，不是数字）—— 英文语序
  是 `October 2026`，只有整句交给译文才对；月名复用已翻好的键，所以应用翻了月名，标题语序自动跟着对。
  随包 `en` 表补一条 `:month :year`，于是 `Locale('en')` 下的日历标题从 `2026 年 12 月` 变成
  `December 2026`（此前是英文界面里唯一还露中文的地方）。
  `tools/i18n.php` 增加**占位符集合对账**：源码缺省里的 `:name` 必须与每条表条目逐名一致（只比集合
  不比顺序）—— 表里写 `:months` 而代码传 `month` 时，英文界面会直接露出 `:months`，而中文一切正常。
  家族判据同时补上**连续**：`calendar.month.*` 少一条时那一格会静默回退中文，而"这一族有翻译"照样绿。
  缺省文案因此必须是字面量；`I18nKeys::computed()` 的豁免清单删掉（现在零条，判据不再有例外）。

  **Breaking**：`calendar.title.day` 现在吃 `:year` / `:month` 两个参数。应用自己给这条表项时要带上
  占位符（静态文案仍然可用，只是不会跟月份变）；`BuiltinMessages::keys()` 换成 `entries()`（返回整张表）。

- **系统语言进 `Platform`，协商在组合根（A149）**：`Platform::uiLanguages()` 是与 `configDir()` 同类的
  **进程级**查询（不收句柄）：BCP 47 标签列表、用户最想要的在前，答不上来返回空数组（与"用户没偏好"
  同一处理）。Win32 走 `GetUserPreferredUILanguages(MUI_LANGUAGE_NAME)`（拿 BCP 47 而非旧式 LANGID），
  X11 读 `LANGUAGE` → `LC_ALL` → `LC_MESSAGES` → `LANG` 第一个非空的并剥掉 `.codeset` / `@modifier`、
  `C` / `POSIX` 不算语言。`LocaleNegotiator::negotiate($available, $preferred)` 是**纯函数**：
  RFC 4647 lookup，按偏好顺序 × 由具体到泛化（`en-GB` 命中 `en`），**不做近似匹配**（`zh-TW` 不命中
  `zh-CN`），没匹配返回 `null` 让调用方用默认。`examples/users` 的组合根是样板 —— 系统是 `en-US` 时
  框架文案（窗口按钮无障碍名、`请选择` 一类）真的出英文。
  ★ 声明要按系统报的形状写：Windows 的 MUI 列表给 `zh-Hans-CN`，lookup 只从尾部截断 ⇒ 只声明
  `zh-CN` 的简体应用在中文 Windows 上会**静默落到默认值**（现象与协商成功一样）。示例声明
  `['zh-Hans', 'zh-CN', 'en']`，单测钉住这个坑。

  **Breaking**：`Platform` 接口新增 `uiLanguages(): array`。自定义平台实现补一个方法即可（答不上来
  就 `return []`）；`HeadlessPlatform` 已带 `withUiLanguages()` 供测试塞偏好。

- **英文随包 + 换语言有了运行时入口（A148）**：`BuiltinMessages` 带一张 `en` 表（47 条，覆盖
  A147 引入的全部框架文案），`BuildContext::text()` 变成**应用表 → 随包表 → 源码缺省**三级回退。
  应用装不装 i18n，`Locale('en')` 下的框架文案都是英文 —— 那些字符串应用根本没写过，没法自己翻；
  中文不另发一张表（源码缺省就是 `zh`）。`Locale::parents()` 补上回退链（`zh-Hant-TW` ⇒
  `zh-hant-tw` / `zh-hant` / `zh`，在 `-u-` / `-x-` 扩展段前截断），随包表按链由具体到泛化找。
  **Breaking**：`environmentValues()` 收成 `final`，唯一写入口是新增的
  `Application::setEnvironment()`（构造期装一次；挂载后调用即热切换，与换主题同一条下发路径
  `pushContext()`）；`ApplicationHost` 去掉 `environmentValues()`（快照改由 `AppShell` 持有，
  门面只持壳）。`BuildContext::withTheme()` / `withEnv()` / `withWindow()` 在值没变时返回同一实例
  —— `Element::applyContext()` 的幂等判据是对象身份，此前每次都造新实例，等于把那条短路废掉
  （每次主题事件全树重建）。新增静态门 `tools/i18n.php`（源码字面量键 ⇄ 随包表双向对账，
  `verify` 的 `i18n` 步）；`CalendarView::stepLabel()` 的键从变量里挪回 `text()` 实参位置，
  否则对账扫不到。

- **lint 新增 `syntax`：输入得先是 PHP**：`token_get_all()` 默认只做**词法**，语法错误在 token
  层看不见 —— 一个根本不解析的文件会让其余每条规则在空 token 上静默跳过，整仓照样报「0 error」。
  判据落在 `SourceFile` 构造期的 `TOKEN_PARSE`（解析失败即留空 token + 记行号），规则只把结果
  转成诊断。★ 2026-12-06 真事故：`AsyncView` 里写了 `static fn ($v) use ($r): Widget =>`
  （箭头函数不能带 `use`），lint 全绿，直到跑 unit 才吐 `ParseError`。夹具 `SyntaxBad` /
  `SyntaxGood` 一对（前者是真的不解析的文件）；lint 41 ⇒ 42 条。

- **框架自带文案全部可本地化（A147）**：四种「产生子描述」的工厂统一接收 `BuildContext` ——
  `StatelessWidget::build()` / `State::build()` / `MultiChildRenderObjectWidget::kidList()` /
  浮层内容工厂 `\Closure(BuildContext): Widget`。规则是「谁产生 `Widget`，谁就看得见环境」；
  渲染盒（`RenderBox`）**仍然拿不到** ctx —— 它只管几何与绘制，文案在描述期就定好了。
  至此 `AppBar` 窗口按钮、`ComboBox` / `Select` 的占位与空态、`DatePicker` / `DateTimePicker`
  占位、`TimeView` 三列名、`Modal` 关闭、`ErrorPlaceholder` 与错误边界、`AsyncView` 三态默认支
  都走 `$ctx->text()`，键名见[多语言指南](docs/guides/text-and-theme.md)。
  占位符字段降成 `?string`：`null` 时才按 ctx 解析，应用显式 `->placeholder()` 仍压过消息表。
  `ErrorPlaceholder` 的前缀改走 `:message` 占位符，译文可以改语序。
  顺带删掉 `MultiChildRenderObjectWidget::expandChildren()`（只服务单子控件的 `ProxyElement`，
  多子控件走 `MultiChildElement`，此前是死代码）；`AsyncView` 的 `$error` 从「必有值」降成
  「可空 + `??` 分流」，删掉 `errorOverridden` 布尔。默认路径逐字不变（整页基线零改动）。

  **Breaking**：`MultiChildRenderObjectWidget::kidList()` 现在收一个 `BuildContext`。
  自定义多子控件把 `kidList(): array` 改成 `kidList(BuildContext $context): array`；
  用不到就照样写形参（PHP 允许忽略），要用直接 `$context->text()` 即可本地化。
  `AsyncView` 的**用户分支签名不变**（`\Closure(AsyncValue): Widget`）—— AOT 校验实参个数，
  改签名会让既有调用点真机崩；需要 ctx 就在外面套一层 `Bind`。

- **语境值沿树下行（A146）**：`BuildContext` 新增 `EnvironmentValues` 快照槽，承载主题之外的横切值
  （locale / 消息表 / 阅读方向 / 应用自定义）。键是类名、读取是一次按键、**不做向上查找**；
  子树局部覆盖用 `EnvironmentScope`（与 `ThemeScope` 同形状，换快照不重建子树），语义是
  **按键合并**而非整份替换。根注入走 `Application::environmentValues()`，默认空快照 ⇒
  现有应用零改动；只在建根上下文时读一次，**没有运行时切语言**，换语言要重建根。
  i18n 最小闭环：`Locale`（BCP 47 标签 + 语言级 RTL 判定）、`Messages` 契约、
  `ArrayMessages`（`:name` 占位符按名字长度降序替换，避免 `:n` 吃掉 `:num` 的前缀；
  缺失返回 key 而不是空串）。`CalendarView` 是第一个消费者：`calendar.weekday.1..7` /
  `calendar.month.1..12` 有就换、没有就逐条回退原文案 —— 默认路径逐字不变，整页基线零改动。
- **`BuildContext::text()`：查表 + 回退收进上下文**：`$ctx->text('key', '缺省文案')` 替你判
  "装没装 / 有没有这条"，缺了回退缺省值而不是 `translate()` 返回的 key。占位符替换抽成
  `Text\Placeholders` 唯一实现（`strtr` 最长键优先 + 单次扫描）。`CalendarView` 的全部文案
  （星期 / 月格 / 三档标题 / 六个翻页语义）都走它；翻页文案按"每种组合一条完整 key"给，
  不拼 `上` + `个月`（英文 `Previous month`、法语 `Mois précédent` 语序不同）。

- **判据夹具不再靠文件加载顺序共享**：扫全仓「定义在 `*Test.php` 尾部、被别的文件引用」
  的类，修掉三组 —— `CounterApplication` / `CounterProbe` / `CounterState` 下沉
  `tests/Support/`；`QueryApplication` / `QueryProbe` / `QueryState` 下沉
  `tests/Feature/Debug/`；`DeferredHost` 下沉 `tests/Feature/Watermark/`。
  此前 `NetworkTest` / `AlignTest` / `DebugSessionTest` / `BusyGateTest` 单跑分别报
  2 / 1 / 8 / 4 个 `Class not found`，全量能过只是加载顺序的巧合。
  取状态改走 `Application::state()`（`root()->findStateOf()`），删掉静态 `$last`：
  同进程连跑用例时它会把上一个用例的实例留给下一个，症状是状态写到陌生节点而不报错。
  `FrameScheduleTest` 自建的那套 `CounterWidget` / `CounterState` 一并删掉、复用同一夹具
  （`bump()` / `n` 即 `increment()` / `count`）。判据条数不变。

- **网络耗时分解（A145）**：一次请求的耗时从「一个总时长」变成互斥六段 ——
  `dns` / `connect` / `tls` / `send` / `wait` / `download`，加和恒等于总时长
  （三场景实测误差 0.00）。TLS 单列而不是像 HAR 那样藏在 connect 里：实测
  HTTPS 的 TLS 是 518ms、最大段，藏起来等于把最大瓶颈报成「连接慢」。
  `redirectMs` 是重叠项（实测含它加和 44.33 > total 39.91），只作参考、不进加和。
  分段可空：worker 回传与旧证据包只有总时长，此时五段为 `null` 而非 `0` ——
  0 会被读成「这段不耗时」，是相反的事实。出口三处同口径：CLI 列表加「瓶颈」列、
  `debug-network --request=N --timing` 给六段条形明细、Web 列表同一列且与 PHP 同算法。
  值对象 `App\Io\HttpTiming`；`HttpResponse::elapsedMs()` 降为 `timing->totalMs` 的投影。

- **Web 内存面板接上已注册的查询面**：新增 `/api/memory`（走 `QueryRouter` 已有的
  `memory` 查询，透传 limit）+ 侧栏面板，进程标量与活树对象存活跨度按 CLI 同源字段呈现。
  离线包没有活树时明确报"不支持"，不画空表冒充"没有对象"。不新增采集、不进证据/schema/指纹；
  契约判据 3 条 / 22 断言，limit 写死与路由缺失两处变异均咬红。

- **静态守门器收进验证唯一清单**：`check-debug-scope` / `check-web-routes` 从 CI 手写 gate
  改为 `VerifyPlan` 的 static/fast step —— `verify --list` 可见、`verify --fast` 真跑，
  缺陷题库也从同一清单生成通道（此前这两条的「牙」无人回答）。
  `check-web-routes` 判据主体抽成 `Build\WebRoutes`、合成用例迁 unit 档，
  移除 `--selftest`；CI 加反向断言禁止 gate 写回 YAML，报告断言钉住两条 step 真跑。
  fast 13 ⇒ 15 步。

- **盒样式唯一存储判据归 lint（A143）**：删掉 `smoke.php` 里反射遍历 `[Button, PopupPanel, AppBar]` 的窄判据，换成 lint 规则 `box-style-storage` —— 覆盖**全部 41 个产盒 Widget**（两条工厂路径都算），类型走 FQN 比对，可空 / 限定名不再漏。判据从 `pr` 档提到 `fast`，档位前移；射程严格限 `src/Widget/**`，不误伤 `src/Layout/Render*::$box` 与 `Modifier::$style`。

### Breaking

- **后端选择改为 `RenderBackend` enum**：`Win32Platform` / `X11Platform` / `MacosPlatform` 与三个 `SurfaceProvider` 的 `?string $renderer` 改为 `?RenderBackend`；`new Win32Platform('soft')` 要写成 `new Win32Platform(RenderBackend::Soft)`。`RenderBackend` 从 `Drift\Platform` 移到 `Drift\Rendering` 并成为公开面；未知字符串由 `RenderBackend::from()` 抛 `ValueError`，不再静默降级。

- **观测面重做（A134）**：`Application::setDebugRecorder()` / `debugRecorder()` 改为
  `setTraceSink()` / `traceSink()`，参数是 `Drift\Debug\TraceSink` 而非 `Recorder`。
  `Recorder` 及其 15 个证据类型从 `src/Debug/Session` 搬到 `devtools/Debug`，命名空间
  `Drift\Debug\Session` → `Drift\DevTools\Debug`。`src/Debug` 只剩 `Trace`（事件总线）与
  `TraceSink`（契约）；`Recorder::install()` 保留为 devtools 侧薄工厂，用法不变。

- **阴影公开面重做（A133）**：`Widget::shadow(float $alpha)` 改为 `shadow(BoxShadow ...$layers)`
  （零参 = 清空，顺序即绘制顺序）；`Modifier::withShadow(float)` 改为 `withShadows(array)`；
  `ShadowPainter::paintOutside()` / `tryPaint()` 合并为 `paint(Canvas, Rect, float, BoxShadow)`。
  新增 `Drift\Rendering\BoxShadow`（颜色 + `dx` / `dy` / `blur` / `spread`，不含矩形 ——
  声明期不知道盒多大）。旧写法 `->shadow(0.12)` 改成
  `->shadow(BoxShadow::elevation(Elevation::Floating))`，或直接 `new BoxShadow(...)` 给
  颜色与偏移。降级形状也收进 `ShadowPainter`：`Button` 与 `PopupPanel` 不再各写一份。
- **`PopupPanel::elevation()` 改名 `shadowBlur()`**：旧名与 `Elevation` 的浓度档位
  （`0.06` / `0.12` / `0.18`）撞词，而它收的是**像素**（模糊半径，同时决定 `2×` 盒内留白）。
  写 `->elevation(0.12)` 想「浮一点」会得到 0.12px 的模糊 —— 等于没有，且不报错。
  同时 `OptionPanel::ELEVATION` 常量改名 `SHADOW_BLUR`；三个内置面板（Option / Snackbar /
  Tooltip）已同步。
- **示例与内部工程分家（A120）**：`apps/` 拆为 `examples/`（hello / tutorial / showcase /
  users / watermark）与 `dev/`（开发壳 + `bench` + `pacing`）。构建脚本统一通过
  `tools/ProjectCatalog.php` 解析工程，`php tools/drift-build.php <app>` 仍按名字工作；
  依赖旧 `apps/` 路径的脚本、文档或本地分支需要同步迁移。命名空间不变，Composer 的
  PSR-4 路径已更新。
- **`alignSelf` 收成 `?FlexAlign`（A127）**：`Widget::alignSelf()` / `Modifier::withAlignSelf()` /
  `RenderBox::setFlexIntent()` 的末参从 `int` 改为 `?Drift\Geometry\FlexAlign`，`null` = 跟父容器的
  `crossAlign`；`RenderBox::ALIGN_*` 五个常量删除。`FlexAlign` 从 `Drift\Layout` 迁到
  `Drift\Geometry`（`Modifier` 要持有它，渲染层不能反向依赖布局层）。手写 `int` 的调用点
  改成枚举常量或 `null`。
- **删三个无消费者的几何方法**：`Matrix2D::singularHint()`（注释声称"供 `Errors::report`
  复用、避免两处文案漂移"，而全仓既无第二处文案也无调用；`inverted()` 返 `null` 时命中
  测试是**有意静默**，没有可挂载的报错点）、`Matrix2D::decomposeAxisAligned()`（为"光栅
  后端按轴对齐走改尺寸"准备，该优化从未落地，真实路径是 AABB 降级）、
  `BoxConstraints::enforce()`（零调用零测试；`LayoutSelfCheck` 检查的是布局纯函数性，
  接不上"子约束 ⊆ 父约束"）。其余零内部调用的几何方法作为公共工具 API 保留。

- **示例改为 Composer 工程布局**：根 `composer.json` 的 `autoload.psr-4` 只留框架前缀
  （`Drift\` / `Drift\Dev\` / `Drift\DevTools\` / `Drift\Dev\Tests\`），五个示例各自带
  `composer.json`（`type: project` + path repository）声明自己的 `App\*`，`project.yml`
  用 `vendor/yuan-dian/drift/...` 引用框架。`tools/Psr4Table.php` 把两边聚合成一张表供
  装载器 / lint / 路由清单共用；`tools/autoload.php` 改为引导 `vendor/autoload.php`，
  工具脚本因此需要 `composer install`（`fetch-deps` / `pack-deps` 除外）。根清单新增
  `bin: [bin/drift]`，装进应用的依赖可拿到 `vendor/bin/drift`，`drift build` 省略目标
  时编当前目录的应用。

- **Skia 定位退出编译配置**：`build/base.yml` 不再写 `/I"cpp/skia"` 与 `.lib` 全路径
  （它们只能相对 cwd，应用搬出框架仓即 C1083/LNK2019），改由 `drift-build` 按
  `DRIFT_SKIA_HOME`（默认 `<仓库根>/cpp/skia`）追加 `-I` / `-L`，`ld-flags` 只留库名。
  `dev/` 家族没有 vendor，由新增的 `dev/base.yml` 把框架包内路径换回仓库相对路径。

- **`TaskHost` 增加 `shutdown()`（N8）**：接口多一个生命周期方法，所有实现都要补
  （`SyncTaskHost` 空实现，测试替身同理）。`WindowSet::run()` 的 finally 现在会在所有
  窗口关完后调 `AppScope::dispose()` → `TaskHost::shutdown()`：`ProcessTaskHost` 改为
  **先 terminate 再 close**（以前只 fclose，worker 跑长任务时关窗后会跑完才退、留下
  孤儿进程），`ThreadTaskHost` 保持 join（原生 IO 任务短，跑完再退）。要"关窗后跑完"
  的业务，自己在 `WindowSet` 的 `release` 闭包里 await 关键 `Future`。

- **帧诊断与指针捕获从门面收回各自的归属（A111）**：`Application` 与 `AppShell` 上按字段
  平铺的十个方法删除。帧诊断（`frameCount` / `frameCostMs` / `worstFrameMs` / `overBudget` /
  `zeroViewportFrames` / `animationVisits` / `activeAnimationCount`）收成一次快照
  `frameStats(): FrameStats` —— 分八次读会拿到不同帧的数（耗时只有帧结束才知道）；
  指针捕获（`capturePointer` / `releasePointer` / `captureNode`）改走 `input(): InputRouter`，
  原先的六层代答变一层。`FrameClock` 的入参从 `Application` 收窄到新接口 `FrameDriver`
  （5 方法），它不再认识 `Application` 的 74 个公开方法。
  迁移：`$app->frameCostMs()` → `$app->frameStats()->lastMs`；
  `$app->overBudget()` → `$app->frameStats()->overBudget`；
  `$app->capturePointer($node)` → `$app->input()->capturePointer($node)`。
  `Pipeline::activeAnimationCount()` 改名 `pendingAnimationCount()` —— 它是"待入表队列"，
  与壳的"活跃表"是两个数一个名字。

- **拖动的四个直调入口删除：`Application::beginDrag()` / `updateDrag()` / `dropDrag()` /
  `cancelDrag()`**（`AppShell` 同名方法一并删除，`InputRouter` 里的三个相位方法降为
  private）。拖动是指针手势，相位只由 `dispatchInput()` 的 `down` / `move` / `up` /
  `leave` 推进；`drag()` 保留为读面（`isDragging()` / `active()` / `source()` /
  `hoverTarget()`）。删的不是四个转发，是**第二套"拖动源是谁"的答案**：直调那条用
  `focus()->lastHit()` 猜，命中链那条用 `Draggable` 声明者 —— 同一个概念两套规则，
  而且直调那条的返回值恒 `true`（本身就是假信息）。需要拖动的地方一律声明
  `Draggable`。`DragController::begin()` 的 `$source` 随之变为必填。

- **`drift debug` 无参数默认输出从帧报告改为简报**：零参数（或第一项是选项）以前转发
  `debug-report`（帧因果表），现在转发 `debug-brief`（预算内简报 + 下一步查哪）。
  `report` 动词本身不变。理由：第一次敲的人要的是"现在什么情况"，因果表是定位之后
  才读的。裁决 A96。

- **快照从此只记应用，不含调试装饰**：`Recorder` 的快照帧在调试高亮 / 检查器叠加**之前**
  拍（A81）。此前高亮框会被烤进底图、`repaintForResize()` 还会顺手多拍一张 —— 于是
  "同一份脚本跑两遍"因调试开关不同拿到不同快照，而帧号在 resize 路径上不前进（那条路
  没有 `beginFrame`），多出来的那张快照与上一帧同号。现在拍帧与画装饰是两个动作。
  叠加层"有没有真的上屏"仍照记，但改按层：`Recorder::ledger()['overlay']` 从
  `{frame, node}|null` 变成 `layer => {frame, node}` 的映射，`History::overlayDrawn()`
  带层名参数（默认 `highlight`）。两个叠加层能独立失败，"高亮上了屏"不等于
  "检查器也上了屏"。
- **`ScrollView::vertical()` 改名为 `isVertical()`**：与 `LazyList` / `Flex` 的同一判据同名
  （此前同一个问题有三个叫法，读代码要先确认是哪一种容器的哪个词）。唯一消费者是
  `ScrollViewState`，应用侧零改动。
- **取消能力从四档降为三档**：`CancelSupport::QueuedOnly` 删除（三个后端早已全部升到
  `Killable`，这档只剩枚举与文案在误导读者）；`Killable` 的 `value` 由 3 改为 2，
  按"能省多少活"的递增序仍成立。`revokesQueued()` 现在只认 `Killable`。
- **组合根入口改为实例**：`Bootstrap` 必须 `extends Drift\App\AppEntry`，`run()` 由基类
  继承且为 `final`，应用改写 `protected function start()`（后台应用再加
  `protected function jobs()`）；`main.php` 从 `\App\X\Bootstrap::run();` 改为
  `(new \App\X\Bootstrap())->run();`。`WorkerProcess::serveIf(array)` 删除，改为
  `isWorker()` + `serve(array)`，且不再是 `@api` —— 应用引用它会被 `internal-leak` 与
  `app-worker-role` 两道闸门报 error。
- **用户配置路径改为应用专属目录**：`Platform::configDir()` 只返回平台基础目录
  （Win32 `%APPDATA%` / X11 `$XDG_CONFIG_HOME`），不再写死 `Drift` 子目录——框架名不进
  用户目录，多个第三方 Drift 应用不会因同名状态文件互相覆盖。组合根向 `WindowSet`
  声明一次应用名，框架经 `AppPaths` 拼出 `<base>/<app>/window.state`，
  分隔符按平台自动处理（修掉 X11 下硬编码 `\` 生成怪文件的问题）。这个两层模型对齐
  Qt / Electron / Tauri。
- `Paths::userConfig()` 被 `AppPaths` 取代并删除；`WindowSet` 构造第二参数由完整路径
  字符串改为应用名（路径拼装内部化，`AppPaths` 不再是组合根要接触的类型）。旧位置（`%APPDATA%\Drift\<app>.window`）的状态文件不再读取，
  窗口几何会重置一次。
- 诊断工具的相应路径假设同步更新（`probe_win.py` / `probe-window.py` /
  `probe-two-windows.py` / `probe-hotreload-p15.php`）。

- **调试协议升到 2：事件与响应共用一条 NDJSON 管道**：顶层有整数 `id` 是响应，有字符串
  `event` 是事件，两者皆无回 `BAD_RESPONSE`；事件信封 `{event, seq, data}`，`seq` 是宿主
  单调序号、不是帧号，首版只有 `frame`，`data` 为 `{id, cost}`（`cost` 量不到给 `null`）。
  `MIN_VERSION = VERSION = 2`：旧 AOT exe 带 `protocol: 1` 会收到明确的 `unsupported_version`，
  不再静默按当前版解释。预览阶段无仓库外消费者，宿主默认推给所有已连接通道，不设
  `subscribe`；这个前提的失效条件写在裁决 A80。

- **`Bind` 的 builder 收 `BuildContext`**：原先要求 `fn (): Widget`，于是任何"细粒度
  订阅 + 需要当前主题色"的段落都得额外造一个只为了把 ctx 带进 `build()` 的
  `StatelessWidget` 壳（watermark 里这样的壳有 4 个）。现在统一为
  `fn (BuildContext $ctx): Widget`，与 `build()` / `LayoutBuilder` 同一条约定
  （Flutter 的 `ValueListenableBuilder` / `AnimatedBuilder` 同样带 `BuildContext`）。
  所有调用点需补参数。

- **手写订阅机制退役**：删除 `Drift\State\SubjectBuilder`（335 行：`select` 切片 +
  `builder` + 手工同值门控 + `select/unstable` 抖动检测）与 `Drift\State\SubscribingWidget`
  （空标记接口）。两者零生产消费者 —— `examples/` 里 2026-11-22 就全迁到了格子 + `Bind`，
  只有测试还覆盖着它们。A18 的"整块广播 + 切片订阅"例外条款随之退役：`Subject` 保留为
  基座（`Cell` / `AsyncCommand` 继承它，控件内部信号如 `SelectPanelSignal` 用它），
  但"多字段同频一致快照"目前**没有原语**，真需要时按 A18 的重裁条件做 `Cell` 组合原语。
  连带退役三条 lint 规则 —— `subscriber-mark` / `select-purity` / `cached-subscriber`：
  判据分别是"调 `->select()`/`->watch()` 必须标接口"与"`SubjectBuilder` 不许存字段"，
  被守护的 API 消失后它们只会匹配到应用自己同名的非订阅方法。

- **`verify` 的退出码与 JSON `status` 分了三态**：此前只把 `127`（命令起不来）算"没测到"，
  判据自己返回的 `2` 被算成红。现在 `2` 与 `127` 同归没测到：有步骤没测到 ⇒ 整体退出 `2`，
  `items[].status` 从 `ok|fail` 变成 `ok|fail|skip`（顶层仍是 `ok` 布尔值与 `exitCode`）。
  自动化上有一处语义变化——"某步返回 2"
  以前得到退出码 `1`（有红），现在得到 `2`（没测到）；按 `status !== 'ok'` 判严的断言不受
  影响，`skip` 仍不算通过。裁决 A89。

- **表格编辑会话的指针归文本、提交边界改为"点格即提交"**：单元格进入编辑后，
  - 按在**编辑格内**（整格，含文字右侧的空白）⇒ 插入符落到指针处（`Shift` 扩选），
    按住拖动 ⇒ 拖选文字。此前这条按下的泛化路径被行容器 `ownsPress` 抢走，
    单击格内、拖选文字都不生效，只有双击能定点。
  - 按在**编辑格之外**（同一行的另一格、表头、别的行）⇒ 一律提交。此前"同一行
    不提交"，会同时画两个"当前格"（焦点框在新格、编辑盒在旧格），接着打字改的是旧格。
    依赖"同格内单击不提交"的用法不受影响（格内按下已归文本）。
  - `TableState::caretRect()` 改为按编辑盒的 Widget 定位，不再取"表内第一个
    `RenderTextField`"：应用在别的列用 `cell()` 放输入框时，IME 候选窗不再贴错格。
  - `Tab` 仍提交并把焦点交还焦点链（表格不抢 Tab 做格间移动）；可打印字符不直接
    进入编辑（Excel 的 type-to-replace 需 opt-in，否则与应用加速键冲突）。

- **表格复制 / 剪切的 TSV 改为选区包围盒，`TableSelection::withAll()` 删除**：`Ctrl+C` / `Ctrl+X`
  以前把每行补齐到**全表宽**（未选中的列输出空串），于是"只选 `name` 一列"得到的 TSV 以 `\t`
  开头；而粘贴按光标列偏移落点 ⇒ 复制再粘一次就把 `name` 写成空串。现在范围是最左被选中列
  到最右被选中列（内部空列仍保留，多块选区靠它对齐），整行选区输出与以前逐字相同。
  `withAll()` 零生产消费者（批量的"并入"用 `withRange(new TableRange($keys), false)`），
  一并删除。裁决 A103。

- **表格粘贴的落点改为光标格，`onPaste` 的 `$colKey` 不再恒 `null`**：此前左上角借
  扩选的锚点算，于是纯键盘 `Shift+方向键` 扩选后再移光标会粘回旧格（鼠标点过就刷新锚点，
  只有键盘路径中招），且整行行为（默认）下锚点的列恒 `null` ⇒ 应用永远不知道从哪一列
  开始。现在落点是 `focusedRow/focusedCol`，整行行为也报列 key；光标停在表头时不再吃
  `Ctrl+V`（表头不是数据格，键放行）。依赖 `$colKey === null` 判断"整行粘贴"的应用
  需要改判据点。裁决 A102。

### 修复

- **`drift lint` 不再把同一份类结构算四遍（10.1s → 8.3s）**：`SourceQuery::classes()` 被 `ClassTable`（读世界）+ 3 个 `WidgetShape`（建控件索引）+ 6 条规则各调一遍，每次重解析整份 tokens；`ClassTable::fromProject()` 也被 5 条规则各建一遍全仓索引。现在文件级事实 memo 在 `SourceFile::classes()`、世界级索引 memo 在 `Project::classTable()` —— **事实源仍各一处**（`SourceQuery` / `ClassTable`），只把结果按归属缓存。全仓 0 error 不变。

- **`drift lint` 在应用工程里判的是应用，不是框架包（A132）**：`tools/lint.php` 的扫描根原先是包根，装成依赖后 `vendor/bin/drift lint` 扫的是框架自己 —— 跑出来是绿的，而这个绿没有任何含义（外部工程复刻实验的两条 P0 就是这么漏掉的）。现在 `Project` 分「世界 / 受检」双根：受检 = 工程的 `src/` + `bin/`，世界 = 框架 `src/` + 工程源码，所以 `extends` 框架类、`use` 框架类型、`nonbox-decoration` 这类跨根判据都成立。作用域跟着调用者 cwd 走，输出末行印出这次判了谁；受检 0 个文件时退出码 `2`（没测到）而不是 `0`。只判仓库自身的规则以 `RepoScope` 标记，`--list` 第三列可见。

- **`alias-mutate` 不再把 `$root = $this` 判成别名**：豁免只认字面 `$this`，而"把 `$this` 存进局部变量再用"是最常见写法 ⇒ 每个多子节点页都误报。现在 `$x = $this;` 的变量与 `$this` 同待遇（外部工程实测的第一条误报）。

- **`Stack` 全定位子塌成 0×0 时留诊断**：这是契约行为（定位子不撑大本盒），但屏幕上什么都没有、一个错都不报。现在有子、全定位、两轴落 0 时留一条 DIAGNOSTIC，指路到 `SizedBox` 或"留一个非定位子当主内容"。

- **Flex 起点由子自己的声明决定（A123）**：旧实现遇到同层有 `shrink()` 子时，会把整行弹性子都先量自然尺寸，纯 grow 子（`Expanded` / `Spacer`）因此从「拿剩余」变成「自然尺寸 + 份额」，且多量一次。现在 `basis` 显式用它、纯 grow 起点恒 0、只有 `shrink` 子才预量；`grow` 与 `shrink` 同层的行不再随兄弟变化。

- **子控件的 `onActivate()` 不再静默漏跑（A126）**：旧 `isActive()` 靠逐层查父的 `children` 判断"有效在树里"，而 mount 期间自己还没进那个数组 ⇒ 作为子节点挂载的 State 永远收不到首次激活，深层子树同样中招。活跃性改为挂载/卸载/Offstage 摘挂三处写的显式位，查询只沿父链走；宽列表里的 `isActive()` 也不再随兄弟数线性变慢。

### 已实现

- **A98 的量具重新可跑（`composer aot-micro`）**：`tools/Bench/AotMicro.php` 的两侧阶梯表还在、AOT 侧的 `probes/aot_micro/` 也还在，但两个驱动在 S4 删 V1 编排层时被一并删掉 ⇒ 裁决 A98 的失效条件（"按新读数重取"）**没有入口可走**。现在收成一条命令：默认量解释器侧（15 级 + 四条自证），`--aot=<捕获>` 与 AOT 侧逐级相除。相除的前提判据换了口径 —— 级集合与 `n` 的唯一权威是 `AotMicro::levels()`，不再"两侧互相比"（两侧编的是同一个 `levels()`，一起漏掉同一级时互相比看不出来）；不可比是**没量成**（退出码 2），不是红，因为"谁更快"是报告不是判据。解析与相除住 `tools/Bench/AotMicroCompare.php`，**故意不进任何 AOT sources**（tpc 没有死码消除）；它的口径由 `tests/Unit/Bench/AotMicroCompareTest.php` 守（进 unit 档，往返用真的 `report()` 产出表格再解析回来，`report()` 改列宽不会静默漂），驱动不再另配一份 `--selftest`。

- **短名漏 use 收成一条判据（41 → 40 条规则）**：`instanceof-missing-use` 与 `class-missing-use` 判的是同一件事 —— 短名解析后指向不存在的类、而仓里确实有这个类 ⇒ 漏 `use`。差别只在落点（`new` / `::` / `catch` / `instanceof`）与错法（运行期炸 / catch 静默不命中 / instanceof 恒 false），修法完全一样。两处 90% 相同的实现合并进 `class-missing-use`，措辞按 `among` 分；`SourceQuery::instanceofNames()` 保留（`app-instanceof-concrete` 仍在用）。夹具与期望表合并，`class-missing-use` 该响 4 条。

- **`smoke.php` 的地图修对了（A138）**：正文里 9 块「已迁出」标记（61 行）收到文件头一张落点表 —— 它们下面压着活判据（实测 5 处：路径填充、`examples/tutorial`、语义激活、`examples/users`、TestApp），标题写着"已迁出"会让下一个读文件的人以为那些判据已经搬走了。顺带删掉 5 处 `fresh($log)` 后冗余的 `unlink`（`fresh()` 自己就删）。**明确不拆文件**：523 个顶层变量里有 30 个跨区（`$probe` 跨 17 个区），按域切函数只会把隐式全局变成隐藏全局；继续按域迁 PHPUnit 才是那条路。另清掉 `tools/` 与 `tests/` 的死 import 70 条（`src/` 的 20 条留到能跑 AOT 的那一轮）。

- **观测面按入口形状分工（A137）**：`tools/Inspect/` 退役（`Snapshot` 477 行 + `RecordingSurface` 46 行）。它 477 行里有 350 行零消费者（`toTree` / `diff` / 语义段 / 指令直方图），活着的只有"挂载 + 跑帧 + 元素树投影"。现在收成 `tools/Golden/PageTree`（`mount()` 走真管线、`flatten()` 给 `p/d/w/b/r`）+ `SceneFrame`（像素 + 产出它的根元素）：**归因用的树来自产出这批像素的同一次挂载**，不再另 new 一个页面重跑一帧；`regionNodes()` 顺带退化成 `(elements, bbox) => 文本` 的纯函数，"这页要哪些构造参数"的抄写（2026-11-06 Fatal 过一次）一并消失。**没有**给 DevTools 补"挂任意 Widget"的入口 —— 那会让 CI 闸门的归因依赖调试链。产物从四段降到 `{schema:2, size, elements}`。

- **判据按形状归位（A136）**：`tools/M2Conformance.php` 退役，W1–W8 各回各家 —— 静态那半场（W1/W2/W3）迁成 lint 的三条规则 `box-factory-path` / `box-field-alignment` / `dead-widget-property`，运行时那半场（W4–W8 + 盒身份 + Tab 序）迁进 `smoke`。净效果是**覆盖从 `manual` 提到 `fast`/`pr`**：它们原本挂在 `verify` 的 device/manual 档，日常闸门根本不跑。量具反例自检也一并归位 —— 从"写临时 PHP 到 `_build/` 再 `require_once`"换成 lint 的 `fixtures` + 精确期望表。`verify` 少一条 `m2` 项，判据总数不变（lint 41 条规则、smoke 491 条）。

- **`tools/` 收敛（A135）**：删掉两个判据已被覆盖、且没有任何 gate / 活文档引用的真机探针（`probe-scroll-diag.py` 的淡出判据已在 `probe-motion.py` ④⑤；`probe-first-input.py` 的「移开→移回」已由 `RebuildRuntimeStateTest` 覆盖）；`smoke.php` 的 61 处「已迁出」说明压成落点文件清单，5,670 → 5,133 行。不为减行数抽通用 check runner —— 净收益接近零，却把每个判据耦合到一层框架。
- **判据补齐即删探针（A140）**：悬停浮起（盒外影子环 / 移开收回）搬进 `HoverPixelTest::testHoverPaintsShadowOutsideBox`，滚动条圆角端（端列数 < 中段列数）搬进 `ScrollBarFadePixelTest::testThumbEndsAreNarrowerThanMiddle`，两条都用真光栅且变异自证（`Elevation::Raised` 改 0 ⇒ 环 0；`paint()` 半径改 0 ⇒ 6/6 列）。随之删除 `probe-motion.py` / `probe-scrollbar.py` 与三个零消费者的量具（`find_scrollbar` / `column_luma` / `nonwhite_ratio`）；`probe-press.py` 只留外部独有的四条。**不删**窗口 / DPI / 退出码 / 真实输入 / 第二窗 / 跨进程 / UIA 那些进程内不可知的通道。

- **smoke 首域迁移（A138 续）**：M2 控件族夹具页整体的 8 条判据搬进 `tests/Feature/Preview/M2LayoutPageTest.php` —— 这是「按域迁移」而非「按域切文件」的第一刀：依赖闭包完全自包含（`M2LayoutPage` 走 autoload、所有 `$m2*` 都在段内定义）、无 `exit(3)` 子进程语义、不碰 `$probe` 那类跨 17 区的脚本全局，`check()` 一字未改仍由 `SmokeTestCase` 汇总。`smoke.php` 5,305 → 5,157 行 / 495 → 487 条，清掉 3 条死 import，落点表补上 `Feature/Preview/M2LayoutPageTest.php`。借鉴 Flutter `testWidgets` 与 Qt `QTest` 的 widget test：先真挂载、再推进事件循环才判几何，两帧身份/稳定判据必须各推进一次（只推一帧会假绿）。判据总数守恒：feature 1,501/1,501、smoke 487/487。

- **量具自证归位（A138 续）**：TestApp 宿主自身的 5 条判据（虚拟列表可见行 / 滚轮 1 格 = 48px / 帧时钟推进 / 几何只动子盒 / 模态 tap-tapAt-像素 / 反例会红）搬进 `tests/Feature/Tools/TestAppTest.php`，与 `CheckReportTest` 同列。理由是层次错位：这是测 DSL 的 R1（查 Element 不查 Widget）、R2（选择器默认唯一）、R4（显式 pump）与「动词没被场景走通过就不算实现」，不是「应用能不能跑」的冒烟判据，却一直寄居在 5,000 行业务脚本里。借鉴 pytest `pytester` / Qt qtestlib 的自测都留在自己的测试框架里。`smoke.php` 5,157 → 5,020 行 / 487 → 482 条，清 5 条死 import；变异自证（48px 改 49px）当场 1/5 红。判据守恒：feature 1,502/1,502、smoke 482/482。

- **Key 身份判据源归位（A138 续）**：`tools/smoke.php`「⑪ Key」段 8 条搬进 `tests/Unit/Widget/KeyTest.php`。理由是 `Key::same()` 是 §12.3 身份口径的**唯一真相**（`Each` / `Element` 都按它决定复用，`EachTest` 那条「'1' 与 1 不算重复」也明说同口径），但判据源自己此前只在 smoke 里被测、没有单元测试 —— 源没有牙，依赖它的判据会一起假绿。React reconciliation 的 `key='1'` 与 `key={1}` 不同键、Flutter `ValueKey`/`ObjectKey` 按值/按身份之分都是同一件事；最容易被人「优化」掉的是把 `===` 改成 `==`（看着更宽容，实则让重排误复用 State），所以类型不互转单列一条判据，不并进「异值不同身份」。另保留 `key()` 走 `mutate()` 的触点自证（返回同一实例），否则 Seal-on-Mount 的探针触点是假的。`smoke.php` 4,897 → 4,884 行 / 465 → 457 条，零死 import；变异自证（`new Key('1')`→`new Key(1)`）当场 1/5 红。

- **系统外观快照去重（A139 落地）**：`tools/smoke.php`「⑬-b 系统外观快照」8 条整段删除 —— 它们在 `tests/Unit/Theme/SystemAppearanceTest.php` 已有等价判据（假桥读色、四槽拆 Color、七个 token 覆盖、HC 正交、无系统色回退、非 HC 不问系统色），且 PHPUnit 版用 `pairs` 逐 token 更细。这是 A139「同一主张不许有两份实现」的直接落地：**删重复，不是再迁一遍**。删前逐条核对发现唯一不等价的是输入面 —— smoke 测 Dark+HC 经 `ThemeData::forAppearance()` 后仍 `isDark()`，PHPUnit 只测 Light+HC ⇒ 仍 light；先补进 `testAppearanceKeepsHcOrthogonalToDarkMode`（变异自证 `isDark`→`!isDark` 当场 1/4 红），再整段删。段尾 `winSystemAppearanceFake(false,false,[])` 的恢复调用也确认无后续依赖（后面的 BuildContext 段只用 `ThemeData::light()`）。`smoke.php` 4,956 → 4,897 行 / 473 → 465 条，清 4 条死 import，落点表明确标注「已删重复而非迁出」以免被误读成覆盖丢失。

- **真字体面归位与沉积层切分（A138 续）**：`tools/smoke.php`「真字体度量面」段 9 条判据搬进 `tests/Unit/Text/TtfFaceTest.php` —— 此前按「依赖跨区」判为不可迁，追构造链才发现 `$latinFace` / `$cjkFace` / `$body` / `$unit` 全部来自 `DeterministicFontManager::standard()` 这一行确定性工厂，不是 `$probe` 那类带状态的脚本全局；改成显式 fixture 后每段自给自足。`smoke.php` 5,020 → 4,956 行 / 482 → 473 条，清 3 条死 import，落点表补 `Unit/Text/TtfFaceTest`。判据字符「位图收集器会收走字面量里的 Ω」的坑原样保留：用运行时纯 int 码点做 TTF-only 判据。变异自证（hmtx 0.758→0.759）当场 1/9 红。
  同时把降采样灰度 570 行按真实子域切开清点：8 个子域（灰度 / 上屏 / Key 身份 / 子表配对 / 盒样式唯一存储 / 修饰字段 / 主题解析 / 系统外观 / BuildContext）。发现「系统外观快照」8 条与 `tests/Unit/Theme/SystemAppearanceTest.php` **已有的 8 条等价**（假桥读色、槽号拆 Color、七个 token 覆盖、HC 正交、无系统色回退、非 HC 不问系统色）—— 这是 A139 说的「同一主张两份实现」，下一刀应**删重复**而不是再迁一遍；其余子域留在 smoke 等按域建模。

- **夹具命名空间隔离（A142）**：`tools/Lint/fixtures/` 改名 `tools/Lint/Fixture/`，目录与 namespace 一起对齐 PSR-4（`Drift\Dev\Lint\Fixture\Drift\Widget` 等）—— 此前 32 个夹具声明 `Drift\Widget` / `Drift\Core` 等与核心框架同名的 namespace，IDE 索引整个仓库后按符号跳转会落到夹具而不是真实现。撞车是量具自检的隔离模型所致（夹具目录是独立小世界，没有真实 `src/` 类，夹具必须自己扮演核心类），不能靠改声明绕过：`Project::scan` 增加 **namespace + path 双投影**，扫描时在 `token_get_all()` 之前把声明还原成 `Drift\Widget`、把报告路径还原成 `src/Widget/`，`SourceFile` / `ClassTable` / 全部 lint 规则 / 精确期望表一行不改。缺路径投影时 `backend-branch` / `paint-shift` / `app-bootstrap-loop` / `dependency-direction` 四条当场失效。不为减行数合并 Bad/Good 夹具（A136 的整表精确比对靠"多一条少一条都红"）；`smoke.php` 的 497 条按 A138 逐域迁 PHPUnit 是另一轮。

- **模态探针退役（A141）**：`probe-modal.py` 六条判据都有进程内等价物。「面板是中央近白大块」搬进 `ModalTest::testPanelPaintsAsNearWhiteBlockWithCloseInkOnlyWhenDismissible`，判据**不写死尺寸**而是让光栅白块与布局算出的面板矩形互校（近白覆盖 ≥85% + 中心对齐 ±6px，主题/内容一改不会退化成"刚好过"）；「右上角有 X 墨迹」用深墨像素数判 —— `showsCloseIcon()` 为真证明不了"画了"，按钮在树上却零尺寸/画到盒外时只有像素判据会红；`dismissible(false)` 走同一判据的反例分支。三向变异自证：声明为真但不画 ⇒ 墨迹 0 px、忽略 `dismissible` ⇒ 反例 28 px、面板底色 `Surface`→`Pane` ⇒ 近白 0 px。同时补上 showcase「打开不可关闭的对话框」入口的离线断言 —— 此前只有探针点过它，死按钮不抛错，最容易长期躺着。

- **新 lint 规则 `static-closure-this`（A88 同类）**：`static function` / `static fn` 里的 `$this` —— `php -l` 全绿，执行到那行才报 `Using $this when not in object context`，而 tpc 在翻译期就拒。判据按"往外走找第一个有对象的作用域"，所以静态闭包里的匿名类方法不误报。

- **dev 壳自动设资源基目录**：壳以 Drift 包为 cwd，工程的 `assets/` 不在 `ImageLoader` 的候选链里，从前必须手写 `setBaseDir(__DIR__.'/assets')` 才能让 dev 与 AOT 一致。启动器现在把 `<工程>/assets` 经 `DRIFT_DEV_ASSETS` 递进去，启动日志打一行 `[dev] cwd=… assets=…`。

- **无头预览声明字模边界**：`drift-preview` 用的是内置点阵子集（按本仓字面量生成），真机走系统字体 ⇒ 外部应用的汉字缺字是预览的边界。每次运行在 stderr 说明这一点，避免被当成应用 bug。

- **验证档位新增 `pr`，PR 补跑行为回归**：tier 改为有序的 `fast ⊂ pr ⊂ full`；
  `feature` / `smoke` 归 `pr`，`pages` / `reopen` 留 `full`。`verify.yml` 保留双版本
  `gate-fast`，新增单版本 `gate-behavior` 跑 `--layer=behavior --tier=pr`；手动全量与
  发版仍走 `--full`。composer 增加 `verify:pr` 别名，判据清单仍只在 `--list`。

- **`Drift\State\Effects` 删除，`Machine::dispatch()` 改为返回新状态（A117）**：`step` 的签名从
  `(state, event, seq) → Effects` 收成 `(state, event, seq) → state`，`dispatch()` 应用新状态并
  返回它。命令数组从头到尾没有执行者 —— 唯一消费者 `RemoteSearchStore::arrive()` 拿"命令非空"
  当布尔用，命令内容没人读。迁移：`return new Effects($s, [...])` → `return $s`；
  `$fx = $m->dispatch($e); $fx->state` → `$s = $m->dispatch($e)`。
  "这次事件被接受了吗"由调用方比前后状态得出。

- **`Subject::unsubscribeAllOf()` 删除，退订只剩 `Subscription::cancel()`（A118）**：
  `subscribeFor(object $owner, ...)` 的 `$owner` 保留但只用于诊断（报错点出是谁的回调炸了），
  订阅表不再存 `spl_object_id`。不在广播端记属主身份的理由：存强引用会让属主永不死
  （handler 几乎总捕获属主），`WeakMap` 弱标识虽可行，但需要整批退的场景里订阅方本就
  拿着这些句柄 —— 整批退用订阅方自己的袋子（`State::$disposers` 已是这个形状）。
  零生产消费者，唯一调用点在测试里。

- **`State::runBuild()` 收编 build 的三件副作用（A119）**：`enterBuild()` / `leaveBuild()` 删除，
  标"正在 build 的 State"、开依赖采集帧、按采集结果同步订阅由 `State::runBuild()` 一次配平；
  `StatefulElement::rebuild()` 只剩三句。此前三层嵌套 `try/finally` 中任一层写错都静默：
  标记漏清 ⇒ 之后所有 `markDirty()` 误报 E-FLUSH-CYCLE；采集帧漏关 ⇒ 下一帧的读记到上一帧上。
  `@internal` 面变化，应用侧不受影响。

- **`Wrap::runAlignment(Stretch)`（A116）**：把盒子多出来的高度**按行均分**（CSS
  `align-content: stretch`），不再 FATAL。行高成为分行的输出、定位的输入：`runAlignment`
  只决定最终行高，`alignment(Stretch)` 按最终行高拉行内子 —— 两者可同时给、互不覆盖；
  没有余量时静默退化为 `Start`。余量含 `runSpacing`，最后一行吸收浮点余数。
  顺带复核了另一条候选：`Wrap` 的 min-content 内禀**不做** —— 本仓内禀是单一
  max-content 口径，没有"最小不溢出"的消费者，加第二套 API 的收益为零。
- **`Modifier::diff()` 分出合成维（A115）**：`opacity` / `translateX` / `translateY` 以前被归进
  "绘制维" ⇒ 改一次透明度要付两笔：`applyCompose()` 失效外层边界 + `markPaintChanged()` 再从
  **自己**开始走一遍祖先。而 `pushLayer(alpha)` / `translate` 在 `paintComposed()` 里、
  `paintOrReplay()` **之外**现算 —— 本盒缓存的命令流里根本没有它们 ⇒ 第二笔是把一份**可重放**
  的命令流白丢了，等于每帧重录整棵子树。现在 `DIFF_COMPOSE = 4` 与 `DIFF_GEOMETRY` /
  `DIFF_VISUAL` 组成位掩码（"变了哪几维"而不是"最重要的那一维"），`setMods()` 三分支：
  几何 ⇒ 重排、绘制 ⇒ 重录、**合成 ⇒ 什么都不做**（`applyCompose()` 已经失效并要过帧）。
  `transform` 刻意留在绘制维：`applyTransform()` 只失效外层、不 `bumpPaintEpoch()`，
  归进合成维会变成"声明改了但没人排帧"。
  顺带把两份隐式动画的节奏常量收成一个引用（`AnimatedOpacity::HALF_LIFE_MS` 指向
  `RenderAnimatedProxy::HALF_LIFE_MS`），并删掉"两个数必须相等"那条判据（引用之后它恒真）。
  A114 的失效条件就此重开，结论是**不合并 `AnimatedOpacity`**：失效范围持平了，但每帧算术
  `Modifier::lerp()` 实测 2.44µs 对一条 float 曲线，60fps 下 20 个节点同时动也只占帧预算
  0.3% —— 量级正反都不足以当理由；而删控件会带走 `AnimatedBox` 没有的 0..1 范围校验。
- **隐式动画 `AnimatedBox`（A114）**：以前只有 `AnimatedOpacity` 一个隐式动画控件，要补
  `AnimatedContainer` / `AnimatedPadding` 就得每个抄一份「记旧值 → `toward()` → 每帧
  写盒 → `build()` 交当前值」的 State。现在机制住**盒**里（`RenderAnimatedProxy`）：
  `setMods()` 收到的声明当**目标**、`mods()` 是**当前值**，`tickAnimations()` 推进一条
  0..1 的进度并用 `Modifier::lerp()` 写回 —— 不重建、不重排，也没有「`build()` 该交
  当前值还是目标值」那个坑（那套只能靠注释传下去）。
  用法：`AnimatedBox::make($kid)->paddingAll($hovered ? 12.0 : 8.0)->radius(...)` ——
  它继承普通修饰面，**一个控件覆盖全部修饰**（Flutter 要 N 个是因为它的样式是各控件的
  构造参数，Drift 的样式是值对象）。
  语义：首次挂载不播；中途改目标从**当前值**起新斜坡；只改 `disabled` 这类意图字段
  **不起斜坡**（否则每次切换白转一秒、帧时钟空转）。`Modifier::lerp()` /
  `BoxStyle::lerp()` 是纯函数：`NAN`（未设尺寸）取目标、`null` 底色按**全透明**插值
  （所以底色能淡入淡出）、渐变 / 虚线 / `transform` 没有中间态 ⇒ 取目标。
- **`Wrap::alignment(FlexAlign::Stretch)`（A113）**：以前一律 FATAL，理由是"行高来自子项、
  子项又要按行高排 ⇒ 需要第二遍布局"。复核发现那个环**不存在** —— 行高 = 该行**最高**
  子项，把更矮的拉到行高之后 `max` 不变 ⇒ 一步收敛的不动点。故分行完成后按行高重排
  更矮的子项，**已经等于行高的不重排**（常见形态零代价）；拉伸**不参与分行**，
  所以"分行只做一次"这条不变式照旧成立。交叉轴无界也能拉伸（行高来自子项而非父，
  与 `RenderFlex` 不同）。`runAlignment(Stretch)` 仍不支持，但换成独立消息：它是
  "把盒子多出的高度按行均分"，与行内拉伸是两件事。
  顺带纠一条注释说谎：`RenderWrap` 类注写"交叉轴超上界交给基类 C6 响亮报"，实际
  `performLayout()` 返回的是 `constrain()` 之后的值 ⇒ 一直是**静默裁剪**（这才是对的，
  与 `RenderFlex` 交叉轴同口径）。新增一条**真的会报**的失败：拉伸给了紧交叉轴后，
  主轴尺寸随交叉轴变化的子项（`aspect` 修饰）被反推变宽 ⇒ 该行超出可用宽 ⇒ 响亮失败，
  不静默重叠。
- **渐变描边与 `borderGradient()`（A112）**：`Paint` 早就支持 `gradient + stroke` 并存 ——
  Raster 的描边路径把渐变传给 `fillSpanOrGrad()`，Skia 的 `setShader` 与 `kStroke_Style`
  正交；构造期那条 FATAL 是"未验证"不是"未实现"。放开之后把应用层入口补齐：
  `BoxStyle::borderGradient` + `borderPaint()`（与 `backgroundPaint()` 对称）、
  `WidgetModifiers::borderGradient(?Gradient, float $width = 1.0)`（与 `border()` 对称）。
  `hasBorder()` 改成"有宽度且有颜色**或**渐变"——只给渐变也画得出来。
  顺带修一个真缺陷：`AppBar` 的盒合并漏传 `borderDash`（声明虚线边框被静默丢弃），
  逐字段合并收成 `BoxStyle::mergedOver()`，边框四件（色 / 宽 / 图案 / 渐变）整组取一边。
- **语义域与拖动域收口**：语义那 7 个一行转发（`setSemanticsSink` / `semanticsTree` /
  `semanticsMode` / `invokeSemanticsNode` / `setSemanticsValue` / `setSemanticsScroll` /
  `setSemanticsExpanded`）收成 `AppShell::semantics()`，门面直取 `SemanticsRuntime`；
  拖动的 4 条直调入口直接删除（见 Breaking）。壳 1538 → **1481 行**、public 61 → **51**，
  `Application` 86 → **82**。判据：`testSemanticsDomainExposesOnePort`（7 个转发回流就红）、
  `testDragIsDrivenByPointerOnly`（相位方法变 public 就红），两处变异各咬红 1 条；
  `DragDropTest` 改为全程走 `dispatchInput()` 的指针序列。

- **帧失效判定全改登记制（A107 收尾）**：`Frame` 的 paint 门控此前比三样东西 ——
  `paintEpoch`、浮层 id 序列、外面传进来的 `paintRequested` 布尔 —— 每加一类树外失效
  都要回 `Frame` 改判据。现在 `Pipeline` 只留两个登记位：`pendingPaint`（主树像素）与
  `pendingComposite`（树外合成：浮层增删 / 焦点环 / 调试叠加 / 面板落后），判据塌成
  `!$layoutRan && !pendingPaint && !pendingComposite`。**`Frame::run()` 删掉第六个参数
  `$paintRequested`**（破坏性），调用方改说 `markNeedsComposite()`。清位时机从帧末改为
  **画之前**、失败补回：绘制期新增的登记留给下一帧，半帧失败必须重画。
  `Frame` 的 `last*` 观测字段清零（四个约束快照改名 `prev*` —— 它比的是输入变没变）。
  顺手补上 `OverlayManager` 的 push / remove 从不举手：layout 脏了不代表有人排帧，
  帧外改栈一帧都排不出来，面板要等下一次输入才出现。

- **调试装饰独立成片（`DebugRuntime`）**：高亮 / 拾取标记 / 录制器绑定 / 帧出口观察者 /
  叠加层闭包与版本，以及"画完 → 记账"这条出口整体搬出壳。收益不是搬代码，而是**记账
  从四个写入口收敛成一份**：版本与已画版本、描边目标与已画目标必须成对读写，一次性
  补画标记只在"画成了"那一刻清。散在壳里时 `frame()` 里那条判据已经悄悄变成恒假。
  新增 `DebugOverlayTarget`（描谁 + 哪个版本）把"判据 / 绘制 / 记账用同一份快照"变成
  类型约束 —— 以前传三个裸参数，只改一处就得到"画新目标、记旧目标"，每帧都判定没上屏。
  壳 1788 → **1538 行**、public 70 → **61**。`Application` 侧 API 一字未变。
- **补上"叠加层改了要重画"的判据**：`requestOverlayRepaint()` 此前**零调用者测试**，
  把版本比对改成恒假后 24 条调试/快照判据全绿 —— 因为装叠加层那一帧树还是脏的，靠脏
  树顺带画一次就过了。新判据落在"树完全静止"的时刻，两处变异各咬红 2 条 / 3 条。

- **壳的浮层域收成一个口子**：`AppShell` 上 16 个一行转发（`showMenu` / `overlays` /
  `showModal` / `toggleWidgetPanel` …）删掉，改由 `overlayManager()` 把 `OverlayManager`
  整个递出去，门面直取片本体。壳 1895 → 1788 行、public 86 → 70，加一个浮层能力从改
  三处（片 / 壳 / 门面）变成改两处。`frame()` 里那段恒假的面板落后判据一并删掉
  （`placeOverlays()` 在 settle 之前已更新 `seenAnchor`，那里问必然为假），并补上跨树
  重建「必须再要一帧」的判据 —— 此前 `SelectStateTest` 靠手动补两帧把这条要求藏了起来。

- **UTF-8 底座修三处结构性缺口**：`decode()` 不再伪造码位 —— 截断的 `\xF0` 以前解出
  `U+0000`、`\xED\xA0\x80` 解出代理区 `U+D800`、`\xF5\x80\x80\x80` 解出 `U+140000`，
  现在一律 `U+FFFD`，也不再每次吐一条 `Uninitialized string offset`。字符边界从
  「解码整串再线性扫」改成 O(1) 字节原语（`Utf8::boundaryBefore()` / `boundaryAfter()`），
  32 KB 文本区一次退格 14.2 ms → 1.8 µs、一次按键 7.8 ms → 1.8 µs。`length()` 在合法串上
  改用 `mb_strlen`（117–175×，畸形串仍自己数，否则 `ED A0 80` 会被算成 3 个字符），
  `decode()` 在合法 UTF-8 上走 `mb_convert_encoding` 批量转换
  （CJK 2.3×），畸形串才落回手写路径（`mbstring` 的替换符是进程级全局设置，不能依赖）。
  禁则表 `in_array()` → `isset()`（1.8×）。复审又补四处：断行选点时跳过尾部空白看下一个
  非空白码位，避免 `trimWhitespace()` 把"！"推到行首；`isCjk/isWide` 补 CJK 扩展区
  （0x20000–0x323AF）与 emoji 宽码位、`isWhitespace` 补 U+2028/2029；`encode()/byteLength()`
  对代理区 / 超范围 / 负数抛 `InvalidArgumentException`；`decodeAt()` 非法首字节早退。
  第二轮复审再修两处：码位下限的移位公式 `1 << (6 * (declared - 1))` 是错的（正确指数
  7/11/16 不等差），会把畸形串里夹的合法 emoji / U+0800 起静默变成 `U+FFFD`，改为显式
  `match` 表；禁则空白穿透的对称面也修了 —— `trimWhitespace()` 吃掉行尾空白后"（"会
  落成上一行行尾，现在按 trim 后真正相邻的两个码位双向复核（共用 `Utf8::allowsLineBoundary()`）。

- **交互域独立成片（`InteractionRuntime`）**：点击链 / 输入模态 / 输入时刻 / 已画焦点环
  目标四个状态与"切管线 ⇒ 记时刻 ⇒ 标点击链 ⇒ 翻模态 ⇒ 守卫 ⇒ 语义 ⇒ 路由"这条编排
  从 `AppShell` 移出。真正的收益是**焦点环的三维从壳里 5 处手工同步收敛成 1 处状态**：
  此前可见性、目标、已画各写一遍（字段 / `focusRingTarget()` / `frame()` 的 `$ringBefore` /
  `continueFrame()` 的比对），漏一处就是"焦点变了环不刷新"或"静止应用空转"。
  不新增 `*Host` 接口 —— 片复用 `InputHost` 的 `focus()` / `root()`，语义事件经构造注入
  的 `SemanticsRuntime` 分派。`AppShell` 1983 → 1884 行。新判据
  `testFocusRingAndModalityLiveInInteractionRuntime`（字段回流就红），并补上此前无覆盖的
  `testRepeatedNavigationKeyDoesNotArmTheClock`（模态未翻转时不该排帧 —— 把翻转守卫改成
  无脑 `scheduleFrame()` 时，功能判据全绿，只有它能咬红）。测试方法名统一为英文。

- **测试方法名统一英文**：全仓 73 个中文方法名（21 个文件）改成 `testXxx` 驼峰直译，
  同步 3 处文档引用（`docs/decisions/README.md` 的 A108、评审报告的 P1-4 / P2-2）。
  标识符全英文、中文只留注释与字符串，这条写进[测试指南](docs/guides/testing.md)。
  新判据 `Utf8Test` 穷举 65 792 个 1–2 字节串验证边界原语与 `decode()` 逐值等价，
  另加"畸形前缀 + 合法边界字符"7 例与行首 / 行尾两侧禁则判据；18 组变异全部咬红。
  顺带删掉零消费者成员 `GlyphRun::indexOfCluster()` / `advanceTo()` 与
  `Paragraph::cacheKey()` 实例方法。裁决 A106。

- **语义 / 交互字段从 `Widget` 基类收进值对象**：12 个 `sem*` 私有字段 → `SemanticsSpec`、
  13 个交互槽 → `InteractionSpec`，基类字段 31 → 8；`Text` 单实例实测 674 → 352 字节。
  fluent 写侧一个都没删、签名不变，只把读侧 25 个 `@internal` getter（`semanticsRole()` /
  `draggableValue()` / `keyHandlerValue()` …）换成 `semanticsSpec()` / `interaction()` 两处
  字段直读 —— 内部 API，应用侧零改动，误用是编译期报错而非静默取到默认值。语义侧仍是
  "没声明就不建节点"（`semanticsSpec()` 见 `null`），交互侧仍是"永远非空、写侧 clone 后改"。
  `WidgetSurfaceTest` 补一条基类字段数上限，性质与方法数上限那条相同：防回退。裁决 A99。

- **`Element::findStateOf()`：子树里按 `State` 类查节点**：`ComboBox` 自己写了 20 行递归找
  `TextFieldState`（要在面板行上把按键转发给它），框架侧只有"找盒"没有"找 State"，于是
  各控件各写一份。收到基类后与 `findBoxOf()` / `effectiveBoxOf()` 同族；找不到给 `null`
  不抛 —— "包了一层但里面没有目标"是合法布局，不是错误。

- **选项面板内容抽成 `OptionList::content()`**：`Select` 与 `ComboBox` 的 `panelContent()`
  约 300 行逐行同构（三态行 / 选项行 / 空态兜底 / 整行可点 / 按键转发），差异只有"高亮
  下标"与"空态文案"。抽成一处后两个控件仍各自独立（交互模型不同：按钮触发展开 vs 输入框
  过滤），共享的只是渲染。`OptionPanel` 壳体与两个 State 结构都没动。

- **`SizedBox` 职责澄清：定尺寸回 `Modifier`，它只做空盒**：`SizedBox::make($kid)->width()` 这种
  「包一层给有孩子的组件定尺寸」在 10 处改为直接 `$kid->width()` / `->boxSize()`（结果一样，
  少一层 Element）。`SizedBox` 保留三件事：无子空位与色块（`make()`）、条件渲染（`zero()`）、
  以及**不产渲染盒控件**（`ScrollView` / `LazyRow`）的包装——后者不能用 mods，`lint
  nonbox-decoration` 守着。删掉零调用的 `kid()`。类注释改写为「空盒」，开头写明「给有孩子的
  组件定尺寸，不要用它」，并说明 `make($kid)` 保留的唯一理由是 `LayoutBuilder` 需要一个约束落点。

- **AOT 微基准补两级，纠正"闭包不贵"的错判**：`tools/Bench/AotMicro.php` 新增
  `L13 invokeStored`（存好的闭包反复调）与 `L14 ifaceMono`（跨文件单实现接口），
  补上"创建闭包+立即调"测不出的那一面。`-O2` 实测：具体类静态直调 ~15ns、单态接口 ~47ns、
  闭包 ~54ns、多态虚调用 ~119ns。此前用**解释器**基准得出"闭包只慢 3ns"——同一份代码
  CLI 上 40 vs 41ns，AOT 上 54 vs 47ns，**测错了环境**。结论仍是不改 API
  （每帧 20–100 次 ⇒ 占预算 0.007%–0.032%），但"热路径该不该换接口"的判据换了：
  多态调用点换接口反而贵 2.2 倍。裁决 A98。

- **表格配色收口到 `TableTheme`；叠加与遮罩从硬编码变 token**：`TableState` 的 9 处
  配色决策搬进 `TableTheme`（`ThemeExtension`），字段全可空 ⇒ 应用可只覆盖选中底、
  其余仍跟主题走；控件侧走 `ThemeData::tableTheme()`，不必自己判空。顺带把"选中底 =
  `Accent` 压 36/255"从三处重复收成一处。新增 `ColorToken::OverlayHover` /
  `OverlayPressed`（强调实心底上的提亮，与 `Hover` / `Pressed` 的换底色分工）与
  `Scrim`（模态遮罩），`Button` / `Segment` / `ModalHost` 里 5 处 `new Color(...)`
  清零 ⇒ `src/Widget` 现在零硬编码颜色。裁决 A97。

- **调试入口收敛：一条命令到"看见"，帮助按阶段分组**：`drift dev <app> --web` 起壳时
  自动开 live 调试、伴生 `debug-web` 并打开浏览器；壳重启时面板跟着换（不挂在旧端口）。
  `debug web` 新增 `--open`（用默认浏览器打开面板）。`drift debug` 帮助按「常用 / 深入 /
  底层」分组，`host` / `ctl` 这类基础设施不再和 `brief` 并列；没有会话时的提示补了三种
  起步方式。裁决 A96。

- **网络中间件：请求 / 响应拦截有了业务入口，短路自报 mock**：`AsyncHttp::useMiddleware()`
  （或组合根 `AppScope::setHttpMiddleware()`）装配 `HttpMiddleware`，洋葱模型 ——
  `handle(HttpRequest, $next)` 里可加鉴权头、改 URL、`then` 解包响应、失败重试；
  不调 `next` 就是短路（mock / 离线响应）。`HttpRequest` 是 readonly 值对象，
  `HttpResponse` 补了 `withBody` / `withStatus` / `withHeader` / `withUrl` /
  `withElapsedMs`（值替换，不原地改）。短路必须自报：记 `path=middleware` /
  `mock=true`，不伪装成一次真实往返；Web 网络泳道与请求详情都显示标记。
  边界：Job 里直接调 `Http::get()` 不经过中间件（worker 不执行 `start()`），见裁决 A94。

- **网络面板补请求列表；响应头随报文采、整值脱敏**：`Redactor::scrubHeaders()` 按头名
  整值替换（body 正则对 `Authorization: Bearer …` 只遮第一个词，凭证会漏），带前缀的
  `X-Api-Key` 也遮；头随 `NetworkBodyRecord` 进 `bodies` 预算，不进骨架。Web 网络面板加
  请求列表（ID / 方法 / URL / 状态 / 耗时 / 帧 / 触发 / 标记）与四个筛选（全部 / 失败 /
  mock / 慢 >500ms），点击行落到请求详情；终端 `debug network --request` 也打印头。
  时序分段（DNS / 连接 / TTFB）暂不做：新 `CURLINFO_*` 常量本地无法验 AOT。裁决 A95。

- **`drift clean`：清理构建与调试产物，默认只列不删**：看过清单再加 `--yes`。默认档清
  `_build/`、`_codegen/`、`.drift/`、`build/*.out`，`--all` 才把 `examples/<name>/build` 与
  仓库根的 exe / lib / exp / map / obj 一并计入。清单是写死的白名单，`build/base.yml`、
  `build/app.manifest` 这类构建输入永远不在里面。裁决 A85。

- **常量整数除法进 lint 内环**：新规则 `int-literal-division` 只判"两个字面量整数相除且
  **除不尽**"——解释器得 float、AOT 得截断的 int，而 `php -l` 与解释器都不报。`8 / 4`
  （两侧都是 int 2）、`16.0 / 9`（浮点字面量）、`340.0 * 2 / 3` 里的链中间项、除零都不报：
  一条会误报的 AOT 规则会被关掉，比不写更差。裁决 A88。

- **`verify --device` 新增 `window` 档**：走 dev 壳跑真窗口五判据（标题 / 客户区 / 有内容 /
  DPI 感知 / shutdown 退出码），改 PHP 不用重编译。必须用 `--dev` 而不是 `--dev-runner`
  —— 后者重拼 PATH 会把运行时排到系统 PHP 前面，壳加载到错版本 DLL 后秒退，探针会误报成
  "窗口出来前就退出了"。无 dev.exe 或无桌面会话时返回 `2`（没测到），不算红。裁决 A89。

- **DevTools 对照评审与路线更新**：新增 `_legacy-docs/REVIEW-DevTools对照成熟检查器-2026-11-28.md`，按 26 项能力给当前分支 **7.2**、成熟基线 **8.75**；证据链与成熟工具持平，Web 属性编辑 / 源码落点 / 生态是短板。`ROADMAP` 与[调试器成熟度路线](docs/concepts/debugger-roadmap.md)同步收口 P9（真机检查器与 HUD），P10 明确收敛顺序；真机 hover follow、3D / 设计稿叠加与插件生态保持不做。

- **Web 视图与终端同词，判据止于契约**：四态前缀改为 `· 空` / `— 未采集` / `✗ 出错`，`error` 不再把异常原文当说明；新增源码契约判据（段名双向闭合、`/api/*` ⊆ 路由表、每种 `status` 都有前缀、禁 `innerHTML` / `eval` / `new Function`），渲染正确性交 `testing.md` 五条人工清单 —— 页面常挂 SSE，headless 端到端不稳定，不把 flaky 的判据塞进 `unit`。裁决 A90。

- **真机检查器补上文字读数**：选中盒标 `w×h`，盒模型环标非零 padding / border，选中框加外描边。只在「视口 + 选中盒尺寸」签名稳定的帧标文字，拖窗口期间只有框没有数字；`Label` 自身缓存上限 128，只标选中节点不标祖先，避免拖窗口把无上限的度量缓存灌满。裁决 A91。

- **源码上下文可按需展开**：`/api/source` 只收仓库内相对路径，拒 `..` 与盘符、`realpath` 必须仍在根内、超 1 MB 不整读；源码索引与节点卡共用 `getcwd()`（Web 的 `$root` 是静态资源目录，不能拿来当仓库根）。`?snippet=1` 可直达。裁决 A92。

- **属性面板按 owner 分组**：`Props::rows()` 改为 `groups` + `total`，相邻同名 owner 做 run-length 合并（不全局重排字段），类全名独占一行，值列回到约 230px；终端 `debug props` 与页面读同一份 `groups`。内部接口形状有破坏性调整，不是公开 API。裁决 A93。

- **真机 HUD 说人话，段取渲染三件套**：身份带面包屑（`TextFieldCell #673 in Dock > Card`）、
  尺寸带 px 与屏幕坐标、帧耗时带 60fps 预算参照、约束翻成"宽锁定 608 / 尺寸由内容决定"、
  间距用中文且 0 不占位（全零写 `无间距`）。分段改读 `FrameRecord::stageNs` 的
  布局 / 绘制 / 整理，**不再读 `stages`** —— 后者只有壳的 pump 段，会显示
  `pumpIo 0 / pumpTasks 0.1 ...` 这种与布局无关、又全是 0 的噪声；低于 0.05ms 的段不占位。
  拾取模式下 `↑/↓` 在命中链上换层——点中的永远是最深节点，父级 padding 往往才是要看的。

- **真机拾取改成模式，并支持窗口内快捷键**：`Ctrl+Shift+I` 进出拾取，点哪选哪，
  不再"点一次就失效"；应用自己绑了同一组合时让位，只留 `debug-pick-live`。
  模式期间 HUD 首行标 `PICK`，`/api/state.picking` 与 Web 顶栏同步显示"拾取中"。
  `debug-pick-live` 默认只进入模式，`--wait` 才等一次点击。

- **Web 检查器补盒模型四层图与开关镜像**：选中节点时 canvas 按 `boxModel` 的
  margin / border / padding 数值画四层（与真机同一套公式），节点卡片补三行数值；
  顶栏镜像真机此刻开着的层（`真机叠加 bounds · hud`），不提供控制。

- **真机检查器加 HUD 层**：`debug inspect --layer=hud` 在窗口右下角叠一块实底面板，
  三行 —— `#帧号 耗时 重画数` / `类名 宽x高` / `pad | border | margin`。
  帧号、耗时、重画数取**上一完成帧**（`Recorder::stats()`）：`paint()` 跑在帧中间，
  正在录的帧还没有 `costMs`，混用会让 HUD 出现"帧号是新的、耗时是旧的"。`hudValues()`
  同时是绘制输入与 `inspect` 回执，测试拿它与 `stats()`、`BoxLayers` 逐值比。`hud` 与
  `box-model` 一样需要先选中。第四行发现计数暂缺：`Facts::gather()` 每帧跑会把规则引擎
  拖进热路径，完整列表在 Web。

- **`drift-build` 极简化：786 行 → 254 行，编译决策全归 tpc**。删掉输入指纹、SKIP 短路、
  清缓存、旧产物备份还原、ABI preflight、`--dry` —— 这些都是重复 tpc 已有的能力。
  脚本只剩三件事：把 bash 变成 MSVC 环境（tpc 找不到 cl.exe / ini / PHPX）、跑 tpc
  （stdout/stderr **直连终端**，不经管道，所以实时）、判产物（`exit==0` **且** 新 exe 存在）。
  `--full` 只透传 `--force`。
  起因：2026-11-01 那次"新增类没生成 `.cc`"的 stale 事故**不可复现**（复现实验：新增类在
  增量下正常生成 `.cc`，只重编 19 个单元），而"输入一变就清缓存"的保险让改一行 PHP
  付 7 倍时间（474s vs 68s）。连带的 `StalePolicy` / `StalePolicyTest` /
  `tools/build-stale-check.php` 与 verify 的 `stalepolicy` 步骤一并退役。

- **构建不再因环境块超限而"0.2 秒失败"**：`Environment::prepare()` 新增 `pruneEnv()`。
  Windows 每进程环境块上限 32767 字节，宿主 IDE / 智能体注入的 `CODEBUDDY_MCP_CONFIG`
  一条就 15KB，287 个变量合计 34KB，`CreateProcess` 截断后 PHP 的 curl 扩展初始化失败，
  tpc 报 `Unable to start curl module` 并立刻退出 —— 同一条命令在干净 shell 里却完全正常。
  现在先整片剔宿主前缀（`CODEBUDDY_*` / `WORKBUDDY_*`），仍超预算再按体积降序剔，
  但 `PATH` / `SystemRoot` / `TEMP` / `PHPRC` / `INCLUDE` / `LIB` 等必需项永不碰
  （比较按大写：Windows 环境变量不区分大小写）。裁掉的项会打一行告知。
  判据 `tools/env-budget-check.php`：含 20KB 假变量的正反例，并用裁剪后的 env 真起
  一个 PHP 验证 curl 能加载。

- **构建不再"卡住"看得见也收拾得干净**：`drift-build` 的子进程监督抽成
  `Drift\Dev\Build\Supervisor`，三件事一起解决 ——
  - **输出实时透传**：tpc 的 stdout/stderr 写 `_build/tpc.stdout.log`，脚本按偏移增量转发，
    `Compiling [███]` 的 `\r` 进度条原样上屏。此前输出攒在管道里、进程退出才一次性落盘，
    "真卡"与"只是慢"在屏幕上完全一样。根因是 Windows 匿名管道**设不了非阻塞**
    （`stream_set_blocking()` 直接返回 false），读管道会阻塞到 EOF。
  - **停滞看门狗**：判据是「最后一次进展距今」而不是「开工至今」（真全量要 200s+，总超时必误杀）。
    进展取两处——输出文件变长、`build/` 与 `examples/<app>/build/` 下文件数或 mtime 变化；两者同时静默
    超过 `--stall-timeout`（默认 300s，可用 `DRIFT_BUILD_STALL_TIMEOUT` 覆盖）即判停滞，
    `taskkill /T /F` 清整棵进程树，并给"这是上游 tpc 收尾死锁、直接重跑"的明确错误。
  - **孤儿兜底**：构建 PID 落 `_build/tpc.pid`；父进程被 SIGTERM 直接截断时 shutdown 钩子跑不到，
    下次启动先清这个残留 —— 它握着 MSVC 的 PDB 锁，不清理则"卡一次之后次次卡"。
  - 判据 `tools/build-supervise-check.php`（21 条，含正反例）：静默必须被杀、持续输出不许误杀、
    只落盘也算进展、孙进程一起消失、pid 文件指向自己时绝不自杀。
  - 构建失败时旧产物**先改名备份、成功才删**：此前先 `unlink` 再 `proc_open`，启动失败就让用户
    既没有新 exe 也没有旧 exe。
- **`drift-build` 的参数解析与编译参数收口**：未知选项直接报错（`--increment` 静默失效
  会让"又走了全量"变成无从解释）；脚本不再收 `--jobs` / `DRIFT_BUILD_JOBS`，也不再往 tpc
  命令行追加 `-O2` / `-m bin` / `-j` —— 模式与并发由工程 yml 及其 include 的
  `build/base.yml` 决定（`mode: bin`、`job: 16`），此前命令行把并发钉成 1，让全量构建从
  分钟级拖到十分钟级，且改 yml 不生效。`--full` 只透传 `--force`；
  `DriftBuildCommandTest` 钉住命令装配块，变异回加 `-j` 即红。
- **`--dry` 不要求工具链**：缺 MSVC / PHPX 时降级为警告并照常打印决策 —— 它存在的意义就是
  "环境坏了先看决策"，此前却在 `--dry` 分支之前就把缺失当致命。新增 `--print-command`
  打印真实 argv 与 `PHPRC` / `PHPX_HOME` / `INCLUDE` / `LIB`。
- **根 `php.ini` 出库**：它由构建生成、内容是构建机绝对路径（`extension_dir`），提交它等于
  让别人 clone 后拿到一个指向不存在目录的 ini。已移出版本控制并进 `.gitignore`；
  `drift-dev` 在这种情况下会自己拼一份最小可用的（不再写出空 ini 让壳报 `undefined mb_substr`）。
- **`drift-dev` 停进程按本次 PID**：此前 `taskkill /IM dev.exe` 会连带杀掉别的终端里那个实例
  （它的 `finally` 不跑、业务状态直接丢）。现在启动前记 `tasklist` 集合、启动后取差集，
  只停自己那个；认不出 PID 时才退回 `/IM`，并打一行警告。壳编译改走 `proc_open` + 实时透传
  （`passthru()` 不返回句柄，父进程被截断时 `cmd.exe` 与 `tpc.php` 都留成孤儿）。
  `--print-runtime` 提到编译分支之前（壳指纹一变，这条诊断此前要先等三分钟编译）。
- **`docs/guides/build-troubleshooting.md`**：真卡 / 假卡 / 孤儿三类症状的判别表、看门狗口径、
  为什么不要随手 `kill`、手动干预时为什么必须 `/T`。

- **`debug inspect`：真机叠加层**。协议新增 `inspect` 动词（干预组第 4 个，与 `highlight`
  同形：不进证据包 / 指纹 / 重放，但进 `state.inspector` 与 `state.inspectorDrawn`），
  两个叠加层可分别开关、覆盖式传参（`--layer=a,b` 与 `--layer=a --layer=b` 同义）：
  - `bounds`：全体盒边界。容器淡画（alpha 64）、叶子浓（144）、选中节点整条祖先链满
    （255）；视口外的盒不画。
  - `box-model`：选中节点的 margin / border / padding / content 四环。边框在盒边线上
    描、内外各半宽，所以环厚恰等于 `borderWidth`（`border` 不占布局，减进原点就是错）。
  - 数据读**活树**（`RenderBox::absoluteOrigin()` + `Modifier`），不读几何记录：后者只留
    60 帧内变过的节点，空闲几秒就滚出窗口。`BoxLayers::of()` 的字段名与 `boxModel()` 对齐，
    判据是"同一帧两边逐值相同"，不是"看起来差不多"。
  - 壳侧只认一个 `?\Closure(Canvas): bool`（返回"这一帧画了东西吗"）—— 注入形状如此，
    `src/` 才不必引用 `Drift\DevTools\`（A72）。叠加层绕过 `setState`，闭包是同一对象，
    故用单调递增的 `debugOverlayVersion` 驱动重绘；它进 `frame()` 与 `continueFrame()`
    两处判定，漏一处就是"开了 inspect 屏幕没反应"。
- **调试器事件通道（A80）**：`frame` 事件与请求/响应共用同一条 NDJSON 管道。事件名与
  `data` 形状只在 `Events::describe()` 声明并双向闭合；`RemoteSession::call()` 遇到事件先入
  256 条有界缓冲再继续等响应，新增 `events()` / `waitEvents()` / `droppedEvents()`。宿主侧
  `Host::advance(\Closure)` 与 `publishFrame()` 是唯一发布点，靠 `publishedFrame` 水位线做
  边沿触发；写失败的通道当场摘除，不影响其他观察者。管道传输的 `readable()` 恒 `false`、
  `waitEvents()` 只取已有缓冲，socket 上才用 `stream_select` 主动等。事件不进证据、指纹
  与重放。
- **`debug web` 改由 SSE 唤醒**：`HttpServer` 从单连接阻塞改成 `stream_select` 多连接循环，
  handler 可返回一次性响应或 `{stream}` 流式响应；`/api/events` 推 `frame`（协议事件）与
  `tick`（Web 兜底节拍，不进 `Events::ALL`），前端 `EventSource` + 200ms 合并窗口替代
  定时轮询。判据钉住“流开着时另一个 `/api/state` 仍在 1 秒内应答”，否则单连接阻塞下
  一条 SSE 会占死服务位。顺带修掉 A73 搬迁后静态资源根失效导致的 web 404。
- **调试宿主两处收敛**：`FrameTable` 合并原先两份帧表/墙钟实现；`Host::dispatch()` 改成
  动词 → handler 一张表，`unavailable()` 检查只留一处，`Methods::ALL` 与 handler 表双向闭合。

- **UIA `IScrollProvider`（滚动容器无障碍）**：语义节点新增 `scrollAxis` 三态
  （`0` 非滚动容器 / `1` 水平 / `2` 垂直）与 `scrollOffset` / `scrollMax` /
  `scrollViewportW/H`，由 `SemanticsBuilder` 从容器 `State` 的 `ScrollMetrics` 构建期现读
  （`Element::semanticsScrollMetrics()`；`StatefulElement` 在 `state` 实现该接口时给出）。
  Windows 侧新增 `ScrollAdapter`：可滚 / 百分比 / 视口比例六项属性 + `Scroll()`（方向步进
  折成目标百分比）+ `SetScrollPercent()`（转投 `kMsgUiaScroll`，两轴 `-1` = 不动），
  滚动位置变化发 `Scroll{Horizontal,Vertical}ScrollPercent` 属性事件。写回经
  `Application::setSemanticsScroll()` 落到 `ScrollMetrics::scrollTo()`；要滚的轴不是主轴
  （或内容装得下）回 `UIA_E_NOTSUPPORTED`，不假装成功。单轴语义到 UIA 两轴视图的换算
  集中在 `uiaScrollPercent` / `uiaScrollViewSize` 一处，属性面与事件面共用。
- **`nested-subscribe` 覆盖虚拟化列表**：前置闸从"文件提及 `Each`"改为参数形态
  —— 只查 `items(array, callable)` 中第二参是闭包字面量的调用。`LazyColumn` /
  `LazyGrid` 等大列表原先整文件漏检，而它们恰恰最怕"每行一个订阅者"；菜单单参、
  数据 getter 零参，天然不在射程内，也不必再维护控件名单。
- **`dead-subscription` 判据收窄到事实**：原判据是"build() 里读 `Subject`/`Cell` ⇒ 必须
  `implements SubscribingWidget`"，而那句豁免是个**做不到的承诺** —— `watch()` 是
  `State::watch()`（`protected`），一个 `StatelessWidget` 标了接口也没有订阅袋。更糟的是
  报错文案（"重建会静默丢订阅"）与事实相反：`StatelessElement` 复用环境采集帧，
  `StatelessWidget` 读 `Cell` 时读点会被最近的 `StatefulElement` 记住，界面照常更新。
  现在只判**非 `Readable` 的 `Subject`**（`Cell::get()` / `AsyncCommand::get()` 自己
  `Tracker::record()`，不会陈旧），文案改为指向真正的修法。夹具里两条 "Marked"
  假绿用例（`implements SubscribingWidget` 就不报）一并删除。
- **`nested-subscribe` 判据收窄**：`->items()` 里只认 `->watch()`。原先还认 `->select(`，
  那是已退役的切片入口；逐行 `Bind` 不在射程内 —— 那是现在的主流写法，粒度由格子决定。
- `ClassTable::implementorsOf()` 随三条规则一起删除（退役后零消费者）。
- **删除随下载职责迁走而遗留的 331 行**：`DownloadResultsJob` / `DownloadReport` 在
  "结果图交给 `Image` 控件自治"之后没有任何派发点（`WatermarkStore` 里只剩一句 `use`，
  `JobRegistry` 却仍注册着），四个测试文件则在断言它**不该**被调用 ——「测试断言某段
  代码不该执行」是死代码的强信号。连同 `DownloadReportTest`、`BatchJobTimeoutTest` 的
  下载用例、`MockApiClient` 的过时注释一并删除。`SelectedImage` 的
  `looksLikeImage()` / `sizeLabel()`（零消费者）与 `$size` 字段（只写不读）同时删掉 ——
  `fromPath()` 现在真的零 IO，与它的类注释一致。
- **`SizedBox::zero()`**：`build()` 必须返回 Widget，条件渲染只能写
  `SizedBox::make()->size(0.0, 0.0)`（全仓 9 处）。命名构造让"这一块这帧不存在"
  自解释。不叫 `shrink()` —— 那个名字在 `WidgetModifiers` 里是 flex 收缩权重。
- **状态语义档归位**：`ResultCard` 里的 `status → StatusTone` 映射搬回
  `TaskResult::statusTone()`，与 `StatusMessage::tone()` 同一层职责（业务语义住在
  值对象上，视图只把档位翻成主题色）。
- **`FetchSignJob` 删掉手写的 `name()`**：`JobArgs` trait 已提供，五个 Job 里只有它
  多一份（早于 trait 提供该方法时写的）。`PollResultJob` 注释里引用的
  `Application::after()` 早已不存在，改为真实的 `AsyncScope::sleep()` +
  `Environment::delay()` 链。
- **滚动读面单一实现**：新增 `Traits\ScrollViewHost`，`ScrollView` / `LazyList` 的
  `maxOffset` / `scrollTo` / `animateTo` / `scrollAxis` / `viewportExtent` /
  `scrollByAxis` / `glideByAxis` / `ensureVisible` 只有一份；两类各自只回答"主轴是哪个"
  "盒在哪""句柄是谁"。`scrollBy()` 仍分岔（懒列表要多一步换窗），留在各类。
  `TextArea` 不进来：它的盒是 `RenderTextArea`，没有 `revealDelta()`。
  新增结构判据：任一类把这八个方法抄回来就红。
- **日期选择器共用骨架**：新增 `abstract CalendarPickerState`，`DatePicker` /
  `DateTimePicker` 的"触发框 + 面板开合 + 翻月通知 + 关闭汇合 + 受控值签名"只有一份；
  两者只剩面板内容与"选完收不收"两处差异（`DatePicker` 收、`DateTimePicker` 不收）。
  此前 70 行逻辑各存一份，改一处漏一处不会报错。
- **删掉 `AppContext` 转发层**：P2 拆分留下的这个 11 方法纯转发壳只被 `Application`
  的默认实现用到，现在那四处（主题 / 度量 / 端口 / 提交）直接读 `AppScope`，
  壳不再持有上下文。原先守"上下文不收帧内方法"的反射断言迁到真正的服务容器
  `AppScope` 上——守卫对象比原先更实在。
- **输入链顺序单一真相**：键盘六环（Esc → 编辑 → 焦点 → 加速键 → 激活 → 上下文菜单键）
  的散落描述收敛到 `InputRouter::dispatch()` 的注释，`FocusManager` 不再抄一份顺序图，
  交互指南补上此前漏掉的 Esc 环。新增 `InputChainOrderTest` 按调用位置钉住六环顺序
  ——顺序写错不报错、只是行为错（Esc 被输入框吃掉、`Ctrl+W` 绕过对话框），
  这类纪律必须由工具守。
- **CI 架构判据纳入本地验证**：`assert-workflows.php` 一直是 `verify.yml` 的独立步骤、
  不在 `VerifyPlan` 里，A28 删 `ShowcaseNav`/`NavEntry` 后它引用已删文件，本地全绿而 CI 红。
  判据改用 A29 后的导航链（生成清单 → `PageRegistry` → `RouteDescriptor`）做锚点，并作为
  `workflows` static step 并入 `bin/drift verify`——同一份脚本，本地与 CI 不再漂移。
- **注释与文档跟上拆分后的类名**：`Application` 拆成 `AppShell` 与若干协作者之后，34 处
  注释仍写 `Application::pumpSemantics()` / `activateFocusedWidget()` / `placeOverlays()`
  等已迁走或已不存在的方法（含 5 篇指南），现改为真实归属（`AppShell` / `InputRouter` /
  `OverlayLayout` / `OverlayManager` / `PumpHost` / `ScrollInputRouter`）。同时清掉 5 处
  叠置的 docblock（旧说明紧贴新说明、旧的那份描述的是被替换前的实现）与文档里两处漂移
  （`ForEach` 应为 `Each`、`Bootstrap::run()` 应为实例调用）。
- **剪贴板单一真相**：`Environment` 的剪贴板读写原先直连 `AppScope` 端口，而编辑命令环
  走 `Application::clipboard()` 覆写点——应用覆写后两者指向不同端口且不报错。现门面经
  `AppShell` 注入的覆写点闭包访问，两条路径合一；覆写机制保留，与 `theme()`/`metrics()`
  一致。
- **示例台切页保活**：`ShowcaseRoot` 改用框架现成的 `PageHost` + `RouteTable`，34 页按
  稳定 id 注册、页面实例只造一次、换页走 Offstage 保活——表单草稿 / 滚动位置 / 异步
  结果切走再切回都还在（此前每次切页 `new` 新页，23 个 StatefulWidget 的 State 全丢）。
  新增 `PageHost::current()`（纯 UI 态直接给页名，不必再造 Subject）与 `expanded()`
  （内容区撑高），Offstage 加稳定 Key，侧栏顺序不再是身份。
- **`State::onActivate()` 首次可见钩子**：全常驻容器首帧就 mount 所有页，`initState()`
  不再等于"用户进过这页"。示例台的三个异步页把首次取数从 `initState()` 迁到这里。
- **隐藏页不再白烧 CPU**：`OffstageElement` 摘出可见树的子树从帧活跃表剔除，其环境
  变化（主题 / 明暗）也会补发给 parked 子树，切回来直接是新主题。
- **探针坐标锁解除**：6 个真机探针按导航项的无障碍名点击，不再记 `90 + N * 36` 的
  像素行号；插页 / 重排不会再让探针静默点错页。
- **组合根样板下沉**：后台装配收进框架——`AppScope::useBackgroundJobs()` 收掉取 exe →
  建进程池 → 预热 → 装端口四步；watermark / users / showcase 三份逐字相同的装配删除。
  `worker-argv` lint 禁止第四份开关字面量重抄。第二窗 / 无边框 / 材质 / 恢复 / 关闭守卫
  仍是应用语义，留在各自组合根，不塞进配置对象。
- **进程角色分流收进 `AppEntry`**：应用组合根继承基类，只声明 `jobs()`（后台任务表，可省）
  与 `start()`（UI 装配），看不见 `--drift-worker`、不 import `WorkerProcess`。`jobs()` 一处
  声明、两处消费（worker 干活 + `useBackgroundJobs()` 装池），不再各 `make()` 一遍。
  `app-worker-role` lint 守“角色判定不许搬回应用层”。裁决 A25。
- **`AsyncView::retryOn()`**：error 默认支持一行装"错误 + 重试按钮"，showcase 的异步表格与
  并发取数两页删掉重抄的 `Center(Column(ErrorPlaceholder + Button))`；显式 `error()` 仍优先
  （分页失败要保留旧行，LoadMore 页因此不迁）。新增裁决 A23 / A24。
- **UI 线程异步 HTTP（`AsyncHttp`）两条分流均有真机消费者**：门面按 body 大小 / multipart
  分流——小 JSON 走帧内 `curl_multi`，multipart / 大 body 走 `HttpRequestJob` 进程池，
  两条路共用 `Http::prepare()` / `finish()`。示例台 `DRIFT_SHOWCASE_HTTP=1` 时「异步表格」
  取数走前者、「上传示例」按钮带进度走后者；`probe-async.py` 在 AOT 产物上对两条支路各验
  在途→回贴。AOT 下帧内路径不调 `curl_close()`（对象属性 handle 传进去会原生崩溃，症状是
  请求成功却永久 loading）。裁决 N6。
- **取消在途任务真停 CPU**：`CancelSupport` 升到四档，`ProcessTaskHost` 取最高档 `Killable`
  ——取消一条在途任务会杀掉独占它的 worker、下帧补池（每 worker 在途 ≤1 ⇒ 不连坐），
  排队中的仍只是摘队列。取消不是失败：不投 `Failure` / 不 onError、`Future` 保持未结算。
  此前进程后端只能撤排队、在途只能"不交付"，后台照烧 CPU。裁决 N7。
- **表格 `Ctrl+C` 接上剪贴板（两个零消费者 token 落地）**：`Table::onCopy()` 钩子与
  `Environment::setClipboardText()` 此前都只有实现与单测、apps 零消费者。示例台表格页
  组合根注入 `Environment` 后声明 `onCopy`，把 `TableState` 算出的选区 TSV 交剪贴板；
  无头 / golden 默认构造不注入 ⇒ 不声明 `onCopy`、键交回应用，逐像素不变。`Ctrl+A` /
  `Ctrl+C` 键名大写（壳给 `A`–`Z` 大写），判据用真实键盘事件驱动而非直调回调。

- **`Table` 族目录重组 + `TableState` 按能力面拆 trait（A100 / A101）**：15 个 Table 文件
  搬进 `src/Widget/Table/`，命名空间改为 `Drift\Widget\Table`（应用只改 `use` 行）。
  `TableState` 2603 → 2089 行：选区（7 方法）与编辑会话（18 方法）分别抽成
  `TableStateSelection` / `TableStateEdit` trait —— 判据是**状态读写面是否封闭**而不是行数，
  被键盘导航与 `build()` 共用的光标三元组留在宿主。语义字段映射收口到 `SemanticsSpec::fill()`；
  新增 `spec-write` lint 守"共享 spec 实例只读、写必 clone"（A100）。

- **剪贴板三键在非编辑态形成闭环（A102 / A103）**：过去编辑命令环只认 `editingText()`，
  表格有选区但没在编辑单元格时 `Ctrl+V` / `Ctrl+X` 都静默无事发生。现在 V 由桥的
  `PasteTarget` 转 `Table::onPaste()` 交 TSV 矩形（原样不裁剪，左上角落选区锚点）；
  X 进 `TableState` 键表与 C 同源，`Table::onCut()` 交 TSV + 按行分组的待清格。
  控件只算不写库；TSV 保持矩形列对齐、cells 只列真选中的格 —— 两者有意不对称。
  没声明对应钩子就不吃键，编辑态三键仍归草稿。

- **示例台表格页接上 C/X/V 全流程**：`TablePage` 从只挂 `onCopy` 扩到三钩子齐全 ——
  X 写入剪贴板并只清唯一可编辑列 `name`（清掉 ID 就丢了行身份），V 由桥读文本、
  控件交回矩形后按锚点行序写回同一列；一次变更只发一次数据版本信号，不按格重排一万行。
  无头 / golden 默认构造仍不注入门面、三钩子都不挂，行为逐像素不变。
  `ShowcaseTableClipboardTest` 用真实键盘事件验两条落点（不是直调回调），三处变异各自咬红；
  showcase 开发态真机 5/5。

## v0.1.0（2026-11-20 · 首个无后缀的预览版）

这一版把 preview.1 之后的能力补齐定为一个可下载的发布档位；**仍属技术预览**，
但去掉了 `-preview.N` 后缀——`0.x` 版本号本身即表明预览状态，`1.0.0` 才是正式版。
相比 `v0.1.0-preview.1`：

### 已实现

- **Linux x64 / X11 第二平台**：X11Platform 端到端门在公开 CI（`ubuntu-24.04`）真跑通——
  真窗口出现、关闭事件链、消息泵收工、干净退出；环境为 Xvfb + fluxbox。
- **X11 平台能力补全**：XSettings / 环境外观（暗色与高对比度跟随）、zenity / yad 对话框、
  yad 托盘图标、xclip `TARGETS` 剪贴板探测、XIM 插入符定位。Wayland / AT-SPI / 组合 IME /
  per-monitor DPI 仍不在能力面。
- **双 PHP 矩阵**：Windows 与 Linux 两条 CI 均按 PHP 8.4 / 8.5 ZTS 双版本验证；工具链统一
  使用 `swoole` 官方源（ref 钉死），失败日志按版本分存。
- **依赖分发**：`deps-v2` 双平台依赖包（Windows / Linux 各一资产，schema=2 单锁，Skia pin
  到 `13ffba25`）；dev shell 按 PHP 版本命名 `drift-dev-shell-win-x64-php8.4/8.5.zip`。
- **文档结构**：按 start / guides / concepts / reference / decisions / contributing 六区重组，
  统一 Windows + Linux 双平台口径。

### 明确不包含（预览阶段）

- ❌ 完整多平台对等（Wayland / AT-SPI / 完整 IME 组合输入 / per-monitor DPI 未接）
- ❌ i18n 框架 / 触控 / 笔 / 安装器 / 代码签名 / 自动更新 / 第三方组件生态与包管理
- ❌ 全匿名、零本机替代的端到端重跑（本机代理中断所阻，非产品缺陷；换网络可重跑）

## v0.1.0-preview.1（2026-11-10 条目 · 已打 tag）

初版技术预览。能力面见下方条目，边界见 [`框架概览`](docs/start/overview.md)。

### 已实现

- 声明式 UI 三层树（Widget / Element / RenderObject）+ 单向下行 + 组合根注入
- Skia 自绘 + Raster 软后端双渲染；高 DPI（Per-Monitor V2）/ 多屏 / 分数缩放
- 布局系统（单遍约束传递）、文本自排版 + IME
- 显式 `Equatable` 状态契约；`Subject` 响应式；`TaskHost` 三后端异步 + `Future` / `AsyncScope`
- 手势竞技场 + 焦点通道 + 键盘 / 滚轮 / 拖放
- 动画（`AnimatedValue` / `Curve` / `AnimationController` / 隐式动画）
- 多窗口（`WindowHost` / `WindowSet`）
- 深色主题（`ColorToken` + `SystemTheme` 跟随系统）+ 系统高对比度跟随
  （HC 独立轴 + `GetSysColor()` 用户选色）
- 主题扩展缝：`ThemeExtension` + `ThemeData::withExtension()`，应用侧可挂自定义 token
- Windows 无障碍满配（UIA provider + 树导航 + 结构 / 焦点事件）
- 控件面约 130 个类（含 8 个接口；精确清单以 `src/Widget/` 为准）
- 8 个应用样例（hello / tutorial / users / showcase / watermark / bench / dev / pacing）
- 工程质量：统一闸门（`composer checks` 是清单的唯一权威，项数以输出为准）+ 变异四律 + 三态判据 + 金样确定性注入 + T0/T1/T2 分层 + 真机探针
- X11 能力补全：XSettings / 环境兜底的暗色与高对比度跟随、xclip `TARGETS` 探测、
  zenity / yad 对话框（模态时间入账）、yad 托盘图标、XIM 插入符定位
- 双平台依赖分发（deps-v2 已双平台发布）：Windows / Linux 各一资产、共享 schema=2 单锁；Windows Skia 裁剪未使用模块，macOS 仅预留平台表
- 依赖链：Skia 预编译包与字体走 Release 资产（SHA256 入库、可断点续传），另有
  `SKIA_REVISION` + `tools/skia/` 构建输入支持从 pinned commit 源码重建；
  CI 两条流水线已入库（依赖包重建 / 产品 draft release），都跑在托管 `windows-2022` 上

### 明确不包含（preview 阶段）

- ❌ 完整多平台对等（preview 提供 Windows 完整桌面 + Linux x64/X11 能力子集；Wayland / AT-SPI / 完整 IME 组合输入 / per-monitor DPI 未接；X11 系统色无统一 API）
- ❌ i18n 框架
- ❌ 安装器 / 代码签名 / 自动更新
- ❌ 第三方组件生态 / 包管理
- ❌ 触控 / 笔
- ❌ 远程崩溃上报

### Breaking

- `Screen` 端口新增 `appearance(): SystemAppearance`（唯一实现 `Win32Screen` 已跟上）；
  `ThemeChangedEvent` 新增带默认值的 `appearance` 参数，无参构造仍可用。
- 壳 ↔ PHP 新增 `drift_win_high_contrast()` / `drift_win_system_color(int)` 两个桥函数，
  并接了 `WM_SYSCOLORCHANGE`。ABI 无运行期握手，**改 C++ 壳必须整树重编译**。

### 已知限制

- 布局为整树重排，无 `RelayoutBoundary`；12k 节点实测仍有余量（读数见
  读数见 git 历史），桌面工具类够用。
- 壳 ↔ PHP ABI **运行期无握手**：改 C++ 壳或 PHP 接口必须同步重编译。跨层契约不是没人守 ——
  静态契约由 `php tools/abi-check.php` 管（stub 为唯一事实源，`--json` 出 schemaHash）。
- AOT 增量构建**已有** stale 判据（`StalePolicy`，首次自动全量）。发版验收仍用 `--full`，
  理由是排除增量缓存的影响，不再是因为判据缺失。
- **源码树不自足：Skia 预编译包与字体不入库**。`/cpp/` 整个目录在 `.gitignore` 里，
  `git clone` 后 `cpp/skia/`（约 141 MB）与 `cpp/fonts/`（约 21 MB）**不存在**，
  缺了构建期直接链接失败。本仓提供 `php tools/pack-deps.php` 打成
  `dist/drift-deps-win-x64.zip`（Skia M148 + Noto Sans SC，约 50 MB）并输出 SHA256，
  包内随附 `cpp/licenses/`（11 份许可全文 + `THIRD-PARTY.md` 索引），并为 Skia 与 OFL 在
  `cpp/skia/LICENSE`、`cpp/fonts/OFL.txt` 留了就近副本 —— 九个静态库的许可不再只给链接；
  但**包本身不进 git 历史**：托管在 GitHub Releases，用 `php tools/fetch-deps.php` 取 ——
  下到 `dist/`、拿入库的 `deps.lock.json` 校验、解压后核对 lib/字体/许可数量，
  支持 `DRIFT_DEPS_URL` 镜像回退与断点续传。仓库公开后 Release 资产匿名可取
  （`deps-v1` 已发布）；落在私有镜像时带 token 走 API 解析；发布一侧由
  `php tools/release-deps.php` 完成，不需要 `gh`（tag 由 `DEPS_VERSION` 决定，
  发版前还会对账包内 `deps.lock.json` 的版本锚点）。
  `doctor` 新增「Skia 依赖包」一项，`drift-build` 缺包时直接给出取包命令，
  不再一路跑到链接期才报 LNK2019。`deps-v1` 已发布，`php tools/fetch-deps.php`
  匿名即可拉取；离线 / 内网场景仍可 `php tools/fetch-deps.php --url=<本机 zip 路径>`
  （或 `DRIFT_DEPS_URL=<目录>`），与在线那条共用同一套校验（lock → SHA256 → 解压后数
  lib / 字体 / 许可），流程见
  [`依赖与发布`](docs/guides/dependencies-and-release.md)。`SKIA_REVISION` 已 pin 到 Skia M148
  的真实 commit，lock 的 `skiaRevision` 与 `provenance: ci` 同步；`deps-v1` 已由
  `windows-deps.yml` 从这个 commit 重建并发布，来源声明与产物一致。入口见该文档的
  「CI 自动构建依赖包」一节。
  另：`PHPX` 与 `tpc` 源码树属
  TypePHP 编译器项目，同样不在本仓。搭建步骤见 [`README.md`](README.md) 的「构建环境」。
- 只用运行态时**不需要**上述工具链：`php bin/drift verify` 是纯 PHP 的，
  `composer install` 也不必跑（`tools/autoload.php` 直接读 psr-4）。
