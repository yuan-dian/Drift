# Widget

> 所有控件的根基类。 fluent-first：全部 API 活在同一个类上，链式方法以 `mutate()` 开头、`return $this` 收尾。 挂载时 Element 调 `seal()` 封存，封存后再写 ⇒ Fatal。

> 由 `php tools/api-doc.php --write` 从源码 `@api` 标注与 docblock 生成，勿手改；公开面口径见 [公开 API 面](../api-surface.md)。

| 项 | 值 |
|---|---|
| 命名空间 | `Drift\Widget` |
| 种类 | class |
| 层 | Widget |
| 源文件 | `src/Widget/Widget.php` |
| 公开成员 | 46（方法 46 · 属性 0 · 常量 0） |

## 方法（46）

### `__construct()`

```php
public function __construct()
```

★ 子类必须调 `parent::__construct()`。

### `key()`

```php
public function key(string|int $value): static
```

给本控件一个跨位置稳定的身份。
不给 ⇒ 身份由在 `children([...])` 里的位置决定；给了 ⇒ 重排也能保住 `State`。
`Each` 的 key 是**必填**的，因为列表重排最需要它。

### `mutate()`

```php
final protected function mutate(): void
```

链式修饰的统一入口 —— 一个口径一个落点，不是每方法各写一遍守卫。
封存后写入 ⇒ 响亮失败（Fatal 级，release 也中止）。
应用自定义 Widget 写自己的链式方法时**必须**调它，否则能绕过封存、在挂载后改字段。

### `focusOrder()`

```php
public function focusOrder(int $order): static
```

*来自 trait `WidgetFocus`*

显式指定本控件在同一父容器内的 Tab 序。

不声明 ⇒ 文档序（深度优先）。同一容器内混用有/无 `focusOrder` 时相对顺序有歧义；
该 lint 守卫尚未落地，当前行为是有序的排在无序的前面、同侧按文档序。

### `skipFocus()`

```php
public function skipFocus(): static
```

*来自 trait `WidgetFocus`*

整棵子树不进 Tab 序（典型：`AppBar` 的工具按钮组）。必须显式，不做"智能跳过"。

★ 只影响 Tab 序，不影响指针激活 —— 跳过 Tab 的按钮仍点得动；要"点不动"用 `disabled()`。
★ 复合控件别整块跳过：`skipFocus()` 挡不住方向键，把日期格全跳过后方向键够得着、
  Tab 却进不来。正确做法是 roving tabindex —— 只让活动格不跳，其余照跳；
  且占站 ⇔ 真按得动（没回调的格子不该占入口）。

### `autoFocus()`

```php
public function autoFocus(): static
```

*来自 trait `WidgetFocus`*

焦点**空着**时自动落到本控件（进页面 / 弹出模态之后就能直接打字）。

只认 Tab 序里**第一个**声明者，且只在没人聚焦时接管 —— 与 Flutter 的
`autofocus` 同语义。`skipFocus()` / `disabled()` 的子树不进 Tab 序，不参与。

### `cursor()`

```php
public function cursor(CursorShape $shape): static
```

*来自 trait `WidgetFocus`*

声明本控件（及未覆写的后代）的鼠标指针形状。

是声明不是状态：命中链取最深者，解析住在 `FocusManager`（与焦点链同源）。
不给自绘光标的口子 —— 那要把渲染路径拉进输入态，不划算。

### `draggable()`

```php
public function draggable(Draggable $value): static
```

*来自 trait `WidgetInteraction`*

声明"本控件及其子树可被拖动"。
拖动状态机住 `Drift\App\DragController`；指针驱动：down 记意图 → move 过阈值 begin → up 放置。

### `dragTarget()`

```php
public function dragTarget(DragTarget $value): static
```

*来自 trait `WidgetInteraction`*

声明"本控件接受放置"。

### `contextMenu()`

```php
public function contextMenu(ContextMenu $value): static
```

*来自 trait `WidgetInteraction`*

声明右键弹出的上下文菜单（挂在子树上，命中链向上找最近的声明者）。

### `hover()`

```php
public function hover(\Closure $handler): static
```

*来自 trait `WidgetInteraction`*

声明"指针悬停在我上面时通知我"。
只在目标变化时派发（进入 / 离开各一次）；回调签名 `function (bool $entered): void`。

### `pointer()`

```php
public function pointer(\Closure $handler, bool $ownsPress = false): static
```

*来自 trait `WidgetInteraction`*

声明"我要处理指针事件"。
★ 捕获不是"能收到更多事件"：捕获期指针事件不再命中测试（拖到控件外仍归我）；
  抬起 / 捕获者卸载 / 窗口失焦时自动释放。
`$ownsPress = true` ⇒ 命中链上最近声明者接管按下，跳过 `activateFocusedWidget()`，
  焦点照旧落上（键盘可达）。坐标是客户区坐标，要局部坐标减 `RenderBox::absoluteOrigin()`；
  回调第二参是命中的 `Element`（盒每帧重建 ⇒ 现取 `effectiveBox()`，别缓存盒）。

### `onLongPress()`

```php
public function onLongPress(\Closure $handler, float $holdMs = 500.0): static
```

*来自 trait `WidgetInteraction`*

声明"按住本控件 `$holdMs` 后通知我"。
回调 `\Closure(float, float): void`（触发坐标）；位移过拖动阈值则让位给 drag。

### `onDoubleTap()`

```php
public function onDoubleTap(\Closure $handler): static
```

*来自 trait `WidgetInteraction`*

声明"双击本控件时通知我"。
回调 `\Closure(float, float): void`；仅声明了本槽时才把单击延迟到连击窗口过期。

### `windowDrag()`

```php
public function windowDrag(\Closure $handler): static
```

*来自 trait `WidgetInteraction`*

声明"按在本控件上就拖动窗口"（无边框窗的标题栏替代品）。
只在命中的"本控件这一层"生效：沿父链遇到自己处理按下的控件（可聚焦 /
`Activatable` / 有 `pointer()`）就立刻让位，否则按钮会被一起拖走。
闭包无参；只在按下时调一次，不捕获指针（拖窗鼠标循环归平台）。

### `onFilesDropped()`

```php
public function onFilesDropped(\Closure $handler): static
```

*来自 trait `WidgetInteraction`*

声明"本控件（及其子树）接收系统拖放进来的文件"。
落点是命中 → 沿父链冒泡找最近声明者（`InputRouter::dispatchFilesDropped`），
所以包裹式控件也能挂。找不到声明者 ⇒ 静默丢弃（拖到不接收处是合法的）。
闭包 `\Closure(FilesDroppedEvent): void`；异常由路由层兜住、不吞消息泵。

### `keyboard()`

```php
public function keyboard(\Closure $handler): static
```

*来自 trait `WidgetInteraction`*

声明"我要处理键盘"。
★ 沿焦点控件的父链找"最近的声明者"（`FocusManager::dispatchKey`）——
  所以包裹式控件也能挂：`ComboBox` 包 `TextField` 时焦点在 `TextField`，
  而 `ComboBox` 自己声明的 `keyboard()` 照样收得到。
回调 `\Closure(KeyEvent, Element): (bool|KeyResult)`：
★ 两个形参必须写全：AOT 校验实参个数、解释器忽略多余实参（lint `callback-arity` 守）。
- `true` / `KeyResult::Handled` ⇒ 吃掉这个键；
- `false` / `KeyResult::Owned` ⇒ 不吃，但**这个键仍归我**（下游各环照跑，
  框架的方向键导航不跑）。默认口径，`Select` 面板关着靠它让位给激活；
- `KeyResult::Declined` ⇒ 不要这个键，交回框架默认语义（方向键几何导航 /
  翻页键滚容器）。**只认一两个键的控件必须用它**，否则就等于整组按键归我
  （树只认 ←→、日历只认 PageUp/PageDown 都是这么写的）。
第二个参数是**声明者自己**的 `Element`（拿 `effectiveBox()` 用）—— 不是焦点控件；
焦点控件可能在这条链的更深处（`ComboBox` 包 `TextField` 时就是这个形状）。
只对焦点控件那一支调（Tab / Shift+Tab 之后）。

### `tooltip()`

```php
public function tooltip(string $text): static
```

*来自 trait `WidgetInteraction`*

声明"悬停在我上面时显示这段提示"。
浮层生命周期归 `Application`（控件只把文字交出去）。多行由 `\n` 表达，渲染侧负责换行。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$text` | `string` | 单行提示文本 |

### `overlayPanel()`

```php
public function overlayPanel(\Closure $factory, ?float $maxWidth = null): static
```

*来自 trait `WidgetInteraction`*

声明"激活我时，浮一个面板"。
工厂收一个 `dismiss` 闭包（面板里的按钮拿不到 `Application`，只能由
`Application` 在开面板时注入）。声明了本字段 ⇒ 激活时开面板，不走 `onPressed` / 命令。
面板的落位 / 锚点 / 归属 / 关闭归 `Application`。

| 参数 | 类型 | 说明 |
|---|---|---|
| `$maxWidth` | `float\|null` | 面板宽上限（逻辑像素）。`null` = 框架默认（320）；需要并排两块的面板必须自报，否则默认上限会把 `Row` 挤爆。 |

### `overlaySignature()`

```php
public function overlaySignature(\Closure $signature): static
```

*来自 trait `WidgetInteraction`*

声明"我的面板在意什么" —— 一个字符串签名。
★ 签名必须是"语义"而不是"身份"：应用每次重建都造新实例，用对象身份比
  必然"天天在变" ⇒ 面板每帧重建 ⇒ 列表滚动位置回顶部。
求值时机：框架在锚点 Widget 换了之后才调一次，没重建就一次不调。

### `padding()`

```php
public function padding(EdgeInsets|EdgeInsetsDirectional $insets): static
```

*来自 trait `WidgetModifiers`*

四边等距内边距。

★ `padding` 是唯一"不该统一"的修饰：容器类刻意覆写它写自己的字段来拿
  padding 参与排布数学；塞回 `$mods` 会让布局再施加一次 ⇒ 双份内距且不报错。
  判据："盒怎么让位"→ `$mods`；"布局算法怎么用这个数"→ 自己字段。

### `boxSize()`

```php
public function boxSize(?float $width = null, ?float $height = null): static
```

*来自 trait `WidgetModifiers`*

定尺寸（`SizedBox` 的字段形态）：给了的那一轴钉死，`null` = 该轴透传。

### `aspect()`

```php
public function aspect(float $ratio): static
```

*来自 trait `WidgetModifiers`*

宽高比（宽 ÷ 高）—— `AspectRatio` 的字段形态，任意控件可用。
★ AOT 下写 `16.0 / 9.0` 不要写 `16 / 9`：后者在 tpc 生成的 C++ 里是
  整数除法（= 1），解释器里是 1.7778 ⇒ 真机悄悄变成 1:1。

### `widthIn()`

```php
public function widthIn(?float $min, ?float $max): static
```

*来自 trait `WidgetModifiers`*

宽度区间：`null` = 该端不设。子仍可在区间内按内容取尺寸（与 `width()` 定值不同）。

```php
->widthIn(180.0, 320.0)   // 弹层宽度随内容，但落在 180..320
->widthIn(null, 480.0)    // 只封顶
```

★ 两端都 `null` = 清掉区间。父约束更紧时听父的（与 `width()` 同一条规则）。

### `background()`

```php
public function background(Color $color): static
```

*来自 trait `WidgetModifiers`*

底色。

### `gradient()`

```php
public function gradient(?Gradient $gradient): static
```

*来自 trait `WidgetModifiers`*

底色换成一个渐变（盒内比例的形态，不需要知道盒多大）。
与 `->background($c)` 同时声明时画渐变；`->gradient(null)` 清掉它，实色才算数。

### `borderDash()`

```php
public function borderDash(?DashPattern $dash): static
```

*来自 trait `WidgetModifiers`*

边框改虚线（`null` = 回到实线）。
只声明图案这一轴：颜色与宽度照常逐轴取 —— 没声明 `border()` 时拿到的是主题那根边，
不是"什么也不做"。

### `shadow()`

```php
public function shadow(BoxShadow ...$layers): static
```

*来自 trait `WidgetModifiers`*

阴影层（`BoxShadow` 列表，先声明的先画、后声明的盖在上面；零参 = 不画）。

一层：`->shadow(BoxShadow::elevation(Elevation::Raised))`（按浓度推几何）。
多层：`->shadow($near, $far)` —— 近处实、远处虚是"浮起来"的主要线索。
阴影画在盒外 ⇒ 父布局不留白，块间留 ≥ 4px 否则邻块底色盖掉它。

★ 只此一个入口：浓度糖在 `BoxShadow::elevation()`，绘制在 `ShadowPainter`。
★ 变参元素**不可空**（与 `TextField::inputFormatters()` 同形）：可空元素本身
  是支持的（变参恒编译成 `php::Array`，见 `aot-constraints.md` 第六节），
  但「零层」已经由零参表达，再收 `null` 就是同一件事的第二种写法。

### `opacity()`

```php
public function opacity(float $value): static
```

*来自 trait `WidgetModifiers`*

不透明度（`1.0` = 不透明）。
声明值：`RenderBox::setMods()` 读一次初始化合成参数，动画走 `RenderBox::setCompose()`
直接写盒；rebuild 后回到这里声明的值。

### `translate()`

```php
public function translate(float $dx, float $dy): static
```

*来自 trait `WidgetModifiers`*

绘制期平移（不开层、不重排）—— 合成维，与 `opacity()` 同一组。

### `disabled()`

```php
public function disabled(bool $on = true): static
```

*来自 trait `WidgetModifiers`*

禁用：不接指针、不进 Tab 序、不进可聚焦表、语义 `enabled=false`、置灰。
一个声明、四处消费：命中测试早退、焦点跳过、语义 `IsEnabled=false`、绘制乘 `DISABLED_ALPHA`。
与 `skipFocus()` 分工：后者只移出 Tab 序仍点得动，本方法连"点得动"一起取消。

### `inert()`

```php
public function inert(bool $on = true): static
```

*来自 trait `WidgetModifiers`*

惰性：整棵子树不接指针、不进焦点、不进语义树，但照常排版绘制。

与 `disabled()` 差在**穿透 vs 吸收**：禁用的控件把点击吃掉（它存在但拒绝），
惰性的控件让点击落到它下面的东西上（这层对交互不存在）。转场期退场的旧页、
被模态盖住的背景层用它；要"看着灰且点不动"仍然用 `disabled()`。

### `clip()`

```php
public function clip(bool $on = true): static
```

*来自 trait `WidgetModifiers`*

把内容裁到盒矩形（含内边距）。`clip(false)` 可显式关掉。
与容器 `->overflow(Overflow::Clip)` 分工：前者管布局期"放不下报错还是夹住"，
`clip()` 管绘制期"画时裁掉"；会超的容器两者都要。装饰（背景 / 边框 / 圆角 / 阴影）不被裁。

### `repaintBoundary()`

```php
public function repaintBoundary(bool $on = true): static
```

*来自 trait `WidgetModifiers`*

声明本盒为重绘边界：内容没变时只重放上次录下的绘制命令，跳过整棵子树的 `paint()`。
只给粗粒度子树开（滚动内容区、LazyColumn 行、Table 行区）；给小盒开是负收益。

### `alignContent()`

```php
public function alignContent(Alignment|AlignmentDirectional $alignment): static
```

*来自 trait `WidgetModifiers`*

把内容在本盒内按锚点摆放（`Align` / `Center` 的字段形态）。
只对**单子**有意义：多子容器（`Stack` / `Flex`）用它们自己的对齐 API
（`Stack::alignment()` / `Flex::cross()`），在本类上调它多数场景看不出变化。
与 `alignSelf()` 不同：`alignSelf` 只在 `RenderFlex` 消费（无 Flex 父是死字段），本修饰任何盒都消费。

### `centerContent()`

```php
public function centerContent(bool $on = true): static
```

*来自 trait `WidgetModifiers`*

把内容在本盒内居中（`Alignment::center()` 的糖）。

### `grow()`

```php
public function grow(int $weight): static
```

*来自 trait `WidgetModifiers`*

主轴放大份额（`Expanded` 的字段形态）。

### `shrink()`

```php
public function shrink(int $weight): static
```

*来自 trait `WidgetModifiers`*

主轴压缩份额（`Flexible` 的字段形态）。
空间不够按 `shrink × 起始尺寸` 加权压缩。下限是 0 无保底：被压到 0 不报错；
`width` 也压不动（`tighten()` 把 `width` 夹进父区间，紧约束一起夹成 0）。

### `positioned()`

```php
public function positioned(?float $left = null, ?float $top = null, ?float $right = null, ?float $bottom = null): static
```

*来自 trait `WidgetModifiers`*

声明本控件在层叠父容器（`Stack`）里的位置。
★ 只有 `Stack` 读它：父不是 `Stack` ⇒ 四条边是死字段、不报错。
`null` = 该边不声明（不是 0）：声明一条 ⇒ 贴那边；两条对边 ⇒ 该轴拉伸；
没声明的轴按 `Stack::alignment()`。定位子不撑大 `Stack`（全定位子的 `Stack` 尺寸 0，要自己套 `SizedBox`）。

### `transform()`

```php
public function transform(Matrix2D $matrix, bool $aroundCenter = false): static
```

*来自 trait `WidgetModifiers`*

绘制期仿射变换：不参与布局，只改画出来的样子。
不影响布局 ⇒ 放大后视觉溢出到邻居；命中测试跟着变换（`RenderBox::hitTest()` 反变换）：
点在变换后可见位置才命中。`$aroundCenter` 为真 ⇒ 以盒中心为原点。

### `rotate()`

```php
public function rotate(float $degrees): static
```

*来自 trait `WidgetModifiers`*

绕盒中心旋转 `$degrees` 度（顺时针为正，与 Skia / CSS 同向）。

### `scale()`

```php
public function scale(float $factor): static
```

*来自 trait `WidgetModifiers`*

绕盒中心等比缩放（1.0 = 不变；负值会镜像，不拦）。

### `semantics()`

```php
public function semantics(SemanticsRole $role, ?string $name = null, ?string $value = null, ?bool $enabled = null): static
```

*来自 trait `WidgetSemantics`*

声明"这个控件是什么"—— 角色 + 人读信息，供 `SemanticsBuilder` 建语义树。

```php
Button::make('保存', 'doc.save')   // 内部即 ->semantics(Button, '保存')
TextField::make()->label('邮箱')    // label 同时是可访问名
```

★★ **这是字段赋值，不是虚方法覆写**（§9 P3）：tpc 有全程序去虚化缺陷，
  "基类给默认实现 + 子类覆写 `semantics()`" 会被**静默忽略**，症状是
  "所有节点角色为空"且编译期不报错。控件必须在自己的构造/设值处调它。
★ 不声明 = 不进语义树（加性）：`Text` / `Row` / `Card` 这类结构与叶子一律不调。
★ `null` 参数 = "不动这一项"（便于分次补设，如先角色后取值）。

### `semanticsRange()`

```php
public function semanticsRange(float $min, float $max): static
```

*来自 trait `WidgetSemantics`*

声明取值区间（只对 `range` 族角色有意义：`Slider` / `Progress`）。

```php
$w->semantics(SemanticsRole::Slider, $label, '42', true)->semanticsRange(0, 100);
```

★ `UIA IRangeValueProvider` 必须有 `Minimum`/`Maximum`；不给 ⇒ 两者都是 0。

### `semanticsState()`

```php
public function semanticsState(?bool $selected = null, ?bool $expanded = null, int $level = 0): static
```

*来自 trait `WidgetSemantics`*

声明"这个控件现在是什么状态"（§65）—— 选中 / 展开 / 层级。

```php
$row->semanticsState(selected: true, expanded: false, level: 2);
```

★★ `null` 与 `false` **不是一回事**：`null` = 没有该概念（UIA 不提供对应
  Pattern，客户端据此知道"不可展开/不可选"）；`false` = 有概念且现在是关的。
  混用会让每个按钮都声称自己能展开。

### `semanticsMeta()`

```php
public function semanticsMeta(?string $hint = null, ?string $automationId = null, ?string $acceleratorKey = null): static
```

*来自 trait `WidgetSemantics`*

声明静态描述：读屏提示 / 自动化 ID / 快捷键（`null` = 不动这一项）。
