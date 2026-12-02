# src/Layout 架构 review（2026-12-02）

> 范围：`src/Layout/` 46 文件 / 9046 行，重点 `RenderBox`、`RenderFlex`、`RenderStack`、`RenderWrap`、
> `RenderScrollView`、`RenderTable`，以及 `RenderObject` / `Modifier` / `BoxConstraints` 的契约。
> 方法：先读码与消费者，再对照 Flutter（一手 API 文档）、CSS Flexbox（MDN）、Compose 的设计，
> 从第一性原则问"这条抽象在解决什么"，最后按架构 / 扩展 / 实现 / DX 四维评估。
> 本轮**只读不改码**。既有裁决（`DESIGN-INCREMENTAL-LAYOUT-VERDICT-2026-11-04` 否决增量布局）
> 已复核，本文不重提已被判死的方向。

## 0. 结论先行

| # | 发现 | 性质 | 建议 |
|---|---|---|---|
| 1 | `RenderBox` 1255 行同时承担布局 / 绘制 / 命中 / 交互瞬态 / 动画 / 合成 / 层缓存 / 光标 / 浮层基址 | 抽象过载（但多数是历史演进的合理沉淀） | **不整体拆**；只把"父容器意图"移出基类（见 2） |
| 2 | flex/stack 意图字段（grow/shrink/basis/alignSelf + 4 条 inset）挂在 `RenderBox` 上，而 Flutter 用 ParentData | 抽象错位：**任何盒都背着所有父容器的私有参数** | 可破坏兼容地引入 `ParentData`；但先量成本（见 §2），证据不足则维持 |
| 3 | `RenderFlex` 两套分配公式（老 `hasFlex` 路径 + `allocateAdvanced`），靠 `$advanced` 条件分流 | **语义漂移**（不只是重复）：有 `shrink` 兄弟时，纯 grow 子的起点从 0 变成自然尺寸（见 §9 修正） | P1：统一到「起点 0」口径；**先补一条混合场景判据**（见 §9） |
| 4 | `RenderFlex` 的 flex 子"第一遍跳过不量"，Flutter/CSS 都是"先量再分" | 纯 grow 场景与 Flutter 一致（Flutter 也是非 flex 子先量无界）；差异只在混合场景的起点 | 随 3 一起收敛（见 §9） |
| 5 | `Overflow::Scroll` 不是死枚举：`RenderScrollView::overflow()` 返回它，是真实能力声明 | 容器不支持 ≠ 枚举无用 | **保留**（原判断已修正，见 §9） |
| 6 | `LayoutBuilder` 需 `Frame` 多轮约束回灌，稳态 1 遍、漂移那帧 2 遍 | 不是过度设计，是"约束在 layout 之后才知道"的必要代价 | 保留；文档已写清"最后手段" |
| 7 | `Modifier` 有 60+ 方法、承载几何/视觉/合成/交互四类声明，`setMods()` 一次投影到盒 | 边界偏宽但内聚（都是"Widget 给盒的声明"） | 保留；禁止再加新类别而不扩 `diff()` 维度 |
| 8 | `RenderObject` 持 hover/press/动画/光标，与布局同层 | 职责混层，但有真实消费者与性能理由 | 保留；若拆须先分离 `RenderObject` 的"树节点"与"可交互"两顶帽子 |

一句话：**结构总体健康；真正的债是 `RenderFlex` 两条路径在混合子项下的语义漂移（不是简单重复），以及 `RenderBox` 的父意图字段。其余"看起来乱"的地方多半是为 AOT 与可检查性付的必要代价。**

## 1. 第一性原则：这套布局在解决什么

约束布局的第一性问题只有三个：**（a）父给子多大空间、（b）子回报多大、（c）父把子放哪**。
Drift 的回答是 `layout(BoxConstraints): Size` 单遍 + `setOffset()`，父管挂接、子不自定位，
`final layout()` 做 C6 上界检查，`performLayout()` 是纯函数。这部分**与 Flutter RenderBox 协议同构**，
且 `LayoutSelfCheck` 主动验证纯函数性、"全树重排"是 11-04 的显式裁决而非疏漏 —— 底层抽象站得住。

三个衍生约束也合理：

- **无界用 `INF`**、不用 0 哨兵：0 是合法上界，混用会把"多长"变成"不占地方"。与 Flutter `double.infinity` 同款。
- **上界超了才算违规、下界提升不算**：`tight()` 是父的职权。与 CSS/Flutter 一致。
- **绝对原点只有一个出处**：`absoluteOrigin()` 沿盒父链累加，命中 / IME / 菜单锚点 / 语义几何共用，避免逐消费者各算一遍漂移。

问题不在协议，在**协议的承载物**：`RenderBox` 一个基类同时是布局节点、绘制节点、交互节点、动画节点、
合成节点、层缓存节点、浮层锚点。9046 行代码里 `RenderBox` 独占 1255 行，是第二名的 2.3 倍。

## 2. 抽象错位：父容器的意图挂在子盒身上

### 现状

`RenderBox` 持有 9 个只为父容器服务的字段：`grow/shrink/basis/alignSelf`（Flex 读）与
`insetLeft/Top/Right/Bottom`（Stack 读），用 `NAN` 表"未设"，由 `Element::syncBox()` 唯一写入。
消费者只有 `RenderFlex`、`RenderStack`、`RenderMenuItem`（一处直接 `setFlexIntent`）。

### 对照成熟框架

Flutter 明确把这类数据分离：`RenderFlex` 给子节点设 `FlexParentData`（含 flex/fit），
`RenderStack` 设 `StackParentData`（含 left/top/right/bottom），`RenderObject.setupParentData()`
在挂接时初始化。父数据属于**关系**，不属于**节点自身**；一个 `RenderBox` 可以被不同父容器挂接，
父数据随关系换，盒自身字段不变。Compose 更彻底：`Row`/`Column` 的 `RowScope` 通过 `Modifier.weight()`
在 measure 阶段读，不写进节点的常驻字段。

### 第一性原则判断

"什么数据该放谁身上"的判据是：**换一个父，这个数据还有意义吗？**
`grow=2` 脱离 `Flex` 父毫无意义；`insetLeft=10` 脱离 `Stack` 父毫无意义。
它们是**父子关系的属性**，现挂在子节点上，属于抽象错位。后果三条：

1. **每个盒都付 9 个槽**：AOT 下是 C++ 对象常驻字段，而绝大多数盒既不在 Flex 也不在 Stack 里。
   （注意：本仓已实测 AOT 减速主因是"每节点 2–4 次小对象分配"——见 11-04 归因——
   所以用 ParentData 对象换掉标量字段**未必更快**，这是下面"不急着改"的理由。）
2. **语义靠哨兵表达**：`NAN` 表示未设，两套字段各用一套哨兵；`alignSelf` 用 int 而 `FlexAlign` 是 enum，
   因为要表达"继承"case。这些是为"字段常驻"付出的表达税。
3. **写入点唯一但分散**：`setMods()` 里写 4 个、`setFlexIntent()` 一次性写 4 个、`setStackIntent()` 一次性写 4 个，
   `Element::syncBox()` 是唯一调用者。一旦新增父容器意图，就要改基类字段 + 投影 + 写入点三处。

### 建议（可破坏兼容，但先量再动）

- **方案 A（推荐候选）**：仿 Flutter 加 `ParentData`，`RenderFlex`/`RenderStack` 在挂接子时写。
  好处是抽象正交、子盒不背父字段；坏处是 AOT 下多一次对象分配 + 挂接期要处理换父时父数据残留。
- **方案 B（低风险）**：保留字段，但收敛成一个 `LayoutIntent` 值对象挂在 `RenderBox` 上，
  去掉 9 个散字段，投影一次写完整。语义更清楚，但**没有解决抽象错位**，只是打包。
- **裁决（2026-12-02，A124）：维持现状，不做 A/B。** 依据现有 AOT 量具：M0 实测 getter
  净成本 **+24 ns/read**（ParentData 每次读多一层）；M3 实测 27 页里 **layout 只占帧
  0.3%–1.1%**（每节点 12 ns）；11-04 归因显示每节点小对象分配是 AOT 最贵原语。
  ⇒ 用一个最贵的原语换 <1% 的收益上限，期望值为负。`Expanded::flex` 也保持 `int`：
  `0.0 === 0` 为假，放宽会静默改掉全仓 `=== 0` 的 grow/shrink 判定，且无小数比例消费者。
  失效条件见 A124（真实出现「同一盒被不同父要求不同布局数据」或 layout 占帧 >10% 时重议）。

## 3. 真正的债：`RenderFlex` 两套分配公式

### 现状

`performLayout()` 先扫三标志（`hasFlex` / `needsNatural` / `hasBasis`），
`$advanced = $needsNatural || $hasBasis` 决定走哪条：

- **老路径**：`hasFlex && mainBounded`，弹性子第一遍**跳过不量**（`$mains=0` 占位），
  第二遍按 `grow` 分 `maxMain - fixedMain - gap`，再紧约束量一次。
- **新路径** `allocateAdvanced()`：起点 = `basis` 或第一遍自然尺寸 → 有剩余按 `grow` 加权加 →
  溢出按 `shrink × size` 加权压缩，带 3 轮冻结迭代 → 最后紧约束量一次。

注释明说"与老路径唯一差别是 grow 在起点之上加增量（纯 grow 子起点 0 ⇒ 等价）"。
也就是说：**在纯 grow 场景两条路径等价，新路径是老路径的超集。** 这是同一语义的历史叠加，
不是两种用户可感知的模式。

### 对照成熟框架

- **Flutter `RenderFlex`** 一条 6 步算法：非 flex 子拿**无界主轴**先量 → 按 flex factor 分剩余 →
  flex 子拿分配到的 `max` 约束量 → `FlexFit.tight/loose` 决定是否填满 → 按对齐定位。
  没有"老/新"分流。
- **CSS Flexbox**：`flex-basis` 定起点 → 正剩余按 `flex-grow` 分、负剩余按 `flex-shrink × flex-base-size`
  加权扣 → `min-content` 兜底。Drift 的 `allocateAdvanced` 明显借了 CSS 的 shrink 加权
  （`shrink × size`）而非 Flutter 的简单 factor 分配 —— 这是有意混合，值得写进文档但不必改。

### 差异点：flex 子第一遍"跳过不量"

Drift 在有界主轴且无 shrink 时跳过弹性子的第一遍测量；Flutter 是先量非 flex 子（无界主轴），
弹性子在第二步之后才量。两者都能得出正确份额，但 Drift 的 `$needsNatural` 判断链
（"有子要压缩却不知本来多宽 ⇒ 第一遍不跳"）是为双路径打的补丁：
如果只有一条 CSS 口径的公式，`basis`/自然尺寸在第一步统一算清，`needsNatural` 这个标志可以消失。

### 建议（P0，改动可控）

1. **合并为一条**：所有带 flex 意图的子都走 `allocateAdvanced` 的口径
   （起点 → grow 加 → shrink 加权扣 → 紧约束量一次）。删掉老路径的 `hasFlex` 分支、
   `$needsNatural` 标志与"弹性子第一遍跳过"特判。
2. **补 `min-content` 下限**（可选，破坏性更大）：CSS 有 `min-content` 兜底，Drift 现在把子压到 0
   （注释明说"被压到 0 的子不可见但不报错，今天无保底"）。若有真实消费者要求"小项不消失"，
   给 `Modifier` 加 `minWidth` 并在压缩下限用它；否则维持 0 下限（简单且可预测）。
3. **收益**：`RenderFlex` 543 → 约 400 行；判断链从 3 标志降为 1；`RenderFlex` 与 CSS 心智对齐，
   开发者不用理解"什么时候走哪条"。已有判据（flex 分配 / basis / shrink 冻结）应能直接覆盖。

### 兼容性

`Expanded::flex(int)` 要求份额 ≥ 1、`grow` 是 `int`；CSS/Flutter 都用浮点比例。
允许 `flex(0.5)` 是**改善 DX 的低风险破坏**（`int` → `float`，AOT 下 float 运算无障碍），
但会让"份额"的最小语义从"至少 1 份"变成"任意正比例"，配合上面的合并更顺。建议单列一笔，不与合并混做。

## 4. 其它判断（为什么不建议动）

### 4.1 `Overflow::Scroll` 死枚举 —— 保留

`RenderFlex` / `RenderDock` 收到 `Scroll` 会报错并指路 `ScrollView`，容器自己滚已被裁决否决。
一个只用于报错的 case 看着不整洁，但**错误消息指路**对 DX 有实际价值（否则开发者以为"等以后实现"）。
删掉它是"为了整洁牺牲指引"，不划算。

### 4.2 `LayoutBuilder` 多轮回灌 —— 不是过度设计

`Frame::run()` 的 ① settle → ② layout → ②c 约束回灌循环，稳态 1 轮、约束真变那帧 2 轮，
有 `seenDrifts` 震荡检测与相等门控。这解决的是真问题：**build 期拿不到 layout 期的约束**
（Flutter 的 build 与 layout 交织，所以 `LayoutBuilder` 直接能读；Drift 两棵树分离，必须回灌）。
代码注释已把它标注为"最后手段"，并指向 SwiftUI `GeometryReader` 的同款坑。
保留；只需在文档里提醒开发者"先问这是不是布局层该干的"。

### 4.3 `RenderObject` 职责混层 —— 有证据，不动

`RenderObject` 持 hover / press / 动画进度 / 光标，与布局同层。第一眼该拆，
但消费者与性能理由都在：I-2 实测悬停态住盒字段使 `contentVersion` 不变、映射缓存必中
（2000 元素 41ms → 0.36ms）；`AppShell` / `FocusManager` / `InputRouter` 都按"盒"读这些态。
拆开要重做整条交互链，收益只是"看起来更纯"。**不动**；可考虑在文档把 `RenderObject` 明确定位为
"渲染树节点 + 交互/动画宿主"，而不是"布局基类"。

### 4.4 `Modifier` 60+ 方法 —— 边界宽但内聚

几何 / 视觉 / 合成 / 交互四类声明都写进 `Modifier`，`diff()` 用 `DIFF_GEOMETRY / VISUAL / COMPOSE`
三维区分失效路径。批评点：它是个又一个"上帝对象"。但它回答的是同一个问题
（"Widget 想让盒变成什么样"），而且 `setMods()` 的声明没变就不动字段——用统一入口换掉了散落 setter。
**保留**；纪律是：新增声明必须同步扩 `diff()` 维度，否则会静默失效（已有判据守）。

## 5. 成熟框架对照：借什么 / 排什么坑

| 框架 | 做法 | Drift 可借 | 要排的坑 |
|---|---|---|---|
| Flutter `RenderBox` | `layout(constraints) → size`，parent data 分离，命中测试逆序 | 协议本身已同构；ParentData 分离作方案 A 候选 | 别为"像 Flutter"而引入对象分配（AOT 归因显示分配更贵） |
| Flutter `RenderFlex` | 6 步单算法，flex 子按 allocated max 量，`FlexFit.tight/loose` | 单算法的清晰；`fit` 的"是否填满"可考虑补进 `Expanded` | 它的两遍量不适合 Drift 的 AOT 成本口径（多一次子树遍历） |
| CSS Flexbox | `flex-basis` 起点，`grow` / `shrink × base` 两侧分配，`min-content` 兜底 | `allocateAdvanced` 已借 shrink 加权；缺 `min-content` 是有意识的选择 | CSS 的"自动换行 / 隐式最小尺寸"依赖文档流，Drift 无此前提，别照抄 |
| CSS Grid / Compose `LazyGrid` | 二维轨道 + 跨格 | Drift 的 `Table` 走独立 `TableGeometry`/`ExtentIndex`，职责清晰 | 别把 Grid 塞进 `RenderFlex`；两个模型混在一个盒里必然长出双路径（正是 §3 的病） |
| Compose `MeasurePolicy` | measure 与 place 一步内完成，约束对象带 `min/max` | Drift 的 `final layout()` 同款 | Compose 的 `IntrinsicSize` 是多遍测量，Drift 已判死增量布局，不引入 |

## 6. 推荐动作（按优先级）

| 优先级 | 动作 | 破坏性 | 前置 |
|---|---|---|---|
| P0 | 合并 `RenderFlex` 双路径到单一 CSS 口径，删 `$needsNatural` 与"弹性子跳过第一遍" | 中（内部行为等价，需判据确认） | 跑全量 flex 判据 + 27 页 AOT 等价 |
| P1 | `Expanded::flex(int → float)`，允许正小数份额 | 小（API 放宽） | 与 P0 分开提交 |
| P2 | ~~量 9 标量字段 vs ParentData~~ **已裁决（A124）：维持** —— M0 +24ns/read、M3 layout 占帧 0.3–1.1%、分配是最贵原语 | 无（已量） | 现有 bench 数据即可 |
| 不做 | 增量布局 / `Overflow::Scroll` 自滚 / 拆 `RenderObject` / 拆 `Modifier` | — | 已有裁决或缺证据 |

## 7. 验证计划（若实施 P0）

1. `php -l` → `lint` → `bin/drift verify --fast` → `doccheck`（本轮只读未触发）。
2. flex 相关判据全跑：`tests/Unit/Rendering`、`tests/Feature/Widget` 中 flex/basis/shrink 用例
   （本目录相关测试约 234 个文件提到布局词汇，改动面广）。
3. 变异三组证明判据有牙：把新公式改回老公式（应红）、把 shrink 权重去掉（应红）、
   把压缩下限从 0 改成 min-content（若未实现则验证不改变现有判据）。
4. AOT 等价：`php tools/aot-equivalence.php` 比对 27 页几何逐值相同（11-04 已建立同口径）。
5. 真机：至少 `showcase` 窗口探针 5/5 —— 它是唯一覆盖 35 页宽场景的应用。

## 8. 边界（诚实版）

- 本文是**静态 review + 一手 API 文档对照**，没有跑改码后的量具；§2 的性能判断引用的是 11-04 的
  AOT 归因结论，不构成本轮新测。方案 A/B 的取舍必须先量。
- 9046 行里有大量"为什么"注释，本文的判断部分依赖这些注释的真实性；注释与实现若已漂移，
  以判据与真机为准。
- "成熟框架怎么做"只作为**候选形状**，不是结论。Drift 的约束（AOT、27 页余量 4.8×、无 GPU 依赖、
  可检查性优先）与 Flutter/CSS 不同，照抄它们的解会重演 11-04 已记过的"调研结论会腐烂"。

## 9. 复核修正（同一日，二读）

对上一版做反向验证后，有三处结论必须修正。三处都不是措辞问题，而是会改变改动优先级的事实判断。

### 修正 1：两条路径不是「等价重复」，而是「混合子项下语义漂移」（原 §3）

上一版写「注释自承纯 grow 起点 0 ⇒ 等价」，把注释当成了免责。重读代码后：**等价只在"全是纯 grow / 全是 basis"时成立，混合时不等价。**

- 老路径：弹性子第一遍**不量**（`$mains[$index]=0` 占位），第二遍拿 `space*flex/totalFlex` 的紧约束。
- 新路径：起点是 `is_nan(basis) ? $mains[$index] : basis`。当这一行里有任何一个 `shrink>0` 的子，
  `$needsNatural=true` ⇒ 第一遍**所有弹性子都改为拿 INF 主轴量自然尺寸**（注释写明是为了让 shrink 能用上）。
  于是纯 grow 子的 `$mains` 不再是 0，而是它的自然尺寸；新路径起点 = 自然尺寸 + grow 增量。

**后果**：同一个 `Expanded`，在一行里只要多一个 `shrink()` 兄弟，就会从「拿全部剩余」变成
「自然尺寸 + 剩余份额」，尺寸变大、且不报错。这是真实的行为不一致，被 `testFlexSharesRemainingSpace`
（纯 grow）与 `testWeightedShrinkCompression`（纯 shrink）两组判据各自覆盖，**没有任何一条判据同时放
grow + shrink**，所以这个漂移今天测不出来。

修正后的建议（P1，而非上一版的 P0「直接合并」）：

1. **先补判据**：一行 `[Expanded(内容宽 40), SizedBox(宽 10)->shrink(1)]`，钉住 `Expanded` 的尺寸
   与"无 shrink 兄弟"时一致。这条判据现在会红 —— 先红后改，才证明修的是真缺陷。
2. **统一到「起点 0」还是「起点自然尺寸」**：CSS 的 `flex: 1 1 0`（起点 0）与 `flex: 1 1 auto`
   （起点自然）是两种合法语义，必须显式选。`Expanded` 的名字与 Flutter 语义都是"吃剩余" ⇒ 起点 0；
   `basis` 显式声明才用自然/指定起点。定了这一条，两条路径才能真的合成一条。
3. **别把合并当纯重构**：动手前必须知道它会改哪些像素。这不是"删重复代码"，是"修行为 + 删重复"。

### 修正 2：`Overflow::Scroll` 不是死枚举（原 §4.1）

上一版说它是"只用于报错的死 case"，错。`RenderScrollView::overflow()` 返回 `Overflow::Scroll`，
是 `ScrollBarHost` / 滚动能力的**真实声明**；`RenderFlex` / `RenderDock` 拒绝它，是"容器不支持"，
不是"枚举没用"。结论仍然是保留，但理由从"错误消息有 DX 价值"升级为"它有真实实现，删了会伤 ScrollView"。
上一版这条判断属于"看到拒绝分支就以为无人用"，正是本仓 `lint` 反复防的那类误读。

### 修正 3：`shrink` / `basis` / `alignSelf` 生产零消费者（原 §3 未提）

- `grow()`：生产有用（`Expanded`、`Spacer`）。
- `positioned()`：生产有用（`watermark/ImageThumb`）。
- `shrink()` / `basis()` / `alignSelf()`：**`src` / `examples` / `dev` 里零生产调用**，
  只有 `tests/Unit/Layout/FlexTest.php` 与 `tools/Smoke` 的夹具在用。

这不改变"保留能力"的结论（预留在框架里是对的，删公开 API 是更大的破坏），但它改变**优先级**：
上一版把"合并 flex 双路径"列为 P0，可它服务的主要是零生产消费者的分支。
⇒ 修正为 **P1**，且第一条动作是**补判据**而不是改实现。P0 让位给"确认这个漂移是否影响现有页面"
（`showcase` / `users` / `watermark` 里 `Row` + `Expanded` 有没有与 `shrink` 同层）。

### 修正 4（小）：字段数是 8，不是 9

grow / shrink / basis / alignSelf + insetLeft/Top/Right/Bottom = **8 个**父意图字段。
上一版写「9 个槽」是数错（把 `hasBase` 一类算进去了，那是浮层锚点、不是父容器意图）。

### 修正后的优先级

| 优先级 | 动作 | 变化 |
|---|---|---|
| P0 | 查现有页面有没有 `grow` 与 `shrink` 同层（决定漂移是否已发生） | 新增（上一版没有这一步） |
| P1 | 补「grow + shrink 混合」判据（先红）→ 统一到起点 0 → 删一条路径 | 从 P0 降级，且顺序改为"判据先行" |
| P1 | 放宽 `Expanded::flex` 为浮点 | 不变 |
| P2 | ~~量 8 字段 vs ParentData~~ **已裁决（A124）：维持** | 已完成 |
| 不做 | 增量布局 / 拆 `RenderObject` / 拆 `Modifier` / 删 `Overflow::Scroll` | 不变 |

### 复核的诚实边界

- 三处修正都来自重读实现与 `FlexTest`，没有新增运行时实证。§修正 1 的漂移是**读码推断**，
  没有跑一个真实夹具量尺寸差；它应当在 P1 第一步用判据验证（先红即证实，绿则说明推断有误）。
- 上一版"234 个测试文件提到布局词汇"是 `grep -l` 的行数，不等于有效判据数；本文不再用它当覆盖证据。
- 结论方向（底层协议健康、债在 Flex 双路径与父意图字段）未变；变的是**性质、优先级与第一步动作**。
