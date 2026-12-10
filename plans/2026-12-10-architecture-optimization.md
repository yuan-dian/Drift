# 2026-12-10 架构优化方案

> 基于只读 review 的结论：**不重写架构**，只收掉两个结构热点、一个死接口，再为 1.0 做 API 面与目录收敛。
> 每个 Phase 独立成提交/PR，行为不变优先；涉及 `src/Core` 或 `src/Layout` 的改动必须单独开验证窗口。

> **执行状态（2026-12-10，已压缩合并进 main `ecccf2b4`）**：本文件是**提案原文**，不是结论。
> Phase 1 按原文落地；**Phase 2 / 3 / 4 在实现前被证据否决**（Phase 2 抽量具零依赖变化且要给
> 黑匣子供快照、Phase 3 的 40 条转发零个零调用者、Phase 4 的 `Element` 全仓 11 个全在 `Widget`）。
> 现行结论看裁决表 **A189 / A190**，不要照本文件重开这三项。
> 另：帧税量具口径修好之后，**A6 的失效条件已改写为「走查 `walkUs` 超半预算」**
> （全脏重排是 resize 的固有成本，任何边界都救不了，不能拿它判），读数与理由看裁决表 A6。

## 0. 结论

主体架构健康：

- `Widget` / `Element` / `RenderObject` 三棵树职责清楚。
- `Application` / `AppShell` / `AppScope` 的声明、每窗运行时、进程服务三分没有串。
- `Platform` 是能力端口集合，不是上帝接口；窗口级能力按句柄参数化。
- 依赖矩阵是 fail-closed 的“有流量白名单”，`Widget → App` 为 0。
- 帧管线、Io 归属、关窗清场已经过 A182–A187 收口。

需要优化的是：

1. `Pipeline` 把帧状态、调度、指标、黑匣子、关窗钩子压在一起。
2. `TextInputClient` 是零实现的死接口，但文档仍在描述它。
3. `Application` / `AppShell` 的公开方法面偏宽。
4. `Modifier` 的扁平字段包已到上限。
5. `ThemeScope` 与 `ThemeScopeElement` 跨命名空间，目录边界不够直观。

## 1. 基线读数

| 对象 | 读数 | 说明 |
|---|---|---|
| `src/` | 551 个 PHP 文件 | `Widget` 182 / `App` 79 / `Platform` 58 / `Layout` 49 |
| `Pipeline` | 914 行 / 76 个 public 方法 / 36 个字段 | 类本身 `@internal`，问题在内聚不在公共 API |
| `AppShell` | 1500 行 / 45 个 public 方法 | 实现 6 个 host 接口 |
| `Application` | 775 行 / 81 个 public 方法 | 其中仅 18 个显式 `@api` |
| `Modifier` | 1166 行 / 75 个 public 方法 / 36 个字段 | 值对象，性能取舍成立，但已到上限 |
| `TextInputClient` | 0 个实现 | 文档 3 处仍写“IME 走 TextInputClient” |
| `@api` 总量 | 614 | `Widget` 206 / `App` 101 / `Layout` 53 |

基线扫描脚本：`.workbuddy-ai/tmp/arch_review_scan.php`（一次性，不进 git）。

## 2. 目标与非目标

### 目标

- **G1**：删掉或兑现死接口，消除文档与实现的分叉。
- **G2**：把 `Pipeline` 的指标/黑匣子职责抽成独立对象，降低单类宽度。
- **G3**：给 `Application` / `AppShell` 的公开面定边界，避免 1.0 前继续膨胀。
- **G4**：为 `Modifier` 的新增字段建立“准入检查”，不重写值对象。
- **G5**：修掉 `ThemeScope` / Element 的跨命名空间分裂，目录只做增量收敛。

### 非目标

- 不重写三棵树、不引入 `InheritedWidget` / `BuildContext::of`。
- 不把 `Modifier` 改成 Compose 式节点链。
- 不拆 `TableState`（A30）、`RasterCanvas`（扫描线算法）、`RenderBox`（渲染树基类）。
- 不做全仓 namespace 大搬迁。
- 不改变任何平台行为；Phase 1/3/4 不应触碰 C++ 桥。

## 3. 工作流总览

| Phase | 内容 | 风险 | 验证 |
|---|---|---|---|
| 0 | 基线固化与裁决入口 | 无 | 只读 |
| 1 | 清理 `TextInputClient` 死接口 | 低 | lint / doccheck / fast |
| 2 | 从 `Pipeline` 抽 `FrameMetrics` | 中 | fast + feature + T2 |
| 3 | `Application` / `AppShell` API 面收窄 | 中 | `lint --api` / `internal-leak` |
| 4 | `Modifier` 准入与 `ThemeScope` 同层 | 低 | lint / doccheck / fast |

依赖关系：Phase 1 可立即做；Phase 2 独立；Phase 3 在 Phase 2 后做更容易看清 `Pipeline` 的读口；Phase 4 可与 Phase 3 并行。

---

## 4. Phase 0：基线固化

### 动作

1. 记录本方案第 1 节的读数，后续每个 Phase 完成后重跑同一脚本。
2. 确认 `php bin/drift verify --fast` 当前绿。
3. 确认 `php tools/doccheck.php` 当前绿。
4. 不新增永久 lint，不建第二张能力矩阵（A180）。

### 验收

- 基线读数可复现。
- 不产生源码改动。

---

## 5. Phase 1：清理 `TextInputClient` 死接口

### 5.1 先裁决

在 `docs/decisions/README.md` 新增一条（预计 A188，编号以落表时为准）：

> **IME 预编辑串不做；删除 `TextInputClient`，只保留候选窗定位路径。**
> 失效条件：出现中文组合输入的真实交付需求，且确认要自己实现 `NSTextInputClient` / `WM_IME_COMPOSITION` 全套。

裁决要写清：`TextInputClient` 是旧设计留下的协议，零实现、零调用；实际可用能力是 `TextEditingBridge::imeCaretRect()` → `Application::imeCaretRect()` → `Platform::imeCaret()`。

### 5.2 代码改动

- 删除 `src/Text/TextInputClient.php`。
- 更新 `src/Platform/Clipboard.php` 中引用 `TextInputClient` 的注释。
- 不改 `TextEditingBridge` / `Platform::imeCaret`：它们已经是实际路径。

### 5.3 文档改动

- `docs/concepts/rendering.md`：把“IME 走 `TextInputClient`”改成“候选窗定位走 `imeCaret`；组合输入未接”。
- `docs/start/overview.md`：同上，不把未实现能力写成已实现。
- `docs/guides/text-and-theme.md`：重写“IME 接入点”一节，写实际调用链、坐标口径与缺口。
- `docs/guides/platform-ports.md`：macOS 行已经写“完整 IME 未接”，只核对话术，不重复造表。
- `CHANGELOG.md`：在 Unreleased 的 Breaking 小节记录 `TextInputClient` 移除与迁移说明（没有实现者，迁移就是“不再需要实现这个接口”）。

### 5.4 判据

- `git grep TextInputClient -- src docs` 只剩历史文档或零命中。
- `php tools/lint.php --api` 不再列出 `TextInputClient`。
- `php tools/doccheck.php` 绿。
- `php bin/drift verify --fast` 17/17。
- 不跑 T2：没有 AOT 代码路径变化。

### 5.5 回滚

删除单文件 + 文档改动，`git revert` 即可；无运行时状态迁移。

---

## 6. Phase 2：从 `Pipeline` 抽 `FrameMetrics`

### 6.1 目标边界

`Pipeline` 保留“帧状态机”：

- 结构/内容版本；
- dirty / pendingBuild / pendingLayout / pendingPaint / pendingComposite；
- 帧调度（schedule / begin / end / wants / deadlines）；
- 布局/绘制 epoch；
- 语义 id；
- 挂载队列、动画扫描、约束观察者、焦点宿主；
- 关窗钩子。

`FrameMetrics` 接走“纯观测”：

- `layoutCount` / `paintCount` / `replayCount` / `pairChecks`；
- `settleRun` / `settleSkip` / `paintRun` / `paintSkip`；
- `constraintRounds` / `constraintDrift`；
- 对应的 `bump*` / `note*` / `*Count()`。

**不要**在第一刀里抽关窗钩子、挂载队列、动画扫描；它们和帧生命周期耦合，先不动。

### 6.2 落地步骤

1. 新建 `src/Core/FrameMetrics.php`（`@internal`，纯计数器，不依赖 `App` / `Rendering`）。
2. `Pipeline` 构造时持有 `private readonly FrameMetrics $metrics`，新增 `metrics(): FrameMetrics`。
3. 迁移调用点：
   - `src/App/Frame.php`：`bumpSettleRun` / `bumpSettleSkip` / `bumpPaintRun` / `bumpPaintSkip` / `noteConstraintRounds` / `noteConstraintDrift`。
   - `src/App/AppShell.php`：`settleSkipCount` / `paintSkipCount` 的读口。
   - `src/Widget/Element.php`：`bumpPairCheck`。
   - `src/Layout/RenderBox.php`：`bumpReplay`。
   - `tests/Feature/App/FrameTest.php`、`PipelineIsolationTest.php`、`tests/Feature/Rendering/LayerCacheTest.php`、`tests/Feature/Table/*`、`tools/Bench/FrameTaxMeasure.php`、`tools/smoke.php` 的读法统一改成 `pipeline->metrics()->...`。
4. `Pipeline` 上的旧方法先删干净，不保留转发壳；这是 `@internal` 面，不需要兼容层。
5. 保留 `Pipeline::blackBox()` 与 `setPaintObserver()` 原位：它们需要帧 begin/end，和 metrics 不是同一生命周期。

### 6.3 判据

- `FrameTest` / `PipelineIsolationTest` / `LayerCacheTest` / `Table` 相关 feature 全绿。
- `php bin/drift verify --fast` 17/17。
- 变异自证：去掉一个 `bumpSettleRun()`，`FrameTest` 必须红；去掉 `bumpReplay()`，`LayerCacheTest` 必须红。
- T2：`php tools/drift-build.php hello` + 真机 probe 5/5；`Pipeline` 在 `src/Core`，不能只靠 fast。
- 目标读数：`Pipeline` 行数下降约 150–220，public 方法减少约 30；`FrameMetrics` 约 150–220 行。

### 6.4 风险与回滚

- **风险**：`Pipeline` 是热路径，新增对象可能影响 AOT 类型推断。
- **缓解**：`FrameMetrics` 只用 `int` / `string`，不引入联合类型、闭包、枚举返回；先在一个应用上 T2，不并行改其他结构。
- **回滚**：`FrameMetrics` 是独立类，删除新类 + 恢复 `Pipeline` 字段即可；无数据迁移。

---

## 7. Phase 3：`Application` / `AppShell` API 面收窄

### 7.1 先审计，不先拆类

- 跑 `php tools/lint.php --api`，把 `Application` 的 81 个 public 方法与 18 个显式 `@api` 对齐。
- 逐项标记：
  - **应用契约**：`buildRoot` / `title` / `commands` / `commandGates` / 生命周期钩子 / `theme` / `environment` / 异步提交。
  - **组合根/调试内部**：`pipeline` / `input` / `io` / `rootBox` / `overlayManager` / `debug` / 直接 `handleSystemEvent`。
- 内部方法加 `@internal`，不改变调用方式；先让“承诺面”与“可调面”分开。

### 7.2 再定能力分组

优先用已有对象收口，不新造大接口：

- `overlays()` 已有只读视图；`showMenu` / `closeMenu` / `showModal` / `closeModal` 逐步归到 overlay 能力。
- `semanticsTree()` / `invokeSemanticsNode()` 等归到语义能力。
- `debug` 相关归到 `DebugRuntime`，`Application` 只留调试入口。
- `AppShell` 的 host 接口已经窄（`InputHost` 4 / `OverlayHost` 7 / `SemanticsHost` 6 / `PumpHostHost` 3），保留；不要再把新能力塞进 `ApplicationHost`。

### 7.3 验收

- `lint --api` 差异逐条审过；没有新增未标注的公开面。
- `internal-leak` 无新报。
- `docs/concepts/model.md` 的公共面表同步，不手抄数量。
- `verify --fast` 绿；无 T2（纯标注/转发不改行为）。

### 7.4 明确不做

- 不把 `Application` 拆成多个对象后让应用改构造方式。
- 不为了“接口好看”给每个方法造一个单方法接口。
- 不在这一阶段改 `AppShell` 的帧编排。

---

## 8. Phase 4：`Modifier` 准入与 `ThemeScope` 同层

### 8.1 `Modifier`：不重写，只加准入

保留扁平字段包（性能/AOT 取舍成立），但新增字段必须过一张检查表：

- 字段必须归入 `DIFF_GEOMETRY` / `DIFF_VISUAL` / `DIFF_COMPOSE` 之一；
- 必须进 `isDefault()`；
- 必须决定 `lerp()` 是插值还是取目标；
- 必须有 `with*()` 与反射测试覆盖。

现有 `testEveryFieldParticipatesInDiff` / `testDiffClassifiesEveryWithMethod` 已经是护栏；本 Phase 只补文档与命名，不拆类。

### 8.2 `ThemeScope` 与 Element 同层

- 现状：`src/Theme/ThemeScope.php` + `src/Widget/ThemeScopeElement.php`。
- 方案 A（推荐）：把 `ThemeScopeElement` 移到 `src/Theme/ThemeScopeElement.php`，命名空间改 `Drift\Theme`；`Theme → Widget` 已在允许集内，不新增例外。
- 方案 B：把 `ThemeScope` 移到 `Widget`；会新增 `Widget → Theme` 文件例外，不优先。
- 同步 `ThemeScope::createElement()` 的 import 与文档类名引用。

### 8.3 目录约定

- 不做全仓搬迁；新增文件按域进子目录（如 `App/Io`、`Widget/Table`、`Widget/Menu` 已有先例）。
- 新增公共类型优先放“它服务的那一层”，不按“看起来像”放。

### 8.4 验收

- `php tools/lint.php`（含 `dependency-direction`）绿。
- `php tools/doccheck.php` 绿。
- `php bin/drift verify --fast` 17/17。
- 命名空间移动涉及 autoload，补一次 `drift-build hello`；若只改注释/文档则免 T2。

---

## 9. 明确不做

- 不拆 `TableState`：A30 的失效条件未触发（没有第三个表格消费者）。
- 不拆 `RasterCanvas`：扫描线算法内聚，等算法级 bug 或第二消费者。
- 不把 `RenderBox` 切成多个接口：基类宽是渲染树代价，先做 `@api` 审计。
- 不引入 `InheritedWidget` / `BuildContext::of`：与 A1/A2 的静态可判定性冲突。
- 不把 `Modifier` 节点化：会改变渲染节点数量与 golden。
- 不为了“减少文件数”合并 `Text` / `Rendering` / `Layout`。

## 10. 提交与验证策略

| 改动 | 最低验证 |
|---|---|
| Phase 1 文档/死接口 | `doccheck` + `lint --api` + `verify --fast` |
| Phase 2 `Pipeline` | `verify --fast` + feature + T2 hello/probe |
| Phase 3 API 标注 | `lint --api` + `internal-leak` + `doccheck` + `fast` |
| Phase 4 命名空间 | `lint` + `doccheck` + `fast` + `drift-build hello` |

提交纪律：

- 一个 Phase 一个提交/PR；不把 Phase 2 与平台/渲染改动混在一起。
- 提交信息不挂裁决号；裁决号只进 `docs/decisions/README.md`。
- 不 `git add -A`；按文件归属分组。

## 11. 最终验收清单

- [ ] `TextInputClient` 已删或已实现，文档与代码一致。
- [ ] `FrameMetrics` 独立，`Pipeline` 行数/public 方法数下降，T2 绿。
- [ ] `Application` 的 `@api` 面经审计，内部方法有 `@internal`。
- [ ] `Modifier` 新增字段检查表已写入维护文档。
- [ ] `ThemeScope` 与 Element 同层。
- [ ] `verify --fast` 17/17；`doccheck` 绿；`lint --api` 无未审新增。
- [ ] 没有重开 `TableState` / `RasterCanvas` / `RenderBox` 的拆分。
