# 约束布局实战

> 本篇解决：怎样用一套单向约束把界面排好，以及滚动、溢出、自定义盒这些地方怎么做才不静默出错。

## 约束下行、尺寸上行

布局是单遍的。`RenderBox::layout(BoxConstraints)` 是 `final`，子类只实现 `performLayout(BoxConstraints): Size`：父把约束递下来，子在这一遍里算出自己的尺寸并给自己的子定位，尺寸再往上回。没有 `measure` / `place` 两步分离。

`layout()` 做三件事：调 `performLayout()` 拿测量尺寸；检查上界约束——只有**超过上界**才算违规，下界提升不算（父把尺寸定死是本职工作）；把结果用 `constraints->constrain()` 钳回约束内。所以在 `performLayout()` 里拿到 `Size` 后，真正被采用的是钳过的尺寸，算子节点位置要基于它。

方向是单向的：父给子 `layout()` 和 `setOffset()`，子永远不自己定位。`Element::adoptBoxes()` 后序把子盒收进父盒；绝对原点只有 `RenderBox::absoluteOrigin()` 一处沿父链累加，命中测试、IME 候选框、菜单锚点、语义几何都走它——自己沿 Element 链累加会重复算。

布局是纯函数：同样的约束必须给出同样的尺寸与子偏移，不要在 `performLayout()` 里读时钟、写字段或发事件。重排时机由调用方决定。

## 单位与量化

对外只有一种单位：**DIP（逻辑像素）**。布局、控件、主题、命中测试全程说 DIP；`Rect` / `Size` / `Point` / `EdgeInsets` 的字段都是 DIP。`dpi` 由平台报上来，`dpr = dpi / 96` 由 `Scale` 持有。

DIP → 设备像素有三类量，口径不同，别混：

| 量 | 走法 | 例子 |
|---|---|---|
| 位置 / 矩形 | 只经 `Scale`，别处不自己乘 `dpr` | 绘制矩形、裁剪矩形 |
| 长度 | 只乘 `dpr`，**不加偏移、不取整** | 圆角半径、描边宽度、字号、阴影圆角/偏移/模糊、虚线 on/off/phase、渐变半径、设备模式下的平移增量 |
| 落点 | 绘制侧自己 `round()` | 字形位图、位图目标像素（缓存键要整数，位图已在设备空间，见 `RasterCanvas::blendBitmap()`） |

`Scale` 的出口（三类量各一个）：

| 出口 | 语义 |
|---|---|
| `deviceX()` / `deviceY()` | 位置量：加画布偏移再乘 `dpr`，**不取整**（调用方在落点自己 `round()`） |
| `deviceRect()` | 位置量：加偏移后**一次** `quantizeRect` —— 偏移与量化同步，分成两步会差半个像素 |
| `deviceLength()` | 长度量：`logical × dpr`，不偏移、不取整 |
| `quantize()` / `quantizeRect()` | 纯量化：`round(logical * dpr)` |

位置量里，布局算出的尺寸、偏移、约束都不取整——取整的误差会累积进子盒。长度量是尺度而非坐标，量化会把 dpr=2 下的虚线砍成一半。画布实现里不许出现裸 `* $dpr`：位置与长度都从 `Scale` 走。

`RasterCanvas` 内部（裁剪矩形、字形落点）是**设备像素**空间，这是 `Rect` 唯一装设备坐标的地方；`device*` 一族存在的意义就是把这层混用收在一处。做过但没采用的方案是给设备像素单独一个 `DeviceRect` 类型（Compose 的 `Dp` / `Px` 双类型路线）——当前与 Flutter 同档：单一 `float` + `device*` 前缀约束；换它要连 `Scale` 与两个后端一起改。

## 常用容器与对齐

组合优先，别先写盒：

- `Row` / `Column` / `Each` 继承 `Flex`。**骨架走构造**：`Column::make(children: [...], spacing: 12.0)`（位置写法 `Column::make([...], 12.0)` 等价，`Row` 同；`Wrap` 另收 `runSpacing`，`Stack` 收 `children`）。**调参走链**：`paddingAll(float)` 给内边距，`cross(FlexAlign)` 定交叉轴对齐（`FlexAlign` 有 `Start` / `Center` / `End` / `Stretch` / `Baseline`），`main(MainAlign)` 定**主轴剩余空间**放哪里（`MainAlign` 有 `Start` / `Center` / `End` / `SpaceBetween` / `SpaceAround` / `SpaceEvenly`），`overflow()` 定策略。链式 `children()` / `spacing()` 仍然可用 —— 子列表要按条件追加时只能用它。
- **`main()` 不是 `Expanded` 的替代**：`grow` 是"占剩余"，`main()` 是"剩余没人要时放哪里"。有 `grow` 子时剩余已被分光，`main()` 自然什么都不做；溢出时也不参与（仍从起点排）。
- `Padding::make($child)->all()` / `symmetric()` / `only()`：只加内边距，尺寸由子决定。
- **内距三入口同口径**：`padding(EdgeInsets|EdgeInsetsDirectional)` / `paddingAll(float)` / `paddingOnly(l, t, r, b)`（没给的边 = 0，与 `EdgeInsets::only()`、`Padding::only()` 一致）。三者都经虚方法 `padding()` ⇒ `Column` / `Row` / `LazyColumn` / `LazyGrid` / `PopupPanel` 覆写一处即全家族生效，内距进各自的排布数学，不写进 `$mods`。
- `Center::make($child, $alignment?)`：居中或按 `Alignment` 放。
- **定尺寸直接设在控件上**：`$child->width($w)` / `->height($h)` / `->boxSize($w, $h)`。它们写进 `Modifier`，任何产盒的控件都能用。**不要**再包一层 `SizedBox::make($child)->width(…)` —— 多一层 Element，布局结果一样。
- **要区间而不是定值**：`->widthIn($min, $max)` / `->heightIn($min, $max)`（`null` = 该端不设）。子仍可在区间内按内容取尺寸；父约束更紧时听父的，与 `width()` 同一条规则。**没有 `ConstrainedBox`**：约束是修饰字段，不是包装控件（做成包装器会引入 `Expanded(ConstrainedBox(x))` 与 `ConstrainedBox(Expanded(x))` 的顺序陷阱）。
- `Expanded::make($child)->flex($share)`：在主轴上吃弹性份额，`RenderFlex` 读 `flex()`。
- `Offstage`：跳过 layout，尺寸为 null，命中测试自然为 null——切页保活就是靠它，不靠销毁。

修饰是盒的属性，`background` / `border` / `radius` / `padding` 一类方法写进 `Modifier`，`Element::syncBox()` 拿到盒后再 `setMods()`。不产盒的控件（`StatelessWidget`、没覆写 `createRenderObjectFromState()` 的 `StatefulWidget`、`ScrollView`、`LazyRow`、`ThemeScope`、`Offstage`）上直接套修饰不会生效，运行期撞守卫才 Fatal。要加边距就套 `Padding::make($x)`；**要定尺寸就套 `SizedBox::make($x)`** —— 这两个是给不产盒控件用的包装器，不是因为 `SizedBox` 才能定尺寸。lint `nonbox-decoration` 守这条（只认内联链，变量形式不追）。

`SizedBox` 本身是"空盒"：`SizedBox::make()` 无子用作空位与色块，`SizedBox::zero()` 表示"这一帧不显示"。

`->width()` 只给宽度、让高度交给内容更稳：高度小于内容会触发上界约束，把整帧拖垮。

### 四种对齐，各管一层

这一块最容易混的是"名字像、管的层不同"。按"管谁"记：

| 写法 | 管什么 | 用在哪 |
|---|---|---|
| `Column::cross(FlexAlign)` | 交叉轴上的子排列 | `Flex` 容器 |
| `Column::main(MainAlign)` | 主轴**剩余空间**的落位（居中 / 贴尾 / 两端 / 均分） | `Flex` 容器 |
| `->alignSelf(FlexAlign)` | 单个子覆盖父的交叉轴对齐 | `Flex` 的子 |
| `Stack::alignment(Alignment)` | 非定位子相对**盒**的位置 | `Stack` |
| `->alignContent(Alignment)` | 单个内容在**盒内**的位置 | 单子控件（`Align` / `Center` 是它的类形态） |

`alignContent` 用在 `Stack` 上不报错，但语义是"整块内容在盒里怎么放"——盒不比内容大时看不出变化。写错会留一条 `stack-align-content` 诊断。

### 基线对齐（图标 + 文字混排）

```php
Row::make()->spacing(6.0)->cross(FlexAlign::Baseline)->children([
    Icon::make(IconName::Check, 16.0),   // 无基线 ⇒ 按底边参与
    Text::make('已完成'),
]);
```

`FlexAlign::Baseline` 把一组混排的**首行基线**摆到同一条线上 —— 图标与文字按中心对齐总差几像素，按底对齐又被下行字母（`g` / `y`）带偏，基线是唯一"看起来齐"的那条线。

- 基线的**唯一来源是文本盒的首行**（`RenderBox::baseline()`；`RenderText` / `RenderRichText` 已实现，其余返回 `null`）。距离是"盒顶到基线"，**含内边距** —— 带 `padding` 的文本与裸文本混排才对得齐。
- **无基线的盒按底边当基线**参与：`SizedBox` 图标、色块不用特别处理，也不会被推到文字腰上。
- 锚点取全排**最靠下**的那条基线，靠上的子往下移；靠下的子不动。
- 三种退路都有声响：`Column` 上声明、`Wrap` 上声明 —— 各留一条 `[DX]` 诊断（竖直堆叠里每条基线各占一行，跨行摆基线要先对齐行高）；一个基线都没有时按 `Start` 排（原地不动，不会整排上移出盒）。

## 可拖动分栏

`SplitView` 是**唯一**能拖的两栏容器 —— `Dock` 五槽固定、`Flex` 只按 `grow` 分，都改不了比例。

```php
SplitView::make($this->sidebar(), $this->content())
    ->minFirst(180.0)     // 第一块最少 180px（窗口太小时比例让位于它）
    ->minSecond(320.0)
    ->fraction($this->store->sidebar())                    // 受控：值住应用
    ->onChanged(fn (float $f) => $this->store->setSidebar($f))
```

- `fraction` 是**比例**不是像素 —— 窗口缩放时两侧按比例跟随，不必在 resize 时重算。
- 拖动只调 `onChanged(新值)`，与 `Slider` 同一条受控纪律：**必须写回** `fraction()`，否则拖得动、松手回弹。
- 不给 `onChanged` 时分隔条不可拖（不亮光标、不接指针）—— 固定分栏用 `Dock` / `Flex`。
- 只做两栏。三栏以上用**嵌套**：`SplitView::make($nav, SplitView::make($list, $detail))`。
- 主轴无界（放进 `ScrollView`）时比例没有分母，两块按自然尺寸排。
- `padding()` 有效，但它会把分隔条一起内缩 —— 要线贯通整个高度，两侧留白在各自内部声明。

## 无界用 INF，不用 0 哨兵

`BoxConstraints`（在 `src/Geometry/`）用 `INFINITY = INF` 表示无界：`__construct()` 默认两轴 `min = 0.0`、`max = INF`。`unbounded()` 给两轴都无界，`capWidth($maxWidth)` 给"只限宽"的松约束，`tight(Size)` / `loose(Size)` 给紧/松约束，`hasBoundedWidth()` / `hasInfiniteHeight()` 等回答查询。

绝不拿 `0` 当"不限"的哨兵：0 是合法的上界，把它和无界混用会让"这段内容有多长"变成"这段内容不占地方"。也不要在调用点手写 `BoxConstraints::INFINITY`——只限宽走 `capWidth()`，让 `INF` 与数字的约定集中在一处。`constrain()` / `tighten()` 是纯函数，布局是纯函数的前提也靠它们。

`tight()` 把尺寸定死不是违反上界约束；`maxWidth` 超了才是。窗口帧会把违规降级为裁剪加诊断，纯布局（测试、快照）仍然中止。

## 溢出策略必须显式

`Overflow`（`src/Layout/`）是**舍弃方式**：`Clip`（默认）、`Scroll`、`Report`。判据一句话——这个容器在约束不足时是否必须选择舍弃方式？是就必须显式声明，默认值不许替会超的容器做决定。可能超的是 `Row`、`AppBar`、`Dock` 槽、自绘容器；`Text` / `Icon` / `Padding` 这类尺寸由内容或子决定的用默认值即可。`Report` 不是"不处理"，它响亮失败。

`Flex::overflow()` 接收策略。`RenderFlex` / `RenderDock` 不支持 `Scroll`（会报错并指路 `ScrollView`）：容器自己滚与 `ScrollView` 职责重叠。`Scroll` 是行为声明，不是裁剪开关——真正裁剪的是 `RenderScrollView` 自己在 `paintContent()` 里做的 `pushClip()`，与 `clipsOverflow()` 是两件事。

## 滚动与可见窗口切片

普通滚动用 `ScrollView`，横向滚动传 `vertical: false`；虚拟化列表用 `LazyColumn` / `LazyRow`，二者共用 `LazyListState`，轴只是一个参数。表用 `TableState`。

滚动条偏移是"就地更新"，不走重建也不走重排：`ScrollBarHost::setScrollOffset(Axis, float)` 就地改偏移并返回**夹过的**实际值，`applyScrollOffsets()` 把偏移写到子盒的 `offset` 上。只改 State 字段不落子盒 offset，画面会停在旧位置甚至整段 paint 被跳过；借 `markNeedsLayout()` 让它生效则会重排整棵树。State 持有偏移作为权威，推给盒之后要回写盒夹过的值，否则增量长期大于上限，真机表现是"滚轮转了画面不动"。

内容长度变化必然伴随 State 标脏重建，走完整 layout；只有滚动不必重建。虚拟化窗口就是在这种形状下守住的：`LazyListState` 记下上一帧窗口的内容坐标范围 `[windowStart, windowEnd)`，滚动时判"窗还盖不盖得住视口"，盖不住才 `markDirty()`。`overscan()` / `cacheExtent()` 是两端缓冲带，不是可选优化——没有它，偏移动一像素窗口就变，重建收益当场归零；两者的默认值都是 200px（`overscan(0)` / `cacheExtent(0)` 可关掉缓冲带、换最小节点数）。列宽可变的表用纯函数 `ExtentWindow::visible()` 求可见窗口。

滚轮三条入口按语义分：`scrollBy(Δ)` 立即改，`scrollByAxis(轴, Δ)` 立即且带轴判定（thumb 拖动要 1:1 跟手），`glideByAxis(轴, Δ)` 把一次增量摊成若干帧。动画 = 把大增量拆成小增量再交给现成的 `scrollBy()`，夹取、换窗、锚点都只写一份。

## 布局是纯函数

把 `performLayout()` 当纯函数写，有几条直接后果：

- 不要在里面读系统时间、读 Store、发命令或改 State。给定同一组约束，它必须给出同一组尺寸与偏移；否则快照、golden 与真机三者会各说各话。
- 布局是单遍的，但**不必全树重排**：盒按自动 relayout boundary 划分（根、父给紧约束、两轴显式尺寸；有基线的文本盒不作边界）。`markNeedsLayout()` 只上传到最近边界并登记进 `Pipeline` 脏表，帧只重排脏边界；边界尺寸真变才上传父。全树重排只发生在首帧、根约束变、结构变化、约束反馈轮与自校验开启时。代价仍靠"别在布局期做无关工作"控制，不要在盒里手写跨帧脏标记。
- 偏移这种"只改位置不改尺寸"的变化不该走重排：`applyScrollOffsets()` 直接写子盒 `offset`，并推 `paintEpoch` 保证那一帧必画；纯合成动画（如 `AnimatedOpacityState::tickFrame()`）只写盒的合成槽，连 layout 都不用跑。
- 量具是 `Pipeline::layoutCount()`。"重排了"与"没重排"画出来可能逐像素相同，只有计数器分得出来；判断优化是否生效要看它，不要只看截图。

盒换代序号只有 `Pipeline::layoutEpoch()` 一处；换盒本身仍要标脏（`Element::syncBox()` 把最近祖先盒标到边界，旧盒 `noteReplaced()` 撤掉脏登记），帧不再因"换过盒"一律整树重排。

## 自定义 RenderBox 只实现 performLayout

继承 `RenderBox` 或 `RenderProxyBox`，只实现 `abstract protected function performLayout(BoxConstraints): Size`。在里面：

1. 按约束算本盒尺寸（`constrain()` 后再用）；
2. 对每个子调 `child->layout($childConstraints)`，再用 `setOffset()` 给它相对位置；
3. 返回尺寸；超上界交给 `layout()` 的上界约束检查，不要自己吞。

需要时再覆写 `intrinsicWidth($height)` / `intrinsicHeight($width)`（父盒问固有高度的另一条路径）、`flex()`（默认 0）、`overflow()`（默认 `Clip`）。`RenderText::performLayout()` 按 `maxWidth` 只度量一次并留下 paragraph，是"度量一次、多处复用"的样板。

`Canvas` 没有 `scale`，只有 `save` / `translate` / `restore`，所以缩放要在几何层做：`IconSet::path()` 直接生成乘过 `size` 的 `Path`。`RenderBox` 已有非 readonly 的 `$size`，自定义盒的同名字段要另起名（如 `RenderIcon::$iconSize`），否则 Fatal。

想用组合解决问题的，先看 `TabView`（`Offstage` 保活）、`TreeView`（`StatelessWidget` + 现有布局原语）、`LazyGrid`（复用 `LazyColumn` 虚拟化），它们都不新增 Element 与 RenderBox。

## 相关

- [用 Widget 组合界面](./widgets.md)
- [自定义控件](./custom-widgets.md)
- [渲染模型](../concepts/rendering.md)
- [调试与量具](./debugging.md)
