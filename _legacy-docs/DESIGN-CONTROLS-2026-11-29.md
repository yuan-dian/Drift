# UI 层方案：控件层落地记录

> 2026-11-29 · 方案 + 落地 · 裁决 A97
>
> 本版依据真实影响面收缩了范围：从"三件"缩到"一件"，且那件已按实测形态落地。
> 落地过程又推翻了原方案的两处写法（§2.2 / §2.5），一并记在下面。

## 0. 结论

**一件代码 + 两条规则**。其余不动。

### 那一件已落地

| # | 事 | 状态 |
|---|---|---|
| 1 | **主题收口** | **已完成**：`TableTheme`（`ThemeExtension`）+ 3 个新 token，`src/Widget` 零硬编码颜色 |
| 2 | ~~Table 拆分~~ | **已完成**（早于本方案）：`TableSelection` / `TableSort` / `TableColumnWidth` / `TableRange` 等 **15 个文件**已独立 |
| 3 | ~~热路径去闭包~~ | **不成立**：实测闭包只慢 3ns/次；`LayoutBuilder` 零调用、`itemBuilder` 不存在 |

两个发现（2026-11-29 实测）：

- **Table 早就拆过了**：`TableSelection`（12+ 方法）、`TableSort`（8+ 方法）、`TableColumnWidth`、`TableRange`、`TableSelectionMode`、`TableSortDirection`、`TableGeometry`、`TableContract` 均已是独立类。`TableState` 剩的 2737 行是**交互状态机**（滚动 / 焦点 / 编辑 / 键盘），不是"选中排序揉在一起"。
- **闭包不是性能问题**：2,000,000 次调用基准，闭包 87.8ms / 接口 82.7ms，**每次多 3ns**。60fps 下 20 行 × 5 列 = 100 次/帧，差异 0.0003ms，占预算 0.002%。`LayoutBuilder` 在 `src` 与 `apps` 里**零调用点**，`itemBuilder` 这个名字在 Drift2 里**不存在**（真实的列表构建是 `LazyList::items()` / `TableColumn::cell()`）。

### 两条规则（零代码）

1. **事件分工**：业务用 `->command()`，只改子树 UI 态用 `on*`。
2. **数据边界**：控件收 `T|Readable`，**永不收 Future**。

## 1. 为什么不做全面重构

| 改动 | 真实影响面 | 结论 |
|---|---|---|
| 删 `make()` | **1579 处调用点** | 不做 |
| 目录按域重排 | **1002 行 `use`** | 不做 |
| 统一构造写法 | 无收益 | 不做 |

### 1.1 `make()` 分两类，不是一律"等价"

```php
// 转发型：make 只是 new 的别名，必填项本就在签名里
Select::make(array $options)      → return new self($options);
ComboBox::make(array $options)    → return new self($options);

// 校验型：make 里有校验，且没有 __construct
Table::make(array $columns, array $rows)
    → if ($columns === []) { Errors::report('Table 至少要有一列'); }
```

**修正**：之前说"`make()` 与 `new` 同签名等价"只对转发型成立。`Table` 没有 `__construct`，删 `make()` 会把校验一起删掉。

所以结论不是"一律不删"，而是：

- **转发型 79 个**：保留，它们与 `new` 同义，删了只是统一写法。
- **校验型（Table 这类）**：保留 `make()` 的校验，**补 `__construct`** 让 `new` 也能用——校验逻辑抽到构造函数，`make()` 退化为转发。

### 1.2 两种写法并存是可接受的

`Button::make('保存')` 与 `new Button('保存')` 语义相同，是"两种拼法"而不是"两套 API"。文档写清"两者等价，任选"，比 1579 处改动划算。

## 2. 第一件：主题收口（已落地）

### 2.1 现状复查：17 处里只有 9 处是真决策

```
$ctx->color(ColorToken::X) / $ctx->metric(MetricToken::Y)   12 处
  └─ TableState.php 11 处，Bind.php 1 处（docblock 示例，不是代码）
       ├─ 9 处配色决策  ← 该收
       └─ 2 处 metric 几何兜底（rowHeightPx() ?? metric(RowHeight)）  ← 不收

new Color(...) 硬编码                                        5 处
  └─ Button 2 / Segment 2 / ModalHost 1
```

**修正（落地时发现）**：原方案说"目标零 `ColorToken` / `MetricToken` / `new Color`"，
这个判据过严。`metric()` 的几何兜底是主题的**正当用法**（"没显式设行高就用主题默认"），
搬进 `TableTheme` 只会多一层间接。`src/Widget` 里另有 70 处普通 `color()`（Button 的
`Chrome`、Segment 的 `Muted` 等），那些是"这个控件该用哪个 token"的决策，同理不搬。

真正该动的是两类：**表格的 9 处决策**（散在 2737 行里，且"选中底"重复三次）
与 **5 处硬编码**（Button 与 Segment 各有一份完全相同的「白色 40 / 70」）。

### 2.2 改法：方法收 `ThemeData`（不是构造持有）

```php
final class TableTheme implements ThemeExtension
{
    // 字段全可空，null = 按全局主题推导 ⇒ 应用能只覆盖一项
    public function __construct(
        private readonly ?Color $selectedFill = null,
        private readonly ?Color $hoverFill = null,
        // …
    ) {}

    public function selectedFill(ThemeData $theme): Color
    {
        return $this->selectedFill ?? $theme->color(ColorToken::Accent)->withAlpha(self::SELECTED_ALPHA);
    }
}

// 控件里
$theme = $ctx->theme();
$palette = $theme->tableTheme();
return $palette->selectedFill($theme);
```

**修正（落地时发现）**：原方案写"构造时注入 `ThemeData`"，这条**不可行**——
`TableTheme` 本身存在 `ThemeData` 的 `extensions` 数组里，构造时那个 `ThemeData`
还没建成，谈不上持有。改成方法收参数。Flutter 的 `DataTableThemeData` 也是同一形状
（字段存 null，回落时才读 `ColorScheme`）。

另一处：原示例的 alpha 写 `24`，实际沿用代码里的 `36`——那是既有视觉，方案不该顺手改。

`BuildContext::color()` / `metric()` / `textSize()` **保留**：控件仍要用它们取
"这一处该用什么 token"，只是表格的成组决策不再散落。

### 2.3 优先级：字段级合并

```
实例覆盖（->style(...)）              ← 最高
  ↑ 非 null 才覆盖
主题·状态（tableStyle()）
  ↑
主题·基础（同一方法，Normal）
  ↑
框架兜底（ThemeData 默认 token）
```

与 CSS 层叠同构，也是 Flutter `merge()` 的语义。`BoxStyle` 字段已全可空，基础已具备。

**落地范围**：`TableTheme` 只实现下面两层（应用挂了扩展 → 用它的非 null 字段；否则读 token），
没有"控件实例级 `->style()`"那一层——表格的逐实例微调用的是既有 `Table::rowHeight()` 一类
控件 API，不另造一条样式覆盖链。上面两层足以支撑"默认即对 + 可整组换"。

### 2.4 重算成本：选了 A/B 之外的第三条

原方案担心"每次 `tableTheme()` 都 new 一个，每行调一次"。实际落地用**静态驻留默认实例**，
A 和 B 都不需要：

| 方案 | 做法 | 结果 |
|---|---|---|
| ~~A. 每帧重算~~ | 每次 new | 每行一次分配 —— 没必要 |
| ~~B. 主题级缓存~~ | `ThemeData` 内缓存 + 版本失效 | 多一个缓存，A91 踩过无上限缓存的坑 |
| **C. 静态驻留（已用）** | `TableTheme::fallback()` 返回同一个全 null 实例 | 零分配、零缓存机制 |

C 成立的理由：默认实例**字段全 readonly 且全 null**，共享它没有任何副作用；而应用挂了
自定义 `TableTheme` 时，那个实例本来就存在 `ThemeData::extensions` 里（只有一份），
`tableTheme()` 只是取回同一引用。两条路径都不产生新对象，所以缓存无从谈起。

`TableThemeTest` 里钉了身份判据：`fallback()` 两次调用必须是同一实例 —— 不是为了省分配，
而是 `AppScope::enter()` 用 `!=` 判多窗口主题一致，每次 new 会让"配置相同、缓存冷热不同"
的两个主题判不等，报一条假的主题不一致。

### 2.5 验收（落地后修正）

| 判据 | 口径 |
|---|---|
| `src/Widget/` 零 `new Color(` | **已达成**（硬编码清零，est 5 处） |
| `TableState` 零 `ColorToken` | **已达成**（9 处决策进 `TableTheme`） |
| `src/Widget/` 零 `ColorToken` | **不要求**（70 处普通取色是正当用法，见 §2.1） |
| 文档 token 计数 == 枚举成员数 | **已加判据**：原文档写 17 个、实际已 20 个，旧判据只做单向检查没咬红 |

## 3. Table 拆分：已完成（以下保留作参考）

**结论前置**：这件不用做。`TableSelection`（12+ 方法）/ `TableSort`（8+ 方法）/ `TableColumnWidth` / `TableRange` / `TableGeometry` / `TableContract` / `TableSelectionMode` / `TableSortDirection` 等 **15 个文件**已独立，`Table` 的 `selection()` / `sort()` 只是委托入口。`TableState` 剩的 2737 行是**交互状态机**（滚动 / 焦点 / 编辑 / 键盘），不是"选中排序揉在一起"。

### 3.1 现状：39 个 public 里 21 个是内部访问器

| 文件 | 行数 | public |
|---|---|---|
| `Table.php` | 531 | 39 |
| `TableColumn.php` | 410 | 26 |
| `TableState.php` | 2737 | 29 |

**修正**：39 个 public 不是"职责过载"的证据。拆开看：

- **对外链式配置 18 个**：`rowHeight` `headerHeight` `cacheExtent` `keyOf` `columnSpacing` `striped` `selection` `selectionFrom` `selectionMode` `selectionBehavior` `onCopy` `onSelectionChange` `onRowTap` `sort` `onSortChange` `columnWidths` `onColumnResize` `onCellEdit`
- **内部访问器 21 个**：`createState` `columnList` `rowList` `rowHeightPx` `headerHeightPx` `cacheExtentPx` `keyMapper` `columnSpacingPx` `isStriped` `selectionSet` `selectionReadable` `selectionModeValue` `selectionBehaviorValue` `copyHandler` `selectionChangeHandler` `rowTapHandler` `sortState` `columnWidthOverrides` `columnResizeHandler` `sortChangeHandler` `cellEditHandler`

后 21 个是 `TableState` / `Element` 调用的，**本来就该标 `@internal`**，不是要搬走的职责。

所以"public ≤ 10"是错误指标。正确指标是 **`@api` 方法 ≤ 10**。

### 3.2 拆法（按真实方法名）

| 搬走什么 | 具体方法 | 搬到哪 | 现状 |
|---|---|---|---|
| 选中 | `selection` `selectionFrom` `selectionMode` `selectionBehavior` `onSelectionChange` + 4 个访问器 | `TableSelection` | **已存在** |
| 排序 | `sort` `onSortChange` + `sortState` `sortChangeHandler` | `TableSort` | **已存在** |
| 列宽 | `columnWidths` `onColumnResize` + `columnWidthOverrides` `columnResizeHandler` | `TableColumnWidth` + `TableRange` | **已存在** |
| 编辑 | `onCellEdit` + `cellEditHandler` | `TableState` 内部 | 未外移，可留 |
| 复制 | `onCopy` + `copyHandler` | `TableState` 内部 | 未外移，可留 |
| 配色 | 11 处 token | `TableTheme`（§2） | **待做** |

`Table` 剩下约 9 个对外方法：`rowHeight` `headerHeight` `cacheExtent` `keyOf` `columnSpacing` `striped` `columnList` `rowList` `createState`。

### 3.3 目标（修正行数口径）

- `Table` 的 **`@api` 方法 ≤ 10**（public 总数可以更多，内部访问器标 `@internal`）。
- **拆分后每个类 ≤ 600 行**；`TableState` 保留 800–1000 行属正常——它只剩虚拟化 + 键盘导航 + 编辑草稿。
- 选中 / 排序 / 列宽 / 编辑四块各自可单测。

## 4. 热路径闭包：实测后不改

### 4.1 基准：每次多 3ns

2,000,000 次调用（解释器，预热 10 万次）：

```
闭包   87.8 ms
接口   82.7 ms
闭包慢 6.2%（每次多 3ns）
```

60fps 预算 16.7ms；20 行 × 5 列 = 100 次/帧 ⇒ 差异 **0.0003ms**，占预算 **0.002%**。

**结论**："闭包走动态执行"在实测下不构成性能问题。之前把它列为热路径问题，是定性判断没有量化的结果。

### 4.2 真实分布（比预想的小得多）

| 位置 | 调用点 | 形态 | 结论 |
|---|---|---|---|
| `LazyList::items($items, callable)` | 10 | `fn ($x) => XxxRow::make($x)` 纯转发 | **不改**：`XxxRow` 本身可单测 |
| `TableColumn::cell(callable)` | 1 | `isDisabled` 判断 + 三元（有逻辑） | **抽具名方法**（已做） |
| `LayoutBuilder` | **0** | 框架提供但应用未用 | 不改 |
| `Bind` | — | 子树级重建边界 | 保留 |
| `CustomPainter::paint` | — | 已是具名类 | 不动 |

`itemBuilder` 这个名字在 Drift2 里不存在 —— 之前是把 Flutter 的概念套了过来。

### 4.3 已做的示范

`TablePage` 的状态列原来是内联闭包：

```php
->cell(static fn(array $row): Widget => Text::make(UserDirectory::isDisabled((int) $row['id'])
    ? '停用' : '正常')->caption())
```

改为具名方法 + first-class callable：

```php
->cell(UserStatusText::of(...))
```

收益：可单测、IDE 能跳到判据出处、`cell(callable)` 的 API 一行不改。

### 4.4 判据：什么时候才该具名

| 闭包体内 | 结论 |
|---|---|
| 纯转发（`fn ($x) => Row::make($x)`） | 保留闭包 |
| 有分支 / 有业务判断 | 抽具名方法 |
| 每帧 + 有逻辑 | 抽具名方法（唯一强制项） |

不是"闭包一律消灭"，是"有逻辑的闭包不藏在参数里"。

## 5. 两条规则

### 5.1 事件分工

```php
new Button('保存')->command('user.save');                        // 业务
new Button('展开')->onPressed(fn () => $this->open->set(true));  // 子树 UI 态
```

判据：**handler 里写了 Store / 跨页 Cell，就该是 command。**

**修正**：之前写"lint：`on*` 闭包体内禁止 Store 写入"——不可行。静态分析 `$this->store->users->set()` 需要类型推断，PHP 做不到准确，会既漏报又误报。

降级为：**代码审查 + 文档规则**。不给"看起来能守"的假 lint。

### 5.2 数据边界

```php
new Table(rows: $v->data());   // 收数据
// 不是 new Table(load: fn () => ...) —— 控件永不收 Future
```

异步全在页面与组合根：

```php
// 组合根：决定数据从哪来
new UsersPage(fetch: fn (): Future => $app->http()->get('...'));

// 页面 State：持有 AsyncCommand
$this->rows = $this->asyncCommand($this->fetch);
public function build(BuildContext $ctx): Widget
{
    $v = $this->rows->value();          // 读即订阅，四态
    return new Table(rows: $v->data());
}
```

四态映射两种写法：复杂页自己 `match ($v->state())`；标准页用 `AsyncView`。`AsyncView` 的 `data:` 收具名 `AsyncContent`，不收闭包。

## 6. 自定义控件：三问

| 依次问 | 答"是" | 选 |
|---|---|---|
| 有子吗？ | 有 | 继续 |
| 要跨 build 记 UI 态吗？ | 要 | `StatefulWidget` + `State`（2 类） |
| 要自己算布局 / 画吗？ | 要 | `RenderBoxWidget` + `RenderBox`（2 类） |
| 都不 | — | `StatelessWidget`（1 类） |

**修正**：之前说"2 个类是本质的"——在**不引入额外运行时**的前提下成立。`flutter_hooks` 这类方案用一个函数 + hook 数组也能做，代价是引入"调用顺序"的隐式契约。AOT 下反射不可省 `createState()`，但仍保留这个前提。

自定义控件的链式 setter 必须调 `mutate()`，否则能绕过封存。加 lint。

## 7. 可复用：只抽"共享算法或契约"

### 7.1 已有且正确（不动）

| 抽象 | 覆盖 | 共享什么 |
|---|---|---|
| `Flex` | Row / Column | 布局算法 |
| `ToggleBase` | Checkbox / Radio / Toggle | 布尔值 + 变更 + 语义 |
| `SingleChildRenderObjectWidget` | 7 个 | 单子盒测量 |
| `MultiChildRenderObjectWidget` | 5 个 | 多子盒测量 |
| `LazyList` | LazyColumn / LazyRow | 虚拟化窗口 |

### 7.2 可抽（收益小，按需）

```php
interface ValueInput
{
    public function value(): mixed;                       // T|Readable
    public function onChanged(callable $handler): static;
    public function enabled(bool $on): static;
}
```

覆盖 10 个有 `value + onChanged` 的控件。用接口不用基类：值类型不同。

`DataView` 同理（Table / TreeView / LazyList）。

### 7.3 不该抽

- **展示类**（Text / Icon / Card / Divider）：没有共同形状。
- **外观相似但语义不同**：`Button` 与 `MenuItem` 共享基类的代价，就是现在 `NavButton` 上那两个开关字段（`labelVisible` / `centerLabel`）。

## 8. AOT 边界

| 档 | 位置 | 帧内次数 | 结论 |
|---|---|---|---|
| **热** | Widget 字段、RenderBox、BoxConstraints、每帧 builder | 几十 ~ 上百 | 不用属性钩子 / `readonly` / 闭包 |
| **温** | `BuildContext`（每帧构造一次） | 几次 | 可接受 |
| **冷** | `NetworkRecord` / `TableColumn` / `TableTheme` / 测试替身 | 一次或几次 | 可以 `readonly` / 闭包 |

约束：控件字段保持 `protected` 可变 + `mutate()` 守卫；构造必填靠参数校验；值对象可 `readonly`。

## 9. 验收（落地后修正）

1. `src/Widget/` 零 `new Color(` —— **已达成**；`TableState` 零 `ColorToken` —— **已达成**。
   不要求 `src/Widget/` 零 `ColorToken`（70 处普通取色是正当用法，见 §2.1）。
2. `Table` 的 **`@api` 方法 ≤ 10**；拆分后每个类 ≤ 600 行；四块各自可单测。（Table 拆分早已完成，此项仅作口径）
3. 热路径 builder 零 `\Closure`（`LayoutBuilder` / itemBuilder；`Bind` 保留）。（实测后不再要求，见 §4）
4. 控件构造签名零 `Future` 参数（lint）。
5. 自定义控件链式 setter 全部调 `mutate()`（lint）。
6. **golden 全部重跑**：主题收口改了颜色解析路径，即使色值相同，alpha 计算也可能差 1。
7. 文档 token 计数与枚举成员数一致 —— **已加判据**（旧判据只做单向检查，17 vs 实际 20 没咬红）。

**不再要求**：`make()` 零命中、目录重排、统一构造写法、`on*` 的 lint、
"控件层零 `ColorToken`"。

## 10. 已知风险（落地后）

| 风险 | 处理 |
|---|---|
| ~~`TableTheme` 每帧 new~~ | **已解**：`fallback()` 静态驻留，零分配零缓存（§2.4） |
| 新增 token 让主题面变宽 | 3 个 token 都有真实消费者（`theme` 判据守着）；HC 形态逐条给了判断理由 |
| 应用挂自定义 `TableTheme` 后主题判等 | `TableTheme` 是 readonly 值对象，同配置 `==` 相等；已加判据 |
| `Table` 补 `__construct` 时校验逻辑搬家 | 未做（Table 拆分早已完成，无需动） |
| golden 变色 | 色值全部沿用原值（alpha 36 / 白 40/70 / 黑 90），只换取值路径，应零差异 |

## 11. 一句话

**一件代码（表格配色收进 `TableTheme` + 3 个 token 消掉硬编码）+ 两规则（事件分工、数据边界）。**
`make()` 与 `new` 并存，目录扁平保留，闭包不动——这三项都用实测数据否掉了。

方案演进中推翻了自己 8 处判断：`make()` 等价（实际 Table 是带校验的构造）、`Bind` 可替代
（粒度不同）、Table 需拆分（早已完成）、闭包是性能问题（3ns）、`ColorToken` 归零（`metric()`
兜底是正当用法）、构造持有 `ThemeData`（自引用不可行）、主题级缓存（静态驻留即可）、
文档计数有判据（其实只做单向检查）。
