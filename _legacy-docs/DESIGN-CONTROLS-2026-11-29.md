# UI 层方案：三件该改的事

> 2026-11-29 · 方案（review 修正版）· 未改 `src/` · 待裁决
>
> 本版依据真实影响面收缩了范围，并按 review 修正了 6 处错误假设。

## 0. 结论

只做**三件代码 + 两条规则**。其余不动。

### 只剩一件代码

| # | 事 | 状态 |
|---|---|---|
| 1 | **主题收口** | 待做：17 处（12 处 `$ctx->color/metric` + 5 处 `new Color`） |
| 2 | ~~Table 拆分~~ | **已完成**：`TableSelection` / `TableSort` / `TableColumnWidth` / `TableRange` 等 **15 个文件**已独立 |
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

## 2. 第一件：主题收口

### 2.1 现状：17 处，不是 12 处

```
$ctx->color(ColorToken::X) / $ctx->metric(MetricToken::Y)   12 处
  └─ TableState.php 11 处，Bind.php 1 处

new Color(...) 硬编码                                        5 处
```

**修正**：之前只数了 `$ctx->color`，漏了 5 处 `new Color(...)`。这些同样不吃主题，换主题时不会跟着变。

目标：**零 `ColorToken` / `MetricToken` / `new Color`**。5 处硬编码逐条判断——是"语义色"就换 token，是"叠加效果"（如 hover 白色半透明）就保留并注明理由。

### 2.2 改法：主题持有 ThemeData，方法只收业务参数

```php
final class TableTheme
{
    // 构造时注入，方法不再收 $ctx —— 避免 $ctx->theme()->tableStyle()->rowBackground($ctx, ...) 绕圈
    public function __construct(private readonly ThemeData $theme) {}

    public function rowBackground(bool $selected, int $index): ?Color
    {
        if ($selected) {
            return $this->theme->color(ColorToken::Accent)->withAlpha(24);
        }
        return $index % 2 === 1 ? $this->theme->color(ColorToken::Pane) : null;
    }

    public function headerStyle(): TextStyle
    {
        return $this->theme->textStyle(TextRole::Caption);
    }
}

// 控件里
$bg = $ctx->theme()->tableStyle()->rowBackground($selected, $index);
```

**修正**：原写法 `rowBackground(BuildContext $ctx, ...)` 与 `$ctx->theme()->tableStyle()` 构成循环依赖（从 `$ctx` 拿主题，又把 `$ctx` 传回去读 token）。改为构造持有 `ThemeData`。

`BuildContext::color()` / `metric()` / `textSize()` **保留**——主题实现者（`TableTheme` / `ButtonTheme`）需要读 token，但控件不再直接调。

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

### 2.4 必须回答：主题切换时的重算成本（review 补充）

`TableTheme` 每次 `tableStyle()` 都 new 一个，`rowBackground()` 每行调一次（可见 20 行 = 20 次）。这比现在"控件自己拼 token"多一层对象分配。

两条路，**实施前必须选定**：

| 方案 | 做法 | 代价 |
|---|---|---|
| A. 每帧重算 | `tableStyle()` 每次 new | 简单；每帧 20 次小对象分配，需量具验 |
| B. 主题级缓存 | `ThemeData` 内缓存 `TableTheme` 实例，`withExtension` 时失效 | 多一个缓存；A91 已踩过"无上限缓存"的坑，必须绑主题版本 |

倾向 **B**，但先按 A 落地并用 `recorder-overhead` 量具确认，超标再上缓存。

### 2.5 验收

`src/Widget/` 零 `ColorToken::` / `MetricToken::` / `new Color(`（lint 守；白名单仅限注明的叠加效果）。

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

## 9. 验收（按 review 修正）

1. `src/Widget/` 零 `ColorToken::` / `MetricToken::` / `new Color(`（白名单仅限注明的叠加效果）。
2. `Table` 的 **`@api` 方法 ≤ 10**；拆分后每个类 ≤ 600 行；四块各自可单测。
3. 热路径 builder 零 `\Closure`（`LayoutBuilder` / itemBuilder；`Bind` 保留）。
4. 控件构造签名零 `Future` 参数（lint）。
5. 自定义控件链式 setter 全部调 `mutate()`（lint）。
6. **golden 全部重跑**：主题收口改了颜色解析路径，即使色值相同，alpha 计算也可能差 1。

**不再要求**：`make()` 零命中、目录重排、统一构造写法、`on*` 的 lint。

## 10. 已知风险（review 后）

| 风险 | 缓解 |
|---|---|
| `TableTheme` 每帧 new，20 行 = 20 次分配 | 先按 A 落地，`recorder-overhead` 量具验；超标切 B（主题级缓存 + 版本失效） |
| `Table` 补 `__construct` 时校验逻辑搬家 | 校验抽成私有方法，`make()` 与 `__construct` 都调它 |
| `Table` 拆分破坏调用方 | 保留旧方法一个版本，标 `@deprecated`，内部转调新类 |
| golden 变色 | 先跑一次基线，逐张确认差异原因（alpha 四舍五入可接受） |

## 11. 一句话

三件代码（主题 17 处、Table 3678 行、闭包 3 处）+ 两规则（事件分工、数据边界）。`make()` 与 `new` 并存，目录扁平保留。review 修正了 6 处错误假设，其中两处（`make()` 等价、`Bind` 可替代）如果照原方案做会出错。
