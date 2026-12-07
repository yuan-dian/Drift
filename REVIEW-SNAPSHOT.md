# 审查简报 · 2026-12-07

> **快照锚点**：分支 `feat/environment-values` @ `ad33f2a5`，领先 `main` **14 笔**，工作区干净。
> 未打 tag（`VERSION = 0.1.0`，技术预览）—— 本文描述的是**已落地的事实**与**已裁决的待办**，
> 不构成 1.0 承诺。另有 `stash@{0}`（`inspector-wip`）属于另一条调试器支线，与本简报无关。

---

## 1. 当前进度

### 1.1 本分支的 14 笔（两组，未 push）

| 组 | 提交 | 主题 |
|---|---|---|
| **i18n / 语境值 / lint 判据**（10 笔） | `33d33491` … `e84b6c69` | 语境值沿树下行、`BuildContext::text()` 唯一查表口、描述工厂统一收 `BuildContext`、随包表 + 系统语言 + 占位符对账；新增 `syntax` / `ui-text-literal` 两条 lint 规则，并给 5 条既有规则补双向自测。A146–A150 收口，其中 3 笔 `feat!` 的破坏性变更已在 `CHANGELOG.md` 的 Breaking 小节登记。 |
| **滚动链**（4 笔） | `d516b929` → `ad33f2a5` | A153 → A156，逐轮解决「内层没得滚却吞掉输入」「滚动条轨道是洞」「三条消费路静默缺席」「换句柄静默失效」。 |

### 1.2 本轮四轮能力（A153 → A156）

| # | 用户可见的症状 | 根因（第一性原则） | 关键落地 |
|---|---|---|---|
| **A153** | 表单页里短列表、滚到底的表格，轮子转它不动、页面也不动；焦点在折叠线下时 Tab 什么都没做 | 滚轮只滚「最近一个 `Scrollable`」。可视区域被多层视口罩着时，内层没得给，外层仍是合法目标 | 沿父链找第一个**真能滚**的；三态判据 `canScrollBy(): ?bool`（`null` = 盒没排过，**当能**）；`revealFocused()` 逐层 `ensureVisible()`，目标矩形每层重算 |
| **A154** | 点表格右缘选中那一格、点按钮右缘激活按钮；滚动条空白处没有翻页 | 条是 `paint()` 画的胶囊、不是子盒 ⇒ 命中测试看不见；旧实现只接管 thumb，轨道成了洞 | 轨道几何与 thumb **同源**（`trackRect()`，含贴边 3px）；一屏步长**问盒**（`pageStep()`，表格扣表头）；命中沿父链**从外到内**问；点击走 `scrollByAxis()`（同 PageUp/PageDown） |
| **A155** | 读屏拖不动表格、日志表格没法 `jumpToBottom()`、焦点在表格内非认领控件上时 PageDown 空转 | `ScrollMetrics`（有绝对位置）只有 2/4 个容器实现，而**三条消费路只认它**。接口注释自己写着「只能给确实持有偏移的容器实现」，而 `Table` / `TextArea` 恰好都持有 —— **成员资格判错了** | 两个 State 补齐六方法；`scrollTo()` 用 Δ 表达（夹取仍只有 `ScrollLane::move()` 一条路）；视口取**可见内容区**（行区 / 扣内边距），与 `pageStep()` 同口径；`Table` / `TextArea` 补 `controller()` |
| **A156** | 重建时换一个新句柄：新句柄 `offset()` 恒 0、`jumpTo()` 石沉大海；旧句柄还驱动着活容器 | 绑定只有「挂载 / 卸载」两个时刻，**「声明变了」那一处没有**。绑定是两份生命周期之间的**关系**，关系有三个变更时刻 | 新 trait `ScrollControllerHost`；四个宿主在三个时刻各调一次；幂等换绑（先解旧再挂新）；比对「上次登记的句柄」而非旧 Widget |

### 1.3 验证基线（A156 提交时）

| 门 | 命令 | 结果 |
|---|---|---|
| 全仓静态 | `php tools/lint.php` | **1665 文件 / 43 规则 / 0 error / 0 warn** |
| T1 日常 | `php bin/drift verify --fast` | **17/17 全过**（含 unit 全量） |
| 运行期 | `php tools/phpunit-run.php feature` | **1526 tests / 9967 assertions，全绿**（较 A154 基线 +9） |
| 文档 | `php tools/doccheck.php` | 33 篇 / 229 链接 / **183 条裁决**，通过 |
| T2 构建 | `php tools/drift-build.php showcase` | `showcase.exe` **15.9 MB / 496 文件 / 167.1s**，构建成功 |
| 接口清单 | `php tools/lint.php --api` | 公开面清单（判断破坏性变更用，不靠关键字数） |

> 分层口径：**T0** = 示例/文档（未碰 `src/`）；**T1** = 核心迭代（`--fast`）；**T2** = 提交前（`--fast` + 单应用 AOT + 文档对账）。
> `verify --fast` 只跑 unit；碰 `src/Debug` / `src/App/Io` / `devtools/Debug` 必须补跑 feature。

---

## 2. 关键上下文（审查时最容易被误读的地方）

### 2.1 为什么不合并 `Scrollable` 与 `ScrollMetrics`

一个承诺「收到 Δ 怎么办」（交互面），一个承诺「有绝对位置」（读数面）。四个容器今天恰好两者兼备，但**契约不同源**：合并会逼一个「只会动、不知道自己在哪」的容器造一个假偏移。读屏 `IScrollProvider`、`ScrollController`、翻页键兜底三条路只认后者，这才是 A155 的真实缺口。

`ScrollMetrics` 只表达**主轴**（`Table` ⇒ 竖向）；横向仍由滚轮 / 横条驱动，UIA 侧次轴统一报「不可滚」。A156 里 `Table` 的横向滚动**故意不叫句柄**。

### 2.2 为什么绑定住在 State，不提到 Element

`Element::update()` 的顺序是「先落新描述 → `adoptWidget()` → `didUpdateWidget()`」。到了 State 钩子时 `$this->widget` **已经是新的**，没有「旧 Widget」可问。所以绑定只能比对**上次登记的那个句柄**（trait 里的 `$boundController`），不能比对旧描述。提到 Element 层需要框架认识 `ScrollController` —— 那是把控件特性塞进框架核心；今天四个宿主就够了。

### 2.3 为什么 trait 不声明属性

本仓 trait 一律只读写、不声明字段（`SingleAxisScrollHost` 的 `$lane` 同一条纪律）：宿主显式声明 `private ?ScrollController $boundController`，trait 的文档把这条写成契约。这样 trait 是纯行为，不会在组合两个 trait 时撞字段。

### 2.4 为什么 `sync()` 没有「认主」守卫

**想过、写了、变异咬不红 ⇒ 撤回。** 报出去的值一律取自 `target`，串台根本不可能；去重又会把「先绑的那个容器来报」顺手吞掉。所有权只在 `detach()` 里改，那里才需要认主。撤回后把「为什么不加」写进 `sync()` 注释，防止下一个人重做。

> 这条是本轮最重要的方法论收获：**咬不红的判据要连判据带改动一起删**，不要留成装饰。

### 2.5 AOT 专属红线（解释器与 smoke 都绿，真机才露）

- `$this->可空字段?->m()` 是**静默读空**形状（AOT 约束 §六）。`ScrollController` 里四处已改成「先取局部变量再判空」。
- AOT 校验回调 arity 比 PHP 严；`instanceof` / `new` 漏 `use` 恒 false；同名变量跨类型复用会被钉死类型。碰 `src/` 的新变量名必须跑 T2。
- 会被继承的类，字段一律 `protected`（父类 `private` 不进子类属性表）。

### 2.6 判据纪律

- **`check()` 是唯一观察出口**。临时探针用 `fwrite(STDERR)` + `assertTrue(true)` 一律不输出，框架会报「一条断言都没跑」。
- **判据必须有牙**：纯展示表的 `focusedCell()` 当穿透判据是空转（点上去光标不动），要开 `onRowTap` 探针并**反向点一次内容区**证明探针是活的。
- **变异双向**：去掉正例要变少、往反例塞要变多。只做前者时「不该响 0」可能只是反例没被扫到。
- **形状归位**：源码形状归 lint（fast）、运行期行为归 smoke（feature）、真机像素归 probe；不按里程碑装独立 runner。

### 2.7 判据清单唯一事实源

`tests/Verify/VerifyPlan.php` 是清单的唯一事实源；静态门不写进 `verify.yml` 独立 step；判据的牙由单测/题库回答，不配自带 `--selftest`。判三态时用 0/1/2，**2 与 127 同类，不许当红**。

---

## 3. 下一轮后续（按优先级）

### 3.1 【直接后续 → 已落地 A157】`LazyList` 内容变时的偏移：还原要通知，且要定「谁夹」

- **现象**：`didUpdateWidget` 的锚点还原会 `lane()->set()` 后直接 `return`，**不叫 `syncController()`**。内容被筛掉、偏移被还原到顶部时，句柄的 `onChanged` 不响 —— 应用的「回到顶部」按钮还亮着。
- **关键上下文（别当一行补丁做）**：`ScrollLane::set()` **不夹上界**，只有 `move()` 会回写盒夹过的值。所以那个时刻 `offset()` 是**夹前**值。要一起定「还原后由谁夹、什么时候报」，否则补了通知反而报一个假位置。
- **验收方向**：筛选使内容变短 ⇒ 偏移夹到新上限、`onChanged` 收到夹**后**的值；变异掉通知要咬红。
- **落地形态**：还原收进 `applyRestored()`（先夹、再落、再报）；`maxOffset()` 在 `LazyList` 上改用 Widget 算术（不再问盒，否则答的是上一份内容）；夹过的值不在格边界 ⇒ 锚点跟着走。裁决见 A157。

### 3.2 【架构后续 → 已落地 A158】`ScrollMetrics` 的双轴表达

- **现象**：读屏要双轴 `IScrollProvider` 时，`Table` 的横向无处表达（`offset()` 只报竖向）。
- **关键上下文**：单轴是当前契约；要改就得连 C++ 侧「次轴报不可滚」、载荷格式、AOT 壳指纹一起动（dev 壳指纹含 C++，改了必重编）。X11 无 AT-SPI，不需同步。
- **落地形态**：`scrollAxes(): list<Axis>`（结构性判据）+ 四个方法统一 `?Axis $axis = null`（省略 = 主轴，调用点零改动）；载荷 `scrollAxis` → 位掩码 `scrollAxes` + 两轴各一组读数；C++ 的 `scrollableOn()` 按位掩码 + 该轴 max 判，`Scroll()` 两轴各算各的。`probe-uia.py --verify-scroll` 从"钉住横向必须不可滚"改成逐轴按契约判 + 空转闸。真机实测：showcase 表格页 2 个容器逐轴全绿、`uia_scroll.exe` 纵向写回仍驱动界面（`moved=35 becameVisible=18`）。裁决见 A158。
- **失效条件**：出现第五个滚动容器却不持有绝对偏移 ⇒ 它不该实现 `ScrollMetrics`，消费路要按能力降级而不是强转。

### 3.3 【门槛后续 → 机制已就位，待稳定网络重跑】构建可达

- ROADMAP 方向 1 的待办未封闭：本地干净 checkout 已验证全路径（doctor 11/11、`verify --fast` 13/13、`drift-build hello --full`、`probe-window hello` 5/5），公开仓库匿名可读，但「陌生人 clone → hello」的公开渠道端到端仍差最后一环。这是 1.0 五道门槛之一。
- **落地形态（A159）**：真正的缺口不是网络，而是**匿名路径不可证** —— `depsToken()` 默认读环境变量与 `~/.git-credentials`，配了 token 的机器上跑绿的是 API asset id 路。仓库公开 ⇒ 取包侧**删掉整个 token 路径**（连 `--token=` 与 `--anonymous` 都不留），只走匿名直链；发 release 的写 token 拆到 `depsWriteToken()`。Windows / Linux 构建门取包不带 token；新增 `tools/verify-fresh-clone.php` 一键跑整条链（隔离 HOME / token、拒绝预置 vendor/cpp、失败分类网络 vs 产品）。裁决见 A159。
- **这次没能跑完**：本机代理在 git pack 与 HTTP2 framing 层断流（匿名 HEAD 200，22.5 MB 资产下载两次停在 6.8 / 7.1 MB，续传被拒）。门槛状态保持"未封闭"，不谎称已绿；下次在稳定网络执行 `php tools/verify-fresh-clone.php` 即可收口。

### 3.4 【不做】已在 ROADMAP 明确拒绝的方向

不把本项当生产依赖前的稳定承诺；不为对齐某个框架而把 API 改得像它（借鉴排坑，不为形似）；不提前加空壳 provider（`ITextProvider` / `WM_POINTER` 等）—— 零消费者的口子不预留。

---

## 4. 公开面与兼容

| 本轮新增 | 类型 | 说明 |
|---|---|---|
| `Table::controller(ScrollController)` / `controllerValue()` | 公开（`Table` 标 `@api`） | 与 `ScrollView::controller()` 同型；只表达**主轴（竖向）** |
| `TextArea::controller(ScrollController)` / `controllerValue()` | 公开（`TextArea` 标 `@api`） | 同上；插入符跟随仍在 |
| `ScrollController::sync(bool $force = false)` | `@internal` | 签名维持原样 —— 曾尝试加 `$from` 参数，因变异咬不红而撤回 |
| `ScrollControllerHost` trait | `@internal` | 宿主须自行声明 `$boundController` 并实现 `ScrollMetrics` |
| `ScrollMetrics::scrollAxes()` + 四个方法的 `?Axis $axis = null` | `@api`（破坏性） | 省略轴 = 主轴；第三方容器补 `scrollAxes()` 即可（单轴返回 `[$this->scrollAxis()]`） |
| `SemanticsNode::$scrollAxes` / `$scrollOffsetH`·`V` / `$scrollMaxH`·`V` | `@api`（载荷破坏性） | 单值 → 位掩码 + 两轴读数；自定义平台解析这组键的要跟 |

`@internal` 成员改签名不算破坏性变更；preview 阶段破坏性变更只要求「登记进 CHANGELOG 的 Breaking 小节 + 给一句迁移提示」，本分支 3 笔 `feat!` 已照办。

---

## 5. 如何复核

```bash
php tools/lint.php                      # 静态：43 条规则
php bin/drift verify --fast             # T1：17 项判据
php tools/phpunit-run.php feature       # 运行期：1531 条（约 2.5 分钟，给足超时）
php tools/doccheck.php                  # 文档：链接 / 结构 / 裁决表
php tools/drift-build.php showcase      # T2：AOT 编译（约 2.8 分钟）
```

聚焦本轮判据：

```bash
php vendor/bin/phpunit -c phpunit.xml --testsuite=feature \
  --filter='ScrollControllerTest|ScrollHandleTest|ScrollBarTrackTest|SemanticsScrollTest'
```

裁决原文与失效条件见 `docs/decisions/README.md` 的 A153–A158 行；能力边界见 `docs/start/overview.md`；兼容承诺与 1.0 门槛见 `ROADMAP.md`。
