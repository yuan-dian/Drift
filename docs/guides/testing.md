# 验证体系

> 本篇解决：T0/T1/T2 三层各能抓什么，为什么 `verify` 是唯一入口、判据清单只在 `--list`，以及什么情况下 dev 绿不算绿、必须上真机。

## 速览

- T0/T1/T2 各抓不同层；只有 T2 能抓 AOT 生成物问题。
- `verify` 是唯一入口，判据清单只在 `--list`；不要抄白名单。
- 返回码 `2` 表示没测到，不算通过；dev 绿不等于 AOT 绿。

## 三层：T0、T1、T2

| 层 | 入口 | 能否抓到 AOT 生成物问题 |
|---|---|---|
| **T0** | `bin/drift verify` 的日常档，纯 PHP | 不能 |
| **T1** | `php bin/drift dev <app>`，开发态壳 | 不能 |
| **T2** | `drift-build`（增量）+ 真机探针；发版用 `--full` | 能，唯一能 |

- **T0**：装 PHP 就能跑；`composer.json` 的 PHP 版本无上界，所以 CI 在公开 runner 上用 8.4 / 8.5 双版本跑，只在单版本上验等于承诺没兑现。
- **T1**：只编一次壳与 C++ 桥，业务 PHP 由壳内嵌 ZendVM 加载，改 PHP 即时生效；验解释器与壳层逻辑。
- **T2**：公开 `windows-2022`（`windows-build.yml`）与 `ubuntu-24.04`（`linux-build.yml`，X11）runner 从源码构建工具链，两条通道都按 PHP 8.4 / 8.5 双矩阵跑；**PR 上的两条 T2 门已覆盖常规 `src/` 改动**，本地是否重跑按下面的决策表定。

T1 也能验一部分**真窗口**行为：`verify --device` 的 `window` 档（`probe-window --dev`）跑标题 / 客户区尺寸 / 有内容 / DPI 感知 / shutdown 退出码五条判据，不需要重编译。它抓不到 AOT 生成物的语义分叉，但能抓"壳起不来、DPI 感知退档、关窗崩在 shutdown"这三类与生成物无关的现场问题。没有 `dev.exe` 或没有桌面会话时它返回 `2`（没测到），不会被算成通过。

调试器（`bin/drift debug` 与 `debug web`）把过去要"加日志、重编译再看"的观察留在 T1：帧因果简报回答谁让节点重建，检查器叠加把命中与源码落点对上，网络拦截把请求与响应留在同一份证据链里。这些是**观察能力**，不改变层的边界——大部分"画面为什么不对"在 T1 就能定因，但下一节列出的编译期分叉只能靠 T2。

三层各自能抓的东西不同：T0 抓语言级静态问题、集合封闭、错误码贯通、版本锚点一致性，以及行为层的单元测试、IR 快照、整页像素基线和 smoke；T1 抓"真窗口里跑起来"与解释器 / 壳的语义等价；T2 抓 AOT 生成物与 OS 边界的一切。

## verify 是唯一入口，清单只在 `--list`

所有 `composer` 脚本都经 `bin/drift` 转发到 `tests/Verify/verify.php`：**不是第二个 runner，也没有第二套退出码口径**。`check` / `check:full` / `checks` / `tooling` 只是历史脚本名别名，`verify:pr` 是 PR 行为门别名，一律走同一个 V2 runner。

判据的项数与顺序**只**在 `php bin/drift verify --list` / `composer checks` 里可见，会随新增判据变化，因此不抄进文档、不写进注释——手写白名单会漏掉新增项，漏掉的偏偏是最该进闸门的那批。单点调试用 `composer verify -- --step=<id>`，不要另抄一份白名单。

```bash
composer verify                      # T0 日常（static + behavior 快项）
composer verify -- --step=unit       # 单点调试；-- --json 机器可读、-- --report=<file> 落盘
composer verify:pr                   # T0 PR 行为门（快项 + feature / smoke / pages）
composer verify:full                 # T0 全量（补 reopen 这类交互慢项）
composer checks                      # 当前判据清单（--list，顺序即执行顺序）
composer dev -- <app>                # T1 开发态壳
composer build -- <app>              # T2 AOT 构建（tpc 增量）
composer probe -- <app>              # T2 真机探针
```

裸命令仍在 `tools/` 下（CI、真机探针、调试直接调），但不能据它另抄一份清单：`php bin/drift verify --report=verify-report.json`、`php tools/phpunit-run.php unit`、探针脚本都只是转发后的落点。`--json` 把完整报告（含各 step 全量 stdout/stderr）打到 stdout，适合机器管道；`--report=<file>` 把完整报告落盘，stdout 只打逐项摘要与失败尾部（最多 30 行 / 4000 字节），CI 日志不再被单行 JSON 与子进程噪声淹没。`bin/drift test` 在没装 PHPUnit 时返回 `2`，**不算通过**；AOT 等价检查用 `0 / 1 / 2` 分别表示等价、不等价、无法完成，别把 `2` 当绿。

计划按 `static / behavior / device / corpus` 组织。tier 有序：`fast`（日常）⊂ `pr`（PR 行为门）⊂ `full`（手动 / 发版）；`manual` 只随 `--device`。题库全量对照是 `--layer=corpus` 的独立量具，**不进 verify 报告**。`--shard` 分片只回答"我改的这块还绿吗"，不能当验收报告；覆盖率由 `--full` + corpus 回答。

判据**实现**继续住在 `tools/`（lint 规则、smoke 夹具、静态对账、真机探针），计划文件 `tests/Verify/VerifyPlan.php` 只声明命令，不复制编排逻辑、不重判据。这样"清单"和"实现"不同源：清单能自动跟随新增判据，实现各自负责自己的牙齿。

## 标识符用英文

类名、方法名、属性名、常量名一律英文 —— 测试方法名也算。中文只出现在注释、字符串与
DataProvider 的 key 里，那些是给人读的内容，不是标识符。

测试方法名用 `testXxx` 驼峰直译断言内容（`testUrgentAddedMidFrameStaysUrgent`）：
`--filter` 传中文要转义，CI 日志与 IDE 跳转里也常常显示成方块。

## 判据要有牙齿：变异自证纪律

新增 lint 规则或判据，必须能回答"什么变异能让它报红"，答不上的不上仓。判据有没有牙由缺陷题库 `tests/Contracts/run-corpus.php --suite=v2` 统一回答：它直接读计划表生成通道集合，不会出现第二份清单；组内不再给每条判据配一个 `--selftest`，避免元判据递归。

典型的有牙判据是"接线对账 + 变异自证"成对出现：静态对账检查声明与消费一致，变异检查把声明撤掉后确实会红。只断"有像素变化"不算牙齿——形状退回整盒矩形时它照样绿，要成对断言（顶点不吃色 + 弧线吃色）。文档检查不在这套体系里，命名纪律只保留 lint 的 `project-name` 规则。

**可执行版（首批，手动跑）**：`php tools/mutation-check.php` 读 `tests/Mutation/registry.php`（声明式：每个受检测试方法登记 `edits`（`src/` 文件 + 唯一锚点 from/to）或 `diagnostic` 理由），逐条应用变异 → 只跑该判据 → 必须红（非 0 退出；124 超时 / 127 起进程失败视为基建错误记 `error`，不算 killed；PHPUnit 的 2=测试异常仍算 killed）→ `finally` 还原；锚点漂移报 error 而不是静默跳过；受检文件里未登记的方法列为「未分类」，`--strict` 下算失败。只动 `src/` 且要求目标文件工作区干净，不进 `verify`；首批接入 `VisualWritePointTest` / `GestureArenaTest` / `LongPressDoubleTapTest` / `CanvasSurfaceTest` 4 个类，其余留作未分类清单逐批补。

## 已知红注册表

`tests/Verify/baseline/known-red.txt` 只登记**测试自身无法拥有的非确定性**（墙钟预算抖动），不登记代码错或契约变更 —— 那些必须修。禁止用 `#[ignore]` / `markTestSkipped` 藏红（SKIP≠通过）。

注册表非空时 runner 才对 PHPUnit 的 `unit` / `feature` step（含分片）追加 `--log-junit`，只豁免 XML 里精确命中的登记用例；注册表在开跑前校验（畸形立即失败），空表不产 JUnit；PHPUnit 退出码 2（测试异常）按红归一，不与探针协议的 2（没测到）混淆；注册表畸形、重复、缺原因或追踪卡、JUnit 缺失或畸形、构建或进程失败（XML 无失败却非 0）一律不豁免（fail-closed）。`lint` / `apiface` / `budget` / `smoke` / `pages` 不参与豁免。

- 条目格式：`<Class::method> # <reason> [card: <token>]`，按 `[default]` + `[linux]` / `[windows]` / `[macos]` 分段；段内与全表不得重复。
- `--full` 跑出 `NOW GREEN: 删除注册表条目 …` 时立即删条目；稳定两轮全量跑绿即应退场。
- 注册表默认空；`DRIFT_KNOWN_RED_FILE` 可覆盖路径（判据自测 / 本地实验）。`--step` 单通道退出码原样透传，不受注册表影响。

## dev 绿 ≠ AOT 绿

以下触发条件只在 T2 暴露，dev 壳全绿也照炸或静默错：

- 属性读直接当实参 → `C2440`；
- 闭包 arity 不符 → 真机 `expects exactly N arguments`，解释器忽略多传参数；
- 会被继承的类字段用 `private` → 子类读到错值；
- `$this->不存在的方法()` → AOT 编译成功、真机崩；
- `$this->可空字段?->m()` → 按运行时类名查表读，静默读空；
- 两个原生整数相除 → 截断而非 PHP 语义；
- `#[Native]` 做树节点、注解漏写反斜杠、新增类未进全量构建 → 启动即崩或注解没效果。

因此不要按"动了哪个目录"决定跑哪层，按**改动是否触发 AOT 独有风险**决定；完整触发清单见[AOT 约束与代码纪律](../reference/aot-constraints.md)。解释器与 AOT 的几何逐值等价由 `aot-equivalence` 守，解释器与 dev 壳的语义逐值等价由 `dual-mode-equivalence` 守，二者共用 fingerprint 作唯一 expected。

### 改什么 → 跑什么

| 改动 | 本地 | CI 会补 | `--full` |
|---|---|---|---|
| `examples/<app>/src/` 的业务 PHP（不碰编译敏感写法） | `verify` 日常 + dev 壳；需要时用调试器定因 | `verify.yml` 日常档 | 否 |
| `src/` 的常规 PHP（不触发上一节列出的条件） | `verify` 日常 + dev 壳 | `verify.yml` + 两岸 T2 门 | 否 |
| `examples/showcase/src/Pages/` 的可见版式 / 文案 | 同上；再 `php tools/golden-raster.php --check --pages`（软光栅过渡基线）；有依赖包 + dev 壳时再跑 `--backend=skia`（参考基线，红了按上一节分诊） | `pages` 在 `pr` 档跑 soft；`windows-build.yml` 构建后跑 `--backend=skia` 参考门 | 否 |
| `cpp-src/`、跨进程取数、新增类 / 枚举、编译敏感写法 | 本地 T2：增量 `drift-build` + 真机探针 | 同上 | 仅产物可疑时 |
| 发版 / 工具链升级 / 怀疑缓存 stale | `drift-build --full` + 探针 | `release.yml` 全量 | 是 |

`--full` 透传 `--force`，只用于发版、工具链升级或产物可疑；日常 T2 用增量。CI 的 T2 只编固定的最小应用（Win32 的 `hello`、X11 的最小应用），**不是全应用矩阵**：改了 showcase 且涉及编译期敏感写法时，本地 T2 要指向那个应用，"CI 绿"不能代替它。

## 整页像素基线红了怎么办

`pages` 在 `pr` 档：36 个 showcase 页离屏出图，逐字节比基线。**基线按后端分开存**：
参考档 `skia`（Skia CPU + 包内 Noto 真字体 + HarfBuzz 整形，与真机同一条生产渲染/文本栈）
和过渡档 `soft`（纯 PHP 软光栅 + 内置位图字模，无桥可跑）。文件是
`golden/page/<页名>/expected.<backend>.rgba.gz` 与同目录 `meta.<backend>.json`（环境指纹：
后端 / 字体哈希 / Skia 修订 / 字模哈希）；派生的 `expected.png` 不落在基线目录，统一在
`_build/golden-png/`。

- 软光栅（默认，纯 PHP）：`php tools/golden-raster.php --check --pages`。
- Skia 参考档：`php tools/golden-raster.php --check --pages --backend=skia` —— 纯 PHP
  解释器里没有真 Skia 桥，脚本会自动换到原生开发壳（`dev.exe`，内嵌 ZendVM + Skia /
  HarfBuzz 桥）；壳不存在时先 `php tools/fetch-deps.php` 与 `php tools/drift-build.php dev`。
  `windows-build.yml` 在 AOT 构建后跑这一档。
- `--check` 先对账环境指纹：不一致报 `env-mismatch`（列出变了的键：依赖包 / 字体 / Skia
  修订），**不混进像素 diff** —— 确认是环境变化（如升级 `DEPS_VERSION`）后按新环境重录；
  缺 `meta.*.json` 报 `no-meta`。
- 两个后端的图本就不同（抗锯齿、阴影真模糊 vs 降级形状、字体形状），别拿一个后端比另一个
  后端的基线；同一后端同环境才要求逐字节相同。

红了先看 `golden/page/<页名>/diff/<backend>/diff.png`，按**差异形状**分诊，别直接 `--update`：

| 差异形状 | 含义 | 处理 |
|---|---|---|
| 整块实心 + 大片区域，或整页下半部全变 | 版式/间距/文案变了（内容真的动了） | 有意 ⇒ 更新基线；无意 ⇒ 查排版 |
| 细边框轮廓（方块只剩一圈边，填充不变） | 描边/圆角/阴影口径变了（如 Card 边框读 `MetricToken::BorderWidth`） | 确认是有意改口径 ⇒ 更新基线 |
| 单个控件附近一窄条（滚动条、光标） | 该控件自身读数变了（内容高度、主题度量） | 多半是连带，确认内容区零差异即可更新 |

确认后按对应后端重录：`php tools/golden-raster.php --update --pages --backend=<skia|soft>`，
再 `--check --pages --backend=<skia|soft>` 必须全绿（重录会同时更新 `meta.<backend>.json`
与 `_build/golden-png/` 派生图；`--png` 只还原图、不渲染）。两个后端都要重录时各跑一次。
**裸跑 `--update` 会把回归固化成基线** —— 它的输出永远是"绿"，这正是它不能替代看图的理由。

定位"哪笔提交引入的"：`git worktree add <目录> <提交>` 后在那棵树上跑 `--check --pages`
二分。**不要用 `git stash` 判断** —— 已提交的改动撤不掉，会让你把本轮引入的红误判成"预存在"。

## CI 矩阵与全量档

- **PR / push 主分支**：`verify.yml` 的 `gate-fast` 跑 `php bin/drift verify --report=verify-report.json` 日常档，`windows-2022` + setup-php 的 8.4 / 8.5 版本矩阵，`coverage: none` / `fail-fast: true`，并有环境与版本 / 扩展断言（不信任安装结果）；`gate-behavior` 单版本跑 `verify --layer=behavior --tier=pr --report=verify-report.json`，补 `feature` / `smoke` / `pages`（整页像素基线，36 页软光栅过渡档逐字节比，约 10s）。都不需要 MSVC / tpc。
- **手动全量**：按需触发 `verify.yml` 的手动档，跑 `--full --report=verify-report.json`（补 `reopen` 这类交互慢项；`pages` / `smoke` 已在 PR 门里）；发版 tag 由 `release.yml` 自动跑同一档。题库 `--layer=corpus` 是独立量具，不并进报告。
- **报告断言**：跑 `verify --report=<file>` 的 workflow 都调 `.github/scripts/assert-verify-report.php <报告> [step id...]`（完整报告仍作为 artifact 上传，CI 日志只走可读摘要）。`gate-fast` 钉住 `unit / debugscope / webroutes / budget`，`gate-behavior` 钉住 `unit / feature / smoke / pages / budget`，手动全量与发布钉住 `unit / feature`（以 workflow 实参为准）；"PHPUnit 没装"被记成 `skip` 时，断言走独立路径读 `items[].status`，把"没测到"判红，不让整份报告仍显示通过。`windows-deps.yml` 只跑 `--layer=static` 且不传 step id，因为它的职责是产出依赖包，PHPUnit 不在其中——不装 composer 也不会把"没测到"记成通过。`assert-workflows.php` 另做双向对账：workflow 里 `verify` 的选项与 `assert-verify-report` 点名的 step 必须已在 `VerifyPlan` 注册且落在该 job 的选择集内；`VerifyPlan` 里非 `manual` 的 step 必须被某个 workflow 调用选到（`fast` / `pr` 必须由非 `--full` 调用覆盖），新加 step 不会静默漏在 CI 外。
- **AOT / T2**：`windows-build.yml` 在公开 `windows-2022` runner 上从源码构建 tpc / PHPX，取依赖包，全量编译 `hello` 并跑 `probe-window` 五判据，随后编 dev 壳跑 `golden --check --pages --backend=skia`（Skia CPU 参考基线）；`linux-build.yml` 在 `ubuntu-24.04` 上按 PHP 8.4 / 8.5 双矩阵编 Linux ELF（工具链取 swoole 官方 TypePHP / PHPX 的钉死 commit，不用 fork），并在 Xvfb + fluxbox 下跑端到端门（外部 `xclip` owner 的剪贴板判据、XSettings/环境外观、假助手验 dialog/tray 接线、XIM 插入符定位、WM/输入/IO/解码/干净退出）；`macos-build.yml` 在 `macos-15`（Apple Silicon）原生编译并跑真窗口 / 消息泵 / 剪贴板 / ImageIO 探针与 hello 全量可达性，但未做人工真机验收，不作稳定承诺。前置是 `deps-v4` 三平台资产已发布。`verify.yml` 的结构判据守着这三条通道不退化。CI 里的纯 PHP 判据不等于 AOT 真机构建通过。
- **依赖包构建**：`deps.yml` 是唯一监听 `DEPS_VERSION` 的发布编排，等 `windows-deps.yml` / `linux-deps.yml` / `macos-deps.yml` 三条通道都成功后才组包、提交锁、打 tag、发布并逐平台回验；`release.yml` 只消费 artifact，不覆盖公共 deps tag。依赖与发版流程见[依赖与发布](./dependencies-and-release.md)。

判据集合自动跟随计划表，所以新增判据不需要改 CI 白名单——这也是反对在 workflow 里手写 step id 清单的理由。报告断言里显式要求的 step id 只表达"这一项必须真的跑过"，不是判据全集。

## 真机探针与自关

起窗探针是黑盒验证：启动应用 exe，找窗口并比对标题，量客户区尺寸，抓像素确认有非白内容且颜色分布合主题，查 DPI 感知级别，最后**主动关窗并断言退出码为 0**。它不碰输入，所以在桌面锁定的非交互会话里也能跑；但那只是"能跑通"的证据，交互路径要另走真实输入的探针。

关窗不是收尾的装饰：引擎 shutdown 段曾出现"窗口关得掉、画面也对，最后一步崩"，根因是对象图被静态钩子留到 PHP shutdown 才释放。所以探针必须自己 `App.close()`、等进程退出并检查退出码，而不是只看一眼窗口出现过。关闭语义另有专用探针验四态：关前句柄有效、拒绝后窗口还在、同意后进程自己退出、退出码为 0。脚本靠 `App.close()` 的幂等语义在收尾时再关一次，不会留下僵尸进程。

### 异步链路的两层探针

`probe-window.py` 的五条只证明"窗口能起、内容非白、关窗不崩"——`submit → send → worker → reply → drain → deliver` 这条链在 AOT 上从未被它覆盖。补法是两层独立探针，不往五条里加：

| 探针 | 验什么 | 前置 | 命令 |
|---|---|---|---|
| `probe-worker.py` | AOT worker 的行协议往返：成功回包、未注册任务回 error、错误后仍活着、关 stdin 退出 0 | 只要有 exe 和管道，**不需要桌面 / 前台** | `python tools/probe-worker.py watermark` |
| `probe-async.py` | UI 提交 → worker → 回贴 → UI 解锁全链：按 UIA 进异步页，读「重试」`IsEnabled` 的禁用→恢复翻转，翻页再走一遍。HTTP 档（`DRIFT_SHOWCASE_HTTP=1`）再加三条：点「上传示例」→ 禁用→恢复，验 `AsyncHttp` multipart → `HttpRequestJob` 进程池 + onProgress 回贴 | **需要前台桌面**（真点导航）；HTTP 档另需先起 `showcase-mock.php` | `python tools/probe-async.py` |

两道不能合成一道：`probe-worker.py` 在桌面锁定的会话里照样能跑，`probe-async.py` 必须真输入；混在一起会让窗口五条和协议五条一起变 SKIP。分开还带来失败归因——协议层红就先查 worker，只有它绿而端到端红才是 UI 侧的问题。

`probe-worker.py` 用 `CoreJobs` 自带的 `drift.fetchImage`：url 传本地临时文件时直接短路返回，零网络、零应用改动，所以任何已构建的应用都能验。`probe-async.py` 读按钮而不是读文本：本仓 `Text` 控件不进语义树（真机 dump 证实），而「重试」的 `IsEnabled` 直接来自 `AsyncCommand::isRunning()`，是任务生命周期在 UI 上的真实投影。

两者都走 `probe_check` 的三态协议：全过 0，有判据不过 1，前置不成立（没 exe / 抢不到前台）2。`2` 是"没测到"不是"没通过"，别当绿灯看。验收前可反向变异：把 `PING_JOB` 换成未注册名、或把 `RETRY` 换成恒启用的按钮名，两条探针都必须变红——不变红说明判据是空话。

### 手工验收探针（不进 CI）

下列探针随各功能一起落地、用于一次性真机验收，刻意不进 `VerifyPlan` 与 CI（要前台桌面 / 特定系统状态，不稳定可复现）。改动对应能力时按需重跑，别把它们当日常门：

| 探针 | 验什么 |
|---|---|
| `tools/probe-single-instance.py` | 单实例锁：第二份退出、唤起还原已最小化窗口、强杀后锁释放 |
| `tools/probe-tray.py` | 托盘图标、通知区左键激活、原生右键菜单与勾选态回灌 |
| `tools/probe-uia-p02.py` | UIA 只读通道：语义属性 / 容器 Pattern / 事件面（不依赖前台） |
| `tools/probe-tree-left.py` | 树 `←` 把焦点交给父行（结构判据，AOT 与 dev 壳通用） |
| `tools/probe-hotreload-p15.php` | `WM_CLOSE` 写 `window.state`、强杀不写（只读配置目录） |
| `tools/bench-coldstart.py` | 冷启动时间线与 10s 空闲 CPU / RSS 峰值（A+B+D 面板） |

探针起的应用进程一律带专属的临时 `DRIFT_PROFILE_DIR`（见 A310）：窗口几何、业务恢复文件、激活 mailbox 与单实例锁全部隔离在本次探针的临时 profile 里，不碰用户真实配置，也不与用户正开着的实例抢锁；同一探针内多次启动共享同一 profile（单实例探针验的仍是真实锁语义），探针退出时清理。

## Web 视图：契约自动判，渲染靠人眼

Web 视图（`devtools/View/web/`）的错误几乎都不抛异常：少一段内容、接口改名、状态没措辞，页面只是安静地少一块，或把机器码印给读者。所以判据分两半：

**自动**（`tests/Unit/Debug/WebViewContractTest.php`，进 `unit`）：段名双向闭合（服务端每段都有人取、页面不取不存在的段）、页面调用的 `/api/*` 必须挂在 `Web.php` 路由表上、服务端每种 `status` 在页面上都有前缀、页面不许拼 HTML（`innerHTML` / `eval` / `new Function`）。这几条盯的是"改了一边、另一边没跟上"。

**不自动**：canvas 绘制、树 ↔ 画布悬停联动、SSE 重连后补屏。跑浏览器要引 Selenium / Playwright，本地和 CI 都多一个不确定依赖，而这三项的失效是**看得见**的——人眼一遍比 flaky 的端到端便宜。代价是改 `app.js` / `style.css` 之后必须过一遍清单：

1. `drift debug web --page=<页>` 起来，帧轴有数据；拖到某帧，画布跟着变。
2. 点画布上的节点，树滚到那一行并高亮；悬停树行，画布描边同时出现，提示行不闪回。
3. 节点卡有数据的段出表格或链接；没数据的段分别出 `· 空` / `— 未采集` / `✗ 出错`，三者在页面上不能长得一样。
4. 属性段按 owner 分组：类全名单独一行（可折），组内只有短字段名与值；值列在最窄的 380px 侧栏里仍拿到约 230px（1280 宽，`NullableChildRenderObjectWidget` 这类真名 + 200 字符值），字段名超长被截断但 `title` 里有全名。
5. 关掉宿主，页面不能静默停在旧数据上；重连后要补一屏。
6. 源码段点开：代码块行号右对齐、命中行整行有底色；超长行横向滚动（**不许折行** —— 折了就认不出缩进）；读不到时给一句人话，不是空框。

**源码面板为什么不进端到端**：`/api/source` 的边界（逃逸、越界、大小、半径上限 ⇒ 最多 401 行）由 `SourceSnippetTest` 直测 `SourceCatalog`，参数名闭合由契约判据管；剩下的是样式。而页面挂着 `/api/events` 这条**永不结束**的 SSE，浏览器到自动化判据里就永远等不到"网络空闲" —— 这是不做端到端的又一条硬理由，不只是"依赖重"。

## 应用自己的控件树测试（`Drift\Testing`，@experimental）

框架内部的 `Drift\Dev\*` 夹具不对外承诺。应用要测自己的树，用独立包：

```php
use Drift\Input\KeyChord;
use Drift\Input\SemanticsRole;
use Drift\Testing\Finder;
use Drift\Testing\Harness;

$h = Harness::make($app->buildRoot(), 1280.0, 900.0);
self::assertTrue($h->expect(SemanticsRole::Button, 'Submit')->enabled());
self::assertTrue($h->click(SemanticsRole::Button, 'Submit'));
self::assertCount(1, $h->find(Finder::text('Done')));
self::assertNotNull($h->first(Finder::key('submit-button')));
self::assertGreaterThan(0, $h->surface()->list()->count());
```

六件事要记牢：

1. `make()` 内部挂真实 `Application` 并跑首帧（`Application::attach()` 语义）；之后用 `pump()` / `advance(ms)` 推进，时间由 `advance()` 注入，不 sleep。
2. `Finder::text()` 认三种来源：`Text::content()`、`Button::label()`（按钮标签是控件字段、不是子节点）、叶子产盒的 `RenderText`（`LiveText` 没有 `build()`，文字只在盒里）。
3. `Finder` 还可按 `key()` / `type()` / `semantics()` 查；语义族按 `SemanticsRole` + 可访问名查：`expect()` / `node()` / `nodes()` / `semantics()`。
4. 驱动：`click()`（节点中心 move→down→up）、`doubleClick()`（同刻两次点击，`TapTracker` 标 `clickCount=2`）、`activate()`（读屏 `Invoke` 路径）、`focus()`、`press(KeyChord)`、`typeText()`、`scroll()`、低层 `pointerDown/Move/Up`；`click` / `doubleClick` / `activate` / `focus` / `press` / `typeText` / `scroll` / `pointerUp` / `advance` 自动跑一帧。连续 `click()` 不推进时钟，同刻多次会按连击链处理（声明了 `onDoubleTap` 的控件走双击）；两次独立单击先 `advance()` 过连击窗口。
5. 公开面不绑定断言库：`Expectation` 方法返回 bool；状态断言要求恰好一个匹配，多匹配返回 false（先用 `count()` 排查）。
6. 未命名交互控件审计：`a11yAudit()` 返回 `list<array{id:int, role:string, name:string, type:string, element:int}>` —— 已发布交互角色节点缺名（`role` 非空、`id` 为语义节点 id、`type` 为控件短类名；禁用控件仍进 UIA 树，照报）与「可聚焦却未声明语义」的控件（`role` / `name` 为空、`id` 为 0、`element` 为 `spl_object_id` 区分实例；禁用与 `inert()` 子树不算）。debug 下结构 / 内容 / 可聚焦集合变化时审计并经 `error_log`（stderr）去重报出；首帧早于焦点链建立，挂载收尾补审一次。

`Harness` 住在顶层 `testing/`，不进任何应用的 AOT sources；`RecordingSurface` 只有一份实现（内部引用也用同一个 FQN，没有第二层子类）。`@experimental`：当前有挂载/推进、输入注入、语义查询与断言、按可见语义查询与绘制命令表；像素输出走 `surface()->raster()`（PNG 编码待有消费者再加）。

## 相关

- [命令速查](../reference/cli.md)
- [协作流程](../contributing/workflow.md)
- [环境搭建](../contributing/setup.md)
- [诊断与错误码](../reference/diagnostics.md)
