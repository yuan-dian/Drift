# 渲染后端路线：按成熟 GUI 框架终态反推

> 本页从成熟 GUI 框架（Flutter/Impeller、Chromium viz/cc、Qt RHI、Android HWUI、WPF MilCore、GTK4 GSK、SwiftUI/CoreAnimation）的最终形态反推 Drift 渲染栈的目标、缺口与顺序。既有裁决不作为前提；与本页冲突的旧口径集中列在「需改判」一节，落地前按流程改判。机制背景见[渲染模型](rendering.md)。

## 终态蓝图

成熟框架的渲染栈在终态收敛为同一条流水线（名字各异，分层相同）：

```text
声明层：Widget / State（不可变描述 + 状态）
  └─ 元素层：Element（稳定身份 · diff · 生命周期）
       └─ 渲染层：RenderObject（约束布局 · 命中 · 语义；自动 relayout boundary）
            └─ 图层树：Layer（repaint boundary；transform / opacity / clip / effect / picture）
                 └─ 场景快照：Scene（属性树 + 损伤区；每帧不可变）
                      └─ 合成器：Compositor（瓦片/层光栅缓存 · 字形图集 · 图像/路径缓存 · 损伤合并）
                           └─ 渲染设备：RenderDevice（GPU 上下文 · 资源表 · 能力协商 · swap chain · 帧节奏 · 设备丢失）
                                └─ 平台表面：Win32 DXGI/D3D · X11 Vulkan/GL · macOS Metal
```

六条终态性质：

1. **保留式 + 增量**：只有脏子树重建/重排/重绘；自动 relayout boundary 让单点变更停在子树。
2. **图层树与合成**：repaint boundary 把绘制切成可缓存的层；transform/opacity 动画与滚动只改图层属性、复用光栅结果。
3. **损伤区**：每帧只重光栅、只贴损伤矩形；无损伤零重绘。
4. **缓存归设备**：字形图集（fontKey + glyphId + 字号 + 亚像素 + 颜色）、图像/路径缓存、层瓦片都按设备持有，有内存预算与淘汰。
5. **GPU 是主执行档位**：CPU 光栅是回退与确定性参考；GPU 上下文、交换链、设备丢失归平台端口。
6. **文本是完整 Unicode 栈**：UAX#9 bidi、UAX#14 断行、UAX#29 字素、UAX#24 script、UAX#15 规范化，加 HarfBuzz 整形（GSUB/GPOS/可变字体/特性）、系统字体枚举与样式匹配（family/weight/slant/width）、彩色 emoji；布局 DPR 无关；编辑与命中按字素与 cluster；方向性贯通文本与布局（start/end、镜像、行方向）。

## 现状对照与需改判的旧口径

| 维度 | 终态 | Drift 现状 | 旧口径 | 判断 |
|---|---|---|---|---|
| 重绘模型 | 图层树 + 损伤区 + 瓦片缓存，局部重绘 | 脏帧整树走查 + 整窗绘制 + 整窗 present；`LayerCache` 仅按盒重放 DisplayList | A6「damage 另计」、路线图「损伤区等性能证据」 | **错**：这是架构地基，不是优化选项；等证据等于把地基当装饰 |
| 图层/合成 | 图层树、离屏层、GPU 合成 | 保留式 `Layer` 树 + `OP_DRAW_LAYER` + 真离屏层（A55）+ 层内容光栅缓存（A56）；缺 GPU 合成器 | 路线图把「图层缓存」列为三期 GPU | **错位**：图层树、离屏层与层瓦片光栅缓存已完成，剩余 GPU 合成器，且缓存与 GPU 无关 |
| 设备 | `RenderDevice` 持有资源/能力/交换链/帧节奏/设备丢失 | 只有 `RenderSurface` / `CanvasSurface`；缓存散在进程侧 | 「`RenderDevice` 等第二后端/GPU」 | **错**：设备是所有后端（含 CPU）的资源与帧契约，图层/损伤缓存必须有宿主 |
| 光栅 | GPU 主路径（Skia Graphite 或同代），CPU 回退 + 参考 | Skia CPU 主路径；`skia_enable_ganesh=false`；PHP 软光栅测试替身 | A216「Skia CPU 就是当前」、路线图「GPU 等帧时间证据」 | **半错**：不接 tgfx 成立；但 GPU 是终态主路径，证据只排期不决定架构；Skia 现代 GPU 后端是 Graphite |
| 参考光栅器 | 与主链同文本真值（同 HarfBuzz 整形、真字体） | golden 参考档 `--backend=skia` 走 Skia CPU + 包内 Noto 真字体 + HarfBuzz 整形（经原生壳跑，基线带环境指纹）；PHP 软光栅退为无桥开发替身（`--backend=soft`） | 「soft-raster 测试替身，自基线」 | **已收口（过渡档）**：参考基线已是 Skia CPU；`pages` 主门仍跑 soft，待 CI 原生构建跑通后切主基线（B 终态） |
| 文本 bidi | UAX#9 必备 + 布局方向性 | UAX#9 单段落解析 + 视觉重排 + 方向化类型与子树语境已落地（A278）；混合方向编辑的方向键仍按段落方向镜像 | A129「不做 RTL」 | **已落地**：官方 BidiCharacterTest / BidiTest 全量判据；方向性贯通文本、布局与输入控件 |
| 文本断行 | UAX#14 完整 + 本地化规则 | UAX#14 默认规则集（Unicode 16.0，生成数据表 + 官方 LineBreakTest 全量判据，A276）；本地化 tailoring 未做 | 「完整 UAX#14 等需求」 | **已落地**：默认规则覆盖泰/高棉/老挝/缅甸的 SA 与全部禁则；日/韩/泰 tailoring 按需 |
| Unicode 数据 | ICU 或等价完整数据（bidi/break/script/normalize） | UAX#29 子集 + 自研表 | 「不引入 ICU」 | **需重估**：体积是选型问题（ICU 子集 / fribidi + libunibreak + 小表），不是能力上限 |
| 字体 | 系统枚举（含 ttc）+ 样式匹配 + 彩色 emoji + 可变字体 + OpenType 特性 | 系统枚举与样式匹配、TTC/可变字体、script 分段/特性（A281）、彩色 emoji（A282）已落地；`FontLocator::faceFiles()` 扫全部 face、`ColorGlyphFace` 给软光栅 COLR 图层，Skia 原生画彩色 | 路线图「字体资产补齐」 | **已落地**：彩色字形按 `glyphId` 交给后端，软光栅只解析 COLR v0 并对 CBDT/sbix 诊断降级 |
| 布局边界 | 自动 relayout boundary | 整树走查（A6 实测 10.6k 盒越线） | A6「不做显式边界」 | **部分对**：不做显式边界对，自动边界（Flutter 式）是终态且与图层树配套 |
| 线程/帧节奏 | UI 产场景，光栅/合成异步，vsync | 单线程同帧 settle→layout→paint→present | 单线程亲和 | **可后置**：先做不可变场景/损伤/异步 present，线程分离受 AOT 约束后置 |
| 平台完整 | 三平台语义树 + IME marked text/preedit | 三端语义桥已接（Win32 UIA；macOS NSAccessibility / X11 AT-SPI 见 A291，真机读屏未验）；IME 框架自绘预编辑串三端桥已接（A289），Windows 输入法用户已验、macOS/X11 未验 | A261 延后（语义树，已由 A291 接桥）；A289 | **终态必补**：语义树属平台层，与渲染栈并行 |

## 修正后的路线

按终态依赖重排，不按旧裁决：

| 期 | 状态 | 落点 | 验收 |
|---|---|---|---|
| P0 文本 LTR 基础 | ✅ | 中立字形、HarfBuzz 整形、按字素回退/断行/命中/编辑、DPR 无关布局 | 字素五环 + `TextDprRasterTest` 已有判据 |
| P1 文本正确性补全 | ✅（已收口：UAX #14 断行 A276、UAX #9 bidi 与方向性 A278、字体身份与样式匹配 / TTC / 可变字体 / script 分段 / OpenType 特性 A281、彩色 emoji A282、UAX #15 规范化 A283） | UAX#14 完整断行（✅）；UAX#9 bidi + 布局方向性（✅）；系统字体枚举（含 ttc）+ 样式匹配 weight/slant/width（✅ `FontLocator::faceFiles` / `FontWidth` / `VariableFontFace`）；可变字体（✅ fvar 轴坐标进 `fontKey` + 桥施加）；script 分段（✅ UAX #24 `ScriptData`）；OpenType 特性（✅ `ShapeRequest::features`）；彩色 emoji（✅ COLR v0 软光栅 + Skia 原生，ZWJ 家庭真机验证）、UAX #15 规范化（✅ 独立 UCD 能力，官方全量判据；不接管渲染管线） | 阿拉伯/希伯来/泰语/emoji ZWJ/斜体/多字重真机判据；斜体不得静默直立 |
| P2 重绘架构 | ✅（已落地：Scene 快照 + 损伤区 + 局部帧重放/贴屏；自动 relayout boundary + 局部布局帧；保留式图层树与离屏层；层内容光栅缓存 + 局部更新帧成本量具；设备资源表 + 字形掩码 / 图像 / 路径缓存） | CPU 档字形掩码缓存；Skia 字形沿用引擎内部 strike cache；GPU 纹理图集随 P4 | 损伤区像素与全量重绘逐字节相同；变换/透明度动画不重光栅；滚动不重绘内容；局部更新帧成本降幅可测（判据见 `DamageRegionTest` / `SceneReplayTest` / `RenderSurfaceLifecycleTest` / `DamageFrameTest` / `RetainedLayerTest` / `LayerRasterCacheTest`；量具 `tools/local-frame-cost.php`） |
| P3 设备与合成 | CPU 档已落地（GPU 档随 P4，按 A287 延后） | `RenderSurface` 契约 + `CanvasSurface`（CPU 档唯一实现：持久后缓冲、能力协商、按损伤清屏与呈现、关窗 `release()`）；GPU 档触发后重拆设备 / 交换链 | 同一 Scene 在 CPU/GPU 档位语义一致；无按具体画布类型分支；三平台贴屏不变 |
| P4 GPU 主路径 | 延后（A287；触发条件：帧时证据或真实 GPU 消费者；四场景实测回执 A318：CPU 档仍成立，4K 每帧整屏重绘为已知边界） | Win32 DXGI + Skia Graphite（或等价 D3D/GL 后端）；X11 Vulkan/GL；macOS Metal；瓦片/图集上 GPU；损伤合成 | GPU 主路径、CPU 回退；固定环境像素可复现；帧时间达标 |
| P5 平台完整 | 语义桥已接、真机读屏待验；其余并行/后置 | 三平台语义树（UIA 完整 / AT-SPI 与 NSAccessibility 桥已接）；IME marked text/preedit/候选窗（macOS `NSTextInputClient`、X11 XIM 真机）；原生菜单/托盘/多屏 DPI | 真机门通过 |

## 下一步

**渲染线第一刀 = P2（图层树 + 损伤区 + 缓存）与 P3 的 CPU 档 `RenderDevice` 同批**：

- 理由：GPU、损伤、动画、滚动性能、present 局部更新全挂在这一层；先上 GPU 而不做图层/损伤，等于换更快的引擎继续每帧重画全窗。
- 第一批已落地：每帧不可变 `Scene`、损伤区登记与合并、持久后缓冲按损伤清屏、平台按损伤贴屏、`CpuRenderDevice` 与 `RenderDevice` 契约（见 CHANGELOG Unreleased）。
- 第二批已落地：自动 relayout boundary 与局部布局帧（边界判定、脏边界表、局部重排与局部损伤，见 A54）。
- 第三批已落地：保留式图层树与离屏层（Layer / OP_DRAW_LAYER / 真离屏合成 / 合成槽住保留层，见 A55）。
- 第四批已落地：层内容光栅缓存与局部更新帧成本量具（层瓦片归设备、字节预算 LRU、平移吸附设备网格、动画/滚动帧只合成位图，见 A56；量具 `tools/local-frame-cost.php`）。
- 第五批已落地：设备资源表与字形掩码 / 图像 / 路径缓存（层瓦片 / 字形 / 图像 / 路径共享 32MiB 预算与 LRU；软光栅字形掩码与路径几何、Skia 图像与路径句柄归设备；见 A57）。P2 CPU 档收口。
- 下一步：P1 文本与 P2/P3 CPU 档均已收口；P4 GPU 主路径按 A287 延后（触发条件：帧时证据或真实 GPU 消费者；四场景实测回执见 A318，A319–A322 修复后复采：长列表含滚动输入 p50 2.63 / p95 11.29ms、模态模糊 A324 局部化后 p50 3.70 / p95 6.48ms（`local` 120，修前 8.43 / 12.74ms）、双窗 p50 6.07 / p95 7.82ms，4K 满屏整帧静机 p50 13.69 / p95 15.47ms（后台负载高时 16.5–16.7 / 19.96–22.62ms，需静机复核）；M4 6.95ms 表面链 22.9%，TableFrame 大跨窗 16.7–26.9ms 仍是 PHP settle + layout 占 63–75% 而非光栅/合成 ⇒ CPU 档边界明确，暂不触发），期间先补平台能力缺口（X11 position 回退 / per-monitor DPI、macOS IME surrounding）与文本收尾（复杂文种真机判据、按需 tailoring）。
- 文本线并行推进 P1：UAX #14 断行（A276）、UAX #9 bidi 与布局方向性（A278）、字体身份 / 样式匹配 / TTC / 可变字体 / script 分段 / 特性（A281）、彩色 emoji（A282）、UAX #15 规范化（A283）已落地；文本 P1 收口。

## 需改判（与既有裁决冲突）

- A129（不做 RTL）→ 已改为「bidi + 方向性为必修」，按 A278 落地。
- A6（damage 另计 / 等实测）→ 改为「damage 与图层树为地基，按 P2 落地；布局自动边界与 Flutter 同构」。
- A216（GPU 等证据 / Skia CPU 即当前）→ 保留「不接 tgfx」，改「GPU 为终态主路径，证据只排期」；排期按 A287 延后（触发条件：帧时证据或真实 GPU 消费者）。
- 「不引入 ICU」→ 改为「能力不设上限，依赖可用 ICU 子集或轻量库」。
- 旧版路线图的「不做 bidi / 不做 UAX#14 / `RenderDevice` 等触发 / GPU 等证据 / 字体补齐轻描淡写」→ 作废。

## 明确不做

- 不把 SkParagraph 设为文本真值源（文本语义归 Drift）。
- 不接 TGFX（除非出现真实性能/平台/授权需求）。
- 不追求跨 GPU 驱动的逐字节像素一致。
- 不删除 CPU 参考路径与确定性 golden。
- 不预造触摸/笔、跨应用拖出等无真实消费者的能力。
- 不在 P2/P3 之前直接做 GPU（顺序问题，不是永不做）。

## 相关

- [渲染模型](rendering.md)
- [文本与主题](../guides/text-and-theme.md)
- [平台与窗口](../guides/platform-ports.md)
- [裁决索引](../decisions/README.md)
